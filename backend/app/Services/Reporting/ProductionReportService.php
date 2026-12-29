<?php

namespace App\Services\Reporting;

use Illuminate\Support\Facades\DB;

/**
 * Phase 19 — REPORT D (production) and REPORT J (delivery performance).
 *
 * Planned quantity comes from the production job items the kitchen was given.
 * Nothing here assumes a kitchen capacity, a preparation deadline or a delivery
 * target: only the timestamps that the Phase 17 records actually store.
 */
class ProductionReportService extends BaseReportService
{
    /** On-screen sort key => column or select alias. */
    public const PRODUCTION_SORTS = [
        'reference' => 'pj.reference',
        'status' => 'pj.status',
        'fulfilment_date' => 'pj.fulfilment_date',
        'planned_quantity' => 'planned_quantity',
        'dispatch_status' => 'pj.dispatch_status',
        'requires_review' => 'pj.requires_review',
    ];

    /** On-screen sort key => column or select alias. */
    public const DELIVERY_SORTS = [
        'reference' => 'pj.reference',
        'dispatch_status' => 'pj.dispatch_status',
        'fulfilment_date' => 'pj.fulfilment_date',
        'location_label' => 'pj.location_label',
        'delivery_completed_at' => 'pj.delivery_completed_at',
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function production(ReportPeriod $period, array $filters, int $page, int $perPage): array
    {
        $paginated = $this->paginated($this->sorted($this->productionQuery($period, $filters), $filters, self::PRODUCTION_SORTS, 'pj.id'), $page, $perPage);

        return [
            'period' => $period->meta(),
            'summary' => $this->productionSummary($period),
            'rows' => array_map(fn (array $row): array => $this->presentProductionRow($row), $paginated['rows']),
            'pagination' => $paginated['pagination'],
            'definitions' => [
                'planned_quantity' => 'Meal units recorded on production jobs with a fulfilment date in the period.',
                'completed_quantity' => 'Meal units on production jobs whose status is completed.',
                'quality_exceptions' => 'Production jobs flagged for review by the kitchen.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function productionStream(ReportPeriod $period, array $filters): \Generator
    {
        foreach ($this->productionQuery($period, $filters)->orderBy('pj.fulfilment_date')->cursor() as $row) {
            $row = $this->presentProductionRow((array) $row);

            yield [
                (string) $row['reference'],
                (string) $row['source_label'],
                (string) $row['status'],
                (string) $row['fulfilment_method'],
                (string) ($row['fulfilment_date'] ?? ''),
                (string) $row['planned_quantity'],
                (string) $row['dispatch_status'],
                (string) ($row['requires_review'] ? 'yes' : 'no'),
            ];
        }
    }

    /** @return list<string> */
    public function productionHeadings(): array
    {
        return ['Reference', 'Source', 'Status', 'Fulfilment', 'Fulfilment date', 'Planned quantity', 'Dispatch status', 'Flagged for review'];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function delivery(ReportPeriod $period, array $filters, int $page, int $perPage): array
    {
        $paginated = $this->paginated($this->sorted($this->deliveryQuery($period, $filters), $filters, self::DELIVERY_SORTS, 'pj.id'), $page, $perPage);

        return [
            'period' => $period->meta(),
            'summary' => $this->deliverySummary($period),
            'rows' => array_map(fn (array $row): array => $this->presentDeliveryRow($row), $paginated['rows']),
            'pagination' => $paginated['pagination'],
            'definitions' => [
                'scheduled' => 'Delivery production jobs with a fulfilment date in the period.',
                'completed' => 'Deliveries whose dispatch status is delivered.',
                'failed' => 'Deliveries whose dispatch status is failed.',
                'timing' => 'Only deliveries with both a committed ready time and an actual delivery completion time are measured. No on-time target is applied.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function deliveryStream(ReportPeriod $period, array $filters): \Generator
    {
        foreach ($this->deliveryQuery($period, $filters)->orderBy('pj.fulfilment_date')->cursor() as $row) {
            $row = $this->presentDeliveryRow((array) $row);

            yield [
                (string) $row['reference'],
                (string) $row['source_label'],
                (string) $row['dispatch_status'],
                (string) ($row['fulfilment_date'] ?? ''),
                (string) $row['location_label'],
                (string) ($row['delivery_completed_at'] ?? ''),
                (string) ($row['delivery_failure_reason'] ?? ''),
            ];
        }
    }

    /** @return list<string> */
    public function deliveryHeadings(): array
    {
        return ['Reference', 'Source', 'Dispatch status', 'Fulfilment date', 'Location', 'Delivered at', 'Failure reason'];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function productionQuery(ReportPeriod $period, array $filters): mixed
    {
        $query = DB::table('production_jobs as pj')
            ->whereBetween('pj.fulfilment_date', [$period->startDate(), $period->endDate()])
            ->select([
                'pj.id', 'pj.reference', 'pj.source_type', 'pj.source_reference', 'pj.status', 'pj.fulfilment_method',
                'pj.fulfilment_date', 'pj.kitchen_station', 'pj.dispatch_status', 'pj.requires_review',
                'pj.required_ready_at', 'pj.completed_at', 'pj.cancelled_at',
            ])
            ->selectSub(fn ($sub) => $sub->from('production_job_items as i')
                ->whereColumn('i.production_job_id', 'pj.id')
                ->selectRaw('COALESCE(SUM(i.quantity), 0)'), 'planned_quantity');

        if (filled($filters['status'] ?? null)) {
            $query->where('pj.status', $filters['status']);
        }
        if (filled($filters['source_type'] ?? null)) {
            $query->where('pj.source_type', $filters['source_type']);
        }
        if ($search = $this->likeSearch($filters['search'] ?? null)) {
            $query->where(function ($inner) use ($search): void {
                $inner->where('pj.reference', 'like', $search)->orWhere('pj.source_reference', 'like', $search);
            });
        }

        return $query->orderBy('pj.fulfilment_date')->orderBy('pj.id');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function deliveryQuery(ReportPeriod $period, array $filters): mixed
    {
        $query = DB::table('production_jobs as pj')
            ->where('pj.fulfilment_method', 'delivery')
            ->whereBetween('pj.fulfilment_date', [$period->startDate(), $period->endDate()])
            ->select([
                'pj.id', 'pj.reference', 'pj.source_type', 'pj.source_reference', 'pj.dispatch_status',
                'pj.fulfilment_date', 'pj.location_label', 'pj.required_ready_at',
                'pj.dispatched_at', 'pj.delivery_completed_at', 'pj.delivery_failed_at', 'pj.delivery_failure_reason',
            ]);

        if (filled($filters['dispatch_status'] ?? null)) {
            $query->where('pj.dispatch_status', $filters['dispatch_status']);
        }
        if ($search = $this->likeSearch($filters['search'] ?? null)) {
            $query->where(function ($inner) use ($search): void {
                $inner->where('pj.reference', 'like', $search)->orWhere('pj.source_reference', 'like', $search);
            });
        }

        return $query->orderBy('pj.fulfilment_date')->orderBy('pj.id');
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentProductionRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'reference' => $row['reference'],
            'source_type' => $row['source_type'],
            'source_label' => \App\Models\ProductionJob::SOURCE_LABELS[$row['source_type']] ?? $row['source_type'],
            'source_reference' => $row['source_reference'],
            'status' => $row['status'],
            'fulfilment_method' => $row['fulfilment_method'],
            'fulfilment_date' => $row['fulfilment_date'],
            'kitchen_station' => $row['kitchen_station'],
            'dispatch_status' => $row['dispatch_status'],
            'requires_review' => (bool) $row['requires_review'],
            'planned_quantity' => (int) $row['planned_quantity'],
            'link' => '/admin/production',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentDeliveryRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'reference' => $row['reference'],
            'source_type' => $row['source_type'],
            'source_label' => \App\Models\ProductionJob::SOURCE_LABELS[$row['source_type']] ?? $row['source_type'],
            'source_reference' => $row['source_reference'],
            'dispatch_status' => $row['dispatch_status'],
            'fulfilment_date' => $row['fulfilment_date'],
            'location_label' => $row['location_label'],
            'dispatched_at' => $row['dispatched_at'],
            'delivery_completed_at' => $row['delivery_completed_at'],
            'delivery_failed_at' => $row['delivery_failed_at'],
            'delivery_failure_reason' => $row['delivery_failure_reason'],
            'link' => '/admin/production/dispatch',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function productionSummary(ReportPeriod $period): array
    {
        [$fromDate, $toDate] = [$period->startDate(), $period->endDate()];

        $byStatus = DB::table('production_jobs')->whereBetween('fulfilment_date', [$fromDate, $toDate])
            ->select('status')->selectRaw('COUNT(*) as aggregate')->groupBy('status')
            ->pluck('aggregate', 'status')->map(fn ($count): int => (int) $count)->all();

        $bySource = DB::table('production_jobs')->whereBetween('fulfilment_date', [$fromDate, $toDate])
            ->select('source_type')->selectRaw('COUNT(*) as aggregate')->groupBy('source_type')
            ->pluck('aggregate', 'source_type')->map(fn ($count): int => (int) $count)->all();

        $planned = (int) DB::table('production_job_items as i')
            ->join('production_jobs as pj', 'pj.id', '=', 'i.production_job_id')
            ->whereBetween('pj.fulfilment_date', [$fromDate, $toDate])
            ->sum('i.quantity');

        $completedQuantity = (int) DB::table('production_job_items as i')
            ->join('production_jobs as pj', 'pj.id', '=', 'i.production_job_id')
            ->whereBetween('pj.fulfilment_date', [$fromDate, $toDate])
            ->where('pj.status', 'completed')
            ->sum('i.quantity');

        return [
            'jobs' => array_sum($byStatus),
            'by_status' => $byStatus,
            'by_source' => $bySource,
            'planned_quantity' => $planned,
            'completed_quantity' => $completedQuantity,
            'incomplete_jobs' => array_sum(array_filter(
                $byStatus,
                fn (int $count, string $status): bool => ! in_array($status, ['completed', 'cancelled'], true),
                ARRAY_FILTER_USE_BOTH,
            )),
            'quality_exceptions' => DB::table('production_jobs')
                ->whereBetween('fulfilment_date', [$fromDate, $toDate])
                ->where('requires_review', true)->count(),
            'packaged_jobs' => DB::table('production_jobs')
                ->whereBetween('fulfilment_date', [$fromDate, $toDate])
                ->whereNotNull('packaged_at')->count(),
            'scheduled_dispatches' => DB::table('production_jobs')
                ->where('fulfilment_method', 'delivery')
                ->whereBetween('fulfilment_date', [$fromDate, $toDate])->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deliverySummary(ReportPeriod $period): array
    {
        [$fromDate, $toDate] = [$period->startDate(), $period->endDate()];

        $byStatus = DB::table('production_jobs')
            ->where('fulfilment_method', 'delivery')
            ->whereBetween('fulfilment_date', [$fromDate, $toDate])
            ->select('dispatch_status')->selectRaw('COUNT(*) as aggregate')->groupBy('dispatch_status')
            ->pluck('aggregate', 'dispatch_status')->map(fn ($count): int => (int) $count)->all();

        $measurable = DB::table('production_jobs')
            ->where('fulfilment_method', 'delivery')
            ->whereBetween('fulfilment_date', [$fromDate, $toDate])
            ->whereNotNull('required_ready_at')
            ->whereNotNull('delivery_completed_at')
            ->count();

        $onOrBefore = DB::table('production_jobs')
            ->where('fulfilment_method', 'delivery')
            ->whereBetween('fulfilment_date', [$fromDate, $toDate])
            ->whereNotNull('required_ready_at')
            ->whereNotNull('delivery_completed_at')
            ->whereColumn('delivery_completed_at', '<=', 'required_ready_at')
            ->count();

        return [
            'scheduled' => array_sum($byStatus),
            'by_dispatch_status' => $byStatus,
            'completed' => (int) ($byStatus['delivered'] ?? 0),
            'failed' => (int) ($byStatus['failed'] ?? 0),
            'pending' => array_sum(array_filter(
                $byStatus,
                fn (int $count, ?string $status): bool => ! in_array($status, ['delivered', 'failed'], true),
                ARRAY_FILTER_USE_BOTH,
            )),
            'timing' => [
                'measurable' => $measurable,
                'completed_on_or_before_required' => $onOrBefore,
                'completed_after_required' => $measurable - $onOrBefore,
                'note' => 'Measured only where both the committed ready time and the delivery completion time exist. No on-time target is assumed.',
            ],
        ];
    }
}
