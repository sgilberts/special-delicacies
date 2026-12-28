<?php

namespace App\Services;

use App\Events\FinancialPaymentUpdated;
use App\Models\CommercialDocument;
use App\Models\CommercialDocumentHistory;
use App\Models\Customer;
use App\Models\CustomerCreditLedgerEntry;
use App\Models\Organisation;
use App\Models\PaymentTransaction;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Customer-facing payment of an issued commercial invoice.
 *
 * This is an additive extension of the existing commercial-document and
 * payment-allocation foundation: the invoice stays a `CommercialDocument`, a
 * receipt stays a `PaymentTransaction` (purpose `invoice`), and the paid /
 * outstanding figures are always read from the allocation ledger. No second
 * ledger and no parallel invoice model is introduced.
 *
 * Reservation invoices keep their dedicated `ReservationInvoiceService` flow
 * (acceptance, minimum confirmation payment, reservation lifecycle), so this
 * service refuses them explicitly instead of bypassing those rules.
 *
 * Cash is a legitimate method, but a cash request is only a *pending* receipt:
 * an authorised staff member must confirm actual collection before it may be
 * allocated or counted as received.
 */
class CustomerInvoicePaymentService
{
    public const PURPOSE = 'invoice';
    public const METHOD_GATEWAY = 'gateway';
    public const METHOD_CASH = 'cash';

    public function __construct(
        private readonly CommercialDocumentAccess $access,
        private readonly PaymentAllocationService $allocations,
        private readonly AuditService $audit,
        private readonly FinancialLocks $locks,
        private readonly SettlementGate $gate,
    ) {}

    /**
     * The issued invoice this customer is allowed to pay, or a 404. Draft,
     * voided, cancelled and reservation-linked invoices are not payable here.
     */
    public function payableInvoice(Customer $customer, CommercialDocument $invoice): CommercialDocument
    {
        if ($invoice->document_type !== CommercialDocument::TYPE_INVOICE) {
            abort(404);
        }
        if (! $this->access->allows($customer, $invoice)) {
            abort(404);
        }
        // An organisation invoice exposes its balance only to a representative
        // holding the organisation's financial permission.
        if ($invoice->organisation_id !== null && ! $this->access->allows($customer, $invoice, 'financials.view')) {
            abort(404);
        }
        if ($invoice->status !== CommercialDocument::STATUS_ISSUED || $invoice->voided_at) {
            abort(404);
        }

        return $invoice;
    }

    /** Paid, outstanding and payable figures derived from canonical records. */
    public function summary(CommercialDocument $invoice): array
    {
        $balance = $this->allocations->balance($invoice);
        $totalMinor = PaymentAllocationService::toMinorUnits((string) $balance['invoice_total']);
        $settledMinor = PaymentAllocationService::toMinorUnits((string) $balance['settled_amount']);
        $outstandingMinor = PaymentAllocationService::toMinorUnits((string) $balance['outstanding_balance']);
        $minimumMinor = $invoice->minimum_payment_amount !== null
            ? PaymentAllocationService::toMinorUnits((string) $invoice->minimum_payment_amount)
            : 0;
        $minimumOutstanding = max(0, min($minimumMinor, $totalMinor) - $settledMinor);

        return [
            'currency' => $invoice->currency,
            'invoice_total' => $balance['invoice_total'],
            'paid_amount' => $balance['settled_amount'],
            'allocated_amount' => $balance['allocated_amount'],
            'credit_applied_amount' => $balance['credit_applied_amount'],
            'outstanding_amount' => $balance['outstanding_balance'],
            'minimum_payment_amount' => PaymentAllocationService::formatMinorUnits($minimumMinor),
            'minimum_payment_outstanding' => PaymentAllocationService::formatMinorUnits($minimumOutstanding),
            'payment_state' => $balance['payment_state'],
            'fully_paid' => $outstandingMinor === 0,
        ];
    }

    /**
     * Payment detail for the customer's own invoice: canonical summary, its
     * receipts, and any cash request still awaiting staff confirmation.
     */
    public function present(CommercialDocument $invoice): array
    {
        $summary = $this->summary($invoice);
        $summary['can_pay'] = $invoice->status === CommercialDocument::STATUS_ISSUED
            && ! $invoice->voided_at
            && ! $invoice->reservation_id
            && ! $summary['fully_paid']
            && $this->gate->closedStatus($invoice) === null;
        $summary['online_payment_available'] = app(GatewayPaymentService::class)->configuredGateway() !== null;
        $summary['cash_available'] = true;
        $walletMinor = $this->walletCreditMinor($invoice);
        $summary['wallet_credit_available'] = PaymentAllocationService::formatMinorUnits($walletMinor);
        $summary['wallet_available'] = $summary['can_pay'] && $walletMinor > 0;
        $summary['payments'] = $this->receipts($invoice);
        $summary['credit_applications'] = $this->creditApplications($invoice);
        $summary['pending_cash'] = $this->pendingCash($invoice);

        return $summary;
    }

    /**
     * Every receipt recorded against the invoice, newest first. Reservation
     * invoice receipts are included so the invoice's own history is complete,
     * even though reservation invoices are paid from their reservation page.
     */
    public function receipts(CommercialDocument $invoice): array
    {
        return PaymentTransaction::query()
            ->where('commercial_document_id', $invoice->id)
            ->whereIn('payment_purpose', [self::PURPOSE, ReservationInvoiceService::PURPOSE])
            ->orderByDesc('id')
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
                'received_at' => $payment->received_at?->toIso8601String(),
                'confirmed_by' => $payment->confirmer?->name,
            ])->values()->all();
    }

    /** Cash requests that have not been confirmed as received. */
    public function pendingCash(CommercialDocument $invoice): array
    {
        return PaymentTransaction::query()
            ->where('commercial_document_id', $invoice->id)
            ->where('payment_purpose', self::PURPOSE)
            ->where('payment_method', self::METHOD_CASH)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get()
            ->map(fn (PaymentTransaction $payment) => $this->cashPayload($payment))
            ->values()->all();
    }

    /** Every cash request awaiting staff confirmation, for the admin queue. */
    public function pendingCashQueue()
    {
        return PaymentTransaction::query()
            ->with(['commercialDocument:id,document_number,currency,total,status', 'customer:id,name,email', 'organisation:id,name'])
            ->where('payment_purpose', self::PURPOSE)
            ->where('payment_method', self::METHOD_CASH)
            ->where('status', 'pending')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (PaymentTransaction $payment) => $this->cashPayload($payment) + [
                'document_number' => $payment->commercialDocument?->document_number,
                'invoice_total' => (string) $payment->commercialDocument?->total,
                'invoice_status' => $payment->commercialDocument?->status,
                'payer' => $payment->organisation?->name ?? $payment->customer?->name,
                'customer_email' => $payment->customer?->email,
            ])->values();
    }

    /**
     * Create (or reuse) the pending online-payment intent. Every amount is
     * recalculated from the invoice and its allocation ledger; the browser
     * never supplies a trusted total.
     */
    public function createIntent(Customer $customer, CommercialDocument $invoice, ?string $amount, Request $request): PaymentTransaction
    {
        return $this->locks->run(function () use ($customer, $invoice, $amount, $request): PaymentTransaction {
            $locked = CommercialDocument::query()->findOrFail($invoice->id);
            if (! $this->access->allows($customer, $locked)) {
                abort(404);
            }
            if ($locked->reservation_id) {
                throw new DomainException('Pay this reservation invoice from the reservation page.');
            }
            if ($locked->status !== CommercialDocument::STATUS_ISSUED || $locked->voided_at) {
                throw new DomainException('This invoice is not open for payment.');
            }

            $requested = $this->requestedMinor($locked, $amount);

            $gateway = app(GatewayPaymentService::class)->configuredGateway();
            if (! $gateway) {
                throw new RuntimeException('Online payment is not configured. Please contact the restaurant to pay this invoice.');
            }

            $existing = PaymentTransaction::query()
                ->where('commercial_document_id', $locked->id)
                ->where('payment_purpose', self::PURPOSE)
                ->where('payment_method', self::METHOD_GATEWAY)
                ->where('status', 'pending')
                ->latest('id')
                ->first();
            if ($existing) {
                if (PaymentAllocationService::toMinorUnits((string) $existing->amount) === $requested) {
                    return $existing;
                }
                $existing->forceFill(['status' => 'cancelled'])->save();
            }

            $transaction = PaymentTransaction::create([
                'order_id' => null,
                'reservation_id' => null,
                'commercial_document_id' => $locked->id,
                'customer_id' => $locked->organisation_id === null ? $customer->id : null,
                'organisation_id' => $locked->organisation_id,
                'payment_purpose' => self::PURPOSE,
                'transaction_reference' => 'INVPAY-'.Str::upper(Str::random(14)),
                'provider' => $gateway->provider,
                'payment_method' => self::METHOD_GATEWAY,
                'amount' => PaymentAllocationService::formatMinorUnits($requested),
                'currency' => $locked->currency,
                'status' => 'pending',
                'metadata' => [
                    'commercial_document_id' => $locked->id,
                    'invoice_number' => $locked->document_number,
                    'initiated_by_customer_id' => $customer->id,
                    'gateway_id' => $gateway->id,
                ],
                'reporting_date' => now()->toDateString(),
            ]);

            $this->recordHistory($locked, null, $customer, 'payment_initiated', $request, [
                'transaction_reference' => $transaction->transaction_reference,
                'amount' => (string) $transaction->amount,
                'payment_method' => self::METHOD_GATEWAY,
            ]);

            DB::afterCommit(fn () => app(CustomerAccountBroadcaster::class)->updated($customer, CustomerAccountBroadcaster::INVOICES, $locked->id));

            return $transaction;
        }, invoices: [$invoice->id]);
    }

    /**
     * Start hosted checkout for an invoice payment.
     *
     * @return array{checkout_url: string, transaction_reference: string, amount: string}
     */
    public function initialize(Customer $customer, CommercialDocument $invoice, ?string $amount, Request $request): array
    {
        $gateway = app(GatewayPaymentService::class)->configuredGateway();
        if (! $gateway) {
            throw new RuntimeException('Online payment is not configured. Please contact the restaurant to pay this invoice.');
        }

        $transaction = $this->createIntent($customer, $invoice, $amount, $request);

        $email = $customer->email ?: $invoice->customer?->email;
        if (! $email) {
            throw new RuntimeException('An email address is required to pay this invoice online.');
        }

        $frontendUrl = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $callbackUrl = $frontendUrl.'/account/documents/invoice/'.$invoice->id
            .'?invoice_reference='.rawurlencode($transaction->transaction_reference);

        $checkoutUrl = app(GatewayPaymentService::class)->initializeInvoiceCharge(
            $transaction,
            $gateway,
            (string) $email,
            (string) ($customer->name ?: 'Customer'),
            $customer->phone,
            $callbackUrl,
            'Invoice '.$invoice->document_number,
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
     * Ask the provider for the authoritative charge state. A redirect or a
     * frontend success message never credits the invoice.
     *
     * @return array{provider_status: ?string, transaction: ?PaymentTransaction, invoice: CommercialDocument}
     */
    public function verify(Customer $customer, CommercialDocument $invoice, ?string $reference): array
    {
        $transaction = null;
        if ($reference) {
            $transaction = PaymentTransaction::query()
                ->where('commercial_document_id', $invoice->id)
                ->where('payment_purpose', self::PURPOSE)
                ->where('payment_method', self::METHOD_GATEWAY)
                ->where('transaction_reference', $reference)
                ->first();
        }
        $transaction ??= PaymentTransaction::query()
            ->where('commercial_document_id', $invoice->id)
            ->where('payment_purpose', self::PURPOSE)
            ->where('payment_method', self::METHOD_GATEWAY)
            ->where('status', 'pending')
            ->latest('id')
            ->first();
        if (! $transaction) {
            throw new DomainException('No invoice payment is awaiting verification.');
        }

        $providerStatus = $transaction->status === 'succeeded'
            ? 'success'
            : app(GatewayPaymentService::class)->verifyInvoiceCharge($transaction);

        return [
            'provider_status' => $providerStatus,
            'transaction' => $transaction->fresh(),
            'invoice' => $invoice->fresh(['lines', 'customer', 'organisation']),
        ];
    }

    /**
     * Credit a provider-verified invoice payment exactly once. Safe to call
     * from the callback, the verification endpoint and the webhook repeatedly.
     */
    public function applyVerified(PaymentTransaction $transaction, ?string $providerReference = null): PaymentTransaction
    {
        [$locked, $invoice, $transitioned] = $this->locks->run(function () use ($transaction, $providerReference): array {
            $locked = PaymentTransaction::query()->findOrFail($transaction->id);
            if ($locked->status === 'succeeded') {
                return [$locked, $locked->commercialDocument, false];
            }
            // A replaced or failed checkout can still be paid at the provider. A
            // verified charge is real money, so those are recorded too.
            if (! in_array($locked->status, ['pending', 'cancelled', 'failed'], true) || $locked->payment_purpose !== self::PURPOSE
                || ! $locked->commercial_document_id || $locked->payment_method !== self::METHOD_GATEWAY) {
                return [$locked, $locked->commercialDocument, false];
            }

            $invoice = CommercialDocument::query()->findOrFail($locked->commercial_document_id);

            $locked->forceFill([
                'status' => 'succeeded',
                'provider_reference' => $providerReference ?: $locked->provider_reference,
                'verified_at' => now(),
                'received_at' => now(),
                'reporting_date' => now()->toDateString(),
            ])->save();

            $this->allocations->settleReceipt(
                $locked,
                $invoice,
                'INVPAY-ALLOC-'.$locked->id,
                'Invoice payment verified by the payment gateway.',
            );

            $this->recordHistory($invoice, null, null, 'payment_verified', request(), [
                'transaction_reference' => $locked->transaction_reference,
                'amount' => (string) $locked->amount,
                'provider' => $locked->provider,
            ]);

            return [$locked->fresh(), $invoice->fresh(), true];
        }, payments: [$transaction->id]);

        // A duplicate callback or repeated return request never announces twice.
        if ($transitioned && $invoice) {
            $this->announce($locked, $invoice, 'gateway');
        }

        return $locked;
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
     * Record a customer's intention to pay in cash. Nothing is received yet:
     * the receipt stays pending until an authorised staff member confirms it.
     */
    public function requestCash(Customer $customer, CommercialDocument $invoice, ?string $amount, Request $request): PaymentTransaction
    {
        return $this->locks->run(function () use ($customer, $invoice, $amount, $request): PaymentTransaction {
            $locked = CommercialDocument::query()->findOrFail($invoice->id);
            if (! $this->access->allows($customer, $locked)) {
                abort(404);
            }
            if ($locked->reservation_id) {
                throw new DomainException('Pay this reservation invoice from the reservation page.');
            }
            if ($locked->status !== CommercialDocument::STATUS_ISSUED || $locked->voided_at) {
                throw new DomainException('This invoice is not open for payment.');
            }

            $requested = $this->requestedMinor($locked, $amount);

            $existing = PaymentTransaction::query()
                ->where('commercial_document_id', $locked->id)
                ->where('payment_purpose', self::PURPOSE)
                ->where('payment_method', self::METHOD_CASH)
                ->where('status', 'pending')
                ->first();
            if ($existing) {
                throw new DomainException('A cash payment for this invoice is already awaiting confirmation.');
            }

            $transaction = PaymentTransaction::create([
                'order_id' => null,
                'reservation_id' => null,
                'commercial_document_id' => $locked->id,
                'customer_id' => $locked->organisation_id === null ? $customer->id : null,
                'organisation_id' => $locked->organisation_id,
                'payment_purpose' => self::PURPOSE,
                'transaction_reference' => 'INVCASH-'.Str::upper(Str::random(14)),
                'provider' => null,
                'payment_method' => self::METHOD_CASH,
                'amount' => PaymentAllocationService::formatMinorUnits($requested),
                'currency' => $locked->currency,
                'status' => 'pending',
                'metadata' => [
                    'commercial_document_id' => $locked->id,
                    'invoice_number' => $locked->document_number,
                    'cash_requested_at' => now()->toIso8601String(),
                    'requested_by_customer_id' => $customer->id,
                ],
                'reporting_date' => now()->toDateString(),
            ]);

            $this->recordHistory($locked, null, $customer, 'cash_payment_requested', $request, [
                'transaction_reference' => $transaction->transaction_reference,
                'amount' => (string) $transaction->amount,
                'payment_method' => self::METHOD_CASH,
            ]);

            DB::afterCommit(fn () => app(CustomerAccountBroadcaster::class)->updated($customer, CustomerAccountBroadcaster::INVOICES, $locked->id));

            return $transaction;
        }, invoices: [$invoice->id]);
    }

    /**
     * Pay part or all of a personal invoice from the customer's own available
     * credit. The application is an append-only entry in the existing credit
     * ledger — no second wallet ledger and no fabricated receipt.
     */
    public function applyWalletCredit(Customer $customer, CommercialDocument $invoice, ?string $amount, Request $request): CustomerCreditLedgerEntry
    {
        [$entry, $locked] = $this->locks->run(function () use ($customer, $invoice, $amount, $request): array {
            $locked = CommercialDocument::query()->findOrFail($invoice->id);
            if (! $this->access->allows($customer, $locked)) {
                abort(404);
            }
            if ($locked->reservation_id) {
                throw new DomainException('Pay this reservation invoice from the reservation page.');
            }
            if ($locked->status !== CommercialDocument::STATUS_ISSUED || $locked->voided_at) {
                throw new DomainException('This invoice is not open for payment.');
            }
            if ($locked->organisation_id !== null) {
                throw new DomainException('Pay this organisation invoice online or in cash, or ask an authorised staff member to apply organisation credit.');
            }

            $requested = $this->requestedMinor($locked, $amount);
            $credit = app(CustomerCreditService::class);
            $available = $credit->balanceMinor($customer, $locked->currency);
            if ($available <= 0) {
                throw new DomainException('You have no available credit to apply to this invoice.');
            }
            if ($requested > $available) {
                throw new DomainException('The amount exceeds your available credit of '
                    .$locked->currency.' '.PaymentAllocationService::formatMinorUnits($available).'.');
            }

            $entry = $credit->applyCreditForCustomer(
                $customer,
                $locked,
                PaymentAllocationService::formatMinorUnits($requested),
                'INVCREDIT-'.Str::upper(Str::random(16)),
                'Credit applied to invoice '.$locked->document_number.' by the customer.',
            );

            $this->recordHistory($locked, null, $customer, 'credit_applied', $request, [
                'operation_reference' => $entry->operation_reference,
                'amount' => (string) $entry->amount,
                'credit_balance_after' => (string) $entry->credit_balance_after,
            ]);

            return [$entry, $locked->fresh()];
        }, invoices: [$invoice->id]);

        $this->announceCredit($entry, $locked);

        return $entry;
    }

    /**
     * Staff applying a customer's or organisation's available credit to an
     * invoice on their behalf. Restricted to `financials.customer_credit.manage`
     * at the route; the ledger entry records the staff actor.
     */
    public function applyCreditAsStaff(User $staff, CommercialDocument $invoice, ?string $amount, Request $request): CustomerCreditLedgerEntry
    {
        [$entry, $locked] = $this->locks->run(function () use ($staff, $invoice, $amount, $request): array {
            $locked = CommercialDocument::query()->findOrFail($invoice->id);
            if ($locked->reservation_id) {
                throw new DomainException('Pay this reservation invoice from the reservation page.');
            }
            if ($locked->status !== CommercialDocument::STATUS_ISSUED || $locked->voided_at) {
                throw new DomainException('This invoice is not open for payment.');
            }

            $requested = $this->requestedMinor($locked, $amount);
            $entry = app(CustomerCreditService::class)->applyCredit(
                $locked->id,
                PaymentAllocationService::formatMinorUnits($requested),
                'INVCREDIT-'.Str::upper(Str::random(16)),
                'Credit applied by '.$staff->name.' on behalf of the customer.',
                $staff,
            );

            $this->recordHistory($locked, $staff, null, 'credit_applied', $request, [
                'operation_reference' => $entry->operation_reference,
                'amount' => (string) $entry->amount,
                'applied_by' => $staff->name,
            ]);

            return [$entry, $locked->fresh()];
        }, invoices: [$invoice->id]);

        $this->announceCredit($entry, $locked);

        return $entry;
    }

    /**
     * Staff recording cash actually received at the desk for a customer. The
     * receipt is written as already verified and received, allocated through
     * the same ledger, and announced once. Restricted to
     * `financials.payments.confirm_cash` at the route.
     */
    public function recordCashReceived(User $staff, CommercialDocument $invoice, ?string $amount, Request $request): PaymentTransaction
    {
        [$transaction, $locked] = $this->locks->run(function () use ($staff, $invoice, $amount, $request): array {
            $locked = CommercialDocument::query()->findOrFail($invoice->id);
            if ($locked->document_type !== CommercialDocument::TYPE_INVOICE) {
                throw new DomainException('Only an invoice can take a payment.');
            }
            if ($locked->reservation_id) {
                throw new DomainException('Pay this reservation invoice from the reservation page.');
            }
            if ($locked->status !== CommercialDocument::STATUS_ISSUED || $locked->voided_at) {
                throw new DomainException('This invoice is not open for payment.');
            }
            if ($locked->customer_id === null && $locked->organisation_id === null) {
                throw new DomainException('This invoice has no identified payer.');
            }

            $requested = $this->requestedMinor($locked, $amount);

            $transaction = PaymentTransaction::create([
                'order_id' => null,
                'reservation_id' => null,
                'commercial_document_id' => $locked->id,
                'customer_id' => $locked->organisation_id === null ? $locked->customer_id : null,
                'organisation_id' => $locked->organisation_id,
                'payment_purpose' => self::PURPOSE,
                'transaction_reference' => 'INVCASH-'.Str::upper(Str::random(14)),
                'provider' => null,
                'payment_method' => self::METHOD_CASH,
                'amount' => PaymentAllocationService::formatMinorUnits($requested),
                'currency' => $locked->currency,
                'status' => 'succeeded',
                'verified_at' => now(),
                'received_at' => now(),
                'confirmed_by' => $staff->id,
                'metadata' => [
                    'commercial_document_id' => $locked->id,
                    'invoice_number' => $locked->document_number,
                    'cash_recorded_by_staff' => true,
                    'cash_received_at' => now()->toIso8601String(),
                    'confirmed_by_user_id' => $staff->id,
                ],
                'reporting_date' => now()->toDateString(),
            ]);

            $this->allocations->allocateSystem(
                $transaction->id,
                $locked->id,
                'INVCASH-ALLOC-'.$transaction->id,
                'Cash recorded as received by '.$staff->name.'.',
            );

            $this->recordHistory($locked, $staff, null, 'cash_payment_recorded', $request, [
                'transaction_reference' => $transaction->transaction_reference,
                'amount' => (string) $transaction->amount,
                'recorded_by' => $staff->name,
            ]);

            return [$transaction->fresh(), $locked->fresh()];
        }, invoices: [$invoice->id]);

        $this->announce($transaction, $locked, 'cash');

        return $transaction;
    }

    /**
     * Confirm that the cash was actually received. Restricted to staff holding
     * the existing `financials.payments.confirm_cash` permission at the route.
     */
    public function confirmCash(PaymentTransaction $transaction, User $staff, Request $request): PaymentTransaction
    {
        [$locked, $invoice] = $this->locks->run(function () use ($transaction, $staff, $request): array {
            $locked = PaymentTransaction::query()->findOrFail($transaction->id);
            if ($locked->payment_purpose !== self::PURPOSE || $locked->payment_method !== self::METHOD_CASH || ! $locked->commercial_document_id) {
                throw new DomainException('This payment is not an invoice cash request.');
            }
            if ($locked->status === 'succeeded') {
                throw new DomainException('This cash payment has already been confirmed.');
            }
            if ($locked->status !== 'pending') {
                throw new DomainException('Only a pending cash request can be confirmed.');
            }

            $invoice = CommercialDocument::query()->findOrFail($locked->commercial_document_id);
            if ($invoice->status !== CommercialDocument::STATUS_ISSUED || $invoice->voided_at) {
                throw new DomainException('This invoice is no longer open.');
            }
            $this->gate->assertOpen($invoice);

            $outstanding = $this->allocations->invoiceOutstandingMinor($invoice);
            $requested = PaymentAllocationService::toMinorUnits((string) $locked->amount);
            if ($requested > $outstanding) {
                throw new DomainException('The cash amount now exceeds the outstanding balance of '
                    .$invoice->currency.' '.PaymentAllocationService::formatMinorUnits($outstanding).'.');
            }

            $locked->forceFill([
                'status' => 'succeeded',
                'verified_at' => now(),
                'received_at' => now(),
                'confirmed_by' => $staff->id,
                'reporting_date' => now()->toDateString(),
                'metadata' => array_merge((array) $locked->metadata, [
                    'cash_received_at' => now()->toIso8601String(),
                    'confirmed_by_user_id' => $staff->id,
                ]),
            ])->save();

            $this->allocations->allocateSystem(
                $locked->id,
                $invoice->id,
                'INVCASH-ALLOC-'.$locked->id,
                'Cash payment confirmed received by '.$staff->name.'.',
            );

            $this->recordHistory($invoice, $staff, null, 'cash_payment_confirmed', $request, [
                'transaction_reference' => $locked->transaction_reference,
                'amount' => (string) $locked->amount,
                'confirmed_by' => $staff->name,
                'received_at' => $locked->received_at?->toIso8601String(),
            ]);

            return [$locked->fresh(), $invoice->fresh()];
        }, payments: [$transaction->id]);

        $this->announce($locked, $invoice, 'cash');

        return $locked;
    }

    /**
     * Post-commit side effects: real-time update, in-app notifications and the
     * audit trail. Dispatched after the transaction commits so no subscriber
     * can read a half-written invoice.
     */
    private function announce(PaymentTransaction $transaction, CommercialDocument $invoice, string $method): void
    {
        $summary = $this->summary($invoice);
        $paidInFull = $summary['fully_paid'];
        // Set only when the money arrived too late to settle anything.
        $closed = $this->allocations->paymentAllocatedMinorForPayment($transaction->id) === 0 ? $this->gate->closedStatus($invoice) : null;

        // The money is saved and a repeated callback never comes back here, so an
        // unreachable realtime server must not stop the notices below.
        rescue(fn () => event(new FinancialPaymentUpdated($transaction)));

        // The paying customer's own browsers refresh the invoice, its payment
        // history and the account summary without a reload.
        app(CustomerAccountBroadcaster::class)->updated($transaction->customer_id, CustomerAccountBroadcaster::INVOICES, $invoice->id);
        app(CustomerAccountBroadcaster::class)->updated($transaction->customer_id, CustomerAccountBroadcaster::PAYMENTS);

        // A payment for a bulk order opens that order; any other invoice opens
        // the invoice itself.
        $announcedToStaff = app(ServicePaymentNotifier::class)->received($transaction);

        $dedupe = 'invoice-payment:'.$transaction->id;
        $title = $paidInFull
            ? 'Invoice '.$invoice->document_number.' paid in full'
            : 'Payment received for invoice '.$invoice->document_number;
        // The receipt e-mail names the amount, the method, the receipt reference
        // and the remaining balance, so the customer can reconcile it against the
        // invoice without opening the account.
        $body = $invoice->currency.' '.$transaction->amount.' received by '
            .($method === self::METHOD_CASH ? 'cash' : 'online payment')
            .' (receipt '.$transaction->transaction_reference.'). '
            .match (true) {
                $closed !== null => "This service is {$closed}, so the payment has not been applied. Our team will contact you about returning it.",
                $paidInFull => 'The outstanding balance is settled.',
                default => 'Outstanding balance: '.$invoice->currency.' '.$summary['outstanding_amount'].'.',
            };

        try {
            app(NotificationService::class)->dispatch([
                'category' => 'payment',
                'event' => $paidInFull ? 'invoice_paid' : 'invoice_payment_received',
                'title' => $title,
                'body' => $body,
                'subject' => $invoice,
                'reference' => $invoice->document_number,
                'action_path' => '/account/documents/invoice/'.$invoice->id,
                'customer_id' => $transaction->customer_id,
                'customer_ids' => $transaction->customer_id ? [$transaction->customer_id] : [],
                'organisation_id' => $transaction->organisation_id,
                'notify_organisation' => $transaction->organisation_id !== null,
                'dedupe_key' => $dedupe,
                // One receipt e-mail per confirmed receipt. The dedupe key is the
                // receipt itself, so a replayed callback, repeated verification or
                // duplicate confirmation never sends a second copy.
                'deliver_email' => true,
                'deliver_sms' => false,
                ...($announcedToStaff ? [] : ['staff' => [
                    'permission' => 'financials.view',
                    'event' => $paidInFull ? 'invoice_paid' : 'invoice_payment_received',
                    'title' => $title,
                    'action_path' => '/admin/commercial-documents?document='.$invoice->id,
                    'label' => 'Open invoice',
                ]]),
            ]);
        } catch (\Throwable $exception) {
            report($exception);
        }

        $this->audit->log(null, 'invoice.payment_verified', 'Invoice '.$invoice->document_number.' payment verified', $invoice, null, [
            'transaction_reference' => $transaction->transaction_reference,
            'amount' => (string) $transaction->amount,
            'payment_method' => $method,
            'paid_amount' => $summary['paid_amount'],
            'outstanding_amount' => $summary['outstanding_amount'],
            'fully_paid' => $paidInFull,
        ]);
    }

    /**
     * Post-commit side effects for a credit application. A credit application is
     * a confirmation record distinct from a cash or gateway receipt: it has no
     * payment transaction, its canonical record is the append-only ledger entry,
     * and its notification uses its own dedupe key and event.
     */
    private function announceCredit(CustomerCreditLedgerEntry $entry, CommercialDocument $invoice): void
    {
        $summary = $this->summary($invoice);
        $paidInFull = $summary['fully_paid'];

        app(CustomerAccountBroadcaster::class)->updated($invoice->customer_id, CustomerAccountBroadcaster::INVOICES, $invoice->id);
        app(CustomerAccountBroadcaster::class)->updated($invoice->customer_id, CustomerAccountBroadcaster::PAYMENTS);
        app(CustomerAccountBroadcaster::class)->updated($invoice->customer_id, CustomerAccountBroadcaster::CREDIT);

        $title = $paidInFull
            ? 'Invoice '.$invoice->document_number.' settled with credit'
            : 'Credit applied to invoice '.$invoice->document_number;
        // A credit application is a wallet movement, not new cash: the message says
        // so and carries the application reference instead of a receipt number.
        $body = $invoice->currency.' '.$entry->amount.' of available credit was applied (application '
            .$entry->operation_reference.'), not new cash.'
            .($paidInFull ? ' The invoice is fully paid.' : ' Outstanding balance: '.$invoice->currency.' '.$summary['outstanding_amount'].'.');

        try {
            app(NotificationService::class)->dispatch([
                'category' => 'payment',
                'event' => 'invoice_credit_applied',
                'title' => $title,
                'body' => $body,
                'subject' => $invoice,
                'reference' => $invoice->document_number,
                'action_path' => '/account/documents/invoice/'.$invoice->id,
                'customer_id' => $invoice->customer_id,
                'customer_ids' => $invoice->customer_id ? [$invoice->customer_id] : [],
                'organisation_id' => $invoice->organisation_id,
                'notify_organisation' => $invoice->organisation_id !== null,
                'dedupe_key' => 'invoice-credit:'.$entry->id,
                'deliver_email' => true,
                'deliver_sms' => false,
                'staff' => [
                    'permission' => 'financials.view',
                    'event' => 'invoice_credit_applied',
                    'title' => $title,
                    'action_path' => '/admin/commercial-documents?document='.$invoice->id,
                    'label' => 'Open invoice',
                ],
            ]);
        } catch (\Throwable $exception) {
            report($exception);
        }

        $this->audit->log(null, 'invoice.credit_applied', 'Credit applied to invoice '.$invoice->document_number, $invoice, null, [
            'operation_reference' => $entry->operation_reference,
            'amount' => (string) $entry->amount,
            'applied_by' => $entry->actor_name_snapshot,
            'paid_amount' => $summary['paid_amount'],
            'outstanding_amount' => $summary['outstanding_amount'],
            'fully_paid' => $paidInFull,
        ]);
    }

    /** Credit applications already made against this invoice, newest last. */
    public function creditApplications(CommercialDocument $invoice): array
    {
        return CustomerCreditLedgerEntry::query()
            ->where('commercial_document_id', $invoice->id)
            ->where('entry_type', CustomerCreditLedgerEntry::TYPE_APPLICATION)
            ->orderBy('id')
            ->get()
            ->map(fn (CustomerCreditLedgerEntry $entry) => [
                'operation_reference' => $entry->operation_reference,
                'amount' => (string) $entry->amount,
                'currency' => $entry->currency,
                'reason' => $entry->reason,
                'applied_by' => $entry->actor_name_snapshot,
                'applied_at' => $entry->created_at?->toIso8601String(),
            ])->values()->all();
    }

    /** Available wallet credit for the invoice's payer, in the invoice currency. */
    private function walletCreditMinor(CommercialDocument $invoice): int
    {
        $credit = app(CustomerCreditService::class);
        if ($invoice->organisation_id !== null) {
            $organisation = Organisation::query()->find($invoice->organisation_id);

            return $organisation ? $credit->balanceMinor($organisation, $invoice->currency) : 0;
        }
        if ($invoice->customer_id !== null) {
            $customer = Customer::query()->find($invoice->customer_id);

            return $customer ? $credit->balanceMinor($customer, $invoice->currency) : 0;
        }

        return 0;
    }

    /** Validate a new payment against the service's status and the outstanding balance. */
    private function requestedMinor(CommercialDocument $invoice, ?string $amount): int
    {
        $this->gate->assertOpen($invoice);
        $summary = $this->summary($invoice);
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
                .$invoice->currency.' '.PaymentAllocationService::formatMinorUnits($minimumOutstanding).'.');
        }
        if ($requested > $outstanding) {
            throw new DomainException('The payment cannot exceed the outstanding balance of '
                .$invoice->currency.' '.PaymentAllocationService::formatMinorUnits($outstanding).'.');
        }

        return $requested;
    }

    private function cashPayload(PaymentTransaction $payment): array
    {
        return [
            'id' => $payment->id,
            'transaction_reference' => $payment->transaction_reference,
            'amount' => (string) $payment->amount,
            'currency' => $payment->currency,
            'status' => $payment->status,
            'payment_method' => $payment->payment_method,
            'requested_at' => data_get($payment->metadata, 'cash_requested_at') ?? $payment->created_at?->toIso8601String(),
        ];
    }

    private function recordHistory(CommercialDocument $invoice, ?User $user, ?Customer $customer, string $action, ?Request $request, array $metadata): void
    {
        CommercialDocumentHistory::create([
            'commercial_document_id' => $invoice->id,
            'user_id' => $user?->id,
            'customer_id' => $customer?->id,
            'action' => $action,
            'from_status' => $invoice->status,
            'to_status' => $invoice->status,
            'metadata' => $metadata,
            'ip_address' => $request?->ip(),
            'user_agent' => substr((string) $request?->userAgent(), 0, 500),
        ]);
    }
}
