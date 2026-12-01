<?php

namespace App\Services\Intelligence;

use App\Models\IntelligenceForecastRun;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductionJob;
use App\Models\ProductionJobItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\RecurringServiceOccurrence;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Intelligence\Forecast\TimeSeriesForecaster;
use App\Services\Intelligence\Support\IntelligenceSupport;
use App\Services\Inventory\Decimal;
use App\Services\Inventory\ReferenceGenerator;
use App\Services\Inventory\StockLedgerService;
use App\Services\Procurement\DemandPlanningService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Phase 27 — ingredient demand forecasting.
 *
 * Deterministic. Confirmed demand comes from approved production work and
 * confirmed recurring occurrences; expected demand comes from scheduled but
 * unconfirmed occurrences; forecast-only demand is the statistical expectation
 * beyond those commitments. The higher of commitments and statistical
 * expectation is used per menu item so the same portion is never counted twice.
 *
 * Gross requirement, usable stock, committed stock, incoming stock and the
 * additional purchasing requirement are reported separately. Committed stock is
 * already inside the gross requirement and is never subtracted from available
 * stock a second time.
 */
class IngredientDemandForecastService
{
    public function __construct(
        private readonly TimeSeriesForecaster $forecaster,
        private readonly StockLedgerService $ledger,
        private readonly AuditService $audit,
    ) {}

    /**
     * Build a forecast and store the run for later comparison.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function generate(User $actor, array $input): array
    {
        $result = $this->build($input);

        $run = IntelligenceForecastRun::create([
            'reference' => ReferenceGenerator::make('INT'),
            'domain' => IntelligenceForecastRun::DOMAIN_INGREDIENT,
            'method' => $result['forecast']['method'],
            'horizon_days' => $result['window']['horizon_days'],
            'generated_by' => $actor->id,
            'parameters' => [
                'location_id' => $result['window']['location_id'],
                'history_days' => $result['history']['days'],
            ],
            'summary' => [
                'forecast_meals' => $result['demand']['forecast_meals'],
                'confirmed_meals' => $result['demand']['confirmed_meals'],
                'ingredients' => count($result['ingredients']),
                'purchasing_items' => $result['summary']['purchasing_items'],
                'unresolved' => count($result['unresolved']),
            ],
            'warnings' => $result['warnings'],
            'accuracy' => $result['forecast']['backtest'],
            'data_freshness' => $result['data_freshness'],
        ]);

        $this->audit->log(
            $actor,
            'intelligence.ingredient_forecast_generated',
            "Generated ingredient demand forecast {$run->reference}",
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
     * Pure calculation, safe to call from other intelligence services.
     *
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
        $locationId = isset($input['location_id']) && $input['location_id'] !== null && $input['location_id'] !== ''
            ? (int) $input['location_id']
            : null;

        $historyFrom = $today->subDays($historyDays);
        $historyTo = $today->subDay();
        $windowFrom = $today;
        $windowTo = $today->addDays($horizon - 1);

        $warnings = ['unconfirmed_demand_excluded'];
        $unresolved = [];

        $historyRows = $this->productionHistory($historyFrom, $historyTo);

        if ($historyRows->isEmpty()) {
            $historyRows = $this->orderHistory($historyFrom, $historyTo);
        }

        $series = $this->forecaster->buildDailySeries($historyFrom, $historyTo, $historyRows);
        $forecast = $this->forecaster->forecast($series, $today, $horizon);

        if ($forecast['status'] !== 'ok') {
            $warnings[] = 'insufficient_historical_data';
        }

        $mix = $this->menuMix($historyFrom, $historyTo);
        $menuPortions = $this->menuPortions($mix, (float) $forecast['total'], $windowFrom, $windowTo, $unresolved);

        if ($unresolved !== []) {
            $warnings[] = 'unresolved_menu_item';
        }

        $ingredients = [];
        $this->explodeIntoIngredients($menuPortions, $ingredients, $unresolved, $warnings);

        $ingredients = $this->attachStockPosition($ingredients, $locationId, $windowTo, $warnings);
        $ingredients = array_values($ingredients);
        usort($ingredients, function (array $a, array $b): int {
            $compare = Decimal::compare($b['purchasing_requirement'], $a['purchasing_requirement']);

            return $compare !== 0 ? $compare : strcmp($a['name'], $b['name']);
        });

        $confirmedMeals = array_sum(array_map(fn (array $row): float => $row['confirmed'], $menuPortions));
        $expectedMeals = array_sum(array_map(fn (array $row): float => $row['expected'], $menuPortions));
        $forecastOnlyMeals = array_sum(array_map(fn (array $row): float => $row['forecast_only'], $menuPortions));

        if ($confirmedMeals <= 0 && $expectedMeals <= 0) {
            $warnings[] = 'no_confirmed_future_demand';
        }

        if ($expectedMeals > 0) {
            $warnings[] = 'recurring_occurrences_unconfirmed';
        }

        $reliability = $forecast['reliability'];

        if ($confirmedMeals > 0 && $forecast['status'] !== 'ok') {
            $reliability = [
                'category' => 'low',
                'label' => 'Low reliability',
                'reason' => 'Confirmed commitments are reliable, but there is not enough history to forecast uncommitted demand.',
            ];
        }

        return [
            'generated_at' => CarbonImmutable::now($timezone)->toDateTimeString(),
            'window' => [
                'from' => $windowFrom->toDateString(),
                'to' => $windowTo->toDateString(),
                'horizon_days' => $horizon,
                'location_id' => $locationId,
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
                'reliability' => $reliability,
            ],
            'demand' => [
                'forecast_meals' => $forecast['total'],
                'confirmed_meals' => Decimal::quantity($confirmedMeals),
                'expected_meals' => Decimal::quantity($expectedMeals),
                'forecast_only_meals' => Decimal::quantity($forecastOnlyMeals),
                'menu_items' => array_values(array_map(fn (array $row): array => [
                    'menu_item_id' => $row['menu_item_id'],
                    'name' => $row['name'],
                    'share_percentage' => number_format($row['share'] * 100, 2, '.', ''),
                    'confirmed_portions' => Decimal::quantity($row['confirmed']),
                    'expected_portions' => Decimal::quantity($row['expected']),
                    'forecast_only_portions' => Decimal::quantity($row['forecast_only']),
                    'expected_total_portions' => Decimal::quantity($row['confirmed'] + $row['expected'] + $row['forecast_only']),
                ], $menuPortions)),
            ],
            'ingredients' => $ingredients,
            'summary' => [
                'ingredients' => count($ingredients),
                'purchasing_items' => count(array_filter($ingredients, fn (array $row): bool => Decimal::compare($row['purchasing_requirement'], '0') > 0)),
                'shortage_items' => count(array_filter($ingredients, fn (array $row): bool => Decimal::compare($row['purchasing_requirement'], '0') > 0)),
                'unresolved' => count($unresolved),
            ],
            'unresolved' => $unresolved,
            'warnings' => IntelligenceSupport::warnings($warnings),
            'data_freshness' => IntelligenceSupport::freshness($this->freshness()),
            'definitions' => $this->definitions(),
        ];
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function productionHistory(CarbonImmutable $from, CarbonImmutable $to)
    {
        return ProductionJobItem::query()
            ->join('production_jobs', 'production_jobs.id', '=', 'production_job_items.production_job_id')
            ->whereNotNull('production_jobs.completed_at')
            ->whereBetween('production_jobs.fulfilment_date', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->selectRaw('production_jobs.fulfilment_date as date, SUM(production_job_items.quantity) as value')
            ->groupBy('production_jobs.fulfilment_date')
            ->orderBy('production_jobs.fulfilment_date')
            ->get();
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function orderHistory(CarbonImmutable $from, CarbonImmutable $to)
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
            ->whereBetween('orders.created_at', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->selectRaw('DATE(orders.created_at) as date, SUM(order_items.quantity) as value')
            ->groupBy(DB::raw('DATE(orders.created_at)'))
            ->orderBy(DB::raw('DATE(orders.created_at)'))
            ->get();
    }

    /**
     * Historical share of each menu item.
     *
     * @return array<int, array{name:string,quantity:float}>
     */
    private function menuMix(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $menuByName = MenuItem::query()->pluck('id', 'name');
        $mix = [];

        $rows = ProductionJobItem::query()
            ->join('production_jobs', 'production_jobs.id', '=', 'production_job_items.production_job_id')
            ->whereNotNull('production_jobs.completed_at')
            ->whereBetween('production_jobs.fulfilment_date', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->select('production_job_items.item_name', DB::raw('SUM(production_job_items.quantity) as quantity'))
            ->groupBy('production_job_items.item_name')
            ->get();

        foreach ($rows as $row) {
            $menuItemId = $menuByName[$row->item_name] ?? null;
            if ($menuItemId === null) {
                continue;
            }
            $mix[(int) $menuItemId] = [
                'name' => (string) $row->item_name,
                'quantity' => ($mix[(int) $menuItemId]['quantity'] ?? 0.0) + (float) $row->quantity,
            ];
        }

        if ($mix !== []) {
            return $mix;
        }

        $orderRows = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
            ->whereBetween('orders.created_at', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->whereNotNull('order_items.menu_item_id')
            ->select('order_items.menu_item_id', 'order_items.item_name', DB::raw('SUM(order_items.quantity) as quantity'))
            ->groupBy('order_items.menu_item_id', 'order_items.item_name')
            ->get();

        foreach ($orderRows as $row) {
            $id = (int) $row->menu_item_id;
            $mix[$id] = [
                'name' => (string) $row->item_name,
                'quantity' => ($mix[$id]['quantity'] ?? 0.0) + (float) $row->quantity,
            ];
        }

        return $mix;
    }

    /**
     * Combine menu mix, confirmed commitments and the statistical expectation.
     *
     * @param  array<int, array{name:string,quantity:float}>  $mix
     * @param  array<int, array<string, mixed>>  $unresolved
     * @return array<int, array<string, mixed>>
     */
    private function menuPortions(array $mix, float $forecastMeals, CarbonImmutable $from, CarbonImmutable $to, array &$unresolved): array
    {
        $mixTotal = array_sum(array_column($mix, 'quantity'));
        $menuByName = MenuItem::query()->pluck('id', 'name');

        $confirmed = [];
        $expected = [];

        $productionRows = ProductionJobItem::query()
            ->join('production_jobs', 'production_jobs.id', '=', 'production_job_items.production_job_id')
            ->whereIn('production_jobs.status', DemandPlanningService::APPROVED_PRODUCTION_STATUSES)
            ->whereBetween('production_jobs.fulfilment_date', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->select('production_job_items.item_name', DB::raw('SUM(production_job_items.quantity) as quantity'))
            ->groupBy('production_job_items.item_name')
            ->get();

        foreach ($productionRows as $row) {
            $menuItemId = $menuByName[$row->item_name] ?? null;
            if ($menuItemId === null) {
                $unresolved[] = [
                    'source' => 'production_job',
                    'item_name' => $row->item_name,
                    'quantity' => (int) $row->quantity,
                    'reason' => 'Approved production line name matches no menu item',
                ];
                continue;
            }
            $confirmed[(int) $menuItemId] = ($confirmed[(int) $menuItemId] ?? 0.0) + (float) $row->quantity;
        }

        // Confirmed orders still awaiting fulfilment that have no production
        // record yet are real commitments. Orders already represented by
        // production work are excluded so the same portion is never counted
        // twice.
        Order::query()
            ->whereIn('status', DemandPlanningService::CONFIRMED_ORDER_STATUSES)
            ->whereDoesntHave('productionJobs')
            ->with(['items:id,order_id,menu_item_id,item_name,quantity'])
            ->get()
            ->each(function (Order $order) use (&$confirmed, &$unresolved): void {
                foreach ($order->items as $line) {
                    if ($line->menu_item_id === null) {
                        $unresolved[] = [
                            'source' => 'order',
                            'reference' => $order->order_number,
                            'item_name' => $line->item_name,
                            'quantity' => (int) $line->quantity,
                            'reason' => 'Order line is not linked to a menu item',
                        ];
                        continue;
                    }

                    $confirmed[(int) $line->menu_item_id] = ($confirmed[(int) $line->menu_item_id] ?? 0.0) + (float) $line->quantity;
                }
            });

        $occurrences = RecurringServiceOccurrence::query()
            ->whereBetween('service_date', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->whereNotIn('operational_status', [
                RecurringServiceOccurrence::OPERATIONAL_CANCELLED,
                RecurringServiceOccurrence::OPERATIONAL_MISSED,
            ])
            ->whereNotNull('menu_item_id')
            ->get(['menu_item_id', 'menu_name', 'planned_quantity', 'requested_quantity', 'confirmed_quantity', 'confirmation_status', 'reference']);

        foreach ($occurrences as $occurrence) {
            $quantity = (float) $occurrence->effectiveQuantity();
            if ($quantity <= 0) {
                continue;
            }

            if ($occurrence->isConfirmed()) {
                $confirmed[(int) $occurrence->menu_item_id] = ($confirmed[(int) $occurrence->menu_item_id] ?? 0.0) + $quantity;
            } else {
                $expected[(int) $occurrence->menu_item_id] = ($expected[(int) $occurrence->menu_item_id] ?? 0.0) + $quantity;
            }
        }

        $menuItemIds = array_values(array_unique(array_merge(
            array_keys($mix),
            array_keys($confirmed),
            array_keys($expected),
        )));

        $names = MenuItem::query()->whereIn('id', $menuItemIds)->pluck('name', 'id');
        $rows = [];

        foreach ($menuItemIds as $menuItemId) {
            $menuItemId = (int) $menuItemId;
            $share = $mixTotal > 0 ? (($mix[$menuItemId]['quantity'] ?? 0.0) / $mixTotal) : 0.0;
            $statistical = $forecastMeals * $share;
            $committed = ($confirmed[$menuItemId] ?? 0.0) + ($expected[$menuItemId] ?? 0.0);

            $rows[$menuItemId] = [
                'menu_item_id' => $menuItemId,
                'name' => $mix[$menuItemId]['name'] ?? ($names[$menuItemId] ?? 'Menu item #'.$menuItemId),
                'share' => $share,
                'confirmed' => $confirmed[$menuItemId] ?? 0.0,
                'expected' => $expected[$menuItemId] ?? 0.0,
                'forecast_only' => max(0.0, $statistical - $committed),
            ];
        }

        return $rows;
    }

    /**
     * Scale approved recipe versions by each demand bucket.
     *
     * @param  array<int, array<string, mixed>>  $menuPortions
     * @param  array<int, array<string, mixed>>  $ingredients
     * @param  array<int, array<string, mixed>>  $unresolved
     * @param  array<int, string>  $warnings
     */
    private function explodeIntoIngredients(array $menuPortions, array &$ingredients, array &$unresolved, array &$warnings): void
    {
        foreach ($menuPortions as $menuItemId => $entry) {
            $buckets = [
                'confirmed' => (float) $entry['confirmed'],
                'expected' => (float) $entry['expected'],
                'forecast_only' => (float) $entry['forecast_only'],
            ];

            if (array_sum($buckets) <= 0) {
                continue;
            }

            $recipe = Recipe::query()
                ->forMenuItem($menuItemId)
                ->whereNotNull('current_version_id')
                ->with(['currentVersion.ingredients.item.baseUnit', 'currentVersion.ingredients.unit'])
                ->first();

            if (! $recipe || ! $recipe->currentVersion || $recipe->currentVersion->status !== RecipeVersion::STATUS_APPROVED) {
                $unresolved[] = [
                    'source' => 'recipe',
                    'menu_item_id' => $menuItemId,
                    'item_name' => $entry['name'],
                    'reason' => 'No approved current recipe is linked to this menu item',
                ];
                $warnings[] = 'missing_approved_recipe';
                continue;
            }

            $version = $recipe->currentVersion;

            if ($version->portion_count === null || $version->portion_count <= 0) {
                $unresolved[] = [
                    'source' => 'recipe',
                    'menu_item_id' => $menuItemId,
                    'item_name' => $entry['name'],
                    'reason' => "Recipe {$recipe->reference} has no portion count",
                ];
                $warnings[] = 'missing_portion_count';
                continue;
            }

            foreach ($buckets as $bucket => $portions) {
                if ($portions <= 0) {
                    continue;
                }

                $factor = Decimal::div((string) $portions, (string) $version->portion_count, 8);

                foreach ($version->ingredients as $ingredient) {
                    $item = $ingredient->item;
                    if (! $item) {
                        continue;
                    }

                    $required = Decimal::quantity(Decimal::mul($ingredient->base_quantity, $factor, 8));

                    if (! isset($ingredients[$item->id])) {
                        $ingredients[$item->id] = [
                            'stock_item_id' => $item->id,
                            'name' => $item->name,
                            'sku' => $item->sku,
                            'base_unit' => $item->baseUnit?->code,
                            'confirmed_requirement' => '0.000',
                            'expected_requirement' => '0.000',
                            'forecast_only_requirement' => '0.000',
                            'gross_requirement' => '0.000',
                            'available_stock' => '0.000',
                            'committed_stock' => '0.000',
                            'incoming_stock' => '0.000',
                            'incoming_beyond_window' => '0.000',
                            'purchasing_requirement' => '0.000',
                            'minimum_stock' => null,
                            'below_minimum' => false,
                            'recipe_references' => [],
                            'sources' => [],
                            'warnings' => [],
                        ];
                    }

                    $key = $bucket === 'confirmed'
                        ? 'confirmed_requirement'
                        : ($bucket === 'expected' ? 'expected_requirement' : 'forecast_only_requirement');

                    $ingredients[$item->id][$key] = Decimal::add($ingredients[$item->id][$key], $required, 6);
                    $ingredients[$item->id]['recipe_references'][$recipe->id] = [
                        'recipe_id' => $recipe->id,
                        'reference' => $recipe->reference,
                        'version_number' => $version->version_number,
                        'menu_item' => $entry['name'],
                    ];
                    $ingredients[$item->id]['sources'][] = [
                        'menu_item_id' => $menuItemId,
                        'menu_item' => $entry['name'],
                        'demand_type' => $bucket,
                        'portions' => Decimal::quantity($portions),
                        'recipe_reference' => $recipe->reference,
                        'recipe_version_number' => $version->version_number,
                        'required_base_quantity' => $required,
                    ];
                }
            }
        }
    }

    /**
     * Attach stock, commitments and incoming purchases to each ingredient.
     *
     * @param  array<int, array<string, mixed>>  $ingredients
     * @param  array<int, string>  $warnings
     * @return array<int, array<string, mixed>>
     */
    private function attachStockPosition(array $ingredients, ?int $locationId, CarbonImmutable $windowTo, array &$warnings): array
    {
        if ($ingredients === []) {
            return [];
        }

        $itemIds = array_keys($ingredients);
        $items = StockItem::query()->whereIn('id', $itemIds)->with('baseUnit')->get()->keyBy('id');

        $locationIds = StockLocation::query()->where('is_active', true)->pluck('id')->all();
        if ($locationId !== null) {
            $locationIds = array_values(array_intersect($locationIds, [$locationId]));
        }

        $balances = StockBalance::query()
            ->whereIn('stock_item_id', $itemIds)
            ->whereIn('stock_location_id', $locationIds)
            ->select('stock_item_id', DB::raw('SUM(quantity) as quantity'))
            ->groupBy('stock_item_id')
            ->pluck('quantity', 'stock_item_id');

        $openLines = PurchaseOrderLine::query()
            ->whereIn('stock_item_id', $itemIds)
            ->whereHas('purchaseOrder', fn ($query) => $query->whereIn('status', [
                PurchaseOrder::STATUS_APPROVED,
                PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
            ]))
            ->with(['purchaseOrder:id,reference,status,expected_delivery_date', 'unit'])
            ->get();

        $incoming = [];
        $incomingBeyond = [];
        $missingDeliveryDate = false;
        $conversionFailed = false;

        foreach ($openLines as $line) {
            $item = $items->get((int) $line->stock_item_id);
            if (! $item || ! $line->unit) {
                $conversionFailed = true;
                continue;
            }

            $remaining = Decimal::sub($line->quantity, $line->received_quantity, 3);
            if (Decimal::compare($remaining, '0') <= 0) {
                continue;
            }

            try {
                $base = $this->ledger->toBaseQuantity($item, $line->unit, $remaining);
            } catch (\Throwable) {
                $conversionFailed = true;
                continue;
            }

            $expected = $line->purchaseOrder?->expected_delivery_date;
            if ($expected === null) {
                $missingDeliveryDate = true;
                $incoming[$item->id] = Decimal::add($incoming[$item->id] ?? '0', $base, 6);
                continue;
            }

            $expectedDate = CarbonImmutable::parse($expected)->startOfDay();
            if ($expectedDate->lessThanOrEqualTo($windowTo)) {
                $incoming[$item->id] = Decimal::add($incoming[$item->id] ?? '0', $base, 6);
            } else {
                $incomingBeyond[$item->id] = Decimal::add($incomingBeyond[$item->id] ?? '0', $base, 6);
            }
        }

        if ($missingDeliveryDate) {
            $warnings[] = 'incoming_without_delivery_date';
        }
        if ($conversionFailed) {
            $warnings[] = 'missing_unit_conversion';
        }

        foreach ($ingredients as $itemId => $row) {
            $item = $items->get($itemId);
            $available = Decimal::quantity($balances[$itemId] ?? '0');
            $incomingQuantity = Decimal::quantity($incoming[$itemId] ?? '0');

            if (! $item || ! isset($balances[$itemId])) {
                $ingredients[$itemId]['warnings'][] = 'no_stock_record';
            }

            $gross = Decimal::add(
                Decimal::add($row['confirmed_requirement'], $row['expected_requirement'], 6),
                $row['forecast_only_requirement'],
                6,
            );

            $purchasing = Decimal::sub(Decimal::sub($gross, $available, 6), $incomingQuantity, 6);
            if (Decimal::compare($purchasing, '0') < 0) {
                $purchasing = '0';
            }

            $minimum = $item?->minimum_stock_quantity;
            $belowMinimum = $minimum !== null
                && Decimal::compare(Decimal::add($available, $incomingQuantity, 6), (string) $minimum) < 0;

            $ingredients[$itemId]['gross_requirement'] = Decimal::quantity($gross);
            $ingredients[$itemId]['available_stock'] = $available;
            // The confirmed requirement is already inside the gross figure; it is
            // reported for transparency and never subtracted a second time.
            $ingredients[$itemId]['committed_stock'] = $row['confirmed_requirement'];
            $ingredients[$itemId]['incoming_stock'] = $incomingQuantity;
            $ingredients[$itemId]['incoming_beyond_window'] = Decimal::quantity($incomingBeyond[$itemId] ?? '0');
            $ingredients[$itemId]['purchasing_requirement'] = Decimal::quantity($purchasing);
            $ingredients[$itemId]['minimum_stock'] = $minimum === null ? null : Decimal::quantity($minimum);
            $ingredients[$itemId]['below_minimum'] = $belowMinimum;
            $ingredients[$itemId]['recipe_references'] = array_values($row['recipe_references']);
            $ingredients[$itemId]['warnings'] = array_values(array_unique($row['warnings']));
        }

        return $ingredients;
    }

    /** @return array<string, array{label:string,latest:?string}> */
    private function freshness(): array
    {
        return [
            'production' => [
                'label' => 'Completed production work',
                'latest' => ProductionJob::query()->whereNotNull('completed_at')->max('completed_at'),
            ],
            'orders' => [
                'label' => 'Orders',
                'latest' => Order::query()->max('updated_at'),
            ],
            'stock' => [
                'label' => 'Stock balances',
                'latest' => StockBalance::query()->max('last_movement_at'),
            ],
            'recurring' => [
                'label' => 'Recurring service occurrences',
                'latest' => RecurringServiceOccurrence::query()->max('updated_at'),
            ],
            'recipes' => [
                'label' => 'Approved recipes',
                'latest' => RecipeVersion::query()->where('status', RecipeVersion::STATUS_APPROVED)->max('approved_at'),
            ],
            'purchasing' => [
                'label' => 'Purchase orders',
                'latest' => PurchaseOrder::query()->max('updated_at'),
            ],
        ];
    }

    /** @return list<array{key:string,definition:string}> */
    private function definitions(): array
    {
        return [
            ['key' => 'confirmed_demand', 'definition' => 'Approved production work inside the window, confirmed recurring occurrences, and confirmed orders still awaiting fulfilment that have no production record yet.'],
            ['key' => 'expected_demand', 'definition' => 'Scheduled recurring service occurrences that are not yet confirmed. Advisory, not guaranteed.'],
            ['key' => 'forecast_only_demand', 'definition' => 'Statistical expectation beyond confirmed and expected commitments, from the documented forecast method.'],
            ['key' => 'gross_requirement', 'definition' => 'Confirmed + expected + forecast-only ingredient requirement in the item base unit.'],
            ['key' => 'available_stock', 'definition' => 'Sum of recorded stock balances at active locations (optionally one location).'],
            ['key' => 'committed_stock', 'definition' => 'The part of gross requirement already committed by confirmed demand. Reported for transparency; already included in gross.'],
            ['key' => 'incoming_stock', 'definition' => 'Remaining quantity on approved or partially received purchase orders expected inside the window.'],
            ['key' => 'purchasing_requirement', 'definition' => 'max(0, gross requirement − available stock − incoming stock). Advisory only.'],
        ];
    }
}
