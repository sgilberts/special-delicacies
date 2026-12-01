<?php

namespace App\Services\Reporting;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Phase 19 — operational exceptions.
 *
 * Each group is derived from an existing authoritative record and links back to
 * its own admin workspace. No severity, deadline or target is invented here:
 * the group exists because the source record is in a state that needs action.
 */
class ExceptionReportService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function groups(ReportPeriod $period): array
    {
        $today = now((string) config('app.timezone', 'Africa/Accra'))->toDateString();
        [$start, $end] = [$period->startDateTime(), $period->endDateTime()];

        return [
            [
                'key' => 'catering_awaiting_review',
                'label' => 'Catering requests awaiting review',
                'definition' => 'Catering requests created in the period that are still received, under review, awaiting clarification or being quoted.',
                'count' => DB::table('catering_requests')
                    ->whereBetween('created_at', [$start, $end])
                    ->whereIn('status', ['received', 'under_review', 'awaiting_clarification', 'quotation_preparation'])
                    ->count(),
                'link' => '/admin/catering',
                'requires' => ['reports.exceptions.view', 'reports.catering.view'],
                'financial' => false,
            ],
            [
                'key' => 'quotations_awaiting_response',
                'label' => 'Quotations awaiting customer response',
                'definition' => 'Quotations currently issued and not yet accepted, declined, cancelled or expired. No response deadline is applied.',
                'count' => DB::table('commercial_documents')
                    ->where('document_type', 'quotation')
                    ->where('status', 'issued')
                    ->count(),
                'link' => '/admin/commercial-documents',
                'requires' => ['reports.exceptions.view', 'reports.quotations.view'],
                'financial' => false,
            ],
            [
                'key' => 'invoices_with_outstanding_balance',
                'label' => 'Invoices with an outstanding balance',
                'definition' => 'Issued invoices whose total is not fully covered by active allocations and applied credit.',
                'count' => $this->outstandingInvoiceCount(),
                'link' => '/admin/commercial-documents',
                'requires' => ['reports.exceptions.view', 'reports.receivables.view'],
                'financial' => true,
            ],
            [
                'key' => 'production_incomplete',
                'label' => 'Production not completed for its service date',
                'definition' => 'Production jobs with a fulfilment date up to today that are neither completed nor cancelled.',
                'count' => DB::table('production_jobs')
                    ->whereDate('fulfilment_date', '<=', $today)
                    ->whereNotIn('status', ['completed', 'cancelled'])
                    ->count(),
                'link' => '/admin/production',
                'requires' => ['reports.exceptions.view', 'reports.production.view'],
                'financial' => false,
            ],
            [
                'key' => 'quality_control_exceptions',
                'label' => 'Production flagged for review',
                'definition' => 'Production jobs recorded with a review requirement and not yet completed or cancelled.',
                'count' => DB::table('production_jobs')
                    ->where('requires_review', true)
                    ->whereNotIn('status', ['completed', 'cancelled'])
                    ->count(),
                'link' => '/admin/production',
                'requires' => ['reports.exceptions.view', 'reports.production.view'],
                'financial' => false,
            ],
            [
                'key' => 'deliveries_pending',
                'label' => 'Deliveries still pending',
                'definition' => 'Delivery jobs awaiting dispatch, assigned, collected or in transit.',
                'count' => DB::table('production_jobs')
                    ->where('fulfilment_method', 'delivery')
                    ->whereIn('dispatch_status', ['awaiting_dispatch', 'assigned', 'collected_by_driver', 'in_transit'])
                    ->whereNotIn('status', ['cancelled'])
                    ->count(),
                'link' => '/admin/production/dispatch',
                'requires' => ['reports.exceptions.view', 'reports.delivery.view'],
                'financial' => false,
            ],
            [
                'key' => 'deliveries_failed',
                'label' => 'Failed deliveries',
                'definition' => 'Delivery jobs whose dispatch was recorded as failed.',
                'count' => DB::table('production_jobs')
                    ->where('fulfilment_method', 'delivery')
                    ->where('dispatch_status', 'failed')
                    ->count(),
                'link' => '/admin/production/dispatch',
                'requires' => ['reports.exceptions.view', 'reports.delivery.view'],
                'financial' => false,
            ],
            [
                'key' => 'reservations_awaiting_action',
                'label' => 'Reservations awaiting action',
                'definition' => 'Reservations still pending or awaiting their deposit.',
                'count' => DB::table('reservations')
                    ->whereIn('status', ['pending', 'awaiting_payment'])
                    ->count(),
                'link' => '/admin/reservations',
                'requires' => ['reports.exceptions.view', 'reports.reservations.view'],
                'financial' => false,
            ],
            [
                'key' => 'payment_verification_failures',
                'label' => 'Failed payment transactions',
                'definition' => 'Payment transactions reported in the period whose status is failed.',
                'count' => DB::table('payment_transactions')
                    ->whereBetween('reporting_date', [$period->startDate(), $period->endDate()])
                    ->where('status', 'failed')
                    ->count(),
                'link' => '/admin/financials',
                'requires' => ['reports.exceptions.view', 'reports.payments.view'],
                'financial' => true,
            ],
            [
                'key' => 'refunds_awaiting_processing',
                'label' => 'Refunds awaiting processing',
                'definition' => 'Refund requests requested, approved, submitting or submitted that are not yet confirmed, failed or rejected.',
                'count' => DB::table('refund_requests')
                    ->whereIn('status', ['requested', 'approved', 'submitting', 'submitted'])
                    ->count(),
                'link' => '/admin/refunds',
                'requires' => ['reports.exceptions.view', 'reports.refunds.view'],
                'financial' => true,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function build(ReportPeriod $period, User $user): array
    {
        $groups = array_values(array_filter(
            $this->groups($period),
            fn (array $group): bool => $user->hasAnyPermission($group['requires']),
        ));

        return [
            'period' => $period->meta(),
            'summary' => [
                'open_exceptions' => array_sum(array_map(fn (array $group): int => (int) $group['count'], $groups)),
                'groups_with_exceptions' => count(array_filter($groups, fn (array $group): bool => (int) $group['count'] > 0)),
                'groups_visible' => count($groups),
            ],
            'groups' => $groups,
        ];
    }

    /** Open exception count the given user is allowed to see. */
    public function openCount(ReportPeriod $period, User $user): int
    {
        $count = 0;

        foreach ($this->groups($period) as $group) {
            if ($user->hasAnyPermission($group['requires'])) {
                $count += (int) $group['count'];
            }
        }

        return $count;
    }

    private function outstandingInvoiceCount(): int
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

        return DB::table('commercial_documents as cd')
            ->leftJoinSub($activeAllocations, 'alloc', 'alloc.commercial_document_id', '=', 'cd.id')
            ->leftJoinSub($creditApplications, 'credit', 'credit.commercial_document_id', '=', 'cd.id')
            ->where('cd.document_type', 'invoice')
            ->where('cd.status', 'issued')
            ->whereNull('cd.voided_at')
            ->whereRaw('cd.total - COALESCE(alloc.amount, 0) - COALESCE(credit.amount, 0) > 0')
            ->count();
    }
}
