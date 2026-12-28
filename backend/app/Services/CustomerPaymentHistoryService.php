<?php

namespace App\Services;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Phase 16 — customer payment history and receipts.
 *
 * This is a read model, not a new ledger: every figure comes from the canonical
 * Stage 4A payment transactions, their active allocations and the Stage 4B
 * credit designations. Only receipts that are genuinely settled
 * (succeeded + verified + received, invoice purpose, not an order payment)
 * are visible, and only for the customer's own account or an organisation in
 * which the customer holds the financial permission.
 */
class CustomerPaymentHistoryService
{
    public function __construct(
        private readonly CommercialDocumentAccess $access,
        private readonly PaymentAllocationService $allocations,
    ) {}

    /** @param array{search?: string|null, from?: string|null, to?: string|null, provider?: string|null, per_page?: int|string|null} $filters */
    public function list(Customer $customer, array $filters = []): LengthAwarePaginator
    {
        $query = $this->queryFor($customer)
            ->with([
                'allocations.commercialDocument:id,document_number',
                'allocations.reversal:id,payment_allocation_id',
                'creditDesignations:id,source_payment_transaction_id,amount',
                'customer:id,name',
                'organisation:id,name',
            ]);

        if (filled($filters['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $filters['search']).'%';
            $query->where(fn (Builder $search) => $search
                ->where('transaction_reference', 'like', $term)
                ->orWhere('payment_method', 'like', $term)
                ->orWhere('provider', 'like', $term));
        }
        if (filled($filters['provider'] ?? null)) {
            $query->where('provider', (string) $filters['provider']);
        }
        if (filled($filters['from'] ?? null)) {
            $query->whereDate('received_at', '>=', (string) $filters['from']);
        }
        if (filled($filters['to'] ?? null)) {
            $query->whereDate('received_at', '<=', (string) $filters['to']);
        }

        return $query->orderByDesc('received_at')->orderByDesc('id')
            ->paginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)))
            ->through(fn (PaymentTransaction $payment) => $this->present($payment, false));
    }

    /**
     * One receipt with its per-invoice allocation and the current outstanding
     * balance of each invoice. Returns null when the receipt is not the
     * customer's (the caller answers 404 so another payer's receipt is
     * indistinguishable from a missing one).
     *
     * @return array<string, mixed>|null
     */
    public function receipt(Customer $customer, int $paymentId): ?array
    {
        /** @var PaymentTransaction|null $payment */
        $payment = $this->queryFor($customer)
            ->with([
                'allocations.commercialDocument',
                'allocations.reversal:id,payment_allocation_id',
                'creditDesignations',
                'customer:id,name',
                'organisation:id,name',
            ])
            ->whereKey($paymentId)
            ->first();

        if (! $payment) {
            return null;
        }

        $data = $this->present($payment, true);
        $data['documents'] = $payment->allocations
            ->filter(fn (PaymentAllocation $allocation) => $allocation->reversal === null)
            ->map(function (PaymentAllocation $allocation): array {
                /** @var CommercialDocument|null $document */
                $document = $allocation->commercialDocument;

                return [
                    'commercial_document_id' => $allocation->commercial_document_id,
                    'document_number' => $document?->document_number,
                    'document_status' => $document?->status,
                    'allocated_amount' => (string) $allocation->amount,
                    'document_total' => $document?->total,
                    'document_outstanding' => $document ? PaymentAllocationService::formatMinorUnits(
                        $this->allocations->invoiceOutstandingMinor($document)
                    ) : null,
                    'allocated_at' => $allocation->allocated_at?->toIso8601String(),
                ];
            })->values()->all();

        return $data;
    }

    /** Receipts the customer may see: own account plus organisations with financial access. */
    private function queryFor(Customer $customer): Builder
    {
        $organisationIds = $this->access->organisationIdsFor($customer, 'financials.view');

        return PaymentTransaction::query()
            ->where('payment_purpose', 'invoice')
            ->whereNull('order_id')
            ->where('status', 'succeeded')
            ->whereNotNull('verified_at')
            ->whereNotNull('received_at')
            ->where(function (Builder $payer) use ($customer, $organisationIds): void {
                $payer->where(function (Builder $individual) use ($customer): void {
                    $individual->whereNull('organisation_id')->where('customer_id', $customer->id);
                });
                if ($organisationIds->isNotEmpty()) {
                    $payer->orWhereIn('organisation_id', $organisationIds);
                }
            });
    }

    /** @return array<string, mixed> */
    private function present(PaymentTransaction $payment, bool $detailed): array
    {
        $amountMinor = PaymentAllocationService::toMinorUnits((string) $payment->amount);
        $allocatedMinor = 0;
        foreach ($payment->allocations as $allocation) {
            if ($allocation->reversal === null) {
                $allocatedMinor += PaymentAllocationService::toMinorUnits((string) $allocation->amount);
            }
        }
        $creditMinor = 0;
        foreach ($payment->creditDesignations as $designation) {
            $creditMinor += PaymentAllocationService::toMinorUnits((string) $designation->amount);
        }

        return [
            'id' => $payment->id,
            'receipt_reference' => 'RCPT-'.$payment->transaction_reference,
            'transaction_reference' => $payment->transaction_reference,
            'payment_date' => $payment->received_at?->toIso8601String(),
            'amount' => PaymentAllocationService::formatMinorUnits($amountMinor),
            'currency' => $payment->currency,
            'provider' => $payment->provider,
            'payment_method' => $payment->payment_method,
            'status' => 'verified',
            'allocated_amount' => PaymentAllocationService::formatMinorUnits($allocatedMinor),
            'credit_amount' => PaymentAllocationService::formatMinorUnits($creditMinor),
            'unallocated_amount' => PaymentAllocationService::formatMinorUnits(app(PaymentAllocationService::class)->availableMinorForPayment($payment->id)),
            'payer' => $payment->organisation_id !== null
                ? ['type' => 'organisation', 'name' => $payment->organisation?->name]
                : ['type' => 'customer', 'name' => $payment->customer?->name],
            'documents' => $detailed ? [] : $payment->allocations
                ->filter(fn (PaymentAllocation $allocation) => $allocation->reversal === null)
                ->map(fn (PaymentAllocation $allocation) => [
                    'commercial_document_id' => $allocation->commercial_document_id,
                    'document_number' => $allocation->commercialDocument?->document_number,
                    'allocated_amount' => (string) $allocation->amount,
                ])->values()->all(),
        ];
    }
}
