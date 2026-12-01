<?php

namespace App\Services\Recipes;

use App\Exceptions\InventoryRuleException;
use App\Models\IngredientRequirementLine;
use App\Models\IngredientRequirementRun;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductionJob;
use App\Models\ProductionJobItem;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\StockLocation;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Inventory\Decimal;
use App\Services\Inventory\ReferenceGenerator;
use App\Services\Procurement\DemandPlanningService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 22 — ingredient requirements from confirmed work.
 *
 * R11: only the statuses `DemandPlanningService` already defines are counted;
 * quotations, pending orders, cancelled orders and queued jobs are excluded and
 * the exclusion is reported.
 *
 * R18: availability is reported per location and a shortage is information only.
 * Nothing here reserves, transfers, requisitions or deducts stock.
 */
class IngredientRequirementService
{
    public function __construct(private readonly AuditService $audit) {}

    public function calculate(User $actor, ?string $from = null, ?string $to = null, ?int $locationId = null): IngredientRequirementRun
    {
        if ($from !== null && $to !== null && $from > $to) {
            throw new InventoryRuleException('The requirement window starts after it ends.');
        }

        $demand = $this->collectDemand($from, $to);
        $unresolved = $demand['unresolved'];
        $requirements = [];

        foreach ($demand['menu_items'] as $menuItemId => $entry) {
            $recipe = Recipe::query()
                ->forMenuItem((int) $menuItemId)
                ->whereNotNull('current_version_id')
                ->with(['currentVersion.ingredients.item.baseUnit', 'currentVersion.ingredients.unit', 'menuItem:id,name'])
                ->first();

            if (! $recipe || ! $recipe->currentVersion || $recipe->currentVersion->status !== RecipeVersion::STATUS_APPROVED) {
                $unresolved[] = [
                    'source' => $entry['entries'][0]['source'] ?? 'order',
                    'menu_item_id' => (int) $menuItemId,
                    'item_name' => $entry['name'],
                    'quantity' => (int) $entry['quantity'],
                    'reason' => 'No approved current recipe is linked to this menu item',
                ];
                continue;
            }

            $version = $recipe->currentVersion;

            if ($version->portion_count === null || $version->portion_count <= 0) {
                $unresolved[] = [
                    'source' => $entry['entries'][0]['source'] ?? 'order',
                    'menu_item_id' => (int) $menuItemId,
                    'item_name' => $entry['name'],
                    'quantity' => (int) $entry['quantity'],
                    'reason' => "Recipe {$recipe->reference} has no portion count, so portions cannot be scaled",
                ];
                continue;
            }

            foreach ($entry['entries'] as $demandLine) {
                $factor = Decimal::div((string) $demandLine['quantity'], (string) $version->portion_count, 8);

                foreach ($version->ingredients as $ingredient) {
                    $item = $ingredient->item;

                    if (! $item) {
                        continue;
                    }

                    $required = Decimal::quantity(Decimal::mul($ingredient->base_quantity, $factor, 8));

                    $requirements[$item->id]['item'] = $item;
                    $requirements[$item->id]['required'] = Decimal::add(
                        $requirements[$item->id]['required'] ?? '0',
                        $required,
                        6
                    );
                    $requirements[$item->id]['sources'][] = [
                        'source_type' => $demandLine['source'],
                        'reference' => $demandLine['reference'],
                        'menu_item' => $entry['name'],
                        'portions' => (int) $demandLine['quantity'],
                        'recipe_id' => $recipe->id,
                        'recipe_reference' => $recipe->reference,
                        'recipe_version_id' => $version->id,
                        'recipe_version_number' => $version->version_number,
                        'required_base_quantity' => $required,
                    ];
                }
            }
        }

        return DB::transaction(function () use ($actor, $requirements, $unresolved, $demand, $from, $to, $locationId): IngredientRequirementRun {
            $run = IngredientRequirementRun::create([
                'reference' => ReferenceGenerator::make('REQ'),
                'requested_by' => $actor->id,
                'window_from' => $from,
                'window_to' => $to,
                'unresolved' => $unresolved,
                'excluded' => [
                    'quotations',
                    'draft orders',
                    'unconfirmed (pending) orders',
                    'cancelled orders',
                    'unapproved (queued) production jobs',
                    'recipes without an approved current version',
                    'production lines whose frozen item name matches no menu item',
                ],
            ]);

            $summaryItems = [];

            foreach ($requirements as $itemId => $entry) {
                /** @var StockItem $item */
                $item = $entry['item'];
                $required = Decimal::quantity($entry['required']);
                $sources = $entry['sources'];

                $locations = $this->locationsFor($item, $locationId);
                $totalAvailable = '0';

                foreach ($locations as $location) {
                    $available = Decimal::quantity((string) StockBalance::query()
                        ->where('stock_item_id', $item->id)
                        ->where('stock_location_id', $location->id)
                        ->sum('quantity'));

                    $totalAvailable = Decimal::add($totalAvailable, $available, 6);
                    $shortage = Decimal::compare($required, $available) > 0
                        ? Decimal::quantity(Decimal::sub($required, $available, 6))
                        : '0.000';

                    IngredientRequirementLine::create([
                        'requirement_run_id' => $run->id,
                        'stock_item_id' => $item->id,
                        'stock_location_id' => $location->id,
                        'required_base_quantity' => $required,
                        'available_quantity' => $available,
                        'shortage_quantity' => $shortage,
                        'minimum_quantity' => $item->minimumAt($location->id),
                        'sources' => $sources,
                    ]);
                }

                $totalAvailable = Decimal::quantity($totalAvailable);

                $summaryItems[] = [
                    'stock_item_id' => $item->id,
                    'name' => $item->name,
                    'sku' => $item->sku,
                    'base_unit' => $item->baseUnit?->code,
                    'required_base_quantity' => $required,
                    'total_available' => $totalAvailable,
                    'overall_shortage' => Decimal::compare($required, $totalAvailable) > 0
                        ? Decimal::quantity(Decimal::sub($required, $totalAvailable, 6))
                        : '0.000',
                ];
            }

            $run->forceFill([
                'summary' => [
                    'confirmed_orders' => $demand['order_count'],
                    'approved_production_jobs' => $demand['job_count'],
                    'items' => count($summaryItems),
                    'unresolved' => count($unresolved),
                    'shortages' => count(array_filter($summaryItems, fn (array $row) => Decimal::compare($row['overall_shortage'], '0') > 0)),
                    'ingredients' => $summaryItems,
                ],
            ])->save();

            $this->audit->log($actor, 'recipes.requirements_calculated', "Calculated ingredient requirements {$run->reference}", $run, null, [
                'reference' => $run->reference,
                'items' => count($summaryItems),
                'unresolved' => count($unresolved),
            ]);

            return $run->refresh();
        });
    }

    /**
     * @return array{menu_items:array<int,array<string,mixed>>,unresolved:array,order_count:int,job_count:int}
     */
    private function collectDemand(?string $from, ?string $to): array
    {
        $menuItems = [];
        $unresolved = [];

        $orders = Order::query()
            ->whereIn('status', DemandPlanningService::CONFIRMED_ORDER_STATUSES);

        if ($from !== null) {
            $orders->where('created_at', '>=', $from);
        }

        if ($to !== null) {
            $orders->where('created_at', '<=', $to);
        }

        $orderCount = (clone $orders)->count();

        OrderItem::query()
            ->whereIn('order_id', (clone $orders)->select('id'))
            ->with('order:id,order_number')
            ->get()
            ->each(function (OrderItem $line) use (&$menuItems, &$unresolved): void {
                if ($line->menu_item_id === null) {
                    $unresolved[] = [
                        'source' => 'order',
                        'reference' => $line->order?->order_number,
                        'item_name' => $line->item_name,
                        'quantity' => (int) $line->quantity,
                        'reason' => 'Order line is not linked to a menu item',
                    ];

                    return;
                }

                $this->accumulate($menuItems, (int) $line->menu_item_id, (string) $line->item_name, (int) $line->quantity, 'order', $line->order?->order_number);
            });

        $jobs = ProductionJob::query()
            ->whereIn('status', DemandPlanningService::APPROVED_PRODUCTION_STATUSES);

        if ($from !== null || $to !== null) {
            $jobs->where(function ($query) use ($from, $to): void {
                if ($from !== null) {
                    $query->where('fulfilment_date', '>=', substr($from, 0, 10));
                }
                if ($to !== null) {
                    $query->where('fulfilment_date', '<=', substr($to, 0, 10));
                }
            });
        }

        $jobCount = (clone $jobs)->count();

        $menuByName = MenuItem::query()->pluck('id', 'name');

        ProductionJobItem::query()
            ->whereIn('production_job_id', (clone $jobs)->select('id'))
            ->with('job:id,reference')
            ->get()
            ->each(function (ProductionJobItem $line) use (&$menuItems, &$unresolved, $menuByName): void {
                $menuItemId = $menuByName[$line->item_name] ?? null;

                if ($menuItemId === null) {
                    $unresolved[] = [
                        'source' => 'production_job',
                        'reference' => $line->job?->reference,
                        'item_name' => $line->item_name,
                        'quantity' => (int) $line->quantity,
                        'reason' => 'Production line name matches no menu item',
                    ];

                    return;
                }

                $this->accumulate($menuItems, (int) $menuItemId, $line->item_name, (int) $line->quantity, 'production_job', $line->job?->reference);
            });

        return [
            'menu_items' => $menuItems,
            'unresolved' => $unresolved,
            'order_count' => $orderCount,
            'job_count' => $jobCount,
        ];
    }

    private function accumulate(array &$menuItems, int $menuItemId, string $name, int $quantity, string $source, ?string $reference): void
    {
        if (! isset($menuItems[$menuItemId])) {
            $menuItems[$menuItemId] = [
                'name' => $name,
                'quantity' => 0,
                'entries' => [],
            ];
        }

        $menuItems[$menuItemId]['quantity'] += $quantity;
        $menuItems[$menuItemId]['entries'][] = [
            'source' => $source,
            'reference' => $reference,
            'quantity' => $quantity,
        ];
    }

    /** @return Collection<int, StockLocation> */
    private function locationsFor(StockItem $item, ?int $locationId): Collection
    {
        $query = StockLocation::query()->where('is_active', true);

        if ($locationId !== null) {
            $query->whereKey($locationId);
        }

        $eligible = $item->locationSettings()
            ->where('is_active', true)
            ->pluck('stock_location_id')
            ->all();

        if ($eligible !== []) {
            $query->whereIn('id', $eligible);
        }

        return $query->orderBy('name')->get();
    }
}
