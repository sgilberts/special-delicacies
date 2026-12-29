<?php

namespace App\Services\Reporting;

use Illuminate\Support\Facades\DB;

/**
 * Phase 19 — REPORT F (quotations awaiting response), REPORT G (invoices and
 * outstanding balances), REPORT H (payments and allocations) and REPORT I
 * (refunds and adjustments).
 *
 * Financial states are kept apart exactly as the existing financial foundation
 * records them:
 *   - a quotation is not an invoice;
 *   - an invoice is not proof of payment;
 *   - a pending or failed transaction is not a receipt;
 *   - a reversed allocation is not an active allocation;
 *   - an unallocated receipt is not an invoice payment;
 *   - an approved refund is not a completed refund;
 *   - a credit note is not a cash refund.
 *
 * Outstanding balances use the same rule as PaymentAllocationService::balance():
 * invoice total minus allocations that have not been reversed, minus applied
 * customer/organisation credit.
 */
class FinancialReportService extends BaseReportService
{
    /** On-screen sort key => column or select alias. */
    public const QUOTATION_SORTS = [
        'document_number' => 'cd.document_number',
        'payer' => 'COALESCE(c.name, org.name)',
        'issue_date' => 'cd.issue_date',
        'status' => 'cd.status',
        'total' => 'cd.total',
    ];

    /** On-screen sort key => column or select alias. */
    public const RECEIVABLE_SORTS = [
        'document_number' => 'cd.document_number',
        'payer' => 'COALESCE(c.name, org.name)',
        'issue_date' => 'cd.issue_date',
        'due_date' => 'cd.expiry_date',
        'total' => 'cd.total',
        'outstanding_balance' => 'outstanding_balance',
        'payment_state' => 'payment_state',
    ];

    /** On-screen sort key => column or select alias. */
    public const PAYMENT_SORTS = [
        'transaction_reference' => 'pt.transaction_reference',
        'payer' => 'COALESCE(c.name, org.name)',
        'payment_method' => 'pt.payment_method',
        'amount' => 'pt.amount',
        'status' => 'pt.status',
        'active_allocated_amount' => 'active_allocated_amount',
        'unallocated_amount' => 'unallocated_amount',
    ];

    /** On-screen sort key => column or select alias. */
    public const REFUND_SORTS = [
        'refund_reference' => 'rr.refund_reference',
        'payer' => 'COALESCE(c.name, org.name)',
        'amount' => 'rr.amount',
        'status' => 'rr.status',
        'requested_at' => 'rr.requested_at',
        'confirmed_at' => 'rr.confirmed_at',
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function quotations(ReportPeriod $period, array $filters, int $page, int $perPage): array
    {
        $paginated = $this->paginated($this->sorted($this->quotationQuery($period, $filters), $filters, self::QUOTATION_SORTS, 'cd.id'), $page, $perPage);

        return [
            'period' => $period->meta(),
            'summary' => [
                'quotations' => (int) $this->quotationQuery($period, $filters)->count(),
                'value' => CurrencyTotals::fromRows(
                    $this->quotationQuery($period, $filters)
                        ->reorder()
                        ->select('cd.currency')
                        ->selectRaw('SUM(cd.total) as amount')
                        ->groupBy('cd.currency')
                        ->get()
                )->rows(),
            ],
            'rows' => array_map(fn (array $row): array => $this->presentQuotationRow($row), $paginated['rows']),
            'pagination' => $paginated['pagination'],
            'definitions' => [
                'awaiting_response' => 'Quotations that were issued and have not been accepted, declined, cancelled or expired. No response deadline exists, so nothing is classified as overdue.',
                'days_since_issued' => 'Calendar days since the quotation was issued, shown for information only.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function quotationStream(ReportPeriod $period, array $filters): \Generator
    {
        foreach ($this->quotationQuery($period, $filters)->orderBy('cd.issued_at')->cursor() as $row) {
            $row = $this->presentQuotationRow((array) $row);

            yield [
                (string) $row['document_number'],
                (string) $row['payer'],
                (string) ($row['issue_date'] ?? ''),
                (string) $row['status'],
                (string) $row['total'],
                (string) $row['currency'],
                (string) ($row['issued_at'] ?? ''),
                (string) ($row['days_since_issued'] ?? ''),
            ];
        }
    }

    /** @return list<string> */
    public function quotationHeadings(): array
    {
        return ['Quotation', 'Customer or organisation', 'Issue date', 'Status', 'Quoted value', 'Currency', 'Issued at', 'Days since issued'];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function receivables(ReportPeriod $period, array $filters, int $page, int $perPage): array
    {
        $paginated = $this->paginated($this->sorted($this->receivableQuery($period, $filters), $filters, self::RECEIVABLE_SORTS, 'cd.id'), $page, $perPage);

        return [
            'period' => $period->meta(),
            'summary' => $this->receivableSummary($period, $filters),
            'rows' => array_map(fn (array $row): array => $this->presentReceivableRow($row), $paginated['rows']),
            'pagination' => $paginated['pagination'],
            'definitions' => [
                'invoice_value' => 'Total of invoices issued in the period.',
                'allocated' => 'Active payment allocations against those invoices. Reversed allocations are excluded.',
                'credit_applied' => 'Customer or organisation credit applied to those invoices.',
                'outstanding' => 'Invoice total minus active allocations minus applied credit, never below zero.',
                'due_date' => 'The invoice expiry date stored by the commercial-document service. No ageing bucket is applied.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function receivableStream(ReportPeriod $period, array $filters): \Generator
    {
        foreach ($this->receivableQuery($period, $filters)->orderBy('cd.issue_date')->cursor() as $row) {
            $row = $this->presentReceivableRow((array) $row);

            yield [
                (string) $row['document_number'],
                (string) $row['payer'],
                (string) ($row['issue_date'] ?? ''),
                (string) ($row['due_date'] ?? ''),
                (string) $row['total'],
                (string) $row['allocated_amount'],
                (string) $row['credit_applied_amount'],
                (string) $row['outstanding_balance'],
                (string) $row['currency'],
                (string) $row['payment_state'],
            ];
        }
    }

    /** @return list<string> */
    public function receivableHeadings(): array
    {
        return ['Invoice', 'Customer or organisation', 'Issue date', 'Due date', 'Invoice value', 'Active allocations', 'Credit applied', 'Outstanding', 'Currency', 'Payment state'];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function payments(ReportPeriod $period, array $filters, int $page, int $perPage): array
    {
        $paginated = $this->paginated($this->sorted($this->paymentQuery($period, $filters), $filters, self::PAYMENT_SORTS, 'pt.id'), $page, $perPage);

        return [
            'period' => $period->meta(),
            'summary' => $this->paymentSummary($period),
            'rows' => array_map(fn (array $row): array => $this->presentPaymentRow($row), $paginated['rows']),
            'pagination' => $paginated['pagination'],
            'definitions' => [
                'verified_receipts' => 'Successful payment transactions reported in the period. Pending, failed and cancelled transactions are excluded.',
                'active_allocations' => 'Allocations that have not been reversed.',
                'reversed_allocations' => 'Allocations reversed with an audited reason. They are never counted as active.',
                'unallocated' => 'Verified receipt value not covered by an active allocation. Not an invoice payment.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function paymentStream(ReportPeriod $period, array $filters): \Generator
    {
        foreach ($this->paymentQuery($period, $filters)->orderBy('pt.reporting_date')->cursor() as $row) {
            $row = $this->presentPaymentRow((array) $row);

            yield [
                (string) $row['transaction_reference'],
                (string) ($row['payer'] ?? ''),
                (string) $row['payment_method'],
                (string) $row['provider'],
                (string) $row['amount'],
                (string) $row['currency'],
                (string) $row['status'],
                (string) $row['active_allocated_amount'],
                (string) $row['reversed_allocated_amount'],
                (string) $row['unallocated_amount'],
                (string) ($row['received_at'] ?? ''),
            ];
        }
    }

    /** @return list<string> */
    public function paymentHeadings(): array
    {
        return ['Transaction reference', 'Payer', 'Method', 'Provider', 'Amount', 'Currency', 'Status', 'Active allocated', 'Reversed allocated', 'Unallocated', 'Received at'];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function refunds(ReportPeriod $period, array $filters, int $page, int $perPage): array
    {
        $paginated = $this->paginated($this->sorted($this->refundQuery($period, $filters), $filters, self::REFUND_SORTS, 'rr.id'), $page, $perPage);

        return [
            'period' => $period->meta(),
            'summary' => $this->refundSummary($period),
            'rows' => array_map(fn (array $row): array => $this->presentRefundRow($row), $paginated['rows']),
            'pagination' => $paginated['pagination'],
            'definitions' => [
                'requested' => 'A refund request recorded against a verified receipt.',
                'approved' => 'Approved internally but not yet sent to the provider.',
                'submitted' => 'Sent to the provider; the outcome is not yet confirmed.',
                'confirmed' => 'The provider confirmed the refund completed.',
                'failed' => 'The provider refund failed.',
                'rejected' => 'The refund was rejected internally.',
                'credit_notes' => 'Credit notes issued in the period. A credit note is an adjustment, not a cash refund.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function refundStream(ReportPeriod $period, array $filters): \Generator
    {
        foreach ($this->refundQuery($period, $filters)->orderBy('rr.requested_at')->cursor() as $row) {
            $row = $this->presentRefundRow((array) $row);

            yield [
                (string) $row['refund_reference'],
                (string) ($row['payment_reference'] ?? ''),
                (string) ($row['payer'] ?? ''),
                (string) $row['amount'],
                (string) $row['currency'],
                (string) $row['status'],
                (string) ($row['requested_at'] ?? ''),
                (string) ($row['confirmed_at'] ?? ''),
                (string) ($row['requested_by_name'] ?? ''),
            ];
        }
    }

    /** @return list<string> */
    public function refundHeadings(): array
    {
        return ['Refund', 'Payment reference', 'Payer', 'Amount', 'Currency', 'Status', 'Requested at', 'Confirmed at', 'Requested by'];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function quotationQuery(ReportPeriod $period, array $filters): mixed
    {
        $query = DB::table('commercial_documents as cd')
            ->leftJoin('customers as c', 'c.id', '=', 'cd.customer_id')
            ->leftJoin('organisations as org', 'org.id', '=', 'cd.organisation_id')
            ->where('cd.document_type', 'quotation')
            ->whereNotNull('cd.issued_at')
            ->whereBetween('cd.issued_at', [$period->startDateTime(), $period->endDateTime()])
            ->select([
                'cd.id', 'cd.document_number', 'cd.status', 'cd.issue_date', 'cd.expiry_date', 'cd.currency',
                'cd.total', 'cd.issued_at', 'cd.accepted_at', 'cd.declined_at', 'cd.updated_at',
                'c.name as customer_name', 'org.name as organisation_name',
            ]);

        $status = $filters['status'] ?? 'issued';
        if (filled($status)) {
            $query->where('cd.status', $status);
        }
        if (filled($filters['customer_id'] ?? null)) {
            $query->where('cd.customer_id', $filters['customer_id']);
        }
        if (filled($filters['organisation_id'] ?? null)) {
            $query->where('cd.organisation_id', $filters['organisation_id']);
        }
        if ($search = $this->likeSearch($filters['search'] ?? null)) {
            $query->where(function ($inner) use ($search): void {
                $inner->where('cd.document_number', 'like', $search)
                    ->orWhere('c.name', 'like', $search)
                    ->orWhere('org.name', 'like', $search);
            });
        }

        return $query->orderByDesc('cd.issued_at')->orderByDesc('cd.id');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function receivableQuery(ReportPeriod $period, array $filters): mixed
    {
        $activeAllocations = DB::table('payment_allocations as pa')
            ->leftJoin('payment_allocation_reversals as pr', 'pr.payment_allocation_id', '=', 'pa.id')
            ->whereNull('pr.id')
            ->select('pa.commercial_document_id')
            ->selectRaw('SUM(pa.amount) as amount')
            ->groupBy('pa.commercial_document_id');

        $creditApplications = DB::table('customer_credit_ledger_entries')
            ->where('entry_type', 'application')
            ->select('commercial_document_id')
            ->selectRaw('SUM(amount) as amount')
            ->groupBy('commercial_document_id');

        $query = DB::table('commercial_documents as cd')
            ->leftJoin('customers as c', 'c.id', '=', 'cd.customer_id')
            ->leftJoin('organisations as org', 'org.id', '=', 'cd.organisation_id')
            ->leftJoinSub($activeAllocations, 'alloc', 'alloc.commercial_document_id', '=', 'cd.id')
            ->leftJoinSub($creditApplications, 'credit', 'credit.commercial_document_id', '=', 'cd.id')
            ->where('cd.document_type', 'invoice')
            ->where('cd.status', 'issued')
            ->whereNull('cd.voided_at')
            ->whereBetween('cd.issue_date', [$period->startDate(), $period->endDate()])
            ->select([
                'cd.id', 'cd.document_number', 'cd.status', 'cd.issue_date', 'cd.expiry_date', 'cd.currency',
                'cd.total', 'c.name as customer_name', 'org.name as organisation_name',
            ])
            ->selectRaw('COALESCE(alloc.amount, 0) as allocated_amount')
            ->selectRaw('COALESCE(credit.amount, 0) as credit_applied_amount')
            ->selectRaw('CASE WHEN cd.total - COALESCE(alloc.amount, 0) - COALESCE(credit.amount, 0) > 0 THEN cd.total - COALESCE(alloc.amount, 0) - COALESCE(credit.amount, 0) ELSE 0 END as outstanding_balance')
            ->selectRaw("CASE WHEN cd.total - COALESCE(alloc.amount, 0) - COALESCE(credit.amount, 0) <= 0 THEN 'fully_paid' WHEN COALESCE(alloc.amount, 0) + COALESCE(credit.amount, 0) = 0 THEN 'unpaid' ELSE 'partially_paid' END as payment_state");

        if (($filters['only_outstanding'] ?? 'true') !== 'false') {
            $query->whereRaw('cd.total - COALESCE(alloc.amount, 0) - COALESCE(credit.amount, 0) > 0');
        }
        if ($search = $this->likeSearch($filters['search'] ?? null)) {
            $query->where(function ($inner) use ($search): void {
                $inner->where('cd.document_number', 'like', $search)
                    ->orWhere('c.name', 'like', $search)
                    ->orWhere('org.name', 'like', $search);
            });
        }

        return $query->orderBy('cd.issue_date')->orderBy('cd.id');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function paymentQuery(ReportPeriod $period, array $filters): mixed
    {
        $activeAllocations = DB::table('payment_allocations as pa')
            ->join('payment_allocation_operations as po', 'po.id', '=', 'pa.payment_allocation_operation_id')
            ->leftJoin('payment_allocation_reversals as pr', 'pr.payment_allocation_id', '=', 'pa.id')
            ->whereNull('pr.id')
            ->select('po.payment_transaction_id')
            ->selectRaw('SUM(pa.amount) as amount')
            ->groupBy('po.payment_transaction_id');

        $reversedAllocations = DB::table('payment_allocations as pa')
            ->join('payment_allocation_operations as po', 'po.id', '=', 'pa.payment_allocation_operation_id')
            ->join('payment_allocation_reversals as pr', 'pr.payment_allocation_id', '=', 'pa.id')
            ->select('po.payment_transaction_id')
            ->selectRaw('SUM(pa.amount) as amount')
            ->groupBy('po.payment_transaction_id');

        $query = DB::table('payment_transactions as pt')
            ->leftJoin('customers as c', 'c.id', '=', 'pt.customer_id')
            ->leftJoin('organisations as org', 'org.id', '=', 'pt.organisation_id')
            ->leftJoinSub($activeAllocations, 'active', 'active.payment_transaction_id', '=', 'pt.id')
            ->leftJoinSub($reversedAllocations, 'reversed', 'reversed.payment_transaction_id', '=', 'pt.id')
            ->whereBetween('pt.reporting_date', [$period->startDate(), $period->endDate()])
            ->select([
                'pt.id', 'pt.transaction_reference', 'pt.provider', 'pt.payment_method', 'pt.amount', 'pt.currency',
                'pt.status', 'pt.payment_purpose', 'pt.received_at', 'pt.verified_at', 'pt.reporting_date',
                'c.name as customer_name', 'org.name as organisation_name',
            ])
            ->selectRaw('COALESCE(active.amount, 0) as active_allocated_amount')
            ->selectRaw('COALESCE(reversed.amount, 0) as reversed_allocated_amount')
            ->selectRaw("CASE WHEN pt.status = 'succeeded' AND pt.amount - COALESCE(active.amount, 0) > 0 THEN pt.amount - COALESCE(active.amount, 0) ELSE 0 END as unallocated_amount");

        if (filled($filters['status'] ?? null)) {
            $query->where('pt.status', $filters['status']);
        }
        if (filled($filters['payment_method'] ?? null)) {
            $query->where('pt.payment_method', $filters['payment_method']);
        }
        if ($search = $this->likeSearch($filters['search'] ?? null)) {
            $query->where(function ($inner) use ($search): void {
                $inner->where('pt.transaction_reference', 'like', $search)
                    ->orWhere('pt.provider_reference', 'like', $search)
                    ->orWhere('c.name', 'like', $search)
                    ->orWhere('org.name', 'like', $search);
            });
        }

        return $query->orderByDesc('pt.reporting_date')->orderByDesc('pt.id');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function refundQuery(ReportPeriod $period, array $filters): mixed
    {
        $query = DB::table('refund_requests as rr')
            ->leftJoin('payment_transactions as pt', 'pt.id', '=', 'rr.payment_transaction_id')
            ->leftJoin('customers as c', 'c.id', '=', 'rr.customer_id')
            ->leftJoin('organisations as org', 'org.id', '=', 'rr.organisation_id')
            ->whereBetween('rr.requested_at', [$period->startDateTime(), $period->endDateTime()])
            ->select([
                'rr.id', 'rr.refund_reference', 'rr.amount', 'rr.currency', 'rr.status', 'rr.reason',
                'rr.requested_at', 'rr.approved_at', 'rr.submitted_at', 'rr.confirmed_at', 'rr.failed_at',
                'rr.rejected_at', 'rr.requested_by_name_snapshot', 'rr.provider',
                'pt.transaction_reference as payment_reference', 'c.name as customer_name', 'org.name as organisation_name',
            ]);

        if (filled($filters['status'] ?? null)) {
            $query->where('rr.status', $filters['status']);
        }
        if ($search = $this->likeSearch($filters['search'] ?? null)) {
            $query->where(function ($inner) use ($search): void {
                $inner->where('rr.refund_reference', 'like', $search)
                    ->orWhere('pt.transaction_reference', 'like', $search);
            });
        }

        return $query->orderByDesc('rr.requested_at')->orderByDesc('rr.id');
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentQuotationRow(array $row): array
    {
        $issuedAt = $row['issued_at'] ? new \DateTimeImmutable((string) $row['issued_at']) : null;

        return [
            'id' => (int) $row['id'],
            'document_number' => $row['document_number'],
            'payer' => $row['customer_name'] ?? $row['organisation_name'] ?? '—',
            'issue_date' => $row['issue_date'],
            'status' => $row['status'],
            'total' => $this->money($row['total']),
            'currency' => $row['currency'],
            'issued_at' => $row['issued_at'],
            'last_updated_at' => $row['updated_at'],
            'days_since_issued' => $issuedAt === null ? null : (int) $issuedAt->diff(new \DateTimeImmutable('now'))->days,
            'link' => '/admin/commercial-documents',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentReceivableRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'document_number' => $row['document_number'],
            'payer' => $row['customer_name'] ?? $row['organisation_name'] ?? '—',
            'issue_date' => $row['issue_date'],
            'due_date' => $row['expiry_date'],
            'total' => $this->money($row['total']),
            'allocated_amount' => $this->money($row['allocated_amount']),
            'credit_applied_amount' => $this->money($row['credit_applied_amount']),
            'outstanding_balance' => $this->money($row['outstanding_balance']),
            'currency' => $row['currency'],
            'payment_state' => $row['payment_state'],
            'link' => '/admin/commercial-documents',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentPaymentRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'transaction_reference' => $row['transaction_reference'],
            'payer' => $row['customer_name'] ?? $row['organisation_name'] ?? null,
            'payment_method' => $row['payment_method'],
            'provider' => $row['provider'],
            'payment_purpose' => $row['payment_purpose'],
            'amount' => $this->money($row['amount']),
            'currency' => $row['currency'],
            'status' => $row['status'],
            'verified' => $row['verified_at'] !== null,
            'active_allocated_amount' => $this->money($row['active_allocated_amount']),
            'reversed_allocated_amount' => $this->money($row['reversed_allocated_amount']),
            'unallocated_amount' => $this->money($row['unallocated_amount']),
            'received_at' => $row['received_at'],
            'link' => '/admin/payment-allocations',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentRefundRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'refund_reference' => $row['refund_reference'],
            'payment_reference' => $row['payment_reference'],
            'payer' => $row['customer_name'] ?? $row['organisation_name'] ?? '—',
            'amount' => $this->money($row['amount']),
            'currency' => $row['currency'],
            'status' => $row['status'],
            'requested_at' => $row['requested_at'],
            'approved_at' => $row['approved_at'],
            'submitted_at' => $row['submitted_at'],
            'confirmed_at' => $row['confirmed_at'],
            'failed_at' => $row['failed_at'],
            'rejected_at' => $row['rejected_at'],
            'requested_by_name' => $row['requested_by_name_snapshot'],
            'provider' => $row['provider'],
            'link' => '/admin/refunds',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function receivableSummary(ReportPeriod $period, array $filters): array
    {
        $totals = $this->receivableQuery($period, $filters)
            ->reorder()
            ->select('cd.currency')
            ->selectRaw('SUM(cd.total) as invoice_value')
            ->selectRaw('SUM(COALESCE(alloc.amount, 0)) as allocated_amount')
            ->selectRaw('SUM(COALESCE(credit.amount, 0)) as credit_applied_amount')
            ->selectRaw('SUM(CASE WHEN cd.total - COALESCE(alloc.amount, 0) - COALESCE(credit.amount, 0) > 0 THEN cd.total - COALESCE(alloc.amount, 0) - COALESCE(credit.amount, 0) ELSE 0 END) as outstanding_balance')
            ->groupBy('cd.currency')
            ->get();

        return [
            'invoices' => (int) $this->receivableQuery($period, $filters)->count(),
            'invoice_value' => CurrencyTotals::fromRows($totals, 'invoice_value')->rows(),
            'allocated' => CurrencyTotals::fromRows($totals, 'allocated_amount')->rows(),
            'credit_applied' => CurrencyTotals::fromRows($totals, 'credit_applied_amount')->rows(),
            'outstanding' => CurrencyTotals::fromRows($totals, 'outstanding_balance')->rows(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentSummary(ReportPeriod $period): array
    {
        [$fromDate, $toDate] = [$period->startDate(), $period->endDate()];

        $activeAllocations = DB::table('payment_allocations as pa')
            ->join('payment_allocation_operations as po', 'po.id', '=', 'pa.payment_allocation_operation_id')
            ->leftJoin('payment_allocation_reversals as pr', 'pr.payment_allocation_id', '=', 'pa.id')
            ->whereNull('pr.id')
            ->select('po.payment_transaction_id')
            ->selectRaw('SUM(pa.amount) as amount')
            ->groupBy('po.payment_transaction_id');

        $reversedAllocations = DB::table('payment_allocations as pa')
            ->join('payment_allocation_operations as po', 'po.id', '=', 'pa.payment_allocation_operation_id')
            ->join('payment_allocation_reversals as pr', 'pr.payment_allocation_id', '=', 'pa.id')
            ->select('po.payment_transaction_id')
            ->selectRaw('SUM(pa.amount) as amount')
            ->groupBy('po.payment_transaction_id');

        $base = fn () => DB::table('payment_transactions as pt')
            ->leftJoinSub($activeAllocations, 'active', 'active.payment_transaction_id', '=', 'pt.id')
            ->leftJoinSub($reversedAllocations, 'reversed', 'reversed.payment_transaction_id', '=', 'pt.id')
            ->whereBetween('pt.reporting_date', [$fromDate, $toDate]);

        $byStatus = $base()->select('pt.status')->selectRaw('COUNT(*) as aggregate')->groupBy('pt.status')
            ->pluck('aggregate', 'pt.status')->map(fn ($count): int => (int) $count)->all();

        return [
            'transactions' => array_sum($byStatus),
            'by_status' => $byStatus,
            'verified_receipts' => CurrencyTotals::fromRows($base()->where('pt.status', 'succeeded')
                ->select('pt.currency')->selectRaw('SUM(pt.amount) as amount')->groupBy('pt.currency')->get())->rows(),
            'pending_value' => CurrencyTotals::fromRows($base()->where('pt.status', 'pending')
                ->select('pt.currency')->selectRaw('SUM(pt.amount) as amount')->groupBy('pt.currency')->get())->rows(),
            'failed_value' => CurrencyTotals::fromRows($base()->whereIn('pt.status', ['failed', 'cancelled'])
                ->select('pt.currency')->selectRaw('SUM(pt.amount) as amount')->groupBy('pt.currency')->get())->rows(),
            'active_allocated' => CurrencyTotals::fromRows($base()->where('pt.status', 'succeeded')
                ->select('pt.currency')->selectRaw('SUM(COALESCE(active.amount, 0)) as amount')->groupBy('pt.currency')->get())->rows(),
            'reversed_allocated' => CurrencyTotals::fromRows($base()
                ->select('pt.currency')->selectRaw('SUM(COALESCE(reversed.amount, 0)) as amount')->groupBy('pt.currency')->get())->rows(),
            'unallocated' => CurrencyTotals::fromRows($base()->where('pt.status', 'succeeded')
                ->select('pt.currency')
                ->selectRaw('SUM(CASE WHEN pt.amount - COALESCE(active.amount, 0) > 0 THEN pt.amount - COALESCE(active.amount, 0) ELSE 0 END) as amount')
                ->groupBy('pt.currency')->get())->rows(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function refundSummary(ReportPeriod $period): array
    {
        [$start, $end] = [$period->startDateTime(), $period->endDateTime()];

        $byStatus = DB::table('refund_requests')->whereBetween('requested_at', [$start, $end])
            ->select('status')->selectRaw('COUNT(*) as aggregate')->groupBy('status')
            ->pluck('aggregate', 'status')->map(fn ($count): int => (int) $count)->all();

        $creditNotes = DB::table('commercial_documents')
            ->where('document_type', 'credit_note')
            ->whereBetween('issued_at', [$start, $end])
            ->select('currency')->selectRaw('SUM(total) as amount')->groupBy('currency')->get();

        return [
            'refunds' => array_sum($byStatus),
            'by_status' => $byStatus,
            'requested' => (int) ($byStatus['requested'] ?? 0),
            'awaiting_approval' => (int) ($byStatus['requested'] ?? 0),
            'approved' => (int) ($byStatus['approved'] ?? 0),
            'submitted' => (int) ($byStatus['submitting'] ?? 0) + (int) ($byStatus['submitted'] ?? 0),
            'confirmed' => (int) ($byStatus['confirmed'] ?? 0),
            'failed' => (int) ($byStatus['failed'] ?? 0),
            'rejected' => (int) ($byStatus['rejected'] ?? 0),
            'amounts_by_status' => CurrencyTotals::fromRows(DB::table('refund_requests')
                ->whereBetween('requested_at', [$start, $end])
                ->select('currency')->selectRaw('SUM(amount) as amount')->groupBy('currency')->get())->rows(),
            'credit_notes' => [
                'issued' => (int) DB::table('commercial_documents')
                    ->where('document_type', 'credit_note')
                    ->whereBetween('issued_at', [$start, $end])->count(),
                'value' => CurrencyTotals::fromRows($creditNotes)->rows(),
            ],
        ];
    }
}
