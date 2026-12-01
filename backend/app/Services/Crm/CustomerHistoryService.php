<?php

namespace App\Services\Crm;

use App\Models\CateringRequest;
use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\CustomerFeedback;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\Reservation;
use Illuminate\Support\Collection;

/**
 * The consolidated customer service history.
 *
 * Each row comes from the table that owns the record and links back to that
 * module's screen. Nothing is synthesised and no financial value is copied into
 * a CRM table: receipts and documents are only included when the caller holds a
 * financial grant, exactly as `AdminCustomerController::financials` already
 * requires.
 *
 * The merge is bounded (200 rows per source, newest first) so a customer with a
 * long history cannot make the endpoint unbounded. `meta.truncated` says when a
 * source was capped.
 */
class CustomerHistoryService
{
    private const PER_SOURCE_LIMIT = 200;

    public const SOURCES = ['order', 'catering', 'document', 'reservation', 'receipt', 'feedback'];

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function history(Customer $customer, array $filters, bool $includeFinancial): array
    {
        $sources = $this->requestedSources($filters, $includeFinancial);
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;

        $rows = collect();

        foreach ($sources as $source) {
            $rows = $rows->concat($this->rowsFor($source, $customer, $includeFinancial));
        }

        if (is_string($from) && $from !== '') {
            $rows = $rows->filter(fn (array $row) => $row['occurred_at'] !== null && substr((string) $row['occurred_at'], 0, 10) >= $from);
        }
        if (is_string($to) && $to !== '') {
            $rows = $rows->filter(fn (array $row) => $row['occurred_at'] !== null && substr((string) $row['occurred_at'], 0, 10) <= $to);
        }

        $sorted = $rows->sortByDesc(fn (array $row) => (string) ($row['occurred_at'] ?? ''))->values();

        $perPage = max(1, min((int) ($filters['per_page'] ?? 20), 100));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = $sorted->count();

        return [
            'data' => $sorted->forPage($page, $perPage)->values()->all(),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'sources' => $sources,
                'truncated' => $total >= self::PER_SOURCE_LIMIT * max(1, count($sources)),
                'financial_rows_included' => $includeFinancial,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    private function requestedSources(array $filters, bool $includeFinancial): array
    {
        $available = array_values(array_filter(self::SOURCES, fn (string $source) => $includeFinancial || ! in_array($source, ['document', 'receipt'], true)));

        $requested = $filters['source'] ?? null;
        if (is_string($requested) && $requested !== '') {
            return in_array($requested, $available, true) ? [$requested] : [];
        }

        return $available;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function rowsFor(string $source, Customer $customer, bool $includeFinancial): Collection
    {
        return match ($source) {
            'order' => $this->bounded(Order::query()->where('customer_id', $customer->id)->orderByDesc('created_at'))
                ->map(fn (Order $order) => [
                    'source' => 'order',
                    'reference' => $order->order_number,
                    'occurred_at' => $order->created_at,
                    'status' => $order->status,
                    'label' => 'Restaurant order',
                    'link' => '/admin/orders',
                    'financial' => false,
                    'amount' => null,
                    'currency' => null,
                ]),
            'catering' => $this->bounded(CateringRequest::query()->where('customer_id', $customer->id)->orderByDesc('created_at'))
                ->map(fn (CateringRequest $request) => [
                    'source' => 'catering',
                    'reference' => $request->reference,
                    'occurred_at' => $request->created_at,
                    'status' => $request->status,
                    'label' => 'Catering request',
                    'link' => '/admin/catering',
                    'financial' => false,
                    'amount' => null,
                    'currency' => null,
                ]),
            'document' => $includeFinancial
                ? $this->bounded(CommercialDocument::query()->where('customer_id', $customer->id)->orderByDesc('created_at'))
                    ->map(fn (CommercialDocument $document) => [
                        'source' => 'document',
                        'reference' => $document->document_number,
                        'occurred_at' => $document->issue_date ?? $document->created_at,
                        'status' => $document->status,
                        'label' => ucfirst(str_replace('_', ' ', (string) $document->document_type)),
                        'link' => '/admin/commercial-documents',
                        'financial' => true,
                        'amount' => $document->total,
                        'currency' => $document->currency,
                    ])
                : collect(),
            'reservation' => $this->bounded(Reservation::query()->where('customer_id', $customer->id)->orderByDesc('created_at'))
                ->map(fn (Reservation $reservation) => [
                    'source' => 'reservation',
                    'reference' => $reservation->reference,
                    'occurred_at' => $reservation->created_at,
                    'status' => $reservation->status,
                    'label' => 'Reservation',
                    'link' => '/admin/reservations',
                    'financial' => false,
                    'amount' => null,
                    'currency' => null,
                ]),
            'receipt' => $includeFinancial
                ? $this->bounded(
                    PaymentTransaction::query()
                        ->where('status', 'succeeded')
                        ->where(fn ($query) => $query->where('customer_id', $customer->id)
                            ->orWhereHas('order', fn ($order) => $order->where('customer_id', $customer->id)))
                        ->orderByDesc('received_at')->orderByDesc('created_at')
                )->map(fn (PaymentTransaction $payment) => [
                    'source' => 'receipt',
                    'reference' => $payment->transaction_reference,
                    'occurred_at' => $payment->received_at ?? $payment->created_at,
                    'status' => $payment->status,
                    'label' => 'Verified receipt',
                    'link' => '/admin/financials',
                    'financial' => true,
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                ])
                : collect(),
            'feedback' => $this->bounded(CustomerFeedback::query()->where('customer_id', $customer->id)->orderByDesc('submitted_at'))
                ->map(fn (CustomerFeedback $feedback) => [
                    'source' => 'feedback',
                    'reference' => 'FB-'.str_pad((string) $feedback->id, 6, '0', STR_PAD_LEFT),
                    'occurred_at' => $feedback->submitted_at,
                    'status' => $feedback->status,
                    'label' => 'Customer feedback',
                    'link' => '/admin/feedback',
                    'financial' => false,
                    'amount' => null,
                    'currency' => null,
                ]),
            default => collect(),
        };
    }

    /** @return Collection<int, mixed> */
    private function bounded($query): Collection
    {
        return $query->limit(self::PER_SOURCE_LIMIT)->get();
    }
}
