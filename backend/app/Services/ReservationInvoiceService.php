<?php

namespace App\Services;

use App\Models\CommercialDocument;
use App\Models\CommercialDocumentHistory;
use App\Models\Customer;
use App\Models\PaymentAllocation;
use App\Models\PaymentAllocationOperation;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\Reservation;
use App\Models\RestaurantSetting;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Reservation-specific invoices on top of the existing commercial-document and
 * payment-allocation foundation.
 *
 * The invoice is a `CommercialDocument` (type `invoice`) linked to one
 * reservation. Payments are ordinary `PaymentTransaction` receipts with the
 * dedicated purpose `reservation_invoice`; only a server-verified provider
 * charge may create an allocation, and the allocation ledger remains the single
 * source of the paid/outstanding figures.
 *
 * Invoice status stays on the canonical document lifecycle (draft → issued,
 * then cancelled/voided). Customer acceptance is recorded through `accepted_at`
 * and `accepted_revision`, not by replacing the issued status, because an
 * accepted invoice must still be payable by the allocation ledger.
 */
class ReservationInvoiceService
{
    public const PURPOSE = 'reservation_invoice';

    /** Default minimum confirmation payment, configurable per invoice. */
    public const DEFAULT_MINIMUM_PERCENTAGE = '50.00';

    public function __construct(
        private readonly CommercialDocumentService $documents,
        private readonly PaymentAllocationService $allocations,
        private readonly ReservationNotifier $notifier,
        private readonly AuditService $audit,
        private readonly FinancialLocks $locks,
    ) {}

    /** The invoice currently attached to the reservation (draft or issued). */
    public function activeInvoice(Reservation $reservation): ?CommercialDocument
    {
        return CommercialDocument::query()
            ->where('reservation_id', $reservation->id)
            ->where('document_type', CommercialDocument::TYPE_INVOICE)
            ->whereNotIn('status', [CommercialDocument::STATUS_CANCELLED, CommercialDocument::STATUS_VOIDED])
            ->latest('id')
            ->first();
    }

    /** The invoice whose ledger decides what is owed: sent, and not voided. */
    public function issuedInvoice(Reservation $reservation): ?CommercialDocument
    {
        return CommercialDocument::query()
            ->where('reservation_id', $reservation->id)
            ->where('document_type', CommercialDocument::TYPE_INVOICE)
            ->where('status', CommercialDocument::STATUS_ISSUED)
            ->whereNull('voided_at')
            ->latest('id')
            ->first();
    }

    /**
     * Count deposits the customer already paid towards the invoice, so the
     * balance never asks for the same money twice, less anything refunded.
     * Safe to repeat.
     */
    public function creditDeposits(Reservation $reservation, CommercialDocument $invoice): void
    {
        $this->locks->run(function () use ($reservation, $invoice): void {
            $deposits = PaymentTransaction::query()
                ->where('reservation_id', $reservation->id)
                ->where('payment_purpose', ReservationPaymentService::PURPOSE)
                ->where('status', 'succeeded')
                ->whereNotNull('verified_at')
                ->whereNotNull('received_at')
                ->where('currency', $invoice->currency)
                ->orderBy('id')
                ->get();
            foreach ($deposits as $deposit) {
                // One credit per deposit and invoice: if staff later reverse it,
                // it is not silently put back.
                $reference = 'RSVDP-ALLOC-'.$deposit->id.'-'.$invoice->id;
                if (PaymentAllocationOperation::query()->where('operation_reference', $reference)->exists()) {
                    continue;
                }
                // Wait for an undecided refund, so the one credit is the final amount.
                $undecided = RefundRequest::query()->where('payment_transaction_id', $deposit->id)->whereNotIn('status', RefundRequest::TERMINAL);
                if ($undecided->exists()) {
                    continue;
                }
                $this->allocations->settleReceipt($deposit, $invoice, $reference, 'Reservation deposit applied to its invoice.');
            }
            app(InvoiceSettlementSync::class)->apply($invoice->fresh());
        }, reservation: $reservation->id);
    }

    /**
     * Create or update the reservation's draft invoice. Monetary totals are
     * computed by CommercialDocumentService from the submitted line items; the
     * browser never supplies a document total.
     */
    public function prepare(User $actor, Reservation $reservation, array $input, Request $request): CommercialDocument
    {
        return DB::transaction(function () use ($actor, $reservation, $input, $request): CommercialDocument {
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            // A completed service can still be billed for what is owed.
            if (! $locked->acceptsPayment()) {
                throw new DomainException('An invoice cannot be prepared for a closed reservation.');
            }
            if (! $locked->customer_id) {
                throw new DomainException('Link this reservation to a customer account before preparing an invoice.');
            }

            $invoice = $this->activeInvoice($locked);
            if ($invoice && $invoice->status !== CommercialDocument::STATUS_DRAFT) {
                throw new DomainException('This reservation already has a sent invoice. Void it before preparing another.');
            }

            $payload = [
                'document_type' => CommercialDocument::TYPE_INVOICE,
                'customer_id' => $locked->customer_id,
                'organisation_id' => $locked->organisation_id,
                'notes' => $input['notes'] ?? null,
                'terms' => $input['terms'] ?? null,
                'discount_amount' => $input['discount_amount'] ?? '0.00',
                'discount_description' => $input['discount_description'] ?? null,
                'lines' => $input['lines'],
            ];

            $invoice = $invoice
                ? $this->documents->updateDraft($actor, $invoice, $payload, $request)
                : $this->documents->create($actor, $payload, $request);

            $percentage = $this->normalisePercentage($input['minimum_payment_percentage'] ?? self::DEFAULT_MINIMUM_PERCENTAGE);
            $invoice->forceFill([
                'reservation_id' => $locked->id,
                'minimum_payment_percentage' => $percentage,
                'minimum_payment_amount' => $this->minimumAmount($invoice->total, $percentage),
                'non_refundable_notice' => $this->notice($input['non_refundable_notice'] ?? null),
            ])->save();

            $this->recordHistory($invoice, $actor, null, 'reservation_invoice_prepared', $request, [
                'reservation_reference' => $locked->reference,
                'minimum_payment_percentage' => (string) $invoice->minimum_payment_percentage,
                'minimum_payment_amount' => (string) $invoice->minimum_payment_amount,
                'total' => (string) $invoice->total,
            ]);

            $this->audit->log($actor, 'reservation.invoice.prepared', 'Reservation invoice '.$invoice->document_number.' prepared', $locked, null, [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->document_number,
                'total' => (string) $invoice->total,
                'minimum_payment_percentage' => (string) $invoice->minimum_payment_percentage,
                'minimum_payment_amount' => (string) $invoice->minimum_payment_amount,
            ], $request);

            return $invoice->fresh(['lines', 'customer', 'organisation']);
        });
    }

    /**
     * Issue (send) the draft invoice and move the reservation into the existing
     * awaiting-payment state. A confirmed reservation is never downgraded.
     */
    public function send(User $actor, Reservation $reservation, Request $request): CommercialDocument
    {
        return $this->locks->run(function () use ($actor, $reservation, $request): CommercialDocument {
            $locked = Reservation::query()->findOrFail($reservation->id);
            $invoice = $this->activeInvoice($locked);
            if (! $invoice) {
                throw new DomainException('Prepare an invoice before sending one.');
            }
            if ($invoice->status !== CommercialDocument::STATUS_DRAFT) {
                throw new DomainException('Only a draft invoice can be sent.');
            }
            if (! $invoice->minimum_payment_percentage) {
                throw new DomainException('Set the minimum confirmation payment percentage before sending.');
            }

            // Freeze the minimum amount against the total being issued.
            $invoice->forceFill([
                'minimum_payment_amount' => $this->minimumAmount($invoice->total, (string) $invoice->minimum_payment_percentage),
            ])->save();

            $issued = $this->documents->issue($actor, $invoice, $request, false);
            $this->creditDeposits($locked, $issued);
            $locked->refresh();

            $from = $locked->status;
            $updates = [];
            if ($from === Reservation::STATUS_PENDING) {
                $updates['status'] = Reservation::STATUS_AWAITING_PAYMENT;
            }
            if ($updates) {
                $locked->forceFill($updates)->save();
            }

            $this->recordEvent($locked, 'invoice_sent', $from, $locked->status, 'staff', $actor->id, null, [
                'invoice_id' => $issued->id,
                'invoice_number' => $issued->document_number,
                'total' => (string) $issued->total,
                'minimum_payment_amount' => (string) $issued->minimum_payment_amount,
            ]);

            $detail = 'Invoice '.$issued->document_number.' for '.$issued->currency.' '.$issued->total
                .' is ready. The minimum confirmation payment is '.$issued->currency.' '.$issued->minimum_payment_amount.'.';
            $this->notifier->afterCommit(fn (ReservationNotifier $notifier) => $notifier->customer($locked->fresh(), 'invoice_sent', $detail));

            $this->audit->log($actor, 'reservation.invoice.sent', 'Reservation invoice '.$issued->document_number.' sent', $locked, null, [
                'invoice_id' => $issued->id,
                'invoice_number' => $issued->document_number,
                'reservation_status' => $locked->status,
            ], $request);

            return $issued->fresh(['lines', 'customer', 'organisation']);
        }, reservation: $reservation->id);
    }

    /** Record the customer's acceptance of the issued invoice revision. */
    public function accept(Customer $customer, Reservation $reservation, Request $request): CommercialDocument
    {
        $invoiceId = $this->requireInvoiceFor($customer, $reservation)->id;

        return $this->locks->run(function () use ($customer, $reservation, $invoiceId, $request): CommercialDocument {
            $invoice = CommercialDocument::query()->findOrFail($invoiceId);
            if ($invoice->status !== CommercialDocument::STATUS_ISSUED || $invoice->voided_at) {
                throw new DomainException('This invoice is not open for acceptance.');
            }
            if ($invoice->accepted_at) {
                return $invoice->fresh(['lines', 'customer', 'organisation']);
            }

            $revision = $this->revision($invoice);
            $invoice->forceFill(['accepted_at' => now(), 'accepted_revision' => $revision])->save();

            $this->recordHistory($invoice, null, $customer, 'accepted', $request, [
                'reservation_reference' => $reservation->reference,
                'accepted_revision' => $revision,
                'total' => (string) $invoice->total,
                'minimum_payment_percentage' => (string) $invoice->minimum_payment_percentage,
                'minimum_payment_amount' => (string) $invoice->minimum_payment_amount,
                'non_refundable_notice' => $invoice->non_refundable_notice,
            ]);

            $this->recordEvent($reservation, 'invoice_accepted', $reservation->status, $reservation->status, 'customer', $customer->id, null, [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->document_number,
                'accepted_revision' => $revision,
            ]);

            $this->notifier->afterCommit(function (ReservationNotifier $notifier) use ($reservation, $invoice): void {
                $notifier->staff($reservation, 'invoice_accepted', 'Customer accepted invoice '.$invoice->document_number.'.');
                $notifier->customer($reservation, 'invoice_accepted', 'You accepted invoice '.$invoice->document_number.'.');
            });

            return $invoice->fresh(['lines', 'customer', 'organisation']);
        }, invoices: [$invoiceId]);
    }

    /** Paid, minimum and outstanding figures, derived from active allocations. */
    public function summary(CommercialDocument $invoice): array
    {
        $invoice->loadMissing(['activeAllocations', 'creditApplications']);
        $total = PaymentAllocationService::toMinorUnits((string) $invoice->total);
        $minor = fn ($entry): int => PaymentAllocationService::toMinorUnits((string) $entry->amount);
        $paid = (int) $invoice->activeAllocations->sum($minor) + (int) $invoice->creditApplications->sum($minor);
        $minimum = $invoice->minimum_payment_amount !== null
            ? PaymentAllocationService::toMinorUnits((string) $invoice->minimum_payment_amount)
            : 0;
        $outstanding = max(0, $total - $paid);
        $minimumOutstanding = max(0, min($minimum, $total) - $paid);

        return [
            'currency' => $invoice->currency,
            'invoice_total' => PaymentAllocationService::formatMinorUnits($total),
            'paid_amount' => PaymentAllocationService::formatMinorUnits($paid),
            'outstanding_amount' => PaymentAllocationService::formatMinorUnits($outstanding),
            'minimum_payment_amount' => PaymentAllocationService::formatMinorUnits($minimum),
            'minimum_payment_outstanding' => PaymentAllocationService::formatMinorUnits($minimumOutstanding),
            'payment_state' => match (true) {
                $paid <= 0 => 'unpaid',
                $outstanding === 0 => 'fully_paid',
                default => 'partially_paid',
            },
            'minimum_met' => $paid >= $minimum,
            'fully_paid' => $outstanding === 0,
        ];
    }

    /**
     * Compact invoice block for a reservation list/detail payload. Uses an
     * already-loaded `invoices.activeAllocations` relation when present so the
     * history list does not issue a query per row.
     */
    public function summaryBlock(Reservation $reservation): ?array
    {
        $invoice = $reservation->relationLoaded('invoices')
            ? $reservation->invoices
                ->whereNotIn('status', [CommercialDocument::STATUS_CANCELLED, CommercialDocument::STATUS_VOIDED])
                ->sortByDesc('id')
                ->first()
            : $this->activeInvoice($reservation);
        if (! $invoice) {
            return null;
        }

        $summary = $this->summary($invoice);
        $open = $invoice->status === CommercialDocument::STATUS_ISSUED && ! $invoice->voided_at;
        $accepted = $invoice->accepted_at !== null;

        return [
            'id' => $invoice->id,
            'document_number' => $invoice->document_number,
            'status' => $invoice->status,
            'currency' => $invoice->currency,
            'total' => $summary['invoice_total'],
            'minimum_payment_percentage' => $invoice->minimum_payment_percentage,
            'minimum_payment_amount' => $summary['minimum_payment_amount'],
            'minimum_payment_outstanding' => $summary['minimum_payment_outstanding'],
            'paid_amount' => $summary['paid_amount'],
            'outstanding_amount' => $summary['outstanding_amount'],
            'payment_state' => $summary['payment_state'],
            'accepted_at' => $invoice->accepted_at?->toIso8601String(),
            'non_refundable_notice' => $invoice->non_refundable_notice,
            'can_accept' => $open && ! $accepted && $reservation->acceptsPayment(),
            'can_pay' => $open && $accepted && ! $summary['fully_paid'] && $reservation->acceptsPayment(),
        ];
    }

    /** Invoice payload for both the customer portal and the staff detail view. */
    public function present(CommercialDocument $invoice, Reservation $reservation): array
    {
        $base = app(CommercialDocumentPresenter::class)->present($invoice->fresh(['lines', 'customer', 'organisation']), false);
        $summary = $this->summary($invoice);
        $accepted = $invoice->accepted_at !== null;
        $open = in_array($invoice->status, [CommercialDocument::STATUS_ISSUED], true) && ! $invoice->voided_at;
        $reservationOpen = $reservation->acceptsPayment();

        $base['reservation'] = [
            'id' => $reservation->id,
            'reference' => $reservation->reference,
            'status' => $reservation->status,
            'payment_status' => $reservation->payment_status,
        ];
        $base['minimum_payment_percentage'] = $invoice->minimum_payment_percentage;
        $base['minimum_payment_amount'] = $summary['minimum_payment_amount'];
        $base['minimum_payment_outstanding'] = $summary['minimum_payment_outstanding'];
        $base['paid_amount'] = $summary['paid_amount'];
        $base['outstanding_amount'] = $summary['outstanding_amount'];
        $base['payment_state'] = $summary['payment_state'];
        $base['minimum_met'] = $summary['minimum_met'];
        $base['fully_paid'] = $summary['fully_paid'];
        $base['accepted_at'] = $invoice->accepted_at?->toIso8601String();
        $base['accepted_revision'] = $invoice->accepted_revision;
        $base['non_refundable_notice'] = $invoice->non_refundable_notice;
        $base['can_accept'] = $open && ! $accepted && $reservationOpen;
        $base['can_pay'] = $open && $accepted && ! $summary['fully_paid'] && $reservationOpen;
        $base['payments'] = PaymentTransaction::query()
            ->where('commercial_document_id', $invoice->id)
            ->where('payment_purpose', self::PURPOSE)
            ->orderBy('id')
            ->get()
            ->map(fn (PaymentTransaction $payment) => [
                'transaction_reference' => $payment->transaction_reference,
                'provider' => $payment->provider,
                'payment_method' => $payment->payment_method,
                'amount' => (string) $payment->amount,
                'currency' => $payment->currency,
                'status' => $payment->status,
                'created_at' => $payment->created_at?->toIso8601String(),
                'verified_at' => $payment->verified_at?->toIso8601String(),
            ])->values();
        $base['history'] = $invoice->histories()->with(['user:id,name', 'customer:id,name'])->get()->map(fn ($event) => [
            'action' => $event->action,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'metadata' => $event->metadata,
            'actor' => $event->user ? ['type' => 'staff', 'name' => $event->user->name] : ($event->customer ? ['type' => 'customer', 'name' => $event->customer->name] : ['type' => 'system', 'name' => null]),
            'created_at' => $event->created_at?->toIso8601String(),
        ]);

        return $base;
    }

    /** The invoice the signed-in customer is allowed to see for this booking. */
    public function requireInvoiceFor(Customer $customer, Reservation $reservation): CommercialDocument
    {
        if ((int) $reservation->customer_id !== (int) $customer->id) {
            abort(404);
        }
        $invoice = $this->activeInvoice($reservation);
        if (! $invoice || $invoice->status === CommercialDocument::STATUS_DRAFT) {
            abort(404, 'Invoice not found.');
        }

        return $invoice;
    }

    /**
     * Create (or reuse) the pending invoice-payment intent. Every amount is
     * computed from the invoice's stored terms and its allocation ledger.
     */
    public function createIntent(Customer $customer, Reservation $reservation, CommercialDocument $invoice, ?string $amount, Request $request): PaymentTransaction
    {
        // Committed on its own, so a refused amount still leaves the balance right.
        $this->creditDeposits($reservation, $invoice);

        return $this->locks->run(function () use ($customer, $reservation, $invoice, $amount): PaymentTransaction {
            $locked = CommercialDocument::query()->findOrFail($invoice->id);
            $lockedReservation = Reservation::query()->findOrFail($reservation->id);
            if ((int) $locked->reservation_id !== (int) $lockedReservation->id || (int) $locked->customer_id !== (int) $customer->id) {
                abort(404);
            }
            if ($locked->status !== CommercialDocument::STATUS_ISSUED || $locked->voided_at) {
                throw new DomainException('This invoice is not open for payment.');
            }
            if (! $locked->accepted_at) {
                throw new DomainException('Accept the invoice before making a payment.');
            }
            // Completion is an operational status: a balance stays payable.
            if (! $lockedReservation->acceptsPayment()) {
                throw new DomainException("This reservation is {$lockedReservation->status} and can no longer take a payment.");
            }

            $summary = $this->summary($locked);
            $outstanding = PaymentAllocationService::toMinorUnits($summary['outstanding_amount']);
            $minimumOutstanding = PaymentAllocationService::toMinorUnits($summary['minimum_payment_outstanding']);
            if ($outstanding <= 0) {
                throw new DomainException('This invoice is already fully paid.');
            }

            $requested = $amount === null || trim($amount) === ''
                ? ($minimumOutstanding > 0 ? $minimumOutstanding : $outstanding)
                : PaymentAllocationService::toMinorUnits($amount);

            if ($requested <= 0) {
                throw new DomainException('Enter a payment amount greater than zero.');
            }
            if ($minimumOutstanding > 0 && $requested < $minimumOutstanding) {
                throw new DomainException('The first payment must be at least the minimum confirmation amount of '
                    .$locked->currency.' '.PaymentAllocationService::formatMinorUnits($minimumOutstanding).'.');
            }
            if ($requested > $outstanding) {
                throw new DomainException('The payment cannot exceed the outstanding balance of '
                    .$locked->currency.' '.PaymentAllocationService::formatMinorUnits($outstanding).'.');
            }

            $gateway = app(GatewayPaymentService::class)->configuredGateway();
            if (! $gateway) {
                throw new RuntimeException('Online payment is not configured. Please contact the restaurant to pay this invoice.');
            }

            $existing = PaymentTransaction::query()
                ->where('reservation_id', $lockedReservation->id)
                ->where('commercial_document_id', $locked->id)
                ->where('payment_purpose', self::PURPOSE)
                ->where('status', 'pending')
                ->latest('id')
                ->first();
            if ($existing) {
                if (PaymentAllocationService::toMinorUnits((string) $existing->amount) === $requested) {
                    return $existing;
                }
                $existing->forceFill(['status' => 'cancelled'])->save();
            }

            return PaymentTransaction::create([
                'order_id' => null,
                'reservation_id' => $lockedReservation->id,
                'commercial_document_id' => $locked->id,
                // The receipt names the invoice's payer, or it could not settle it.
                'customer_id' => $locked->organisation_id === null ? $customer->id : null,
                'organisation_id' => $locked->organisation_id,
                'payment_purpose' => self::PURPOSE,
                'transaction_reference' => 'RSVINV-'.Str::upper(Str::random(12)),
                'provider' => $gateway->provider,
                'payment_method' => 'gateway',
                'amount' => PaymentAllocationService::formatMinorUnits($requested),
                'currency' => $locked->currency,
                'status' => 'pending',
                'metadata' => [
                    'reservation_id' => $lockedReservation->id,
                    'reservation_reference' => $lockedReservation->reference,
                    'commercial_document_id' => $locked->id,
                    'invoice_number' => $locked->document_number,
                    'gateway_id' => $gateway->id,
                ],
                'reporting_date' => now()->toDateString(),
            ]);
        }, invoices: [$invoice->id]);
    }

    /**
     * Start hosted checkout for the invoice payment.
     *
     * @return array{checkout_url: string, transaction_reference: string, amount: string}
     */
    public function initialize(Customer $customer, Reservation $reservation, CommercialDocument $invoice, ?string $amount, Request $request): array
    {
        $gateway = app(GatewayPaymentService::class)->configuredGateway();
        if (! $gateway) {
            throw new RuntimeException('Online payment is not configured. Please contact the restaurant to pay this invoice.');
        }
        $transaction = $this->createIntent($customer, $reservation, $invoice, $amount, $request);
        $email = $customer->email ?: $reservation->contact_email;
        if (! $email) {
            throw new RuntimeException('An email address is required to pay this invoice online.');
        }

        $frontendUrl = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $callbackUrl = $frontendUrl.'/account/reservations/'.rawurlencode($reservation->reference)
            .'?invoice_reference='.rawurlencode($transaction->transaction_reference);

        $checkoutUrl = app(GatewayPaymentService::class)->initializeReservationInvoice(
            $transaction,
            $gateway,
            (string) $email,
            (string) $customer->name,
            $customer->phone,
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
     * Ask the provider for the authoritative charge state. A redirect or
     * frontend message never credits the invoice.
     *
     * @return array{provider_status: ?string, transaction: ?PaymentTransaction, invoice: CommercialDocument}
     */
    public function verify(Customer $customer, Reservation $reservation, CommercialDocument $invoice, ?string $reference): array
    {
        $transaction = null;
        if ($reference) {
            $transaction = PaymentTransaction::query()
                ->where('reservation_id', $reservation->id)
                ->where('commercial_document_id', $invoice->id)
                ->where('payment_purpose', self::PURPOSE)
                ->where('transaction_reference', $reference)
                ->first();
        }
        $transaction ??= PaymentTransaction::query()
            ->where('reservation_id', $reservation->id)
            ->where('commercial_document_id', $invoice->id)
            ->where('payment_purpose', self::PURPOSE)
            ->where('status', 'pending')
            ->latest('id')
            ->first();
        if (! $transaction) {
            throw new DomainException('No invoice payment is awaiting verification.');
        }

        $providerStatus = $transaction->status === 'succeeded'
            ? 'success'
            : app(GatewayPaymentService::class)->verifyReservationInvoiceCharge($transaction);

        return [
            'provider_status' => $providerStatus,
            'transaction' => $transaction->fresh(),
            'invoice' => $invoice->fresh(['lines', 'customer', 'organisation']),
        ];
    }

    /**
     * Credit a provider-verified invoice payment exactly once. Safe to call from
     * the callback, the verification endpoint and the webhook repeatedly.
     */
    public function applyVerified(PaymentTransaction $transaction, ?string $providerReference = null): PaymentTransaction
    {
        return $this->locks->run(function () use ($transaction, $providerReference): PaymentTransaction {
            $lockedTransaction = PaymentTransaction::query()->findOrFail($transaction->id);
            if ($lockedTransaction->status === 'succeeded') {
                return $lockedTransaction->fresh();
            }
            // A replaced or failed checkout can still be paid at the provider. A
            // verified charge is real money, so those are recorded too.
            if (! in_array($lockedTransaction->status, ['pending', 'cancelled', 'failed'], true) || $lockedTransaction->payment_purpose !== self::PURPOSE) {
                return $lockedTransaction->fresh();
            }
            if (! $lockedTransaction->commercial_document_id) {
                return $lockedTransaction->fresh();
            }

            $lockedTransaction->forceFill([
                'status' => 'succeeded',
                'provider_reference' => $providerReference ?: $lockedTransaction->provider_reference,
                'verified_at' => now(),
                'received_at' => now(),
                'reporting_date' => now()->toDateString(),
            ])->save();

            $invoice = CommercialDocument::query()->findOrFail($lockedTransaction->commercial_document_id);
            $reservation = Reservation::query()->findOrFail($lockedTransaction->reservation_id);
            $reservation->expireLapsedHold();

            // The ledger update also refreshes the reservation's paid amount and
            // payment status. Payment never completes a reservation: completion
            // stays with the existing staff lifecycle rule.
            $this->allocations->settleReceipt(
                $lockedTransaction,
                $invoice,
                'RSVINV-ALLOC-'.$lockedTransaction->id,
                'Reservation invoice payment verified by the payment gateway.',
            );
            $reservation->refresh();
            // The money is real but the booking is off: keep it on the receipt
            // for staff to refund or credit, and never revive the booking.
            $late = ! $reservation->acceptsPayment();

            $summary = $this->summary($invoice->fresh());
            $paidMinor = PaymentAllocationService::toMinorUnits($summary['paid_amount']);
            $minimumMinor = PaymentAllocationService::toMinorUnits($summary['minimum_payment_amount']);

            $confirmedNow = false;
            if (in_array($reservation->status, [Reservation::STATUS_AWAITING_PAYMENT, Reservation::STATUS_PENDING], true)
                && $paidMinor >= $minimumMinor) {
                $reservation->forceFill([
                    'status' => Reservation::STATUS_CONFIRMED,
                    'confirmed_at' => now(),
                    'hold_expires_at' => null,
                ]);
                $confirmedNow = true;
            }
            $reservation->save();
            app(ServicePaymentNotifier::class)->received($lockedTransaction);

            $event = $late ? 'late_payment' : ($summary['fully_paid'] ? 'invoice_paid' : 'invoice_payment_received');
            $this->recordEvent($reservation, $event, $reservation->status, $reservation->status, 'system', null, null, [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->document_number,
                'transaction_reference' => $lockedTransaction->transaction_reference,
                'amount' => (string) $lockedTransaction->amount,
                'paid_amount' => $summary['paid_amount'],
                'outstanding_amount' => $summary['outstanding_amount'],
            ]);
            if ($confirmedNow) {
                $this->recordEvent($reservation, 'confirmed', Reservation::STATUS_AWAITING_PAYMENT, Reservation::STATUS_CONFIRMED, 'system', null, 'Minimum confirmation payment received.', [
                    'invoice_id' => $invoice->id,
                    'transaction_reference' => $lockedTransaction->transaction_reference,
                ]);
            }

            $this->notifier->afterCommit(function (ReservationNotifier $notifier) use ($reservation, $invoice, $lockedTransaction, $event, $late, $summary, $confirmedNow): void {
                $notifier->customer($reservation, $event, match (true) {
                    $late => "Your payment was received, but this reservation is {$reservation->status}. It has not been applied to the invoice, and our team will contact you about returning it.",
                    $summary['fully_paid'] => 'Your invoice '.$invoice->document_number.' has been paid in full.',
                    default => 'Payment received. Outstanding balance: '.$invoice->currency.' '.$summary['outstanding_amount'].'.',
                });
                if ($confirmedNow) {
                    $notifier->customer($reservation, 'confirmed', 'Your reservation is confirmed.');
                }
                $notifier->staff($reservation, $event, 'Invoice '.$invoice->document_number.' payment '.$lockedTransaction->transaction_reference.' verified.'
                    .($late ? " The reservation is {$reservation->status}, so it was not applied. Refund or credit it through the existing workflow." : ''));
            });

            $this->audit->log(null, 'reservation.invoice.payment_verified', 'Reservation invoice payment verified', $reservation, null, [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->document_number,
                'transaction_reference' => $lockedTransaction->transaction_reference,
                'amount' => (string) $lockedTransaction->amount,
                'paid_amount' => $summary['paid_amount'],
                'outstanding_amount' => $summary['outstanding_amount'],
                'reservation_status' => $reservation->status,
                'payment_status' => $reservation->payment_status,
            ]);

            return $lockedTransaction->fresh();
        }, payments: [$transaction->id]);
    }

    /** Close a failed or cancelled checkout without touching the invoice. */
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
     * Complete reservation-specific financial history from canonical records:
     * invoice events, payment transactions, allocations and financial lifecycle
     * events. Nothing is synthesised when a record does not exist.
     */
    public function financialHistory(Reservation $reservation): array
    {
        $entries = [];
        $invoices = CommercialDocument::query()
            ->where('reservation_id', $reservation->id)
            ->where('document_type', CommercialDocument::TYPE_INVOICE)
            ->with(['histories.user:id,name', 'histories.customer:id,name'])
            ->orderBy('id')
            ->get();

        foreach ($invoices as $invoice) {
            foreach ($invoice->histories as $event) {
                $metadata = $event->metadata ?? [];
                $entries[] = [
                    'event' => $event->action,
                    'actor' => $event->user ? ['type' => 'staff', 'name' => $event->user->name]
                        : ($event->customer ? ['type' => 'customer', 'name' => $event->customer->name] : ['type' => 'system', 'name' => null]),
                    'timestamp' => $event->created_at?->toIso8601String(),
                    'reference' => $invoice->document_number,
                    'amount' => $metadata['total'] ?? $metadata['snapshot']['total'] ?? null,
                    'status' => $event->to_status,
                    'notes' => $metadata['reason'] ?? null,
                ];
            }
        }

        $payments = PaymentTransaction::query()
            ->where('reservation_id', $reservation->id)
            ->where('payment_purpose', self::PURPOSE)
            ->with(['allocations.operation'])
            ->orderBy('id')
            ->get();
        foreach ($payments as $payment) {
            $entries[] = [
                'event' => 'payment_initiated',
                'actor' => ['type' => 'customer', 'name' => $payment->customer?->name],
                'timestamp' => $payment->created_at?->toIso8601String(),
                'reference' => $payment->transaction_reference,
                'amount' => (string) $payment->amount,
                'status' => $payment->status,
                'notes' => null,
            ];
            if ($payment->verified_at) {
                $entries[] = [
                    'event' => 'payment_verified',
                    'actor' => ['type' => 'system', 'name' => null],
                    'timestamp' => $payment->verified_at?->toIso8601String(),
                    'reference' => $payment->transaction_reference,
                    'amount' => (string) $payment->amount,
                    'status' => 'succeeded',
                    'notes' => $payment->provider_reference ? 'Provider reference '.$payment->provider_reference : null,
                ];
            } elseif (in_array($payment->status, ['failed', 'cancelled'], true)) {
                $entries[] = [
                    'event' => 'payment_'.$payment->status,
                    'actor' => ['type' => 'system', 'name' => null],
                    'timestamp' => $payment->updated_at?->toIso8601String(),
                    'reference' => $payment->transaction_reference,
                    'amount' => (string) $payment->amount,
                    'status' => $payment->status,
                    'notes' => null,
                ];
            }
            foreach ($payment->allocations as $allocation) {
                $entries[] = [
                    'event' => 'payment_allocated',
                    'actor' => ['type' => 'system', 'name' => null],
                    'timestamp' => $allocation->allocated_at?->toIso8601String(),
                    'reference' => $allocation->operation?->operation_reference,
                    'amount' => (string) $allocation->amount,
                    'status' => 'allocated',
                    'notes' => 'Invoice balance after allocation '.$allocation->invoice_balance_after,
                ];
            }
        }

        $financialEvents = [
            'invoice_sent', 'invoice_accepted', 'invoice_payment_received', 'invoice_paid',
            'deposit_verified', 'confirmed', 'completed', 'late_payment',
        ];
        foreach ($reservation->events()->whereIn('event_type', $financialEvents)->get() as $event) {
            $entries[] = [
                'event' => $event->event_type,
                'actor' => ['type' => $event->actor_type, 'name' => null, 'id' => $event->actor_id],
                'timestamp' => $event->created_at?->toIso8601String(),
                'reference' => $reservation->reference,
                'amount' => data_get($event->metadata, 'amount'),
                'status' => $event->to_status,
                'notes' => $event->notes,
            ];
        }

        usort($entries, fn (array $a, array $b) => strcmp((string) $a['timestamp'], (string) $b['timestamp']));

        return $entries;
    }

    private function normalisePercentage(string|int|float|null $value): string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return self::DEFAULT_MINIMUM_PERCENTAGE;
        }
        if (! preg_match('/^\d{1,3}(?:\.\d{1,2})?$/', $raw)) {
            throw new DomainException('The minimum payment percentage must be a number between 0.01 and 100.');
        }
        $scaled = PaymentAllocationService::toMinorUnits($raw); // percentage × 100
        if ($scaled < 1 || $scaled > 10000) {
            throw new DomainException('The minimum payment percentage must be between 0.01 and 100.');
        }

        return number_format($scaled / 100, 2, '.', '');
    }

    private function minimumAmount(string|int|float $total, string $percentage): string
    {
        $totalMinor = PaymentAllocationService::toMinorUnits((string) $total);
        $scaled = PaymentAllocationService::toMinorUnits($percentage);
        $minimum = intdiv($totalMinor * $scaled + 5000, 10000);
        if ($totalMinor > 0 && $minimum < 1) {
            $minimum = 1;
        }

        return PaymentAllocationService::formatMinorUnits($minimum);
    }

    private function notice(?string $input): ?string
    {
        $value = trim((string) $input);
        if ($value !== '') {
            return $value;
        }
        $configured = trim((string) RestaurantSetting::getValue('reservation_invoice_notice', ''));

        return $configured !== '' ? $configured : null;
    }

    private function revision(CommercialDocument $invoice): string
    {
        $invoice->loadMissing('lines');

        return hash('sha256', implode('|', [
            $invoice->document_number,
            (string) $invoice->total,
            (string) $invoice->minimum_payment_percentage,
            (string) $invoice->minimum_payment_amount,
            $invoice->lines->map(fn ($line) => implode(':', [
                $line->description, (string) $line->quantity, (string) $line->unit_price, (string) $line->line_total,
            ]))->implode(';'),
        ]));
    }

    private function recordHistory(CommercialDocument $invoice, ?User $user, ?Customer $customer, string $action, Request $request, array $metadata): void
    {
        CommercialDocumentHistory::create([
            'commercial_document_id' => $invoice->id,
            'user_id' => $user?->id,
            'customer_id' => $customer?->id,
            'action' => $action,
            'from_status' => $invoice->status,
            'to_status' => $invoice->status,
            'metadata' => $metadata,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);
    }

    private function recordEvent(Reservation $reservation, string $type, ?string $from, ?string $to, string $actorType, ?int $actorId, ?string $notes = null, array $metadata = []): void
    {
        $reservation->events()->create([
            'event_type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'notes' => $notes,
            'metadata' => $metadata ?: null,
        ]);

        // A confirmation changes resource occupancy, so public availability
        // re-reads the date just as the existing lifecycle transitions do.
        if ($to !== $from && $to !== null) {
            \App\Events\PublicReservationAvailabilityChanged::dispatch($reservation->starts_at->toDateString());
        }
    }
}
