<?php

namespace App\Services\Intelligence;

use App\Models\DeliveryException;
use App\Models\ProductionJob;
use App\Models\ProductionJobItem;
use App\Services\Intelligence\Support\IntelligenceSupport;
use App\Services\Inventory\Decimal;
use App\Services\Reporting\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Phase 27 — operational performance summaries used by the management
 * assistant and the delivery/event views. Reads Phase 17/23/24 records only.
 */
class OperationalPerformanceService
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function deliveryPerformance(array $input): array
    {
        $period = ReportPeriod::fromRequest($input);
        $timezone = (string) config('app.timezone', 'Africa/Accra');

        $delivered = ProductionJob::query()
            ->whereBetween('delivery_completed_at', [$period->startDateTime(), $period->endDateTime()])
            ->where('dispatch_status', ProductionJob::DISPATCH_DELIVERED)
            ->count();

        $failed = ProductionJob::query()
            ->whereBetween('delivery_failed_at', [$period->startDateTime(), $period->endDateTime()])
            ->count();

        $attempts = $delivered + $failed;

        $averageMinutes = ProductionJob::query()
            ->where('dispatch_status', ProductionJob::DISPATCH_DELIVERED)
            ->whereNotNull('dispatched_at')
            ->whereNotNull('delivery_completed_at')
            ->whereBetween('delivery_completed_at', [$period->startDateTime(), $period->endDateTime()])
            ->get(['dispatched_at', 'delivery_completed_at'])
            ->avg(fn (ProductionJob $job): float => (float) $job->dispatched_at->diffInMinutes($job->delivery_completed_at));

        $exceptions = DeliveryException::query()
            ->whereBetween('reported_at', [$period->startDateTime(), $period->endDateTime()])
            ->select('category', DB::raw('COUNT(*) as total'))
            ->groupBy('category')
            ->get()
            ->map(fn ($row): array => ['category' => (string) $row->category, 'count' => (int) $row->total])
            ->all();

        return [
            'status' => $attempts === 0 ? 'insufficient_data' : 'ok',
            'period' => $period->meta(),
            'figures' => [
                'delivered' => $delivered,
                'failed' => $failed,
                'failure_rate_percentage' => $attempts > 0 ? number_format(($failed / $attempts) * 100, 2, '.', '') : null,
                'average_delivery_minutes' => $averageMinutes === null ? null : number_format((float) $averageMinutes, 0, '.', ''),
                'exceptions' => $exceptions,
            ],
            'sources' => [
                ['type' => 'production_jobs', 'description' => 'Phase 24 dispatch and delivery timestamps'],
                ['type' => 'delivery_exceptions', 'description' => 'Recorded delivery exceptions'],
            ],
            'basis' => [
                'Delivered = dispatch status delivered with a completion timestamp in the period.',
                'Failure rate = failed attempts ÷ (delivered + failed attempts).',
            ],
            'limitations' => $attempts === 0 ? ['No delivery attempts are recorded for this period.'] : [],
            'warnings' => IntelligenceSupport::warnings($attempts === 0 ? ['no_delivery_history'] : []),
            'generated_at' => CarbonImmutable::now($timezone)->toDateTimeString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function programmeMeals(array $input, string $sourceType): array
    {
        $period = ReportPeriod::fromRequest($input);

        $rows = ProductionJobItem::query()
            ->join('production_jobs', 'production_jobs.id', '=', 'production_job_items.production_job_id')
            ->where('production_jobs.source_type', $sourceType)
            ->whereNotNull('production_jobs.completed_at')
            ->whereBetween('production_jobs.completed_at', [$period->startDateTime(), $period->endDateTime()])
            ->selectRaw('COUNT(DISTINCT production_jobs.id) as jobs')
            ->selectRaw('SUM(production_job_items.quantity) as meals')
            ->first();

        $meals = (int) ($rows->meals ?? 0);

        return [
            'status' => $meals === 0 ? 'insufficient_data' : 'ok',
            'period' => $period->meta(),
            'figures' => [
                'programme' => $sourceType,
                'completed_jobs' => (int) ($rows->jobs ?? 0),
                'meals' => $meals,
            ],
            'sources' => [
                ['type' => 'production_jobs', 'description' => 'Completed production work for this programme'],
            ],
            'basis' => ['Only completed production work is counted.'],
            'limitations' => $meals === 0 ? ['No completed meals are recorded for this programme in the period.'] : [],
            'warnings' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function supplierLeadTimes(): array
    {
        return [
            'status' => 'insufficient_data',
            'period' => null,
            'figures' => [],
            'sources' => [['type' => 'suppliers', 'description' => 'Phase 21 supplier register']],
            'basis' => [],
            'limitations' => [
                'Supplier lead times are not recorded in the accepted procurement data, so no lead-time ranking can be produced.',
                'Adding lead times would be an additive Phase 21 change and needs an owner decision.',
            ],
            'warnings' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function stationDelays(array $input): array
    {
        $period = ReportPeriod::fromRequest($input);

        $rows = ProductionJob::query()
            ->whereNotNull('completed_at')
            ->whereNotNull('required_ready_at')
            ->whereColumn('ready_at', '>', 'required_ready_at')
            ->whereBetween('fulfilment_date', [$period->startDateTime(), $period->endDateTime()])
            ->selectRaw('kitchen_station as station, COUNT(*) as delayed')
            ->groupBy('kitchen_station')
            ->orderByDesc('delayed')
            ->get();

        $total = (int) $rows->sum('delayed');

        return [
            'status' => $total === 0 ? 'insufficient_data' : 'ok',
            'period' => $period->meta(),
            'figures' => [
                'delayed_jobs' => $total,
                'stations' => $rows->map(fn ($row): array => [
                    'station' => $row->station === null ? 'Unassigned station' : (string) $row->station,
                    'delayed_jobs' => (int) $row->delayed,
                ])->all(),
            ],
            'sources' => [['type' => 'production_jobs', 'description' => 'Required-ready and ready timestamps']],
            'basis' => ['A job is delayed when it became ready after its required ready time.'],
            'limitations' => $total === 0 ? ['No delayed production is recorded for this period.'] : [],
            'warnings' => [],
        ];
    }
}
