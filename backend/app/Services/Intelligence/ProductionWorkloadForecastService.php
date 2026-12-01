<?php

namespace App\Services\Intelligence;

use App\Models\IntelligenceForecastRun;
use App\Models\ProductionJob;
use App\Models\ProductionJobItem;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Intelligence\Forecast\TimeSeriesForecaster;
use App\Services\Intelligence\Support\IntelligenceSupport;
use App\Services\Inventory\Decimal;
use App\Services\Inventory\ReferenceGenerator;
use App\Services\Procurement\DemandPlanningService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Phase 27 — production workload forecasting.
 *
 * Uses completed production work only. Preparation durations come from recorded
 * start and completion timestamps; where none exist, workload minutes are not
 * invented. No kitchen capacity configuration exists in the accepted platform,
 * so capacity shortage is reported as not configured rather than guessed.
 *
 * This service is read-only: it never accepts an order, changes a schedule,
 * changes a priority or bypasses a quality or dietary control.
 */
class ProductionWorkloadForecastService
{
    public function __construct(
        private readonly TimeSeriesForecaster $forecaster,
        private readonly AuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function generate(User $actor, array $input): array
    {
        $result = $this->build($input);

        $run = IntelligenceForecastRun::create([
            'reference' => ReferenceGenerator::make('INT'),
            'domain' => IntelligenceForecastRun::DOMAIN_PRODUCTION,
            'method' => $result['forecast']['method'],
            'horizon_days' => $result['window']['horizon_days'],
            'generated_by' => $actor->id,
            'parameters' => ['history_days' => $result['history']['days']],
            'summary' => [
                'forecast_meals' => $result['forecast']['total'],
                'peak_date' => $result['peaks']['date'] ?? null,
                'peak_meals' => $result['peaks']['meals'] ?? null,
                'stations' => count($result['stations']),
            ],
            'warnings' => $result['warnings'],
            'accuracy' => $result['forecast']['backtest'],
            'data_freshness' => $result['data_freshness'],
        ]);

        $this->audit->log(
            $actor,
            'intelligence.production_forecast_generated',
            "Generated production workload forecast {$run->reference}",
            $run,
            null,
            ['reference' => $run->reference, 'horizon_days' => $run->horizon_days],
        );

        $result['run'] = [
            'id' => $run->id,
            'reference' => $run->reference,
            'created_at' => $run->created_at?->toDateTimeString(),
        ];

        return $result;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function build(array $input): array
    {
        $timezone = (string) config('app.timezone', 'Africa/Accra');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $horizon = max(1, min(
            (int) config('intelligence.forecast.max_horizon_days', 56),
            (int) ($input['horizon_days'] ?? config('intelligence.forecast.default_horizon_days', 14)),
        ));
        $historyDays = (int) config('intelligence.forecast.history_days', 90);

        $historyFrom = $today->subDays($historyDays);
        $historyTo = $today->subDay();
        $windowFrom = $today;
        $windowTo = $today->addDays($horizon - 1);

        $warnings = [];

        $historyRows = ProductionJobItem::query()
            ->join('production_jobs', 'production_jobs.id', '=', 'production_job_items.production_job_id')
            ->whereNotNull('production_jobs.completed_at')
            ->whereBetween('production_jobs.fulfilment_date', [$historyFrom->startOfDay()->toDateTimeString(), $historyTo->endOfDay()->toDateTimeString()])
            ->selectRaw('production_jobs.fulfilment_date as date, SUM(production_job_items.quantity) as value')
            ->groupBy('production_jobs.fulfilment_date')
            ->orderBy('production_jobs.fulfilment_date')
            ->get();

        if ($historyRows->isEmpty()) {
            $warnings[] = 'no_production_history';
        }

        $series = $this->forecaster->buildDailySeries($historyFrom, $historyTo, $historyRows);
        $forecast = $this->forecaster->forecast($series, $today, $horizon);

        if ($forecast['status'] !== 'ok') {
            $warnings[] = 'insufficient_historical_data';
        }

        $confirmed = $this->confirmedWorkload($windowFrom, $windowTo, $warnings);
        $durations = $this->durationProfile($historyFrom, $historyTo, $warnings);

        $stations = [];
        foreach ($durations['stations'] as $label => $station) {
            $forecastMeals = (float) $forecast['total'] * $station['share'];
            $minutes = $station['minutes_per_meal'] === null
                ? null
                : $forecastMeals * $station['minutes_per_meal'];

            $stations[] = [
                'station' => $label,
                'historical_meals' => Decimal::quantity($station['meals']),
                'historical_minutes' => Decimal::quantity($station['minutes']),
                'minutes_per_meal' => $station['minutes_per_meal'] === null
                    ? null
                    : number_format($station['minutes_per_meal'], 2, '.', ''),
                'forecast_meals' => number_format($forecastMeals, 2, '.', ''),
                'forecast_minutes' => $minutes === null ? null : number_format($minutes, 0, '.', ''),
                'forecast_hours' => $minutes === null ? null : number_format($minutes / 60, 2, '.', ''),
            ];
        }

        usort($stations, fn (array $a, array $b): int => (float) $b['forecast_meals'] <=> (float) $a['forecast_meals']);

        $peak = null;
        foreach ($forecast['points'] as $point) {
            if ($peak === null || $point['value'] > $peak['meals']) {
                $peak = ['date' => $point['date'], 'meals' => $point['value']];
            }
        }

        $capacity = $this->capacityPosition($warnings);

        return [
            'generated_at' => CarbonImmutable::now($timezone)->toDateTimeString(),
            'window' => [
                'from' => $windowFrom->toDateString(),
                'to' => $windowTo->toDateString(),
                'horizon_days' => $horizon,
                'timezone' => $timezone,
            ],
            'history' => $forecast['history'],
            'forecast' => [
                'status' => $forecast['status'],
                'method' => $forecast['method'],
                'method_label' => $forecast['method_label'],
                'total' => $forecast['total'],
                'daily_average' => $forecast['daily_average'],
                'points' => $forecast['points'],
                'backtest' => $forecast['backtest'],
                'reliability' => $forecast['reliability'],
            ],
            'confirmed' => $confirmed,
            'peaks' => $peak,
            'stations' => $stations,
            'durations' => [
                'jobs_with_duration' => $durations['jobs_with_duration'],
                'average_minutes_per_job' => $durations['average_minutes_per_job'],
                'average_meals_per_job' => $durations['average_meals_per_job'],
                'late_job_rate' => $durations['late_job_rate'],
                'expected_late_jobs' => $durations['expected_late_jobs'] === null
                    ? null
                    : number_format($durations['expected_late_jobs'], 2, '.', ''),
            ],
            'special_meals' => $durations['special_meals'],
            'capacity' => $capacity,
            'warnings' => IntelligenceSupport::warnings($warnings),
            'data_freshness' => IntelligenceSupport::freshness([
                'production' => [
                    'label' => 'Completed production work',
                    'latest' => ProductionJob::query()->whereNotNull('completed_at')->max('completed_at'),
                ],
                'durations' => [
                    'label' => 'Preparation timestamps',
                    'latest' => ProductionJob::query()->whereNotNull('preparation_completed_at')->max('preparation_completed_at'),
                ],
            ]),
            'definitions' => [
                ['key' => 'confirmed_workload', 'definition' => 'Meal quantity on approved production work with a fulfilment date inside the window.'],
                ['key' => 'forecast_workload', 'definition' => 'Statistical expectation of daily meal quantity from completed production history.'],
                ['key' => 'minutes_per_meal', 'definition' => 'Recorded preparation minutes divided by recorded meals for that station.'],
                ['key' => 'capacity', 'definition' => 'No kitchen capacity configuration exists in the accepted platform, so capacity shortage is not calculated.'],
            ],
        ];
    }

    /**
     * @param  array<int, string>  $warnings
     * @return array<string, mixed>
     */
    private function confirmedWorkload(CarbonImmutable $from, CarbonImmutable $to, array &$warnings): array
    {
        $jobs = ProductionJob::query()
            ->whereIn('status', DemandPlanningService::APPROVED_PRODUCTION_STATUSES)
            ->whereBetween('fulfilment_date', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()]);

        $jobCount = (clone $jobs)->count();
        $meals = (int) ProductionJobItem::query()
            ->whereIn('production_job_id', (clone $jobs)->select('id'))
            ->sum('quantity');

        if ($jobCount === 0) {
            $warnings[] = 'no_confirmed_future_demand';
        }

        $daily = ProductionJobItem::query()
            ->join('production_jobs', 'production_jobs.id', '=', 'production_job_items.production_job_id')
            ->whereIn('production_jobs.status', DemandPlanningService::APPROVED_PRODUCTION_STATUSES)
            ->whereBetween('production_jobs.fulfilment_date', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->selectRaw('production_jobs.fulfilment_date as date, SUM(production_job_items.quantity) as value')
            ->groupBy('production_jobs.fulfilment_date')
            ->orderBy('production_jobs.fulfilment_date')
            ->get()
            ->map(fn ($row): array => ['date' => (string) $row->date, 'value' => (float) $row->value])
            ->all();

        return [
            'jobs' => $jobCount,
            'meals' => $meals,
            'daily' => $daily,
            'source' => 'approved_production_work',
        ];
    }

    /**
     * @param  array<int, string>  $warnings
     * @return array<string, mixed>
     */
    private function durationProfile(CarbonImmutable $from, CarbonImmutable $to, array &$warnings): array
    {
        $jobs = ProductionJob::query()
            ->whereNotNull('completed_at')
            ->whereNotNull('preparation_started_at')
            ->whereNotNull('preparation_completed_at')
            ->whereBetween('fulfilment_date', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->with(['items:id,production_job_id,quantity,dietary_profile,student_label'])
            ->get();

        $stations = [];
        $totalMinutes = 0.0;
        $totalMeals = 0.0;
        $lateJobs = 0;
        $measuredJobs = 0;
        $specialMeals = 0;
        $allMeals = 0;

        foreach ($jobs as $job) {
            $minutes = $job->preparation_started_at->diffInMinutes($job->preparation_completed_at);
            $meals = (float) $job->items->sum('quantity');

            $label = $job->kitchen_station ?: 'Unassigned station';
            $stations[$label] ??= ['meals' => 0.0, 'minutes' => 0.0];

            $stations[$label]['meals'] += $meals;
            $stations[$label]['minutes'] += $minutes;
            $totalMinutes += $minutes;
            $totalMeals += $meals;
            $measuredJobs++;

            if ($job->required_ready_at !== null) {
                $ready = $job->ready_at ?? $job->completed_at;
                if ($ready !== null && $ready->greaterThan($job->required_ready_at)) {
                    $lateJobs++;
                }
            }

            foreach ($job->items as $item) {
                $allMeals += (int) $item->quantity;
                if ($item->dietary_profile !== null || $item->student_label !== null) {
                    $specialMeals += (int) $item->quantity;
                }
            }
        }

        $averageMealsPerJob = $measuredJobs > 0 ? $totalMeals / $measuredJobs : null;
        $lateRate = $measuredJobs > 0 ? $lateJobs / $measuredJobs : null;

        $completedJobs = ProductionJob::query()
            ->whereNotNull('completed_at')
            ->whereBetween('fulfilment_date', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->count();

        $expectedLateJobs = $lateRate !== null ? $lateRate * $completedJobs : null;

        if ($measuredJobs === 0) {
            $warnings[] = 'no_duration_history';
        }

        $stationRows = [];
        foreach ($stations as $label => $station) {
            $stationRows[$label] = [
                'meals' => $station['meals'],
                'minutes' => $station['minutes'],
                'share' => $totalMeals > 0 ? $station['meals'] / $totalMeals : 0.0,
                'minutes_per_meal' => $station['meals'] > 0 ? $station['minutes'] / $station['meals'] : null,
            ];
        }

        return [
            'stations' => $stationRows,
            'jobs_with_duration' => $measuredJobs,
            'average_minutes_per_job' => $measuredJobs > 0 ? number_format($totalMinutes / $measuredJobs, 2, '.', '') : null,
            'average_meals_per_job' => $averageMealsPerJob === null ? null : number_format($averageMealsPerJob, 2, '.', ''),
            'late_job_rate' => $lateRate === null ? null : number_format($lateRate * 100, 2, '.', ''),
            'expected_late_jobs' => $expectedLateJobs,
            'special_meals' => [
                'historical_special_meals' => $specialMeals,
                'historical_meals' => $allMeals,
                'share_percentage' => $allMeals > 0 ? number_format(($specialMeals / $allMeals) * 100, 2, '.', '') : null,
                'note' => 'Special-meal quantities are counted separately and never merged into ordinary quantities.',
            ],
        ];
    }

    /**
     * @param  array<int, string>  $warnings
     * @return array<string, mixed>
     */
    private function capacityPosition(array &$warnings): array
    {
        $warnings[] = 'capacity_not_configured';

        return [
            'status' => 'not_configured',
            'capacity_minutes_per_day' => null,
            'message' => 'No kitchen capacity or operating-hours configuration is recorded, so a capacity shortage is not calculated. The workload figures remain advisory.',
        ];
    }
}
