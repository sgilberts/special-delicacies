<?php

namespace App\Services\Recipes;

use App\Exceptions\InventoryRuleException;
use App\Models\ProductionIngredientIssue;
use App\Models\ProductionJob;
use App\Models\RecipeVersion;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\StockUnit;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Inventory\Decimal;
use App\Services\Inventory\StockLedgerService;
use App\Services\Procurement\DemandPlanningService;
use Illuminate\Support\Facades\DB;

/**
 * Phase 22 (P22.7) — manual production ingredient issuing.
 *
 * R12: stock leaves the store only through the existing ledger, as a
 * `manual_issue` movement with an actor and a reason. Nothing is deducted
 * automatically at any status change.
 *
 * R13: an issue states the quantity it covers, and its own idempotency key means
 * a repeated submission returns the original issue instead of a second movement.
 */
class ProductionIngredientIssueService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly StockLedgerService $ledger,
    ) {}

    public function issue(User $actor, array $data): ProductionIngredientIssue
    {
        $key = trim((string) ($data['idempotency_key'] ?? ''));

        if ($key !== '') {
            $existing = ProductionIngredientIssue::query()->where('idempotency_key', $key)->first();

            if ($existing) {
                return $existing;
            }
        }

        /** @var ProductionJob|null $job */
        $job = ProductionJob::query()->find($data['production_job_id']);

        if (! $job) {
            throw new InventoryRuleException('The selected production job does not exist.');
        }

        if (! in_array($job->status, DemandPlanningService::APPROVED_PRODUCTION_STATUSES, true)) {
            throw new InventoryRuleException('Ingredients can only be issued to a production job the kitchen has accepted.');
        }

        /** @var RecipeVersion|null $version */
        $version = RecipeVersion::query()
            ->with(['recipe.menuItem', 'ingredients'])
            ->find($data['recipe_version_id']);

        if (! $version) {
            throw new InventoryRuleException('The selected recipe version does not exist.');
        }

        if ($version->status !== RecipeVersion::STATUS_APPROVED) {
            throw new InventoryRuleException('Only an approved recipe version can be issued.');
        }

        $ingredient = $version->ingredients->firstWhere('stock_item_id', (int) $data['stock_item_id']);

        if (! $ingredient) {
            throw new InventoryRuleException('The selected stock item is not an ingredient of this recipe version.');
        }

        /** @var StockItem|null $item */
        $item = StockItem::query()->find($data['stock_item_id']);

        if (! $item || ! $item->is_active) {
            throw new InventoryRuleException('The selected stock item is not available.');
        }

        /** @var StockUnit|null $unit */
        $unit = StockUnit::query()->find($data['unit_id']);

        if (! $unit) {
            throw new InventoryRuleException('The selected unit does not exist.');
        }

        $quantity = Decimal::of($data['quantity']);

        if (Decimal::compare($quantity, '0') <= 0) {
            throw new InventoryRuleException('An issue quantity must be greater than zero.');
        }

        $baseQuantity = $this->ledger->toBaseQuantity($item, $unit, $quantity);

        $this->assertWithinPlannedRequirement($job, $version, $ingredient, $baseQuantity);

        return DB::transaction(function () use ($actor, $data, $job, $version, $item, $unit, $quantity, $baseQuantity, $key): ProductionIngredientIssue {
            $movement = $this->ledger->postWithinTransaction([
                'item_id' => $item->id,
                'location_id' => $data['stock_location_id'],
                'batch_id' => $data['stock_batch_id'] ?? null,
                'movement_type' => StockMovement::TYPE_MANUAL_ISSUE,
                'quantity' => $quantity,
                'unit_id' => $unit->id,
                'reason' => "Issued {$item->name} to production job {$job->reference}",
                'source_type' => 'production_job',
                'source_id' => $job->id,
                'source_reference' => $job->reference,
                'idempotency_key' => $key !== '' ? $key : null,
            ], $actor);

            $issue = ProductionIngredientIssue::create([
                'production_job_id' => $job->id,
                'recipe_version_id' => $version->id,
                'stock_item_id' => $item->id,
                'stock_location_id' => $data['stock_location_id'],
                'stock_batch_id' => $data['stock_batch_id'] ?? null,
                'quantity' => Decimal::quantity($quantity),
                'unit_id' => $unit->id,
                'base_quantity' => $baseQuantity,
                'movement_id' => $movement->id,
                'idempotency_key' => $key !== '' ? $key : (string) \Illuminate\Support\Str::uuid(),
                'issued_by' => $actor->id,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->audit->log($actor, 'recipes.ingredient_issued', "Issued {$item->name} to {$job->reference}", $issue, null, [
                'movement_reference' => $movement->reference,
                'base_quantity' => $baseQuantity,
            ]);

            return $issue->refresh();
        });
    }

    /**
     * R12: validate against the planned requirement when one can be resolved.
     * A job line is matched by the frozen item name against the recipe's menu
     * item, which is the only link a production line carries.
     */
    private function assertWithinPlannedRequirement(ProductionJob $job, RecipeVersion $version, $ingredient, string $baseQuantity): void
    {
        $menuItemName = $version->recipe?->menuItem?->name;

        if ($menuItemName === null || $version->portion_count === null || $version->portion_count <= 0) {
            return;
        }

        $portions = (int) $job->items()->where('item_name', $menuItemName)->sum('quantity');

        if ($portions <= 0) {
            return;
        }

        $factor = Decimal::div((string) $portions, (string) $version->portion_count, 8);
        $planned = Decimal::mul($ingredient->base_quantity, $factor, 8);

        $alreadyIssued = (string) ProductionIngredientIssue::query()
            ->where('production_job_id', $job->id)
            ->where('recipe_version_id', $version->id)
            ->where('stock_item_id', $ingredient->stock_item_id)
            ->sum('base_quantity');

        $total = Decimal::add($alreadyIssued, $baseQuantity, 6);

        if (Decimal::compare($total, $planned) > 0) {
            $name = $ingredient->item?->name ?? 'this ingredient';
            $unit = $ingredient->item?->baseUnit?->code;

            throw new InventoryRuleException(
                "This issue would exceed the planned requirement for {$name}: planned "
                .Decimal::quantity($planned)." {$unit}, already issued "
                .Decimal::quantity($alreadyIssued)." {$unit}, requested "
                .Decimal::quantity($baseQuantity)." {$unit}."
            );
        }
    }
}
