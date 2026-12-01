<?php

namespace App\Services\Intelligence;

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Services\Intelligence\Support\IntelligenceSupport;
use App\Services\Inventory\Decimal;
use App\Services\Recipes\RecipeCostingService;
use App\Services\Reporting\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Phase 27 — menu planning assistance.
 *
 * Reads observed menu demand, approved recipe cost estimates, ingredient
 * availability and recorded allergen statements. Every suggestion is advisory:
 * nothing here publishes a menu, changes a price, edits a recipe, introduces an
 * ingredient or removes an allergen or dietary warning.
 *
 * Approved ingredient substitutions are not modelled by the accepted platform,
 * so no substitution is recommended.
 */
class MenuPlanningInsightService
{
    private const MAX_COSTED_ITEMS = 200;

    public function __construct(private readonly RecipeCostingService $costing) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function build(array $input): array
    {
        $period = ReportPeriod::fromRequest($input);
        $timezone = (string) config('app.timezone', 'Africa/Accra');

        $sales = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
            ->whereBetween('orders.created_at', [$period->startDateTime(), $period->endDateTime()])
            ->whereNotNull('order_items.menu_item_id')
            ->select(
                'order_items.menu_item_id',
                DB::raw('SUM(order_items.quantity) as quantity'),
                DB::raw('SUM(order_items.line_total) as revenue'),
                DB::raw('COUNT(DISTINCT orders.id) as orders'),
            )
            ->groupBy('order_items.menu_item_id')
            ->get()
            ->keyBy('menu_item_id');

        // Group by calendar day with a driver-neutral DATE() and derive the
        // weekday in PHP, so SQLite and MySQL return identical results.
        $weekday = [];
        $dailyRows = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
            ->whereBetween('orders.created_at', [$period->startDateTime(), $period->endDateTime()])
            ->selectRaw('DATE(orders.created_at) as day, SUM(order_items.quantity) as quantity')
            ->groupBy(DB::raw('DATE(orders.created_at)'))
            ->get();

        foreach ($dailyRows as $dailyRow) {
            $day = CarbonImmutable::parse((string) $dailyRow->day);
            $label = $day->format('l');
            $weekday[$label] = ($weekday[$label] ?? 0) + (int) $dailyRow->quantity;
        }

        $menuItems = MenuItem::query()
            ->where('is_available', true)
            ->with('category:id,name')
            ->orderBy('name')
            ->get();

        $recipes = Recipe::query()
            ->whereNotNull('menu_item_id')
            ->whereNotNull('current_version_id')
            ->where('status', '!=', Recipe::STATUS_ARCHIVED)
            ->with(['currentVersion.ingredients.item.baseUnit', 'currentVersion.ingredients.unit'])
            ->get()
            ->keyBy('menu_item_id');

        $stockIds = [];
        foreach ($recipes as $recipe) {
            foreach ($recipe->currentVersion?->ingredients ?? [] as $ingredient) {
                $stockIds[$ingredient->stock_item_id] = true;
            }
        }

        $balances = StockBalance::query()
            ->whereIn('stock_item_id', array_keys($stockIds))
            ->select('stock_item_id', DB::raw('SUM(quantity) as quantity'))
            ->groupBy('stock_item_id')
            ->pluck('quantity', 'stock_item_id');

        $stockItems = StockItem::query()
            ->whereIn('id', array_keys($stockIds))
            ->get(['id', 'name', 'minimum_stock_quantity', 'base_unit_id'])
            ->keyBy('id');

        $items = [];
        $costed = 0;
        $incompleteCosts = 0;

        foreach ($menuItems as $menuItem) {
            $row = $sales->get($menuItem->id);
            $recipe = $recipes->get($menuItem->id);
            $quantity = $row ? (int) $row->quantity : 0;
            $revenue = $row ? Decimal::money($row->revenue) : '0.00';

            $cost = null;
            if ($recipe && $recipe->currentVersion && $recipe->currentVersion->status === RecipeVersion::STATUS_APPROVED && $costed < self::MAX_COSTED_ITEMS) {
                $estimate = $this->costing->estimate($recipe->currentVersion);
                $costed++;
                if ($estimate['status'] !== 'complete') {
                    $incompleteCosts++;
                }
                $cost = [
                    'status' => $estimate['status'],
                    'cost_per_portion' => $estimate['cost_per_portion'],
                    'menu_price' => $estimate['menu_price'],
                    'margin_amount' => $estimate['margin_amount'],
                    'margin_percentage' => $estimate['margin_percentage'],
                    'food_cost_percentage' => $estimate['food_cost_percentage'],
                    'missing_items' => array_slice($estimate['missing_items'], 0, 10),
                ];
            }

            $constraints = [];
            foreach ($recipe?->currentVersion?->ingredients ?? [] as $ingredient) {
                $stock = $stockItems->get($ingredient->stock_item_id);
                if (! $stock) {
                    continue;
                }
                $available = Decimal::quantity($balances[$stock->id] ?? '0');
                $minimum = $stock->minimum_stock_quantity;
                if (Decimal::compare($available, '0') <= 0
                    || ($minimum !== null && Decimal::compare($available, (string) $minimum) < 0)) {
                    $constraints[] = [
                        'stock_item_id' => $stock->id,
                        'name' => $stock->name,
                        'available' => $available,
                        'minimum' => $minimum === null ? null : Decimal::quantity($minimum),
                    ];
                }
            }

            $items[] = [
                'menu_item_id' => $menuItem->id,
                'name' => $menuItem->name,
                'category' => $menuItem->category?->name,
                'menu_price' => Decimal::money($menuItem->price),
                'quantity_sold' => $quantity,
                'revenue' => $revenue,
                'orders' => $row ? (int) $row->orders : 0,
                'recipe_reference' => $recipe?->reference,
                'recipe_version' => $recipe?->currentVersion?->version_number,
                'cost' => $cost,
                'allergens' => $recipe?->currentVersion?->contains_allergens,
                'allergens_verified' => $recipe?->currentVersion?->allergens_verified,
                'dietary_tags' => $recipe?->currentVersion?->dietary_tags,
                'ingredient_constraints' => $constraints,
            ];
        }

        $withSales = array_values(array_filter($items, fn (array $row): bool => $row['quantity_sold'] > 0));
        usort($withSales, fn (array $a, array $b): int => $b['quantity_sold'] <=> $a['quantity_sold']);

        $lowDemand = array_values(array_filter($items, fn (array $row): bool => $row['quantity_sold'] === 0));

        // A menu item with no approved recipe version carries a null cost, so the
        // margin list must skip it rather than dereference the null.
        $margins = array_values(array_filter($items, fn (array $row): bool => ($row['cost']['status'] ?? null) === 'complete' && ($row['cost']['margin_percentage'] ?? null) !== null));
        usort($margins, fn (array $a, array $b): int => (float) $b['cost']['margin_percentage'] <=> (float) $a['cost']['margin_percentage']);

        $constrained = [];
        foreach ($items as $item) {
            foreach ($item['ingredient_constraints'] as $constraint) {
                $constrained[$constraint['stock_item_id']] = $constraint + ['menu_item' => $item['name']];
            }
        }

        $suggestions = [];

        foreach (array_slice($margins, 0, 3) as $item) {
            $suggestions[] = [
                'type' => 'promote_high_margin',
                'menu_item_id' => $item['menu_item_id'],
                'message' => "{$item['name']} has an estimated gross margin of {$item['cost']['margin_percentage']}%. Consider promoting it where ingredients are available.",
                'basis' => 'Recorded sales, approved recipe cost estimate and menu price.',
            ];
        }

        foreach (array_slice($lowDemand, 0, 3) as $item) {
            $suggestions[] = [
                'type' => 'review_low_demand',
                'menu_item_id' => $item['menu_item_id'],
                'message' => "{$item['name']} recorded no sales in this period. Review whether it still belongs on the menu.",
                'basis' => 'Delivered and completed orders in the selected period.',
            ];
        }

        foreach (array_slice(array_values($constrained), 0, 3) as $constraint) {
            $suggestions[] = [
                'type' => 'ingredient_constraint',
                'menu_item_id' => null,
                'message' => "{$constraint['name']} is below its recorded minimum stock or unavailable, which constrains {$constraint['menu_item']}.",
                'basis' => 'Stock balances and minimum stock thresholds.',
            ];
        }

        if ($incompleteCosts > 0) {
            $suggestions[] = [
                'type' => 'incomplete_cost',
                'menu_item_id' => null,
                'message' => "{$incompleteCosts} menu item(s) have an incomplete recipe cost because at least one ingredient has no verified cost. Margin is not calculated for them.",
                'basis' => 'Phase 22 recipe costing.',
            ];
        }

        $warnings = [];
        if ($sales->isEmpty()) {
            $warnings[] = 'insufficient_historical_data';
        }
        if ($incompleteCosts > 0) {
            $warnings[] = 'incomplete_recipe_cost';
        }

        return [
            'generated_at' => CarbonImmutable::now($timezone)->toDateTimeString(),
            'period' => $period->meta(),
            'items' => $items,
            'insights' => [
                'top_sellers' => array_slice($withSales, 0, 5),
                'low_demand' => array_slice($lowDemand, 0, 10),
                'best_margins' => array_slice($margins, 0, 5),
                'lowest_margins' => array_slice(array_reverse($margins), 0, 5),
                'constrained_ingredients' => array_values($constrained),
                'weekday_demand' => $weekday,
            ],
            'suggestions' => $suggestions,
            'warnings' => IntelligenceSupport::warnings($warnings),
            'limitations' => [
                'Approved ingredient substitutions are not modelled by the platform, so no substitution is suggested.',
                'No menu is published, no price is changed and no recipe is edited here.',
                'Allergen and dietary statements come from the approved recipe version and are never removed or altered.',
                'Gross margin is an estimate from recipe cost and menu price; it is not an accounting profit figure.',
            ],
        ];
    }
}
