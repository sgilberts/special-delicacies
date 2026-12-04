<?php

namespace App\Services\Intelligence\Assistant;

use App\Models\User;
use App\Services\Intelligence\AnomalyDetectionService;
use App\Services\Intelligence\ContractDemandInsightService;
use App\Services\Intelligence\Culinary\CulinaryIntelligenceService;
use App\Services\Intelligence\IngredientDemandForecastService;
use App\Services\Intelligence\OperationalPerformanceService;
use App\Services\Intelligence\ProductionWorkloadForecastService;
use App\Services\Intelligence\PurchasingSuggestionService;
use App\Services\Intelligence\ReservationEventTrendService;
use App\Services\Intelligence\SalesProfitabilityInsightService;

/**
 * Phase 27 — the allowlisted reporting tools available to the assistant.
 *
 * A question can only reach one of these tools. Each tool declares the
 * permission it needs and returns verified figures with their source
 * references. No tool accepts SQL, a table name or a column name.
 */
final class AssistantToolRegistry
{
    public function __construct(
        private readonly SalesProfitabilityInsightService $sales,
        private readonly IngredientDemandForecastService $ingredients,
        private readonly PurchasingSuggestionService $purchasing,
        private readonly ProductionWorkloadForecastService $production,
        private readonly ReservationEventTrendService $trends,
        private readonly AnomalyDetectionService $anomalies,
        private readonly OperationalPerformanceService $operations,
        private readonly ContractDemandInsightService $contracts,
        private readonly CulinaryIntelligenceService $culinary,
    ) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function tools(): array
    {
        return [
            'sales.summary' => [
                'label' => 'Sales summary',
                'permissions' => ['business_intelligence.sales.view'],
                'keywords' => ['total sales', 'sales last month', 'sales this month', 'revenue', 'turnover', 'order value', 'average order value', 'how much did we sell', 'sales'],
                'examples' => ['What were my total sales last month?'],
                'handler' => fn (array $params): array => $this->salesSummary($params),
            ],
            'sales.top_meals' => [
                'label' => 'Best-selling meals',
                'permissions' => ['business_intelligence.sales.view'],
                'keywords' => ['highest sales', 'top selling', 'best selling', 'most popular', 'most sold', 'best performing meals', 'which meals'],
                'examples' => ['Which meals had the highest sales last month?'],
                'handler' => fn (array $params): array => $this->topMeals($params),
            ],
            'sales.profitability' => [
                'label' => 'Estimated gross margin',
                'permissions' => ['business_intelligence.profitability.view'],
                'keywords' => ['profit', 'margin', 'gross margin', 'profitability', 'food cost'],
                'examples' => ['What is my estimated gross margin this month?'],
                'handler' => fn (array $params): array => $this->profitability($params),
            ],
            'ingredients.shortages' => [
                'label' => 'Ingredient shortage forecast',
                'permissions' => ['forecasting.ingredients.view'],
                'keywords' => ['ingredients likely to run short', 'run short', 'ingredient shortage', 'ingredients will', 'ingredient forecast', 'stock shortage', 'ingredients are likely', 'ingredients'],
                'examples' => ['Which ingredients are likely to run short next week?'],
                'handler' => fn (array $params): array => $this->ingredientShortages($params),
            ],
            'purchasing.suggestions' => [
                'label' => 'Purchasing suggestions',
                'permissions' => ['forecasting.purchasing.view'],
                'keywords' => ['purchase', 'purchasing', 'what should i buy', 'replenish', 'order from supplier', 'suggested purchase'],
                'examples' => ['What should I buy this week?'],
                'handler' => fn (array $params): array => $this->purchasingSuggestions($params),
            ],
            'production.workload' => [
                'label' => 'Production workload',
                'permissions' => ['forecasting.production.view'],
                'keywords' => ['production workload', 'kitchen workload', 'workload next week', 'capacity', 'how busy'],
                'examples' => ['What is the expected kitchen workload next week?'],
                'handler' => fn (array $params): array => $this->productionWorkload($params),
            ],
            'production.delays' => [
                'label' => 'Production delays by station',
                'permissions' => ['forecasting.production.view', 'business_intelligence.anomalies.view'],
                'keywords' => ['delays', 'delayed', 'late production', 'kitchen stations experienced', 'bottleneck', 'station delays'],
                'examples' => ['Which kitchen stations experienced the most recorded delays?'],
                'handler' => fn (array $params): array => $this->productionDelays($params),
            ],
            'delivery.performance' => [
                'label' => 'Delivery performance',
                'permissions' => ['business_intelligence.dashboard.view'],
                'keywords' => ['delivery performance', 'deliveries failed', 'late deliveries', 'failed delivery', 'delivery success'],
                'examples' => ['How did delivery performance compare with last month?'],
                'handler' => fn (array $params): array => $this->deliveryPerformance($params),
            ],
            'corporate.meals_delivered' => [
                'label' => 'Corporate meals delivered',
                'permissions' => ['business_intelligence.dashboard.view'],
                'keywords' => ['meals delivered to corporate', 'corporate customers this month', 'corporate meals', 'how many meals delivered'],
                'examples' => ['What was the total number of meals delivered to corporate customers this month?'],
                'handler' => fn (array $params): array => $this->corporateMeals($params),
            ],
            'suppliers.lead_times' => [
                'label' => 'Supplier lead times',
                'permissions' => ['forecasting.purchasing.view'],
                'keywords' => ['supplier lead time', 'longest lead time', 'lead times', 'suppliers have the longest'],
                'examples' => ['Which suppliers have the longest recorded lead times?'],
                'handler' => fn (array $params): array => $this->supplierLeadTimes(),
            ],
            'reservations.trend' => [
                'label' => 'Reservation trends',
                'permissions' => ['business_intelligence.reservations.view'],
                'keywords' => ['reservations', 'booking', 'table utilisation', 'cancellations'],
                'examples' => ['How are reservations trending this month?'],
                'handler' => fn (array $params): array => $this->reservationTrend($params),
            ],
            'events.trend' => [
                'label' => 'Catering and event trends',
                'permissions' => ['business_intelligence.events.view'],
                'keywords' => ['catering performance', 'event demand', 'catering quotations', 'guest count', 'catering', 'events'],
                'examples' => ['How did catering performance compare with the previous month?'],
                'handler' => fn (array $params): array => $this->eventTrend($params),
            ],
            'recurring.demand' => [
                'label' => 'Recurring contract demand',
                'permissions' => ['business_intelligence.events.view'],
                'keywords' => ['recurring meal contracts', 'recurring contracts', 'confirmed demand next week', 'recurring meal', 'recurring'],
                'examples' => ['Which recurring meal contracts have the highest confirmed demand next week?'],
                'handler' => fn (array $params): array => $this->recurringDemand($params),
            ],
            'anomalies.summary' => [
                'label' => 'Operational anomalies',
                'permissions' => ['business_intelligence.anomalies.view'],
                'keywords' => ['anomalies', 'unusual', 'discrepanc', 'what looks wrong', 'operational risks', 'delays summary'],
                'examples' => ['Are there any unusual operational patterns this week?'],
                'handler' => fn (array $params): array => $this->anomalySummary($params),
            ],
            // Culinary intelligence tools. Read-only and grounded in the local
            // reference set plus the restaurant's own menu; they never change a
            // recipe or publish a menu.
            'culinary.recommendations' => [
                'label' => 'Culinary menu ideas',
                'permissions' => ['business_intelligence.view'],
                'keywords' => ['menu idea', 'menu ideas', 'menu suggestion', 'suggest a menu', 'dish ideas', 'what should we cook', 'culinary', 'local menu', 'ghanaian menu', 'chinese menu', 'italian menu', 'vegetarian menu', 'continental menu'],
                'examples' => ['Suggest a Ghanaian lunch menu'],
                'handler' => fn (array $params): array => $this->culinaryRecommendations($params),
            ],
            'culinary.recipe' => [
                'label' => 'Recipe reference',
                'permissions' => ['business_intelligence.view'],
                'keywords' => ['recipe', 'recipes', 'how do i cook', 'how to cook', 'ingredients for', 'cooking method', 'how do i make'],
                'examples' => ['Give me a recipe for Kung Pao chicken'],
                'handler' => fn (array $params): array => $this->culinaryRecipe($params),
            ],
        ];
    }

    /**
     * Match a question to one allowlisted tool. Deterministic and explainable:
     * the longest matching phrase wins.
     *
     * @return array{slug:string,label:string,score:int,matched:list<string>}|null
     */
    public function match(string $question): ?array
    {
        $haystack = ' '.strtolower((string) preg_replace('/[^a-z0-9\s]/i', ' ', $question)).' ';
        $best = null;

        foreach ($this->tools() as $slug => $tool) {
            $score = 0;
            $matched = [];

            foreach ($tool['keywords'] as $keyword) {
                if (str_contains($haystack, ' '.strtolower($keyword).' ') || str_contains($haystack, strtolower($keyword))) {
                    $score += substr_count($keyword, ' ') + 1;
                    $matched[] = $keyword;
                }
            }

            if ($score > 0 && ($best === null || $score > $best['score'])) {
                $best = [
                    'slug' => $slug,
                    'label' => $tool['label'],
                    'score' => $score,
                    'matched' => array_values(array_unique($matched)),
                ];
            }
        }

        return $best;
    }

    /**
     * @return list<array{slug:string,label:string,examples:list<string>}>
     */
    public function availableFor(User $user): array
    {
        $effective = $user->effectivePermissionSlugs();
        $available = [];

        foreach ($this->tools() as $slug => $tool) {
            if (array_intersect($tool['permissions'], $effective) !== []) {
                $available[] = ['slug' => $slug, 'label' => $tool['label'], 'examples' => $tool['examples']];
            }
        }

        return $available;
    }

    /**
     * Execute one tool, re-checking authorization immediately before the query.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function execute(User $user, string $slug, array $params): array
    {
        $tools = $this->tools();

        if (! isset($tools[$slug])) {
            return [
                'status' => 'unsupported',
                'answer' => 'That question is not supported by an approved reporting tool.',
                'figures' => [],
                'sources' => [],
                'basis' => [],
                'assumptions' => [],
                'limitations' => [],
                'warnings' => [],
            ];
        }

        $tool = $tools[$slug];
        $effective = $user->effectivePermissionSlugs();

        if (array_intersect($tool['permissions'], $effective) === []) {
            return [
                'status' => 'denied',
                'answer' => 'You do not have permission to view that information.',
                'figures' => [],
                'sources' => [],
                'basis' => [],
                'assumptions' => [],
                'limitations' => ['Access is decided by your existing staff permissions.'],
                'warnings' => [],
            ];
        }

        $result = ($tool['handler'])($params);
        $result['tool'] = ['slug' => $slug, 'label' => $tool['label']];

        return $result;
    }

    /** @param array<string, mixed> $params */
    private function salesSummary(array $params): array
    {
        $sales = $this->sales->build($params);
        $orders = $sales['sales']['orders'];

        return [
            'status' => $orders === 0 ? 'insufficient_data' : 'ok',
            'answer' => $orders === 0
                ? "No delivered or completed orders are recorded for {$sales['period']['label']}."
                : "For {$sales['period']['label']}: {$orders} delivered or completed orders with an order value of GHS {$sales['sales']['order_value']} and an average order value of GHS {$sales['sales']['average_order_value']}. Successful receipts recorded in the period total GHS {$sales['cash']['receipts']['value']}.",
            'figures' => [
                'orders' => $orders,
                'order_value' => $sales['sales']['order_value'],
                'average_order_value' => $sales['sales']['average_order_value'],
                'receipts' => $sales['cash']['receipts']['value'],
            ],
            'currency' => 'GHS',
            'period' => $sales['period'],
            'sources' => [
                ['type' => 'orders', 'description' => 'Delivered and completed orders'],
                ['type' => 'payment_transactions', 'description' => 'Successful receipts'],
            ],
            'basis' => [
                'Order value is the grand total of delivered and completed orders and is not cash received.',
                'Receipts are successful payment transactions, not invoice value.',
            ],
            'assumptions' => [],
            'limitations' => [],
            'warnings' => $sales['warnings'],
        ];
    }

    /** @param array<string, mixed> $params */
    private function topMeals(array $params): array
    {
        $sales = $this->sales->build($params);
        $items = array_slice($sales['top_items'], 0, 5);

        if ($items === []) {
            return [
                'status' => 'insufficient_data',
                'answer' => "No item sales are recorded for {$sales['period']['label']}.",
                'figures' => [],
                'currency' => 'GHS',
                'period' => $sales['period'],
                'sources' => [['type' => 'order_items', 'description' => 'Delivered and completed order lines']],
                'basis' => ['Ranked by recorded quantity sold.'],
                'assumptions' => [],
                'limitations' => [],
                'warnings' => $sales['warnings'],
            ];
        }

        $lines = array_map(
            fn (array $item): string => "{$item['name']} ({$item['quantity']} sold, GHS {$item['revenue']})",
            $items,
        );

        return [
            'status' => 'ok',
            'answer' => "For {$sales['period']['label']}, the best-selling meals were: ".implode('; ', $lines).'.',
            'figures' => ['items' => $items],
            'currency' => 'GHS',
            'period' => $sales['period'],
            'sources' => [['type' => 'order_items', 'description' => 'Delivered and completed order lines']],
            'basis' => ['Ranked by recorded quantity sold in the period.'],
            'assumptions' => [],
            'limitations' => [],
            'warnings' => $sales['warnings'],
        ];
    }

    /** @param array<string, mixed> $params */
    private function profitability(array $params): array
    {
        $sales = $this->sales->build($params);
        $profit = $sales['profitability'];

        if ($profit['estimated_gross_margin'] === null) {
            return [
                'status' => 'insufficient_data',
                'answer' => 'An estimated gross margin cannot be calculated for that period because no complete recipe cost is available.',
                'figures' => [],
                'currency' => 'GHS',
                'period' => $sales['period'],
                'sources' => [['type' => 'recipes', 'description' => 'Phase 22 approved recipe cost estimates']],
                'basis' => [],
                'assumptions' => [],
                'limitations' => [$profit['net_profit_reason']],
                'warnings' => $sales['warnings'],
            ];
        }

        return [
            'status' => 'ok',
            'answer' => "For {$sales['period']['label']}: order value GHS {$profit['order_value']}, estimated food cost GHS {$profit['estimated_food_cost']}, estimated gross margin GHS {$profit['estimated_gross_margin']} ({$profit['estimated_gross_margin_percentage']}%). Cost coverage is {$profit['cost_coverage_percentage']}% of sold portions. Net profit is not calculated.",
            'figures' => $profit,
            'currency' => 'GHS',
            'period' => $sales['period'],
            'sources' => [
                ['type' => 'orders', 'description' => 'Delivered and completed orders'],
                ['type' => 'recipes', 'description' => 'Approved recipe cost estimates'],
            ],
            'basis' => ['Estimated gross margin = order value − estimated recipe food cost.'],
            'assumptions' => ['Recipe cost is an estimate from recorded purchase prices, not an audited expense.'],
            'limitations' => [$profit['net_profit_reason']],
            'warnings' => $sales['warnings'],
        ];
    }

    /** @param array<string, mixed> $params */
    private function ingredientShortages(array $params): array
    {
        $forecast = $this->ingredients->build($params);
        $risks = array_slice(array_values(array_filter(
            $forecast['ingredients'],
            fn (array $row): bool => \App\Services\Inventory\Decimal::compare($row['purchasing_requirement'], '0') > 0,
        )), 0, 10);

        if ($risks === []) {
            return [
                'status' => $forecast['forecast']['status'] === 'ok' ? 'ok' : 'insufficient_data',
                'answer' => $forecast['forecast']['status'] === 'ok'
                    ? "No ingredient is forecast to need additional purchasing between {$forecast['window']['from']} and {$forecast['window']['to']}."
                    : 'There is not enough recorded history to forecast ingredient demand, and no confirmed ingredient requirement falls in the window.',
                'figures' => ['ingredients' => []],
                'currency' => 'GHS',
                'period' => null,
                'sources' => [['type' => 'recipes', 'description' => 'Approved recipes'], ['type' => 'stock', 'description' => 'Stock balances and open purchase orders']],
                'basis' => ['Purchasing requirement = gross requirement − available stock − incoming stock.'],
                'assumptions' => [],
                'limitations' => [],
                'warnings' => $forecast['warnings'],
            ];
        }

        $lines = array_map(
            fn (array $row): string => "{$row['name']} needs about {$row['purchasing_requirement']} {$row['base_unit']} more",
            $risks,
        );

        return [
            'status' => 'ok',
            'answer' => "Between {$forecast['window']['from']} and {$forecast['window']['to']}, {$lines[0]}".(count($lines) > 1 ? '; also '.implode('; ', array_slice($lines, 1)) : '').'. This is advisory and does not reserve or order stock.',
            'figures' => ['ingredients' => $risks],
            'currency' => 'GHS',
            'period' => null,
            'sources' => [['type' => 'recipes', 'description' => 'Approved recipes'], ['type' => 'stock', 'description' => 'Stock balances and open purchase orders']],
            'basis' => ['Purchasing requirement = gross requirement − available stock − incoming stock.'],
            'assumptions' => [],
            'limitations' => ['Forecast reliability: '.$forecast['forecast']['reliability']['label'].'. '.$forecast['forecast']['reliability']['reason']],
            'warnings' => $forecast['warnings'],
        ];
    }

    /** @param array<string, mixed> $params */
    private function purchasingSuggestions(array $params): array
    {
        $suggestions = $this->purchasing->build($params);
        $rows = array_slice($suggestions['suggestions'], 0, 10);

        if ($rows === []) {
            return [
                'status' => 'ok',
                'answer' => 'No purchasing suggestion is needed for the selected window.',
                'figures' => ['suggestions' => []],
                'currency' => 'GHS',
                'period' => null,
                'sources' => [['type' => 'stock', 'description' => 'Stock balances and open purchase orders']],
                'basis' => [],
                'assumptions' => [],
                'limitations' => ['Suggestions are advisory and never create a purchase order.'],
                'warnings' => $suggestions['warnings'],
            ];
        }

        $lines = array_map(
            fn (array $row): string => "{$row['name']} about {$row['suggested_quantity']} {$row['base_unit']}",
            $rows,
        );

        return [
            'status' => 'ok',
            'answer' => 'Advisory purchasing suggestions: '.implode('; ', $lines).'. No purchase order has been created.',
            'figures' => ['suggestions' => $rows],
            'currency' => 'GHS',
            'period' => null,
            'sources' => [
                ['type' => 'stock', 'description' => 'Stock balances'],
                ['type' => 'purchase_orders', 'description' => 'Open purchase orders'],
            ],
            'basis' => ['Suggestion = max(additional requirement, minimum-stock top-up).'],
            'assumptions' => [],
            'limitations' => ['Supplier lead times are not recorded, so no delivery date is assumed.'],
            'warnings' => $suggestions['warnings'],
        ];
    }

    /** @param array<string, mixed> $params */
    private function productionWorkload(array $params): array
    {
        $workload = $this->production->build($params);

        if ($workload['forecast']['status'] !== 'ok' && $workload['confirmed']['meals'] === 0) {
            return [
                'status' => 'insufficient_data',
                'answer' => 'There is not enough recorded production history and no approved production work in the window to forecast workload.',
                'figures' => [],
                'currency' => 'GHS',
                'period' => null,
                'sources' => [['type' => 'production_jobs', 'description' => 'Completed production work']],
                'basis' => [],
                'assumptions' => [],
                'limitations' => [],
                'warnings' => $workload['warnings'],
            ];
        }

        return [
            'status' => 'ok',
            'answer' => "Between {$workload['window']['from']} and {$workload['window']['to']}, expected production is {$workload['forecast']['total']} meals, with {$workload['confirmed']['meals']} already on approved production work. The busiest day is expected to be {$workload['peaks']['date']} at {$workload['peaks']['meals']} meals. Kitchen capacity is not configured, so a capacity shortage is not calculated.",
            'figures' => [
                'forecast_meals' => $workload['forecast']['total'],
                'confirmed_meals' => $workload['confirmed']['meals'],
                'peak' => $workload['peaks'],
                'stations' => $workload['stations'],
            ],
            'currency' => 'GHS',
            'period' => null,
            'sources' => [['type' => 'production_jobs', 'description' => 'Completed and approved production work']],
            'basis' => ['Statistical forecast of daily meal quantity from completed production history.'],
            'assumptions' => [],
            'limitations' => ['No kitchen capacity configuration exists, so capacity shortage is not calculated.'],
            'warnings' => $workload['warnings'],
        ];
    }

    /** @param array<string, mixed> $params */
    private function productionDelays(array $params): array
    {
        $result = $this->operations->stationDelays($params);

        if ($result['status'] === 'insufficient_data') {
            return array_merge($result, ['answer' => 'No delayed production is recorded for that period.']);
        }

        $stations = array_map(
            fn (array $row): string => "{$row['station']} ({$row['delayed_jobs']})",
            $result['figures']['stations'],
        );

        return array_merge($result, [
            'answer' => "{$result['figures']['delayed_jobs']} production jobs were ready after their required time. By recorded station: ".implode('; ', $stations).'.',
        ]);
    }

    /** @param array<string, mixed> $params */
    private function deliveryPerformance(array $params): array
    {
        $result = $this->operations->deliveryPerformance($params);

        if ($result['status'] === 'insufficient_data') {
            return array_merge($result, ['answer' => 'No delivery attempts are recorded for that period.']);
        }

        $figures = $result['figures'];

        return array_merge($result, [
            'answer' => "For {$result['period']['label']}: {$figures['delivered']} deliveries completed, {$figures['failed']} failed".($figures['failure_rate_percentage'] !== null ? " ({$figures['failure_rate_percentage']}% failure rate)" : '').($figures['average_delivery_minutes'] !== null ? ", with an average delivery time of {$figures['average_delivery_minutes']} minutes" : '').'.',
        ]);
    }

    /** @param array<string, mixed> $params */
    private function corporateMeals(array $params): array
    {
        $result = $this->operations->programmeMeals($params, 'corporate');

        return array_merge($result, [
            'answer' => $result['status'] === 'insufficient_data'
                ? 'No completed corporate meals are recorded for that period.'
                : "{$result['figures']['meals']} corporate meals were completed across {$result['figures']['completed_jobs']} production jobs for {$result['period']['label']}.",
        ]);
    }

    private function supplierLeadTimes(): array
    {
        $result = $this->operations->supplierLeadTimes();

        return array_merge($result, [
            'answer' => 'Supplier lead times cannot be ranked because lead time is not recorded in the accepted procurement data.',
        ]);
    }

    /** @param array<string, mixed> $params */
    private function reservationTrend(array $params): array
    {
        $trend = $this->trends->build($params);
        $res = $trend['reservations'];

        return [
            'status' => $res['requests'] === 0 ? 'insufficient_data' : 'ok',
            'answer' => $res['requests'] === 0
                ? "No reservation requests are recorded for {$trend['period']['label']}."
                : "For {$trend['period']['label']}: {$res['requests']} reservation requests, {$res['confirmed']} confirmed or completed and {$res['cancelled']} cancelled".($res['conversion_percentage'] !== null ? ", a {$res['conversion_percentage']}% confirmation rate" : '').'.',
            'figures' => $res,
            'currency' => 'GHS',
            'period' => $trend['period'],
            'sources' => [['type' => 'reservations', 'description' => 'Reservation records']],
            'basis' => ['Requests, confirmations, cancellations and completions are counted separately.'],
            'assumptions' => [],
            'limitations' => [],
            'warnings' => $trend['warnings'],
        ];
    }

    /** @param array<string, mixed> $params */
    private function eventTrend(array $params): array
    {
        $trend = $this->trends->build($params);
        $events = $trend['events'];

        return [
            'status' => $events['confirmed_events_in_period'] === 0 ? 'insufficient_data' : 'ok',
            'answer' => $events['confirmed_events_in_period'] === 0
                ? "No confirmed events are recorded for {$trend['period']['label']}. Enquiries and quotations are not counted as confirmed demand."
                : "For {$trend['period']['label']}: {$events['confirmed_events_in_period']} confirmed events with {$events['confirmed_guests_in_period']} guests. {$events['quotations_issued']} quotations were issued and {$events['quotations_accepted']} accepted".($events['quotation_acceptance_percentage'] !== null ? " ({$events['quotation_acceptance_percentage']}%)" : '').'.',
            'figures' => $events + ['upcoming' => $trend['upcoming']],
            'currency' => 'GHS',
            'period' => $trend['period'],
            'sources' => [['type' => 'catering_requests', 'description' => 'Catering requests and quotations']],
            'basis' => ['Only confirmed, in-progress and completed events count as committed guest demand.'],
            'assumptions' => [],
            'limitations' => ['Enquiries, requests and quotations are not guaranteed demand.'],
            'warnings' => $trend['warnings'],
        ];
    }

    /** @param array<string, mixed> $params */
    private function recurringDemand(array $params): array
    {
        $days = (int) ($params['horizon_days'] ?? 7);
        $result = $this->contracts->upcoming($days);

        if ($result['status'] === 'insufficient_data') {
            return array_merge($result, ['answer' => 'No recurring service occurrences fall in the next '.$days.' days.']);
        }

        $top = $result['figures']['contracts'][0];

        return array_merge($result, [
            'answer' => "In the next {$days} days, {$result['figures']['confirmed_meals']} meals are confirmed and {$result['figures']['expected_meals']} are expected but not yet confirmed. The largest confirmed demand is {$top['contract_reference']} ({$top['confirmed_quantity']} confirmed meals).",
        ]);
    }

    /** @param array<string, mixed> $params */
    private function anomalySummary(array $params): array
    {
        $result = $this->anomalies->build();
        $summary = $result['summary'];

        if ($summary['total'] === 0) {
            return [
                'status' => 'ok',
                'answer' => 'No operational anomaly indicator crossed its documented threshold in the last 7 days.',
                'figures' => $summary,
                'currency' => 'GHS',
                'period' => null,
                'sources' => [['type' => 'operational_records', 'description' => 'Orders, production, inventory, delivery and finance records']],
                'basis' => [],
                'assumptions' => [],
                'limitations' => ['An anomaly is an indication for review, not proof of wrongdoing.'],
                'warnings' => [],
            ];
        }

        $labels = array_map(
            fn (array $row): string => "{$row['label']} ({$row['severity']})",
            array_slice($result['anomalies'], 0, 5),
        );

        return [
            'status' => 'ok',
            'answer' => "{$summary['total']} operational indicators crossed their documented thresholds: ".implode('; ', $labels).'. These are indications for review, not findings of wrongdoing.',
            'figures' => $summary,
            'currency' => 'GHS',
            'period' => $result['window'],
            'sources' => [['type' => 'operational_records', 'description' => 'Orders, production, inventory, delivery and finance records']],
            'basis' => ['Each indicator compares the last 7 days with the preceding 28 days.'],
            'assumptions' => [],
            'limitations' => $result['limitations'],
            'warnings' => [],
        ];
    }

    /** @param array<string, mixed> $params */
    private function culinaryRecommendations(array $params): array
    {
        $answer = $this->culinary->research((string) ($params['question'] ?? 'suggest a menu'));
        $dishes = $answer['dishes'] ?? [];

        return [
            'status' => ($answer['status'] ?? 'answered') === 'answered' ? 'ok' : 'insufficient_data',
            'answer' => (string) ($answer['summary'] ?? 'No culinary ideas matched that request.'),
            'figures' => ['dishes' => count($dishes), 'names' => array_column($dishes, 'name')],
            'currency' => 'GHS',
            'period' => null,
            'sources' => [['type' => 'local_knowledge_base', 'description' => 'Shipped culinary reference set']],
            'basis' => ['Menu ideas come from the local culinary reference set, grounded with the restaurant menu.'],
            'assumptions' => [],
            'limitations' => $answer['limitations'] ?? ['Suggestions are advisory and need kitchen review.'],
            'warnings' => [],
        ];
    }

    /** @param array<string, mixed> $params */
    private function culinaryRecipe(array $params): array
    {
        $answer = $this->culinary->research((string) ($params['question'] ?? ''));
        $dish = $answer['dish'] ?? null;

        return [
            'status' => $dish === null ? 'insufficient_data' : 'ok',
            'answer' => (string) ($answer['summary'] ?? 'No recipe matched that dish.'),
            'figures' => $dish === null ? [] : ['dish' => $dish['name'], 'servings' => $dish['servings'], 'minutes' => $dish['total_minutes']],
            'currency' => 'GHS',
            'period' => null,
            'sources' => [['type' => 'local_knowledge_base', 'description' => 'Shipped culinary reference set']],
            'basis' => ['Recipe details come from the local culinary reference set.'],
            'assumptions' => [],
            'limitations' => $answer['limitations'] ?? ['Confirm ingredients, quantities and allergens in the kitchen before service.'],
            'warnings' => [],
        ];
    }
}
