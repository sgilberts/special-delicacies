<?php

namespace App\Services;

use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\Reservation;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Phase 15 (P15.7) — reservation deposit payments.
 *
 * Deposits are recorded in the shared `payment_transactions` ledger with
 * purpose `reservation_deposit`. Only a server-verified provider charge may
 * credit the reservation; a redirect, failed charge, cancelled charge or
 * duplicate callback never changes the outstanding balance.
 */
class ReservationPaymentService
{
    public const PURPOSE = 'reservation_deposit';

    public function __construct(
        private readonly ReservationSettings $settings,
        private readonly ReservationNotifier $notifier,
        private readonly AuditService $audit,
        private readonly FinancialLocks $locks,
    ) {}

    public function pendingTransaction(Reservation $reservation): ?PaymentTransaction
    {
        return PaymentTransaction::query()
            ->where('reservation_id', $reservation->id)
            ->where('payment_purpose', self::PURPOSE)
            ->where('status', 'pending')
            ->latest('id')
            ->first();
    }

    /**
     * Create (or reuse) the pending deposit transaction for a reservation.
     *
     * Serialised on the reservation lock so two simultaneous "pay deposit"
     * clicks cannot open two live checkouts for the same reservation.
     */
    public function createIntent(Reservation $reservation, Request $request): PaymentTransaction
    {
        return DB::transaction(function () use ($reservation) {
            \App\Models\ReservationLock::query()->where('name', 'reservations')->lockForUpdate()->first();
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);

            if ($locked->status !== Reservation::STATUS_AWAITING_PAYMENT) {
                throw new DomainException('This reservation is not awaiting a deposit.');
            }
            if (! $locked->holdIsLive()) {
                throw new DomainException('The payment hold for this reservation has expired. Please contact the restaurant.');
            }

            $depositMinor = PaymentAllocationService::toMinorUnits((string) $locked->deposit_required);
            $paidMinor = PaymentAllocationService::toMinorUnits((string) $locked->amount_paid);
            $outstandingMinor = max(0, $depositMinor - $paidMinor);
            if ($outstandingMinor <= 0) {
                throw new DomainException('No deposit is outstanding on this reservation.');
            }
            $outstanding = PaymentAllocationService::formatMinorUnits($outstandingMinor);

            $gateway = app(GatewayPaymentService::class)->configuredGateway();
            if (! $gateway) {
                throw new RuntimeException('Online payment is not configured. Please contact the restaurant to pay the deposit.');
            }

            $existing = $this->pendingTransaction($locked);
            if ($existing) {
                if (PaymentAllocationService::toMinorUnits((string) $existing->amount) === $outstandingMinor) {
                    return $existing;
                }
                // The deposit changed after the checkout was created: retire the
                // stale pending intent so only the current amount can be paid.
                $existing->forceFill(['status' => 'cancelled'])->save();
            }

            return PaymentTransaction::create([
                'order_id' => null,
                'reservation_id' => $locked->id,
                'customer_id' => $locked->customer_id,
                'organisation_id' => $locked->organisation_id,
                'payment_purpose' => self::PURPOSE,
                'transaction_reference' => 'RSVDP-'.Str::upper(Str::random(12)),
                'provider' => $gateway->provider,
                'payment_method' => 'gateway',
                'amount' => $outstanding,
                'currency' => 'GHS',
                'status' => 'pending',
                'metadata' => [
                    'reservation_id' => $locked->id,
                    'reservation_reference' => $locked->reference,
                    'gateway_id' => $gateway->id,
                ],
                'reporting_date' => now()->toDateString(),
            ]);
        }, 3);
    }

    /**
     * Start hosted checkout for the outstanding deposit.
     *
     * @return array{checkout_url: string, transaction_reference: string, amount: string}
     */
    public function initialize(Reservation $reservation, Request $request): array
    {
        $gateway = app(GatewayPaymentService::class)->configuredGateway();
        if (! $gateway) {
            throw new RuntimeException('Online payment is not configured. Please contact the restaurant to pay the deposit.');
        }
        $transaction = $this->createIntent($reservation, $request);
        $email = $reservation->contact_email ?: $reservation->customer?->email;
        if (! $email) {
            throw new RuntimeException('An email address is required to pay the deposit online.');
        }

        $frontendUrl = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $callbackUrl = $frontendUrl.'/reservations/'.rawurlencode($reservation->reference)
            .'?reference='.rawurlencode($transaction->transaction_reference);

        $checkoutUrl = app(GatewayPaymentService::class)->initializeReservationDeposit(
            $transaction,
            $gateway,
            (string) $email,
            (string) $reservation->contact_name,
            $reservation->contact_phone,
            $callbackUrl,
        );

        $transaction->forceFill([
            'provider' => $gateway->provider,
            'metadata' => array_merge((array) $transaction->metadata, [
                'gateway_id' => $gateway->id,
                'checkout_url' => $checkoutUrl,
            ]),
        ])->save();

        return [
            'checkout_url' => $checkoutUrl,
            'transaction_reference' => $transaction->transaction_reference,
            'amount' => (string) $transaction->amount,
        ];
    }

    /**
     * Verify a deposit with the provider, then return the current state.
     *
     * @return array{provider_status: ?string, transaction: ?PaymentTransaction, reservation: Reservation}
     */
    public function verify(Reservation $reservation, ?string $reference = null): array
    {
        $transaction = null;
        if ($reference) {
            $transaction = PaymentTransaction::query()
                ->where('reservation_id', $reservation->id)
                ->where('payment_purpose', self::PURPOSE)
                ->where('transaction_reference', $reference)
                ->first();
        }
        $transaction ??= $this->pendingTransaction($reservation);
        if (! $transaction) {
            throw new DomainException('No deposit payment is awaiting verification.');
        }

        $providerStatus = $transaction->status === 'succeeded'
            ? 'success'
            : app(GatewayPaymentService::class)->verifyReservationDepositCharge($transaction);

        return [
            'provider_status' => $providerStatus,
            'transaction' => $transaction->fresh(),
            'reservation' => $reservation->fresh(),
        ];
    }

    /**
     * Credit a provider-verified deposit exactly once and apply the resulting
     * reservation state. Safe to call repeatedly (duplicate callbacks).
     */
    public function applyVerified(PaymentTransaction $transaction, ?string $providerReference = null): PaymentTransaction
    {
        return $this->locks->run(function () use ($transaction, $providerReference) {
            $lockedTransaction = PaymentTransaction::query()->findOrFail($transaction->id);
            if ($lockedTransaction->status === 'succeeded') {
                return $lockedTransaction->fresh();
            }
            // A replaced or failed checkout can still be paid at the provider. A
            // verified charge is real money, so those are recorded too.
            if (! in_array($lockedTransaction->status, ['pending', 'cancelled', 'failed'], true) || $lockedTransaction->payment_purpose !== self::PURPOSE) {
                return $lockedTransaction->fresh();
            }

            $lockedTransaction->forceFill([
                'status' => 'succeeded',
                'provider_reference' => $providerReference ?: $lockedTransaction->provider_reference,
                'verified_at' => now(),
                'received_at' => now(),
                'reporting_date' => now()->toDateString(),
            ])->save();

            $reservation = Reservation::query()->findOrFail($lockedTransaction->reservation_id);

            $paidMinor = $this->refreshPaid($reservation);
            $depositMinor = PaymentAllocationService::toMinorUnits((string) $reservation->deposit_required);

            $late = false;
            if ($reservation->status === Reservation::STATUS_AWAITING_PAYMENT) {
                if ($reservation->hold_expires_at !== null && $reservation->hold_expires_at->isFuture() && $paidMinor >= $depositMinor) {
                    $reservation->forceFill([
                        'status' => Reservation::STATUS_CONFIRMED,
                        'confirmed_at' => now(),
                        'hold_expires_at' => null,
                    ]);
                } elseif ($reservation->hold_expires_at !== null && $reservation->hold_expires_at->isPast()) {
                    // The resource may already have been reallocated: never
                    // auto-confirm a late payment.
                    $late = true;
                    $reservation->forceFill([
                        'status' => Reservation::STATUS_EXPIRED,
                        'expired_at' => now(),
                        'hold_expires_at' => null,
                    ]);
                }
            } elseif (! $reservation->acceptsPayment()) {
                $late = true;
            }

            $reservation->save();
            app(ServicePaymentNotifier::class)->received($lockedTransaction);

            $this->recordEvent($reservation, 'deposit_verified', $lockedTransaction, $late);
            if ($late) {
                $this->recordEvent($reservation, 'late_payment', $lockedTransaction, true);
                $this->notifier->afterCommit(function (ReservationNotifier $notifier) use ($reservation): void {
                    $notifier->staff($reservation, 'late_payment', "A deposit was received after this reservation was {$reservation->status}. Review and reallocate or refund through the existing workflow.");
                    $notifier->customer($reservation, 'late_payment', $reservation->status === Reservation::STATUS_EXPIRED
                        ? 'Your payment was received, but the held slot had expired. Our team will contact you.'
                        : "Your payment was received, but this reservation is {$reservation->status}. Our team will contact you about returning it.");
                });
            } elseif ($reservation->status === Reservation::STATUS_CONFIRMED) {
                $this->recordEvent($reservation, 'confirmed', $lockedTransaction, false);
                $this->notifier->afterCommit(function (ReservationNotifier $notifier) use ($reservation): void {
                    $notifier->customer($reservation, 'deposit_verified', 'Your deposit has been verified.');
                    $notifier->customer($reservation, 'confirmed');
                });
            } else {
                $this->notifier->afterCommit(fn (ReservationNotifier $notifier) => $notifier->customer($reservation, 'deposit_verified'));
            }

            $this->audit->log(null, 'reservation.deposit.verified', 'Reservation deposit verified', $reservation, null, [
                'transaction_reference' => $lockedTransaction->transaction_reference,
                'amount' => (string) $lockedTransaction->amount,
                'currency' => $lockedTransaction->currency,
                'payment_status' => $reservation->payment_status,
                'reservation_status' => $reservation->status,
                'late' => $late,
            ]);

            return $lockedTransaction->fresh();
        }, payments: [$transaction->id], reservation: $transaction->reservation_id);
    }

    /** Close a failed/cancelled checkout without touching the balance. */
    public function markFailed(PaymentTransaction $transaction, string $status): void
    {
        if (! in_array($status, ['failed', 'cancelled'], true)) {
            return;
        }

        DB::transaction(function () use ($transaction, $status): void {
            $locked = PaymentTransaction::query()->lockForUpdate()->find($transaction->id);
            if (! $locked || $locked->status !== 'pending' || $locked->payment_purpose !== self::PURPOSE) {
                return;
            }
            $locked->forceFill(['status' => $status])->save();
        });
    }

    /**
     * Recompute what has been paid on a reservation, in place.
     *
     * An issued invoice's ledger is authoritative once there is one (it already
     * holds the deposit). Otherwise it is every verified deposit less confirmed
     * refunds, so a replayed callback can never credit the reservation twice.
     */
    public function refreshPaid(Reservation $reservation): int
    {
        $invoices = app(ReservationInvoiceService::class);
        $invoice = $invoices->issuedInvoice($reservation);
        if ($invoice) {
            $invoices->creditDeposits($reservation, $invoice);
            $reservation->refresh();

            return PaymentAllocationService::toMinorUnits((string) $reservation->amount_paid);
        }

        $sum = fn ($amounts): int => $amounts->sum(fn ($amount): int => PaymentAllocationService::toMinorUnits((string) $amount));
        $deposits = PaymentTransaction::query()
            ->where('reservation_id', $reservation->id)
            ->where('payment_purpose', self::PURPOSE)
            ->whereIn('status', ['succeeded', 'refunded']);
        $refunds = RefundRequest::query()
            ->whereIn('payment_transaction_id', (clone $deposits)->select('id'))
            ->where('status', RefundRequest::STATUS_CONFIRMED);
        $paid = max(0, $sum($deposits->pluck('amount')) - $sum($refunds->pluck('amount')));

        $reservation->forceFill([
            'amount_paid' => PaymentAllocationService::formatMinorUnits($paid),
            'payment_status' => self::paymentStatus(
                PaymentAllocationService::toMinorUnits((string) $reservation->deposit_required),
                $paid,
                PaymentAllocationService::toMinorUnits((string) $reservation->price_total),
            ),
        ]);

        return $paid;
    }

    public static function paymentStatus(int $depositMinor, int $paidMinor, int $totalMinor): string
    {
        if ($totalMinor > 0 && $paidMinor >= $totalMinor) {
            return Reservation::PAYMENT_PAID;
        }
        if ($depositMinor > 0 && $paidMinor >= $depositMinor) {
            return Reservation::PAYMENT_DEPOSIT_PAID;
        }

        return $depositMinor > 0 ? Reservation::PAYMENT_PENDING : Reservation::PAYMENT_NOT_REQUIRED;
    }

    private function recordEvent(Reservation $reservation, string $type, PaymentTransaction $transaction, bool $late): void
    {
        \App\Models\ReservationStatusEvent::create([
            'reservation_id' => $reservation->id,
            'event_type' => $type,
            'from_status' => null,
            'to_status' => $reservation->status,
            'actor_type' => 'system',
            'actor_id' => null,
            'notes' => $late ? 'Payment received after the booking closed.' : null,
            'metadata' => [
                'transaction_reference' => $transaction->transaction_reference,
                'amount' => (string) $transaction->amount,
            ],
        ]);
    }
}
