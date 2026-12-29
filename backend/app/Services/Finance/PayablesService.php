<?php

namespace App\Services\Finance;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 25 — accounts payable register.
 *
 * Read-only. Phase 21 records supplier invoices as claims: there is no approval
 * status, no payment and no settlement (owner decision P7). Phase 25 therefore
 * reports *recorded supplier obligations* and never asserts that anything has
 * been paid or remains unpaid beyond the recorded amount. Supplier payments and
 * settlement are blocked on D25-08.
 *
 * A supplier balance is derived from recorded supplier invoices — never from
 * purchase orders alone.
 */
class PayablesService
{
    /** Invoice list sort key => SQL expression. */
    public const INVOICE_SORTS = [
        'reference' => 'si.reference',
        'supplier' => 's.name',
        'invoice_number' => 'si.invoice_number',
        'invoice_date' => 'si.invoice_date',
        'due_date' => 'si.due_date',
        'amount' => 'si.amount',
        'purchase_order_reference' => 'po.reference',
    ];

    /** Supplier totals sort key => grouped column or select alias. */
    public const SUPPLIER_SORTS = [
        'supplier' => 's.name',
        'currency' => 'si.currency',
        'invoice_count' => 'invoice_count',
        'recorded_total' => 'recorded_total',
        'due_passed_total' => 'due_passed_total',
        'latest_invoice_date' => 'latest_invoice_date',
    ];

    /** @param array<string, mixed> $filters */
    public function summary(array $filters = []): array
    {
        $asOf = $this->asOf($filters);

        $rows = $this->base($filters)
            ->select('si.currency')
            ->selectRaw('ROUND(SUM(si.amount), 2) as recorded_total')
            ->selectRaw('COUNT(*) as invoice_count')
            ->selectRaw('ROUND(SUM(CASE WHEN si.due_date IS NOT NULL AND si.due_date < ? THEN si.amount ELSE 0 END), 2) as due_passed_total', [$asOf])
            ->selectRaw('SUM(CASE WHEN si.due_date IS NOT NULL AND si.due_date < ? THEN 1 ELSE 0 END) as due_passed_count', [$asOf])
            ->groupBy('si.currency')
            ->get();

        $currencies = $rows->map(fn ($row): array => [
            'currency' => (string) $row->currency,
            'recorded_total' => Money::format(Money::minor($row->recorded_total)),
            'invoice_count' => (int) $row->invoice_count,
            'due_passed_total' => Money::format(Money::minor($row->due_passed_total)),
            'due_passed_count' => (int) $row->due_passed_count,
        ])->values()->all();

        return [
            'as_of' => $asOf,
            'currencies' => $currencies,
            'suppliers' => (int) $this->base($filters)->distinct()->count('si.supplier_id'),
            'policy' => $this->policy(),
            'definitions' => $this->definitions(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{column: string, direction: string}|null  $sort  a whitelisted sort, or null for the default order
     */
    public function invoices(array $filters = [], ?array $sort = null): LengthAwarePaginator
    {
        $asOf = $this->asOf($filters);

        $query = $this->base($filters)
            ->leftJoin('purchase_orders as po', 'po.id', '=', 'si.purchase_order_id')
            ->leftJoin('goods_receipts as gr', 'gr.id', '=', 'si.goods_receipt_id')
            ->select([
                'si.id', 'si.reference', 'si.invoice_number', 'si.invoice_date', 'si.due_date',
                'si.currency', 'si.amount', 'si.document_reference',
                's.name as supplier_name', 'po.reference as purchase_order_reference', 'gr.reference as goods_receipt_reference',
            ]);

        if ($sort !== null) {
            $query->orderByRaw($sort['column'].' '.$sort['direction'])->orderBy('si.id', $sort['direction']);
        } else {
            $query->orderByDesc('si.invoice_date')->orderByDesc('si.id');
        }

        return $query->paginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)))
            ->through(fn ($row): array => [
                'id' => (int) $row->id,
                'reference' => $row->reference,
                'invoice_number' => $row->invoice_number,
                'supplier' => $row->supplier_name,
                'invoice_date' => $row->invoice_date,
                'due_date' => $row->due_date,
                'due_passed' => $row->due_date !== null && $row->due_date < $asOf,
                'currency' => $row->currency,
                'amount' => Money::format(Money::minor($row->amount)),
                'purchase_order_reference' => $row->purchase_order_reference,
                'goods_receipt_reference' => $row->goods_receipt_reference,
                'settlement' => 'not_recorded',
                'as_of' => $asOf,
            ]);
    }

    /**
     * Supplier-level recorded totals, one row per supplier and currency.
     *
     * @param  array<string, mixed>  $filters
     * @param  array{column: string, direction: string}|null  $sort  a whitelisted sort, or null for the default order
     */
    public function suppliers(array $filters = [], ?array $sort = null): LengthAwarePaginator
    {
        $asOf = $this->asOf($filters);

        $query = $this->base($filters)
            ->select('si.supplier_id', 'si.currency', 's.name as supplier_name')
            ->selectRaw('ROUND(SUM(si.amount), 2) as recorded_total')
            ->selectRaw('COUNT(*) as invoice_count')
            ->selectRaw('MAX(si.invoice_date) as latest_invoice_date')
            ->selectRaw('ROUND(SUM(CASE WHEN si.due_date IS NOT NULL AND si.due_date < ? THEN si.amount ELSE 0 END), 2) as due_passed_total', [$asOf])
            ->groupBy('si.supplier_id', 'si.currency', 's.name');

        if ($sort !== null) {
            $query->orderByRaw($sort['column'].' '.$sort['direction']);
        }

        $query->orderBy('s.name')->orderBy('si.currency');

        if ($sort !== null) {
            // Only grouped columns may break ties here: a row is a group, not an invoice.
            $query->orderBy('si.supplier_id');
        }

        return $query->paginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)))
            ->through(fn ($row): array => [
                'supplier_id' => (int) $row->supplier_id,
                'supplier' => $row->supplier_name,
                'currency' => $row->currency,
                'invoice_count' => (int) $row->invoice_count,
                'recorded_total' => Money::format(Money::minor($row->recorded_total)),
                'due_passed_total' => Money::format(Money::minor($row->due_passed_total)),
                'latest_invoice_date' => $row->latest_invoice_date,
                'payments_recorded' => '0.00',
                'outstanding' => null,
                'as_of' => $asOf,
            ]);
    }

    /**
     * Stream every recorded supplier invoice in the requested scope for export.
     *
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function exportRows(array $filters = []): \Generator
    {
        $asOf = $this->asOf($filters);

        $rows = $this->base($filters)
            ->leftJoin('purchase_orders as po', 'po.id', '=', 'si.purchase_order_id')
            ->leftJoin('goods_receipts as gr', 'gr.id', '=', 'si.goods_receipt_id')
            ->select([
                'si.reference', 'si.invoice_number', 'si.invoice_date', 'si.due_date', 'si.currency', 'si.amount',
                's.name as supplier_name', 'po.reference as purchase_order_reference', 'gr.reference as goods_receipt_reference',
            ])
            ->orderBy('si.invoice_date')
            ->orderBy('si.id')
            ->cursor();

        foreach ($rows as $row) {
            yield [
                (string) $row->reference,
                (string) $row->supplier_name,
                (string) $row->invoice_number,
                (string) $row->invoice_date,
                (string) ($row->due_date ?? ''),
                (string) $row->currency,
                (string) $row->amount,
                (string) ($row->purchase_order_reference ?? ''),
                (string) ($row->goods_receipt_reference ?? ''),
                $row->due_date !== null && $row->due_date < $asOf ? 'yes' : 'no',
                'not recorded',
            ];
        }
    }

    /** @return list<string> */
    public function exportHeadings(): array
    {
        return ['Reference', 'Supplier', 'Supplier invoice', 'Invoice date', 'Due date', 'Currency', 'Recorded amount', 'Purchase order', 'Goods receipt', 'Due date passed', 'Settlement'];
    }

    /** @return array<string, string> */
    public function policy(): array
    {
        return [
            'recorded_claims' => 'A supplier invoice is a recorded claim (Phase 21, owner decision P7). It is not approved, paid, allocated or settled.',
            'settlement' => 'No supplier payment record exists in this application. Outstanding payables and paid amounts are therefore not reported. Supplier payment and settlement await owner approval (D25-08).',
            'supplier_balance' => 'Derived from recorded supplier invoices only, never from purchase orders.',
        ];
    }

    /** @return array<string, string> */
    public function definitions(): array
    {
        return [
            'recorded_total' => 'Sum of supplier invoice amounts recorded in the period.',
            'due_passed' => 'A recorded supplier invoice whose supplier-supplied due date is earlier than the reporting date. It is a date observation, not an assertion of an overdue payable.',
            'payments_recorded' => 'Always zero: this application has no supplier payment record.',
        ];
    }

    private function asOf(array $filters): string
    {
        $requested = $filters['as_of'] ?? null;

        return $requested
            ? Carbon::parse((string) $requested)->toDateString()
            : Carbon::now(config('app.timezone'))->toDateString();
    }

    /** @param array<string, mixed> $filters */
    private function base(array $filters): Builder
    {
        $query = DB::table('supplier_invoices as si')
            ->join('suppliers as s', 's.id', '=', 'si.supplier_id');

        if (filled($filters['supplier_id'] ?? null)) {
            $query->where('si.supplier_id', (int) $filters['supplier_id']);
        }

        if (filled($filters['currency'] ?? null)) {
            $query->where('si.currency', strtoupper((string) $filters['currency']));
        }

        if (filled($filters['from'] ?? null)) {
            $query->whereDate('si.invoice_date', '>=', Carbon::parse((string) $filters['from'])->toDateString());
        }

        if (filled($filters['to'] ?? null)) {
            $query->whereDate('si.invoice_date', '<=', Carbon::parse((string) $filters['to'])->toDateString());
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $filters['search']).'%';
            $query->where(fn (Builder $search) => $search
                ->where('si.invoice_number', 'like', $term)
                ->orWhere('si.reference', 'like', $term)
                ->orWhere('s.name', 'like', $term));
        }

        return $query;
    }
}
