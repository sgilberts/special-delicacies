<?php

namespace App\Services\Recipes;

use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Recipe;
use App\Models\RecipeCostSnapshot;
use App\Models\RecipeVersion;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\StockUnit;
use App\Models\User;
use App\Services\Inventory\Decimal;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Support\Facades\DB;

/**
 * Phase 22 — estimated recipe costing.
 *
 * R8: the cost of an ingredient is the latest accepted goods-receipt unit cost,
 * converted to the item's base unit, falling back to the most recent approved
 * purchase-order line price. With neither, the ingredient has no verified cost.
 *
 * R9: a snapshot carries one currency and never sums across currencies; no tax,
 * freight or overhead is allocated.
 *
 * R10: a snapshot is written on approval and on explicit recalculation only.
 * R16: figures are labelled estimates and no menu price is ever written.
 */
class RecipeCostingService
{
    public const MENU_CURRENCY = 'GHS';

    public function __construct(private readonly StockLedgerService $ledger) {}

    /**
     * @return array{status:string,currency:string,batch_cost:?string,portion_count:?int,
     *               cost_per_portion:?string,menu_price:?string,margin_amount:?string,
     *               margin_percentage:?string,food_cost_percentage:?string,
     *               lines:array,missing_items:array}
     */
    public function estimate(RecipeVersion $version): array
    {
        $version->loadMissing(['ingredients.item.baseUnit', 'ingredients.unit', 'recipe.menuItem']);

        $lines = [];
        $missing = [];

        foreach ($version->ingredients as $ingredient) {
            $item = $ingredient->item;

            if (! $item) {
                $missing[] = ['stock_item_id' => $ingredient->stock_item_id, 'reason' => 'Stock item not found'];
                continue;
            }

            $source = $this->costSource($item);

            if ($source === null) {
                $missing[] = [
                    'stock_item_id' => $item->id,
                    'name' => $item->name,
                    'reason' => 'No accepted goods receipt or approved purchase-order price',
                ];
                continue;
            }

            $oneUnitInBase = $this->ledger->toBaseQuantity($item, $source['unit'], 1);
            $costPerBase = Decimal::div($source['unit_cost'], $oneUnitInBase, 8);
            $lineCost = Decimal::mul($ingredient->base_quantity, $costPerBase, 8);

            $lines[] = [
                'stock_item_id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity' => (string) $ingredient->quantity,
                'unit' => $ingredient->unit?->code,
                'base_quantity' => (string) $ingredient->base_quantity,
                'base_unit' => $item->baseUnit?->code,
                'source' => $source['source'],
                'source_reference' => $source['reference'],
                'source_unit_cost' => Decimal::round($source['unit_cost'], 4),
                'source_unit' => $source['unit']->code,
                'cost_per_base_unit' => Decimal::round($costPerBase, 6),
                'line_cost' => Decimal::money($lineCost),
                'currency' => $source['currency'],
            ];
        }

        $currencies = array_values(array_unique(array_column($lines, 'currency')));
        $currency = $currencies[0] ?? self::MENU_CURRENCY;

        if (count($currencies) > 1) {
            foreach ($lines as $index => $line) {
                if ($line['currency'] !== $currency) {
                    $missing[] = [
                        'stock_item_id' => $line['stock_item_id'],
                        'name' => $line['name'],
                        'reason' => "Cost is in {$line['currency']} and cannot be combined with {$currency}",
                    ];
                    unset($lines[$index]);
                }
            }
            $lines = array_values($lines);
        }

        $complete = $missing === [] && $lines !== [];

        $batchCost = null;
        $costPerPortion = null;

        if ($complete) {
            $total = '0';
            foreach ($lines as $line) {
                $total = Decimal::add($total, $line['line_cost'], 6);
            }
            $batchCost = Decimal::money($total);

            if ($version->portion_count !== null && $version->portion_count > 0) {
                $costPerPortion = Decimal::money(Decimal::div($batchCost, $version->portion_count, 6));
            }
        }

        $menuPrice = null;
        $marginAmount = null;
        $marginPercentage = null;
        $foodCostPercentage = null;

        $menuItem = $version->recipe?->menuItem;

        if ($complete
            && $costPerPortion !== null
            && $currency === self::MENU_CURRENCY
            && $menuItem !== null
            && Decimal::compare($menuItem->price, '0') > 0) {
            $menuPrice = Decimal::money($menuItem->price);
            $marginAmount = Decimal::money(Decimal::sub($menuPrice, $costPerPortion, 6));
            $marginPercentage = Decimal::round(Decimal::mul(Decimal::div($marginAmount, $menuPrice, 8), 100, 8), 2);
            $foodCostPercentage = Decimal::round(Decimal::mul(Decimal::div($costPerPortion, $menuPrice, 8), 100, 8), 2);
        }

        return [
            'status' => $complete ? RecipeCostSnapshot::STATUS_COMPLETE : RecipeCostSnapshot::STATUS_INCOMPLETE,
            'currency' => $currency,
            'batch_cost' => $batchCost,
            'portion_count' => $version->portion_count,
            'cost_per_portion' => $costPerPortion,
            'menu_price' => $menuPrice,
            'margin_amount' => $marginAmount,
            'margin_percentage' => $marginPercentage,
            'food_cost_percentage' => $foodCostPercentage,
            'lines' => $lines,
            'missing_items' => $missing,
        ];
    }

    public function snapshot(RecipeVersion $version, User $actor, string $reason): RecipeCostSnapshot
    {
        $estimate = $this->estimate($version);

        return RecipeCostSnapshot::create([
            'recipe_version_id' => $version->id,
            'reason' => $reason,
            'currency' => $estimate['currency'],
            'status' => $estimate['status'],
            'batch_cost' => $estimate['batch_cost'],
            'portion_count' => $estimate['portion_count'],
            'cost_per_portion' => $estimate['cost_per_portion'],
            'menu_price' => $estimate['menu_price'],
            'margin_amount' => $estimate['margin_amount'],
            'margin_percentage' => $estimate['margin_percentage'],
            'food_cost_percentage' => $estimate['food_cost_percentage'],
            'lines' => $estimate['lines'],
            'missing_items' => $estimate['missing_items'],
            'created_by' => $actor->id,
        ]);
    }

    /** The current estimate for the recipe's operationally current version. */
    public function current(Recipe $recipe): array
    {
        $version = $recipe->currentVersion ?? $recipe->versions()->first();

        if (! $version) {
            return [
                'status' => RecipeCostSnapshot::STATUS_INCOMPLETE,
                'message' => 'This recipe has no version yet.',
                'currency' => self::MENU_CURRENCY,
                'batch_cost' => null,
                'portion_count' => null,
                'cost_per_portion' => null,
                'menu_price' => null,
                'margin_amount' => null,
                'margin_percentage' => null,
                'food_cost_percentage' => null,
                'lines' => [],
                'missing_items' => [],
            ];
        }

        return $this->estimate($version) + ['recipe_version_id' => $version->id];
    }

    /**
     * @return array{unit_cost:string,unit:StockUnit,currency:string,source:string,reference:?string}|null
     */
    private function costSource(StockItem $item): ?array
    {
        $receiptMovement = StockMovement::query()
            ->where('stock_item_id', $item->id)
            ->where('movement_type', StockMovement::TYPE_GOODS_RECEIPT)
            ->whereNotNull('unit_cost')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first();

        if ($receiptMovement && $receiptMovement->unit_cost !== null) {
            $unit = StockUnit::query()->find($receiptMovement->unit_id);

            if ($unit) {
                $currency = 'GHS';

                if ($receiptMovement->source_type === 'goods_receipt' && $receiptMovement->source_id) {
                    $currency = GoodsReceipt::query()->with('purchaseOrder:id,currency')
                        ->find($receiptMovement->source_id)?->purchaseOrder?->currency ?? $currency;
                }

                return [
                    'unit_cost' => (string) $receiptMovement->unit_cost,
                    'unit' => $unit,
                    'currency' => $currency,
                    'source' => 'goods_receipt',
                    'reference' => $receiptMovement->source_reference,
                ];
            }
        }

        $line = PurchaseOrderLine::query()
            ->select('purchase_order_lines.*')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.purchase_order_id')
            ->where('purchase_order_lines.stock_item_id', $item->id)
            ->where('purchase_orders.status', PurchaseOrder::STATUS_APPROVED)
            ->orderByDesc('purchase_orders.approved_at')
            ->orderByDesc('purchase_order_lines.id')
            ->first();

        if ($line) {
            $unit = StockUnit::query()->find($line->unit_id);

            if ($unit) {
                return [
                    'unit_cost' => (string) $line->unit_price,
                    'unit' => $unit,
                    'currency' => $line->purchaseOrder?->currency ?? 'GHS',
                    'source' => 'purchase_order',
                    'reference' => $line->purchaseOrder?->reference,
                ];
            }
        }

        return null;
    }
}
