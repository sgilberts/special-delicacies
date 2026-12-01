<?php

namespace App\Services\Intelligence;

use App\Models\User;
use App\Services\Intelligence\Support\IntelligenceSupport;
use App\Services\Inventory\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Phase 27 — the management intelligence dashboard.
 *
 * Each section is included only when the signed-in user holds the matching
 * permission. The dashboard deliberately shows highlights, not every metric.
 */
class IntelligenceDashboardService
{
    public function __construct(
        private readonly IngredientDemandForecastService $ingredients,
        private readonly ProductionWorkloadForecastService $production,
        private readonly SalesProfitabilityInsightService $sales,
        private readonly ReservationEventTrendService $reservations,
        private readonly AnomalyDetectionService $anomalies,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $user): array
    {
        $permissions = $user->effectivePermissionSlugs();
        $key = 'intelligence.dashboard.'.$user->id.'.'.md5(implode('|', $permissions));

        // A 60-second cache keeps the dashboard responsive while remaining
        // effectively current. Forecast and detail views always calculate live.
        return Cache::remember($key, 60, fn (): array => $this->sections($user, $permissions));
    }

    /**
     * @param  list<string>  $permissions
     * @return array<string, mixed>
     */
    private function sections(User $user, array $permissions): array
    {
        $can = fn (string $permission): bool => in_array($permission, $permissions, true);
        $timezone = (string) config('app.timezone', 'Africa/Accra');
        $sections = [];
        $warnings = [];
        $freshness = [];

        $ingredientForecast = null;

        if ($can('forecasting.ingredients.view') || $can('forecasting.purchasing.view')) {
            $ingredientForecast = $this->ingredients->build(['horizon_days' => 14]);
            $risks = array_slice(array_values(array_filter(
                $ingredientForecast['ingredients'],
                fn (array $row): bool => Decimal::compare($row['purchasing_requirement'], '0') > 0,
            )), 0, 5);

            if ($can('forecasting.ingredients.view')) {
                $sections['ingredient_forecast'] = [
                    'window' => $ingredientForecast['window'],
                    'forecast_meals' => $ingredientForecast['demand']['forecast_meals'],
                    'confirmed_meals' => $ingredientForecast['demand']['confirmed_meals'],
                    'ingredients' => count($ingredientForecast['ingredients']),
                    'at_risk' => count($risks),
                    'reliability' => $ingredientForecast['forecast']['reliability'],
                    'method' => $ingredientForecast['forecast']['method_label'],
                    'top_risks' => array_map(fn (array $row): array => [
                        'name' => $row['name'],
                        'base_unit' => $row['base_unit'],
                        'purchasing_requirement' => $row['purchasing_requirement'],
                        'available_stock' => $row['available_stock'],
                    ], $risks),
                ];
            }

            if ($can('forecasting.purchasing.view')) {
                $sections['purchasing'] = [
                    'suggestions' => count($risks),
                    'below_minimum' => count(array_filter(
                        $ingredientForecast['ingredients'],
                        fn (array $row): bool => $row['below_minimum'],
                    )),
                    'note' => 'Advisory only. No requisition or purchase order is created.',
                ];
            }

            $warnings = array_merge($warnings, $ingredientForecast['warnings']);
            $freshness = array_merge($freshness, $ingredientForecast['data_freshness']);
        }

        if ($can('forecasting.production.view')) {
            $workload = $this->production->build(['horizon_days' => 7]);
            $sections['production'] = [
                'window' => $workload['window'],
                'forecast_meals' => $workload['forecast']['total'],
                'confirmed_meals' => $workload['confirmed']['meals'],
                'peak' => $workload['peaks'],
                'capacity' => $workload['capacity']['status'],
                'reliability' => $workload['forecast']['reliability'],
            ];
            $warnings = array_merge($warnings, $workload['warnings']);
        }

        if ($can('business_intelligence.sales.view') || $can('business_intelligence.profitability.view')) {
            $sales = $this->sales->build(['preset' => 'this_month']);
            if ($can('business_intelligence.sales.view')) {
                $sections['sales'] = [
                    'period' => $sales['period'],
                    'orders' => $sales['sales']['orders'],
                    'order_value' => $sales['sales']['order_value'],
                    'average_order_value' => $sales['sales']['average_order_value'],
                    'receipts' => $sales['cash']['receipts']['value'],
                    'definition' => $sales['sales']['definition'],
                ];
            }
            if ($can('business_intelligence.profitability.view')) {
                $sections['profitability'] = [
                    'estimated_gross_margin' => $sales['profitability']['estimated_gross_margin'],
                    'estimated_gross_margin_percentage' => $sales['profitability']['estimated_gross_margin_percentage'],
                    'cost_coverage_percentage' => $sales['profitability']['cost_coverage_percentage'],
                    'net_profit' => $sales['profitability']['net_profit'],
                    'reason' => $sales['profitability']['net_profit_reason'],
                ];
            }
            $warnings = array_merge($warnings, $sales['warnings']);
        }

        if ($can('business_intelligence.reservations.view') || $can('business_intelligence.events.view')) {
            $trends = $this->reservations->build(['preset' => 'this_month']);
            if ($can('business_intelligence.reservations.view')) {
                $sections['reservations'] = [
                    'period' => $trends['period'],
                    'requests' => $trends['reservations']['requests'],
                    'confirmed' => $trends['reservations']['confirmed'],
                    'cancelled' => $trends['reservations']['cancelled'],
                    'conversion_percentage' => $trends['reservations']['conversion_percentage'],
                ];
            }
            if ($can('business_intelligence.events.view')) {
                $sections['events'] = [
                    'confirmed_events' => $trends['events']['confirmed_events_in_period'],
                    'confirmed_guests' => $trends['events']['confirmed_guests_in_period'],
                    'upcoming' => $trends['upcoming'],
                ];
            }
            $warnings = array_merge($warnings, $trends['warnings']);
        }

        if ($can('business_intelligence.anomalies.view')) {
            $anomalies = $this->anomalies->build();
            $sections['anomalies'] = [
                'summary' => $anomalies['summary'],
                'top' => array_slice($anomalies['anomalies'], 0, 5),
            ];
        }

        return [
            'generated_at' => CarbonImmutable::now($timezone)->toDateTimeString(),
            'sections' => $sections,
            'warnings' => array_values(array_unique($warnings, SORT_REGULAR)),
            'data_freshness' => IntelligenceSupport::freshness(
                collect($freshness)->mapWithKeys(fn (array $row): array => [$row['key'] => [
                    'label' => $row['label'],
                    'latest' => $row['latest'],
                ]])->all(),
            ),
        ];
    }
}
