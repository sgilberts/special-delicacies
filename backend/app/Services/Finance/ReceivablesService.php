<?php

namespace App\Services\Finance;

use App\Models\CommercialDocument;
use App\Models\PaymentAllocation;
use App\Services\PaymentAllocationService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 25 — accounts receivable reporting.
 *
 * Read-only. The outstanding balance of an invoice is never recalculated here:
 * `PaymentAllocationService::balance()` is the canonical rule and this service
 * uses the same definition in SQL so lists, ageing and totals cannot disagree
 * with the allocation engine.
 *
 *   outstanding = invoice total − active allocations − applied credit (floored at 0)
 *
 * An invoice is a receivable only when it is an issued invoice. A quotation, a
 * draft invoice, a cancelled invoice and a voided invoice are excluded.
 */
class ReceivablesService
{
    /** List sort key => SQL expression. Nothing else can be sorted on. */
    public const SORTS = [
        'document_number' => 'invoices.document_number',
        'payer' => "COALESCE(NULLIF(invoices.organisation_name, ''), invoices.customer_name)",
        'issue_date' => 'invoices.issue_date',
        'due_date' => 'invoices.expiry_date',
        'invoice_total' => 'invoices.total',
        'allocated_amount' => 'invoices.allocated_amount',
        'credit_applied_amount' => 'invoices.credit_applied_amount',
        'outstanding_balance' => self::OUTSTANDING,
        'payment_state' => 'CASE WHEN '.self::OUTSTANDING." <= 0 THEN 'fully_paid' WHEN ".self::SETTLED." > 0 THEN 'partially_paid' ELSE 'unpaid' END",
    ];

    /**
     * The outstanding expression, over the derived table aliased `invoices`.
     * Kept in one place so every query and the summary agree exactly.
     */
    private const OUTSTANDING = 'ROUND((CASE WHEN (invoices.total - invoices.allocated_amount - invoices.credit_applied_amount) < 0 THEN 0 ELSE (invoices.total - invoices.allocated_amount - invoices.credit_applied_amount) END), 2)';

    private const SETTLED = '(invoices.allocated_amount + invoices.credit_applied_amount)';

    public function __construct(private readonly PaymentAllocationService $allocations) {}

    /** Reporting date: the requested date, otherwise today in the application timezone. */
    public function asOf(array $filters): string
    {
        $requested = $filters['as_of'] ?? null;

        return $requested
            ? Carbon::parse((string) $requested)->toDateString()
            : Carbon::now(config('app.timezone'))->toDateString();
    }

    /**
     * Receivable totals per currency, with ageing buckets and open-invoice counts.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters = []): array
    {
        $asOf = $this->asOf($filters);
        $base = $this->outstandingQuery($asOf, $filters);

        $totals = [];
        $buckets = [];
        foreach ((clone $base)->select('invoices.currency')->selectRaw(self::OUTSTANDING.' as outstanding')->cursor() as $row) {
            $currency = (string) $row->currency;
            $totals[$currency] = ($totals[$currency] ?? 0) + Money::minor($row->outstanding);
        }

        $bucketRows = (clone $base)
            ->select('invoices.currency')
            ->selectRaw($this->bucketCase($asOf).' as bucket')
            ->selectRaw(self::OUTSTANDING.' as outstanding')
            ->cursor();

        foreach ($bucketRows as $row) {
            $currency = (string) $row->currency;
            $buckets[$currency][(string) $row->bucket] =
                ($buckets[$currency][(string) $row->bucket] ?? 0) + Money::minor($row->outstanding);
        }

        $counts = $this->counts($asOf, $filters);

        $currencies = [];
        foreach ($totals as $currency => $outstandingMinor) {
            $row = [
                'currency' => $currency,
                'outstanding' => PaymentAllocationService::formatMinorUnits($outstandingMinor),
                'buckets' => [],
            ];
            foreach (config('financials.ageing_buckets') as $bucket) {
                $row['buckets'][] = [
                    'key' => $bucket['key'],
                    'label' => $bucket['label'],
                    'amount' => PaymentAllocationService::formatMinorUnits($buckets[$currency][$bucket['key']] ?? 0),
                ];
            }
            $currencies[] = $row;
        }

        return [
            'as_of' => $asOf,
            'timezone' => config('app.timezone'),
            'currencies' => $currencies,
            'counts' => $counts,
            'definitions' => $this->definitions(),
        ];
    }

    /**
     * Paginated receivable invoice list.
     *
     * @param  array<string, mixed>  $filters
     * @param  array{column: string, direction: string}|null  $sort  a whitelisted sort, or null for the default order
     */
    public function invoices(array $filters = [], ?array $sort = null): LengthAwarePaginator
    {
        $asOf = $this->asOf($filters);
        $query = $this->outstandingQuery($asOf, $filters)
            ->select([
                'invoices.id', 'invoices.document_number', 'invoices.customer_id', 'invoices.organisation_id',
                'invoices.customer_name', 'invoices.organisation_name', 'invoices.issue_date',
                'invoices.expiry_date', 'invoices.currency', 'invoices.total',
                'invoices.allocated_amount', 'invoices.credit_applied_amount',
            ])
            ->selectRaw(self::OUTSTANDING.' as outstanding')
            ->selectRaw($this->daysOverdueExpression($asOf).' as days_overdue')
            ->selectRaw($this->bucketCase($asOf).' as ageing_bucket');

        if ($sort !== null) {
            $query->reorder()
                ->orderByRaw($sort['column'].' '.$sort['direction'])
                ->orderBy('invoices.id', $sort['direction']);
        } else {
            $query->orderByRaw(self::OUTSTANDING.' desc')
                ->orderBy('invoices.issue_date')
                ->orderBy('invoices.id');
        }

        return $query->paginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)))
            ->through(fn ($row): array => $this->presentInvoice($row, $asOf));
    }

    /**
     * Stream every receivable invoice in the requested scope for CSV export.
     *
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function exportRows(array $filters = []): \Generator
    {
        $asOf = $this->asOf($filters);

        $rows = $this->outstandingQuery($asOf, $filters)
            ->select([
                'invoices.document_number', 'invoices.customer_name', 'invoices.organisation_name',
                'invoices.issue_date', 'invoices.expiry_date', 'invoices.currency', 'invoices.total',
                'invoices.allocated_amount', 'invoices.credit_applied_amount',
            ])
            ->selectRaw(self::OUTSTANDING.' as outstanding')
            ->selectRaw($this->bucketCase($asOf).' as ageing_bucket')
            ->orderBy('invoices.issue_date')
            ->orderBy('invoices.id')
            ->cursor();

        foreach ($rows as $row) {
            yield [
                (string) $row->document_number,
                (string) ($row->organisation_name ?: $row->customer_name),
                (string) ($row->issue_date ?? ''),
                (string) ($row->expiry_date ?? ''),
                (string) $row->currency,
                Money::format(Money::minor($row->total)),
                Money::format(Money::minor($row->allocated_amount)),
                Money::format(Money::minor($row->credit_applied_amount)),
                Money::format(Money::minor($row->outstanding)),
                (string) $row->ageing_bucket,
            ];
        }
    }

    /** @return list<string> */
    public function exportHeadings(): array
    {
        return ['Invoice', 'Payer', 'Issue date', 'Due date', 'Currency', 'Invoice total', 'Active allocations', 'Credit applied', 'Outstanding', 'Ageing'];
    }

    /**
     * Detail for one invoice: the canonical balance plus its payment, credit and
     * credit-note history.
     *
     * @return array<string, mixed>
     */
    public function detail(CommercialDocument $document): array
    {
        $balance = $this->allocations->balance($document);

        $allocations = PaymentAllocation::query()
            ->with(['operation' => fn ($query) => $query->with('actor:id,name')])
            ->with('reversal')
            ->where('commercial_document_id', $document->id)
            ->orderBy('allocated_at')
            ->orderBy('id')
            ->get()
            ->map(fn (PaymentAllocation $allocation): array => [
                'id' => $allocation->id,
                'amount' => (string) $allocation->amount,
                'currency' => $allocation->currency,
                'allocated_at' => $allocation->allocated_at,
                'operation_reference' => $allocation->operation?->operation_reference,
                'allocated_by' => $allocation->operation?->actor?->name,
                'reversed' => $allocation->reversal !== null,
                'reversed_at' => $allocation->reversal?->reversed_at,
                'reversal_reason' => $allocation->reversal?->reason,
            ]);

        $creditEntries = DB::table('customer_credit_ledger_entries')
            ->where('commercial_document_id', $document->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn ($entry): array => [
                'id' => $entry->id,
                'entry_type' => $entry->entry_type,
                'amount' => (string) $entry->amount,
                'currency' => $entry->currency,
                'reason' => $entry->reason,
                'created_at' => $entry->created_at,
            ]);

        $creditNotes = CommercialDocument::query()
            ->where('document_type', CommercialDocument::TYPE_CREDIT_NOTE)
            ->where('related_document_id', $document->id)
            ->orderBy('issue_date')
            ->get()
            ->map(fn (CommercialDocument $note): array => [
                'id' => $note->id,
                'document_number' => $note->document_number,
                'status' => $note->status,
                'issue_date' => $note->issue_date?->toDateString(),
                'total' => (string) $note->total,
                'currency' => $note->currency,
            ]);

        return [
            'invoice' => [
                'id' => $document->id,
                'document_number' => $document->document_number,
                'customer' => $document->customer?->name,
                'organisation' => $document->organisation?->name,
                'issue_date' => $document->issue_date?->toDateString(),
                'due_date' => $document->expiry_date?->toDateString(),
                'currency' => $document->currency,
                'total' => (string) $document->total,
                'status' => $document->status,
            ],
            'balance' => $balance,
            'allocations' => $allocations,
            'credit_entries' => $creditEntries,
            'credit_notes' => $creditNotes,
            'definitions' => $this->definitions(),
        ];
    }

    /**
     * Outstanding exposure for one payer scope, in minor units. Used by the
     * credit-limit record; prepaid credit is deliberately not part of it.
     */
    public function exposureMinor(?int $customerId, ?int $organisationId, string $currency, ?string $asOf = null): int
    {
        $asOf ??= Carbon::now(config('app.timezone'))->toDateString();
        $query = $this->outstandingQuery($asOf, ['currency' => $currency]);
        $query->where('invoices.currency', $currency);

        if ($organisationId !== null) {
            $query->where('invoices.organisation_id', $organisationId);
        } else {
            $query->whereNull('invoices.organisation_id')->where('invoices.customer_id', $customerId);
        }

        $total = 0;
        foreach ($query->selectRaw(self::OUTSTANDING.' as outstanding')->cursor() as $row) {
            $total += Money::minor($row->outstanding);
        }

        return $total;
    }

    /**
     * Outstanding exposure for a page of payers in one query, in minor units.
     *
     * @param  array<int, int>  $customerIds
     * @param  array<int, int>  $organisationIds
     * @return array{customer: array<int, int>, organisation: array<int, int>}
     */
    public function exposureByPayer(string $currency, array $customerIds, array $organisationIds, ?string $asOf = null): array
    {
        $asOf ??= Carbon::now(config('app.timezone'))->toDateString();
        $result = ['customer' => [], 'organisation' => []];

        if ($customerIds === [] && $organisationIds === []) {
            return $result;
        }

        $query = $this->invoiceBase($asOf)
            ->whereRaw(self::OUTSTANDING.' > 0')
            ->where('invoices.currency', $currency)
            ->select('invoices.customer_id', 'invoices.organisation_id')
            ->selectRaw('SUM('.self::OUTSTANDING.') as amount')
            ->groupBy('invoices.customer_id', 'invoices.organisation_id');

        $query->where(function (Builder $scope) use ($customerIds, $organisationIds): void {
            if ($customerIds !== []) {
                $scope->orWhereIn('invoices.customer_id', $customerIds);
            }
            if ($organisationIds !== []) {
                $scope->orWhereIn('invoices.organisation_id', $organisationIds);
            }
        });

        foreach ($query->get() as $row) {
            $minor = Money::minor($row->amount);
            if ($row->organisation_id !== null) {
                $result['organisation'][(int) $row->organisation_id] = $minor;
            } else {
                $result['customer'][(int) $row->customer_id] = $minor;
            }
        }

        return $result;
    }

    /**
     * Base query: one row per issued invoice with its active allocations and
     * applied credit already resolved, restricted to invoices with an
     * outstanding balance and to the requested filters.
     */
    private function outstandingQuery(string $asOf, array $filters): Builder
    {
        $query = $this->invoiceBase($asOf)
            ->whereRaw(self::OUTSTANDING.' > 0')
            ->orderBy('invoices.issue_date');

        if (filled($filters['currency'] ?? null)) {
            $query->where('invoices.currency', strtoupper((string) $filters['currency']));
        }

        if (filled($filters['from'] ?? null)) {
            $query->whereDate('invoices.issue_date', '>=', Carbon::parse((string) $filters['from'])->toDateString());
        }

        if (filled($filters['to'] ?? null)) {
            $query->whereDate('invoices.issue_date', '<=', Carbon::parse((string) $filters['to'])->toDateString());
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $filters['search']).'%';
            $query->where(function (Builder $search) use ($term): void {
                $search->where('invoices.document_number', 'like', $term)
                    ->orWhere('invoices.customer_name', 'like', $term)
                    ->orWhere('invoices.organisation_name', 'like', $term);
            });
        }

        match ((string) ($filters['status'] ?? 'open')) {
            'overdue' => $query->whereNotNull('invoices.expiry_date')
                ->whereDate('invoices.expiry_date', '<', $asOf),
            'partially_paid' => $query->whereRaw(self::SETTLED.' > 0'),
            'unpaid' => $query->whereRaw(self::SETTLED.' <= 0'),
            'all' => null,
            default => null,
        };

        return $query;
    }

    /** Issued invoices, including fully settled ones (used for counts). */
    private function invoiceBase(string $asOf): Builder
    {
        $inner = DB::table('commercial_documents as cd')
            ->leftJoin('customers as c', 'c.id', '=', 'cd.customer_id')
            ->leftJoin('organisations as o', 'o.id', '=', 'cd.organisation_id')
            ->select([
                'cd.id', 'cd.document_number', 'cd.customer_id', 'cd.organisation_id',
                'cd.issue_date', 'cd.expiry_date', 'cd.currency', 'cd.total',
                'c.name as customer_name', 'o.name as organisation_name',
            ])
            ->selectRaw('ROUND(COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa LEFT JOIN payment_allocation_reversals pr ON pr.payment_allocation_id = pa.id WHERE pa.commercial_document_id = cd.id AND pr.id IS NULL), 0), 2) as allocated_amount')
            ->selectRaw("ROUND(COALESCE((SELECT SUM(cle.amount) FROM customer_credit_ledger_entries cle WHERE cle.commercial_document_id = cd.id AND cle.entry_type = 'application'), 0), 2) as credit_applied_amount")
            ->where('cd.document_type', CommercialDocument::TYPE_INVOICE)
            ->where('cd.status', CommercialDocument::STATUS_ISSUED)
            ->whereNotNull('cd.issued_at');

        return DB::query()->fromSub($inner, 'invoices');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    private function counts(string $asOf, array $filters): array
    {
        $query = $this->invoiceBase($asOf);

        if (filled($filters['currency'] ?? null)) {
            $query->where('invoices.currency', strtoupper((string) $filters['currency']));
        }
        if (filled($filters['from'] ?? null)) {
            $query->whereDate('invoices.issue_date', '>=', Carbon::parse((string) $filters['from'])->toDateString());
        }
        if (filled($filters['to'] ?? null)) {
            $query->whereDate('invoices.issue_date', '<=', Carbon::parse((string) $filters['to'])->toDateString());
        }

        $row = $query->selectRaw('COUNT(*) as invoices')
            ->selectRaw('SUM(CASE WHEN '.self::OUTSTANDING.' > 0 THEN 1 ELSE 0 END) as open_invoices')
            ->selectRaw('SUM(CASE WHEN '.self::OUTSTANDING.' > 0 AND invoices.expiry_date IS NOT NULL AND invoices.expiry_date < ? THEN 1 ELSE 0 END) as overdue_invoices', [$asOf])
            ->selectRaw('SUM(CASE WHEN '.self::OUTSTANDING.' > 0 AND '.self::SETTLED.' <= 0 THEN 1 ELSE 0 END) as unpaid_invoices')
            ->selectRaw('SUM(CASE WHEN '.self::OUTSTANDING.' > 0 AND '.self::SETTLED.' > 0 THEN 1 ELSE 0 END) as partially_paid_invoices')
            ->selectRaw('SUM(CASE WHEN '.self::OUTSTANDING.' <= 0 THEN 1 ELSE 0 END) as fully_paid_invoices')
            ->first();

        return [
            'invoices' => (int) ($row->invoices ?? 0),
            'open_invoices' => (int) ($row->open_invoices ?? 0),
            'overdue_invoices' => (int) ($row->overdue_invoices ?? 0),
            'unpaid_invoices' => (int) ($row->unpaid_invoices ?? 0),
            'partially_paid_invoices' => (int) ($row->partially_paid_invoices ?? 0),
            'fully_paid_invoices' => (int) ($row->fully_paid_invoices ?? 0),
        ];
    }

    /** Days past the due date. Invoices without a due date are never overdue. */
    private function daysOverdueExpression(string $asOf): string
    {
        $expression = DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(julianday('{$asOf}') - julianday(invoices.expiry_date) AS INTEGER)"
            : "DATEDIFF('{$asOf}', invoices.expiry_date)";

        return "CASE WHEN invoices.expiry_date IS NULL THEN NULL ELSE {$expression} END";
    }

    private function bucketCase(string $asOf): string
    {
        $days = $this->daysOverdueExpression($asOf);
        $case = "CASE WHEN invoices.expiry_date IS NULL OR {$days} <= 0 THEN 'current'";

        foreach (config('financials.ageing_buckets') as $bucket) {
            if ($bucket['from'] === null) {
                continue;
            }
            $case .= $bucket['to'] === null
                ? " ELSE '{$bucket['key']}'"
                : " WHEN {$days} <= {$bucket['to']} THEN '{$bucket['key']}'";
        }

        return $case.' END';
    }

    /** @return array<string, mixed> */
    private function presentInvoice(object $row, string $asOf): array
    {
        return [
            'id' => (int) $row->id,
            'document_number' => $row->document_number,
            'payer' => $row->organisation_name ?: $row->customer_name,
            'payer_type' => $row->organisation_id ? 'organisation' : 'customer',
            'issue_date' => $row->issue_date,
            'due_date' => $row->expiry_date,
            'days_overdue' => $row->days_overdue === null ? null : (int) $row->days_overdue,
            'ageing_bucket' => $row->ageing_bucket,
            'currency' => $row->currency,
            'invoice_total' => Money::format(Money::minor($row->total)),
            'allocated_amount' => Money::format(Money::minor($row->allocated_amount)),
            'credit_applied_amount' => Money::format(Money::minor($row->credit_applied_amount)),
            'outstanding_balance' => Money::format(Money::minor($row->outstanding)),
            'payment_state' => (float) $row->outstanding <= 0
                ? 'fully_paid'
                : (((float) $row->allocated_amount + (float) $row->credit_applied_amount) > 0 ? 'partially_paid' : 'unpaid'),
            'as_of' => $asOf,
        ];
    }

    /** @return array<string, string> */
    public function definitions(): array
    {
        return [
            'receivable' => 'An issued invoice only. Quotations, drafts, cancelled and voided documents are never receivables.',
            'outstanding_balance' => 'Invoice total minus active (non-reversed) payment allocations minus applied customer or organisation credit, never below zero.',
            'overdue' => 'Outstanding above zero and the invoice due date earlier than the reporting date ('.$this->timezoneLabel().'). An invoice with no due date is current.',
            'ageing' => 'Days past the due date: current, 1–30, 31–60, 61–90, over 90.',
            'cash_received' => 'Not shown here. A receipt is not a receivable and an invoice is not proof of payment.',
        ];
    }

    private function timezoneLabel(): string
    {
        return (string) config('app.timezone');
    }
}
