<?php

namespace App\Services\Intelligence\Forecast;

use Carbon\CarbonImmutable;

/**
 * Phase 27 — explainable statistical forecasting.
 *
 * Only reproducible arithmetic is used: historical mean, moving averages,
 * weighted moving averages, simple exponential smoothing, a day-of-week
 * seasonal average and a least-squares linear trend. No model invents a source
 * value and no forecast is produced when there is not enough history.
 *
 * Every method is evaluated against a naive "last observed value" baseline on
 * held-out periods. A method is never described as better than the baseline
 * unless the backtest says so.
 */
final class TimeSeriesForecaster
{
    public const METHOD_MEAN = 'mean';
    public const METHOD_MOVING_AVERAGE = 'moving_average';
    public const METHOD_WEIGHTED_MOVING_AVERAGE = 'weighted_moving_average';
    public const METHOD_EXPONENTIAL_SMOOTHING = 'exponential_smoothing';
    public const METHOD_SEASONAL_NAIVE = 'seasonal_naive';
    public const METHOD_LINEAR_TREND = 'linear_trend';

    public const METHODS = [
        self::METHOD_MEAN,
        self::METHOD_MOVING_AVERAGE,
        self::METHOD_WEIGHTED_MOVING_AVERAGE,
        self::METHOD_EXPONENTIAL_SMOOTHING,
        self::METHOD_SEASONAL_NAIVE,
        self::METHOD_LINEAR_TREND,
    ];

    public const METHOD_LABELS = [
        self::METHOD_MEAN => 'Historical mean',
        self::METHOD_MOVING_AVERAGE => 'Moving average (7 days)',
        self::METHOD_WEIGHTED_MOVING_AVERAGE => 'Weighted moving average (14 days)',
        self::METHOD_EXPONENTIAL_SMOOTHING => 'Exponential smoothing (alpha 0.30)',
        self::METHOD_SEASONAL_NAIVE => 'Day-of-week seasonal average',
        self::METHOD_LINEAR_TREND => 'Least-squares linear trend',
    ];

    private const ALPHA = 0.30;

    /**
     * Build a continuous daily series, filling days with no record with zero.
     *
     * @param  iterable<array{date:string,value:numeric-string|int|float}>  $rows
     * @return array{from:string,to:string,days:int,points:list<array{date:string,value:float}>,values:list<float>}
     */
    public function buildDailySeries(CarbonImmutable $from, CarbonImmutable $to, iterable $rows): array
    {
        $byDate = [];

        foreach ($rows as $row) {
            $date = substr((string) ($row['date'] ?? ''), 0, 10);
            if ($date === '') {
                continue;
            }
            $byDate[$date] = ($byDate[$date] ?? 0.0) + (float) $row['value'];
        }

        $points = [];
        $values = [];
        $cursor = $from->startOfDay();
        $end = $to->startOfDay();

        while ($cursor->lessThanOrEqualTo($end)) {
            $key = $cursor->toDateString();
            $value = round($byDate[$key] ?? 0.0, 4);
            $points[] = ['date' => $key, 'value' => $value];
            $values[] = $value;
            $cursor = $cursor->addDay();
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => count($values),
            'points' => $points,
            'values' => $values,
        ];
    }

    /**
     * Produce a forecast from a daily series.
     *
     * @param  array{from:string,to:string,days:int,points:list<array{date:string,value:float}>,values:list<float>}  $series
     * @return array<string, mixed>
     */
    public function forecast(array $series, CarbonImmutable $firstForecastDate, int $horizon, ?string $method = null): array
    {
        $values = $series['values'];
        $observations = count($values);
        $minPoints = (int) config('intelligence.forecast.min_points', 14);
        $method = $method !== null && in_array($method, self::METHODS, true) ? $method : $this->selectMethod($values);

        $history = [
            'from' => $series['from'],
            'to' => $series['to'],
            'days' => $series['days'],
            'observations' => $observations,
            'non_zero_days' => count(array_filter($values, fn (float $value): bool => $value > 0)),
        ];

        if ($observations < $minPoints) {
            return [
                'status' => 'insufficient_data',
                'method' => $method,
                'method_label' => self::METHOD_LABELS[$method],
                'horizon_days' => $horizon,
                'history' => $history,
                'points' => [],
                'total' => '0.00',
                'daily_average' => '0.00',
                'backtest' => null,
                'reliability' => [
                    'category' => 'insufficient',
                    'label' => 'Insufficient data',
                    'reason' => "Only {$observations} daily observations are available; {$minPoints} are required before a statistical forecast is produced.",
                ],
                'warnings' => ['insufficient_historical_data'],
            ];
        }

        $projected = $this->projectValues($values, $horizon, $method);
        $points = [];
        $cursor = $firstForecastDate->startOfDay();

        foreach ($projected as $value) {
            $points[] = ['date' => $cursor->toDateString(), 'value' => round($value, 2)];
            $cursor = $cursor->addDay();
        }

        $total = array_sum($projected);
        $backtest = $this->backtest($values, $method);

        return [
            'status' => 'ok',
            'method' => $method,
            'method_label' => self::METHOD_LABELS[$method],
            'horizon_days' => $horizon,
            'history' => $history,
            'points' => $points,
            'total' => number_format($total, 2, '.', ''),
            'daily_average' => number_format($total / max(1, $horizon), 2, '.', ''),
            'backtest' => $backtest,
            'reliability' => $this->reliability($values, $backtest),
            'warnings' => [],
        ];
    }

    /**
     * Choose a method from the shape of the data rather than from preference.
     *
     * With at least four weeks of data and a visible weekday pattern, the
     * seasonal average is used. Otherwise a weighted moving average, which
     * reacts to recent demand without discarding the older baseline.
     *
     * @param  list<float>  $values
     */
    public function selectMethod(array $values): string
    {
        if (count($values) >= (int) config('intelligence.forecast.reliability.moderate_min_points', 28)
            && $this->hasWeekdayPattern($values)) {
            return self::METHOD_SEASONAL_NAIVE;
        }

        return self::METHOD_WEIGHTED_MOVING_AVERAGE;
    }

    /**
     * Project the next `$steps` values with the chosen method.
     *
     * @param  list<float>  $values
     * @return list<float>
     */
    public function projectValues(array $values, int $steps, string $method): array
    {
        $values = array_values(array_map(fn ($value): float => (float) $value, $values));
        $count = count($values);

        if ($count === 0 || $steps <= 0) {
            return [];
        }

        $projected = [];

        switch ($method) {
            case self::METHOD_MEAN:
                $mean = array_sum($values) / $count;
                $projected = array_fill(0, $steps, $mean);
                break;

            case self::METHOD_MOVING_AVERAGE:
                $window = array_slice($values, -7);
                $average = array_sum($window) / max(1, count($window));
                $projected = array_fill(0, $steps, $average);
                break;

            case self::METHOD_EXPONENTIAL_SMOOTHING:
                $level = array_sum(array_slice($values, 0, min(7, $count))) / max(1, min(7, $count));
                foreach ($values as $value) {
                    $level = self::ALPHA * $value + (1 - self::ALPHA) * $level;
                }
                $projected = array_fill(0, $steps, $level);
                break;

            case self::METHOD_SEASONAL_NAIVE:
                $projected = $this->seasonalProjection($values, $steps);
                break;

            case self::METHOD_LINEAR_TREND:
                $projected = $this->trendProjection($values, $steps);
                break;

            case self::METHOD_WEIGHTED_MOVING_AVERAGE:
            default:
                $window = array_slice($values, -14);
                $weighted = 0.0;
                $weights = 0.0;
                foreach ($window as $index => $value) {
                    $weight = $index + 1;
                    $weighted += $value * $weight;
                    $weights += $weight;
                }
                $average = $weights > 0 ? $weighted / $weights : 0.0;
                $projected = array_fill(0, $steps, $average);
                break;
        }

        return array_map(fn (float $value): float => max(0.0, $value), $projected);
    }

    /**
     * Rolling-origin backtest against a naive baseline.
     *
     * @param  list<float>  $values
     * @return array<string, mixed>
     */
    public function backtest(array $values, string $method): array
    {
        $horizon = (int) config('intelligence.forecast.backtest.horizon_days', 7);
        $folds = (int) config('intelligence.forecast.backtest.folds', 3);
        $count = count($values);

        if ($count < $horizon * 2) {
            return [
                'status' => 'insufficient_data',
                'reason' => 'At least two forecast windows of history are required to backtest.',
                'horizon_days' => $horizon,
                'folds' => 0,
            ];
        }

        $errors = 0.0;
        $baselineErrors = 0.0;
        $actualTotal = 0.0;
        $baselineActualTotal = 0.0;
        $points = 0;
        $completedFolds = 0;

        for ($fold = $folds; $fold >= 1; $fold--) {
            $cut = $count - ($horizon * $fold);
            if ($cut < (int) config('intelligence.forecast.min_points', 14)) {
                continue;
            }

            $train = array_slice($values, 0, $cut);
            $actual = array_slice($values, $cut, $horizon);
            $predicted = $this->projectValues($train, $horizon, $method);
            $baseline = array_fill(0, $horizon, (float) $train[$cut - 1]);

            foreach ($actual as $index => $value) {
                $errors += abs($value - ($predicted[$index] ?? 0.0));
                $baselineErrors += abs($value - $baseline[$index]);
                $actualTotal += $value;
                $baselineActualTotal += $value;
                $points++;
            }

            $completedFolds++;
        }

        if ($points === 0) {
            return [
                'status' => 'insufficient_data',
                'reason' => 'Not enough history remained after reserving the test window.',
                'horizon_days' => $horizon,
                'folds' => 0,
            ];
        }

        $mae = $errors / $points;
        $baselineMae = $baselineErrors / $points;
        $meanActual = $actualTotal / $points;
        $wape = $actualTotal > 0 ? ($errors / $actualTotal) * 100 : null;
        $baselineWape = $baselineActualTotal > 0 ? ($baselineErrors / $baselineActualTotal) * 100 : null;
        $improvement = $baselineMae > 0 ? (($baselineMae - $mae) / $baselineMae) * 100 : null;

        return [
            'status' => 'evaluated',
            'horizon_days' => $horizon,
            'folds' => $completedFolds,
            'points' => $points,
            'mae' => number_format($mae, 2, '.', ''),
            'wape' => $wape === null ? null : number_format($wape, 2, '.', ''),
            'baseline_method' => 'naive_last_value',
            'baseline_mae' => number_format($baselineMae, 2, '.', ''),
            'baseline_wape' => $baselineWape === null ? null : number_format($baselineWape, 2, '.', ''),
            'mean_actual' => number_format($meanActual, 2, '.', ''),
            'beats_baseline' => $mae < $baselineMae,
            'improvement_percentage' => $improvement === null ? null : number_format($improvement, 2, '.', ''),
            'notes' => $actualTotal > 0
                ? []
                : ['All held-out actual values were zero, so percentage error is not reported.'],
        ];
    }

    /**
     * Reliability category with the rule that produced it.
     *
     * This is a documented rule set, not a statistical probability.
     *
     * @param  list<float>  $values
     * @param  array<string, mixed>|null  $backtest
     * @return array{category:string,label:string,reason:string,metrics?:array<string,mixed>}
     */
    public function reliability(array $values, ?array $backtest): array
    {
        $observations = count($values);
        $minPoints = (int) config('intelligence.forecast.min_points', 14);
        $moderatePoints = (int) config('intelligence.forecast.reliability.moderate_min_points', 28);
        $highRatio = (float) config('intelligence.forecast.reliability.high_mae_ratio', 0.25);
        $moderateRatio = (float) config('intelligence.forecast.reliability.moderate_mae_ratio', 0.50);

        if ($observations < $minPoints) {
            return [
                'category' => 'insufficient',
                'label' => 'Insufficient data',
                'reason' => "Fewer than {$minPoints} daily observations.",
            ];
        }

        if ($observations < $moderatePoints) {
            return [
                'category' => 'low',
                'label' => 'Low reliability',
                'reason' => "Only {$observations} daily observations; at least {$moderatePoints} are needed for a moderate rating.",
            ];
        }

        if (($backtest['status'] ?? null) !== 'evaluated') {
            return [
                'category' => 'low',
                'label' => 'Low reliability',
                'reason' => 'The series could not be backtested on held-out periods.',
            ];
        }

        $meanActual = (float) ($backtest['mean_actual'] ?? 0);
        $mae = (float) ($backtest['mae'] ?? 0);
        $ratio = $meanActual > 0 ? $mae / $meanActual : null;
        $beatsBaseline = (bool) ($backtest['beats_baseline'] ?? false);
        $metrics = [
            'observations' => $observations,
            'mae' => $backtest['mae'],
            'mean_actual' => $backtest['mean_actual'],
            'mae_ratio' => $ratio === null ? null : number_format($ratio, 3, '.', ''),
            'beats_baseline' => $beatsBaseline,
        ];

        if ($ratio !== null && $ratio <= $highRatio && $beatsBaseline) {
            return [
                'category' => 'high',
                'label' => 'High reliability',
                'reason' => 'At least four weeks of history; held-out error is within 25% of average demand and better than the naive baseline.',
                'metrics' => $metrics,
            ];
        }

        if ($ratio !== null && $ratio <= $moderateRatio) {
            return [
                'category' => 'moderate',
                'label' => 'Moderate reliability',
                'reason' => 'At least four weeks of history; held-out error is within 50% of average demand.',
                'metrics' => $metrics,
            ];
        }

        return [
            'category' => 'low',
            'label' => 'Low reliability',
            'reason' => 'Held-out error exceeds 50% of average demand or the method does not beat the naive baseline.',
            'metrics' => $metrics,
        ];
    }

    /** @param list<float> $values */
    private function hasWeekdayPattern(array $values): bool
    {
        $buckets = array_fill(0, 7, []);
        $start = max(0, count($values) - 28);

        for ($index = $start; $index < count($values); $index++) {
            $buckets[$index % 7][] = $values[$index];
        }

        $means = [];
        foreach ($buckets as $bucket) {
            if ($bucket !== []) {
                $means[] = array_sum($bucket) / count($bucket);
            }
        }

        if (count($means) < 7) {
            return false;
        }

        $overall = array_sum($values) / count($values);
        if ($overall <= 0) {
            return false;
        }

        $max = max($means);
        $min = min($means);

        return ($max - $min) / $overall > 0.20;
    }

    /**
     * Average the last four observations of the same weekday, adjusted by a
     * clipped recent trend factor.
     *
     * @param  list<float>  $values
     * @return list<float>
     */
    private function seasonalProjection(array $values, int $steps): array
    {
        $count = count($values);
        $weekdayMeans = array_fill(0, 7, []);
        $start = max(0, $count - 28);

        for ($index = $start; $index < $count; $index++) {
            $weekdayMeans[$index % 7][] = $values[$index];
        }

        $overall = array_sum($values) / max(1, $count);

        $recent = array_slice($values, -14);
        $previous = array_slice($values, -28, 14);
        $recentMean = $recent === [] ? $overall : array_sum($recent) / count($recent);
        $previousMean = $previous === [] ? $recentMean : array_sum($previous) / count($previous);
        $trend = $previousMean > 0 ? $recentMean / $previousMean : 1.0;
        $trend = max(0.80, min(1.20, $trend));

        $projected = [];
        for ($step = 0; $step < $steps; $step++) {
            $weekday = ($count + $step) % 7;
            $bucket = $weekdayMeans[$weekday];
            $base = $bucket === [] ? $overall : array_sum($bucket) / count($bucket);
            $projected[] = $base * $trend;
        }

        return $projected;
    }

    /**
     * Least-squares trend on the observation index.
     *
     * @param  list<float>  $values
     * @return list<float>
     */
    private function trendProjection(array $values, int $steps): array
    {
        $count = count($values);
        $sumX = 0.0;
        $sumY = 0.0;
        $sumXY = 0.0;
        $sumXX = 0.0;

        foreach ($values as $index => $value) {
            $x = $index + 1;
            $sumX += $x;
            $sumY += $value;
            $sumXY += $x * $value;
            $sumXX += $x * $x;
        }

        $denominator = ($count * $sumXX) - ($sumX * $sumX);
        $slope = $denominator === 0.0 ? 0.0 : (($count * $sumXY) - ($sumX * $sumY)) / $denominator;
        $intercept = $count === 0 ? 0.0 : ($sumY - ($slope * $sumX)) / $count;

        $projected = [];
        for ($step = 1; $step <= $steps; $step++) {
            $projected[] = $intercept + ($slope * ($count + $step));
        }

        return $projected;
    }
}
