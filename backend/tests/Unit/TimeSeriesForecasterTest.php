<?php

namespace Tests\Unit;

use App\Services\Intelligence\Forecast\TimeSeriesForecaster;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Phase 27 — statistical forecasting engine.
 *
 * These are pure arithmetic checks: method behaviour, zero filling, refusal on
 * insufficient history, backtesting and the documented reliability rules.
 */
class TimeSeriesForecasterTest extends TestCase
{
    private TimeSeriesForecaster $forecaster;

    protected function setUp(): void
    {
        parent::setUp();
        $this->forecaster = new TimeSeriesForecaster();
    }

    public function test_daily_series_fills_missing_days_with_zero(): void
    {
        $series = $this->forecaster->buildDailySeries(
            CarbonImmutable::parse('2026-11-01'),
            CarbonImmutable::parse('2026-11-04'),
            [
                ['date' => '2026-11-01', 'value' => 4],
                ['date' => '2026-11-03', 'value' => 6],
            ],
        );

        $this->assertSame(4, $series['days']);
        $this->assertSame([4.0, 0.0, 6.0, 0.0], $series['values']);
    }

    public function test_moving_average_projects_the_recent_mean(): void
    {
        $values = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14];
        $projected = $this->forecaster->projectValues($values, 3, TimeSeriesForecaster::METHOD_MOVING_AVERAGE);

        // Last seven values are 8..14, mean 11.
        $this->assertEqualsWithDelta(11.0, $projected[0], 0.0001);
        $this->assertCount(3, $projected);
    }

    public function test_weighted_moving_average_follows_the_most_recent_values(): void
    {
        $values = array_merge(array_fill(0, 14, 10.0), [20.0]);
        $projected = $this->forecaster->projectValues($values, 1, TimeSeriesForecaster::METHOD_WEIGHTED_MOVING_AVERAGE);

        // The last 14 values are thirteen 10s and one 20, weighted towards the
        // newer observation, so the projection is above the plain mean (10.71).
        $this->assertGreaterThan(10.71, $projected[0]);
        $this->assertLessThan(11.5, $projected[0]);
    }

    public function test_forecast_refuses_insufficient_history(): void
    {
        $series = $this->forecaster->buildDailySeries(
            CarbonImmutable::parse('2026-11-01'),
            CarbonImmutable::parse('2026-11-05'),
            [['date' => '2026-11-01', 'value' => 2]],
        );

        $forecast = $this->forecaster->forecast($series, CarbonImmutable::parse('2026-11-06'), 7);

        $this->assertSame('insufficient_data', $forecast['status']);
        $this->assertSame('insufficient', $forecast['reliability']['category']);
        $this->assertSame([], $forecast['points']);
    }

    public function test_backtest_reports_mae_and_compares_with_the_naive_baseline(): void
    {
        $values = array_fill(0, 42, 5.0);
        $backtest = $this->forecaster->backtest($values, TimeSeriesForecaster::METHOD_MOVING_AVERAGE);

        $this->assertSame('evaluated', $backtest['status']);
        $this->assertSame('0.00', $backtest['mae']);
        $this->assertSame('0.00', $backtest['baseline_mae']);
        $this->assertFalse($backtest['beats_baseline']);
        $this->assertSame('0.00', $backtest['wape']);
    }

    public function test_zero_actuals_do_not_produce_a_misleading_percentage_error(): void
    {
        $values = array_fill(0, 42, 0.0);
        $backtest = $this->forecaster->backtest($values, TimeSeriesForecaster::METHOD_MOVING_AVERAGE);

        $this->assertSame('evaluated', $backtest['status']);
        $this->assertNull($backtest['wape']);
        $this->assertNotSame([], $backtest['notes']);
    }

    public function test_reliability_requires_four_weeks_for_a_moderate_rating(): void
    {
        $values = array_fill(0, 20, 4.0);
        $reliability = $this->forecaster->reliability($values, [
            'status' => 'evaluated',
            'mae' => '0.50',
            'mean_actual' => '4.00',
            'beats_baseline' => true,
        ]);

        $this->assertSame('low', $reliability['category']);
        $this->assertStringContainsString('28', $reliability['reason']);
    }

    public function test_reliability_high_requires_accuracy_and_beating_the_baseline(): void
    {
        $values = array_fill(0, 42, 4.0);

        $high = $this->forecaster->reliability($values, [
            'status' => 'evaluated',
            'mae' => '0.50',
            'mean_actual' => '4.00',
            'beats_baseline' => true,
        ]);
        $this->assertSame('high', $high['category']);

        $notBetter = $this->forecaster->reliability($values, [
            'status' => 'evaluated',
            'mae' => '0.50',
            'mean_actual' => '4.00',
            'beats_baseline' => false,
        ]);
        $this->assertSame('moderate', $notBetter['category']);
    }

    public function test_seasonal_method_reacts_to_a_weekday_pattern(): void
    {
        $values = [];
        for ($index = 0; $index < 28; $index++) {
            // Mondays (index % 7 === 0) are much busier.
            $values[] = $index % 7 === 0 ? 30.0 : 5.0;
        }

        $this->assertSame(TimeSeriesForecaster::METHOD_SEASONAL_NAIVE, $this->forecaster->selectMethod($values));

        $projected = $this->forecaster->projectValues($values, 7, TimeSeriesForecaster::METHOD_SEASONAL_NAIVE);
        $this->assertGreaterThan($projected[1], $projected[0]);
    }

    public function test_projections_are_never_negative(): void
    {
        $values = array_merge(array_fill(0, 14, 10.0), [0.0, 0.0, 0.0, 0.0]);
        $projected = $this->forecaster->projectValues($values, 5, TimeSeriesForecaster::METHOD_LINEAR_TREND);

        foreach ($projected as $value) {
            $this->assertGreaterThanOrEqual(0.0, $value);
        }
    }
}
