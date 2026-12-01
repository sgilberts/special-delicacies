<?php

namespace App\Services\Reporting;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Phase 19 — management overview.
 *
 * Every figure is an aggregate over an existing authoritative table. This
 * service deliberately keeps quoted value, invoice value and verified receipts
 * as separate measures: the application has no approved revenue-recognition
 * policy, so nothing here is labelled revenue and no amount is added to an
 * amount in another currency.
 */
class OverviewReportService
{
    /**
     * Metric catalogue: label, plain-language definition and value format.
     *
     * @var array<string, array{label: string, definition: string, format: string}>
     */
    public const METRICS = [
        'catering_requests' => ['label' => 'Catering requests received', 'definition' => 'Catering requests created in the period.', 'format' => 'count'],
        'catering_awaiting_restaurant_action' => ['label' => 'Catering awaiting restaurant action', 'definition' => 'Requests created in the period still received, under review, awaiting clarification or in quotation preparation.', 'format' => 'count'],
        'catering_awaiting_customer_response' => ['label' => 'Catering awaiting customer response', 'definition' => 'Requests created in the period whose quotation has been issued to the customer.', 'format' => 'count'],
        'quotations_issued' => ['label' => 'Quotations issued', 'definition' => 'Quotations issued in the period.', 'format' => 'count'],
        'quotations_accepted' => ['label' => 'Quotations accepted', 'definition' => 'Quotations accepted by the customer in the period.', 'format' => 'count'],
        'quotations_declined' => ['label' => 'Quotations declined', 'definition' => 'Quotations declined by the customer in the period.', 'format' => 'count'],
        'quotations_awaiting_response' => ['label' => 'Quotations awaiting response', 'definition' => 'Quotations currently issued and not yet answered. No response deadline is applied.', 'format' => 'count'],
        'corporate_programmes_active' => ['label' => 'Active corporate programmes', 'definition' => 'Corporate meal orders currently approved.', 'format' => 'count'],
        'corporate_programmes_awaiting_approval' => ['label' => 'Corporate programmes awaiting approval', 'definition' => 'Corporate meal orders currently pending approval.', 'format' => 'count'],
        'school_programmes_active' => ['label' => 'Active school programmes', 'definition' => 'School meal orders currently approved.', 'format' => 'count'],
        'school_programmes_awaiting_approval' => ['label' => 'School programmes awaiting approval', 'definition' => 'School meal orders currently pending approval.', 'format' => 'count'],
        'scheduled_meal_quantity' => ['label' => 'Scheduled meal quantity', 'definition' => 'Meals on approved corporate and school service days falling in the period.', 'format' => 'count'],
        'production_jobs' => ['label' => 'Scheduled production jobs', 'definition' => 'Production jobs with a fulfilment date in the period.', 'format' => 'count'],
        'production_completed' => ['label' => 'Production completed', 'definition' => 'Production jobs in the period whose status is completed.', 'format' => 'count'],
        'production_incomplete' => ['label' => 'Production incomplete', 'definition' => 'Production jobs in the period that are neither completed nor cancelled.', 'format' => 'count'],
        'deliveries_scheduled' => ['label' => 'Scheduled deliveries', 'definition' => 'Delivery production jobs with a fulfilment date in the period.', 'format' => 'count'],
        'deliveries_completed' => ['label' => 'Deliveries completed', 'definition' => 'Delivery jobs in the period whose dispatch status is delivered.', 'format' => 'count'],
        'deliveries_failed' => ['label' => 'Deliveries failed', 'definition' => 'Delivery jobs in the period whose dispatch status is failed.', 'format' => 'count'],
        'reservations' => ['label' => 'Reservations', 'definition' => 'Reservations starting in the period, in every status.', 'format' => 'count'],
        'reservation_guests' => ['label' => 'Reservation guests', 'definition' => 'Total party size of reservations starting in the period, excluding cancelled, declined and expired bookings.', 'format' => 'count'],
        'new_customers' => ['label' => 'New customer accounts', 'definition' => 'Customer accounts created in the period.', 'format' => 'count'],
        'open_exceptions' => ['label' => 'Open operational exceptions', 'definition' => 'Open exception items the current user is permitted to see.', 'format' => 'count'],
        'quoted_value' => ['label' => 'Quoted commercial value', 'definition' => 'Total of quotations issued in the period. Not an invoice and not a receipt.', 'format' => 'money'],
        'accepted_value' => ['label' => 'Accepted quotation value', 'definition' => 'Total of quotations accepted by the customer in the period. Not an invoice and not a receipt.', 'format' => 'money'],
        'invoice_value_issued' => ['label' => 'Issued invoice value', 'definition' => 'Total of invoices issued in the period. An invoice is not proof of payment.', 'format' => 'money'],
        'outstanding_receivables' => ['label' => 'Outstanding receivables', 'definition' => 'Current outstanding balance across issued, unvoided invoices after active allocations and applied credit. A snapshot, not period-bound.', 'format' => 'money'],
        'verified_receipts' => ['label' => 'Verified payment receipts', 'definition' => 'Successful payment transactions reported in the period.', 'format' => 'money'],
        'active_allocations' => ['label' => 'Active payment allocations', 'definition' => 'Allocations made in the period that have not been reversed.', 'format' => 'money'],
        'unallocated_receipts' => ['label' => 'Unallocated receipts', 'definition' => 'Successful receipts in the period not covered by an active allocation. Not an invoice payment.', 'format' => 'money'],
        'refunds_awaiting_action' => ['label' => 'Refunds awaiting action', 'definition' => 'Refunds requested, approved, submitting or submitted but not yet confirmed, failed or rejected.', 'format' => 'count'],
        'refunds_completed' => ['label' => 'Refunds confirmed', 'definition' => 'Refunds confirmed as completed in the period.', 'format' => 'count'],
        'refund_amounts_awaiting' => ['label' => 'Refund amount awaiting action', 'definition' => 'Value of refunds requested in the period that are not yet terminal.', 'format' => 'money'],
        'refund_amounts_completed' => ['label' => 'Refund amount confirmed', 'definition' => 'Value of refunds confirmed as completed in the period.', 'format' => 'money'],
        'credit_note_adjustments' => ['label' => 'Credit-note adjustments', 'definition' => 'Credit notes issued in the period. A credit note is an adjustment, not a cash refund.', 'format' => 'money'],
    ];

    public function __construct(private readonly ExceptionReportService $exceptions)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(ReportPeriod $period, User $user): array
    {
        // Commercial values follow the quotation grant; money already received
        // follows the financial grants. An operational reader sees neither.
        $includeCommercial = $user->hasAnyPermission([
            'reports.quotations.view', 'reports.receivables.view', 'reports.payments.view',
            'reports.refunds.view', 'financials.reports.view',
        ]);
        $includeFinancial = $user->hasAnyPermission([
            'reports.receivables.view', 'reports.payments.view', 'reports.refunds.view', 'financials.reports.view',
        ]);

        $current = $this->metrics($period, $user, $includeCommercial, $includeFinancial);
        $previous = $this->metrics($period->previous(), $user, $includeCommercial, $includeFinancial);

        return [
            'period' => $period->meta(),
            'commercial_visible' => $includeCommercial,
            'financial_visible' => $includeFinancial,
            'metrics' => $this->present($current, $previous),
            'notes' => [
                'Quoted value, accepted value, invoice value and verified receipts are separate measures and are never added together.',
                'Amounts are grouped by currency. No currency conversion is applied.',
                'Outstanding receivables and programme counts are current-state snapshots; every other figure uses the selected period.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function metrics(ReportPeriod $period, User $user, bool $includeCommercial, bool $includeFinancial): array
    {
        [$start, $end] = [$period->startDateTime(), $period->endDateTime()];
        [$fromDate, $toDate] = [$period->startDate(), $period->endDate()];

        $cateringByStatus = DB::table('catering_requests')
            ->whereBetween('created_at', [$start, $end])
            ->select('status')
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $metrics = [
            'catering_requests' => (int) $cateringByStatus->sum(),
            'catering_awaiting_restaurant_action' => (int) collect(['received', 'under_review', 'awaiting_clarification', 'quotation_preparation'])
                ->sum(fn (string $status): int => (int) ($cateringByStatus[$status] ?? 0)),
            'catering_awaiting_customer_response' => (int) ($cateringByStatus['quotation_issued'] ?? 0),
            'quotations_issued' => $this->quotationCount('issued_at', $start, $end),
            'quotations_accepted' => $this->quotationCount('accepted_at', $start, $end),
            'quotations_declined' => $this->quotationCount('declined_at', $start, $end),
            'quotations_awaiting_response' => DB::table('commercial_documents')
                ->where('document_type', 'quotation')->where('status', 'issued')->count(),
            'corporate_programmes_active' => DB::table('corporate_meal_orders')->where('status', 'approved')->count(),
            'corporate_programmes_awaiting_approval' => DB::table('corporate_meal_orders')->where('status', 'pending_approval')->count(),
            'school_programmes_active' => DB::table('school_meal_orders')->where('status', 'approved')->count(),
            'school_programmes_awaiting_approval' => DB::table('school_meal_orders')->where('status', 'pending_approval')->count(),
            'scheduled_meal_quantity' => $this->scheduledMealQuantity($fromDate, $toDate),
            'production_jobs' => $this->productionCount($fromDate, $toDate),
            'production_completed' => $this->productionCount($fromDate, $toDate, ['completed']),
            'production_incomplete' => $this->productionCount($fromDate, $toDate, null, ['completed', 'cancelled']),
            'deliveries_scheduled' => $this->deliveryCount($fromDate, $toDate),
            'deliveries_completed' => $this->deliveryCount($fromDate, $toDate, 'delivered'),
            'deliveries_failed' => $this->deliveryCount($fromDate, $toDate, 'failed'),
            'reservations' => DB::table('reservations')->whereBetween('starts_at', [$start, $end])->count(),
            'reservation_guests' => (int) DB::table('reservations')
                ->whereBetween('starts_at', [$start, $end])
                ->whereNotIn('status', ['cancelled', 'declined', 'expired'])
                ->sum('party_size'),
            'open_exceptions' => $this->exceptions->openCount($period, $user),
        ];

        if ($includeCommercial) {
            $metrics += [
                'quoted_value' => $this->documentValue('quotation', 'issued_at', $start, $end),
                'accepted_value' => $this->documentValue('quotation', 'accepted_at', $start, $end),
            ];
        }

        if ($includeFinancial) {
            $metrics += [
                'invoice_value_issued' => $this->documentValue('invoice', 'issued_at', $start, $end),
                'outstanding_receivables' => $this->outstandingReceivables(),
                'verified_receipts' => $this->verifiedReceipts($period),
                'active_allocations' => $this->activeAllocations($period),
                'unallocated_receipts' => $this->unallocatedReceipts($period),
                'refunds_awaiting_action' => DB::table('refund_requests')
                    ->whereBetween('requested_at', [$start, $end])
                    ->whereIn('status', ['requested', 'approved', 'submitting', 'submitted'])->count(),
                'refunds_completed' => DB::table('refund_requests')
                    ->whereBetween('confirmed_at', [$start, $end])->where('status', 'confirmed')->count(),
                'refund_amounts_awaiting' => $this->refundAmounts($start, $end, ['requested', 'approved', 'submitting', 'submitted'], 'requested_at'),
                'refund_amounts_completed' => $this->refundAmounts($start, $end, ['confirmed'], 'confirmed_at'),
                'credit_note_adjustments' => $this->documentValue('credit_note', 'issued_at', $start, $end),
            ];
        }

        return $metrics;
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $previous
     * @return list<array<string, mixed>>
     */
    private function present(array $current, array $previous): array
    {
        $metrics = [];

        foreach ($current as $key => $value) {
            if (! isset(self::METRICS[$key])) {
                continue;
            }

            $definition = self::METRICS[$key];
            $previousValue = $previous[$key] ?? null;

            if ($definition['format'] === 'money') {
                $metrics[] = [
                    'key' => $key,
                    'label' => $definition['label'],
                    'definition' => $definition['definition'],
                    'format' => 'money',
                    'value' => $value instanceof CurrencyTotals ? $value->rows() : [],
                    'previous' => $previousValue instanceof CurrencyTotals ? $previousValue->rows() : [],
                ];
                continue;
            }

            $currentCount = (int) $value;
            $previousCount = (int) ($previousValue ?? 0);

            $metrics[] = [
                'key' => $key,
                'label' => $definition['label'],
                'definition' => $definition['definition'],
                'format' => 'count',
                'value' => $currentCount,
                'previous' => $previousCount,
                'change' => $this->change($currentCount, $previousCount),
            ];
        }

        return $metrics;
    }

    /**
     * @return array{percent: float|null, absolute: int, direction: string}
     */
    private function change(int $current, int $previous): array
    {
        $absolute = $current - $previous;

        if ($previous === 0) {
            return ['percent' => null, 'absolute' => $absolute, 'direction' => $current > 0 ? 'new' : 'flat'];
        }

        $percent = round((($current - $previous) / $previous) * 100, 1);

        return ['percent' => $percent, 'absolute' => $absolute, 'direction' => $percent > 0 ? 'up' : ($percent < 0 ? 'down' : 'flat')];
    }

    private function quotationCount(string $column, string $start, string $end): int
    {
        return DB::table('commercial_documents')
            ->where('document_type', 'quotation')
            ->whereBetween($column, [$start, $end])
            ->count();
    }

    private function documentValue(string $type, string $column, string $start, string $end): CurrencyTotals
    {
        return CurrencyTotals::fromRows(DB::table('commercial_documents')
            ->where('document_type', $type)
            ->whereBetween($column, [$start, $end])
            ->select('currency')
            ->selectRaw('SUM(total) as amount')
            ->groupBy('currency')
            ->get());
    }

    private function scheduledMealQuantity(string $fromDate, string $toDate): int
    {
        $corporate = DB::table('corporate_meal_order_items as i')
            ->join('corporate_meal_order_days as d', 'd.id', '=', 'i.corporate_meal_order_day_id')
            ->join('corporate_meal_orders as o', 'o.id', '=', 'd.corporate_meal_order_id')
            ->where('o.status', 'approved')
            ->whereBetween('d.service_date', [$fromDate, $toDate])
            ->sum('i.quantity');

        $school = DB::table('school_meal_order_items as i')
            ->join('school_meal_order_days as d', 'd.id', '=', 'i.school_meal_order_day_id')
            ->join('school_meal_orders as o', 'o.id', '=', 'd.school_meal_order_id')
            ->where('o.status', 'approved')
            ->whereBetween('d.service_date', [$fromDate, $toDate])
            ->sum('i.quantity');

        return (int) $corporate + (int) $school;
    }

    /**
     * @param  list<string>|null  $statuses
     * @param  list<string>|null  $exclude
     */
    private function productionCount(string $fromDate, string $toDate, ?array $statuses = null, ?array $exclude = null): int
    {
        $query = DB::table('production_jobs')->whereBetween('fulfilment_date', [$fromDate, $toDate]);

        if ($statuses !== null) {
            $query->whereIn('status', $statuses);
        }
        if ($exclude !== null) {
            $query->whereNotIn('status', $exclude);
        }

        return $query->count();
    }

    private function deliveryCount(string $fromDate, string $toDate, ?string $dispatchStatus = null): int
    {
        $query = DB::table('production_jobs')
            ->where('fulfilment_method', 'delivery')
            ->whereBetween('fulfilment_date', [$fromDate, $toDate]);

        if ($dispatchStatus !== null) {
            $query->where('dispatch_status', $dispatchStatus);
        }

        return $query->count();
    }

    private function outstandingReceivables(): CurrencyTotals
    {
        $activeAllocations = DB::table('payment_allocations as pa')
            ->join('payment_allocation_operations as po', 'po.id', '=', 'pa.payment_allocation_operation_id')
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

        return CurrencyTotals::fromRows(DB::table('commercial_documents as cd')
            ->leftJoinSub($activeAllocations, 'alloc', 'alloc.commercial_document_id', '=', 'cd.id')
            ->leftJoinSub($creditApplications, 'credit', 'credit.commercial_document_id', '=', 'cd.id')
            ->where('cd.document_type', 'invoice')
            ->where('cd.status', 'issued')
            ->whereNull('cd.voided_at')
            ->select('cd.currency')
            ->selectRaw('SUM(CASE WHEN cd.total - COALESCE(alloc.amount, 0) - COALESCE(credit.amount, 0) > 0 THEN cd.total - COALESCE(alloc.amount, 0) - COALESCE(credit.amount, 0) ELSE 0 END) as amount')
            ->groupBy('cd.currency')
            ->get());
    }

    private function verifiedReceipts(ReportPeriod $period): CurrencyTotals
    {
        return CurrencyTotals::fromRows(DB::table('payment_transactions')
            ->where('status', 'succeeded')
            ->whereBetween('reporting_date', [$period->startDate(), $period->endDate()])
            ->select('currency')
            ->selectRaw('SUM(amount) as amount')
            ->groupBy('currency')
            ->get());
    }

    private function activeAllocations(ReportPeriod $period): CurrencyTotals
    {
        return CurrencyTotals::fromRows(DB::table('payment_allocations as pa')
            ->leftJoin('payment_allocation_reversals as pr', 'pr.payment_allocation_id', '=', 'pa.id')
            ->whereNull('pr.id')
            ->whereBetween('pa.allocated_at', [$period->startDateTime(), $period->endDateTime()])
            ->select('pa.currency')
            ->selectRaw('SUM(pa.amount) as amount')
            ->groupBy('pa.currency')
            ->get());
    }

    private function unallocatedReceipts(ReportPeriod $period): CurrencyTotals
    {
        $activeAllocations = DB::table('payment_allocations as pa')
            ->join('payment_allocation_operations as po', 'po.id', '=', 'pa.payment_allocation_operation_id')
            ->leftJoin('payment_allocation_reversals as pr', 'pr.payment_allocation_id', '=', 'pa.id')
            ->whereNull('pr.id')
            ->select('po.payment_transaction_id')
            ->selectRaw('SUM(pa.amount) as amount')
            ->groupBy('po.payment_transaction_id');

        return CurrencyTotals::fromRows(DB::table('payment_transactions as pt')
            ->leftJoinSub($activeAllocations, 'alloc', 'alloc.payment_transaction_id', '=', 'pt.id')
            ->where('pt.status', 'succeeded')
            ->whereBetween('pt.reporting_date', [$period->startDate(), $period->endDate()])
            ->select('pt.currency')
            ->selectRaw('SUM(CASE WHEN pt.amount - COALESCE(alloc.amount, 0) > 0 THEN pt.amount - COALESCE(alloc.amount, 0) ELSE 0 END) as amount')
            ->groupBy('pt.currency')
            ->get());
    }

    /**
     * @param  list<string>  $statuses
     */
    private function refundAmounts(string $start, string $end, array $statuses, string $dateColumn): CurrencyTotals
    {
        return CurrencyTotals::fromRows(DB::table('refund_requests')
            ->whereBetween($dateColumn, [$start, $end])
            ->whereIn('status', $statuses)
            ->select('currency')
            ->selectRaw('SUM(amount) as amount')
            ->groupBy('currency')
            ->get());
    }
}
