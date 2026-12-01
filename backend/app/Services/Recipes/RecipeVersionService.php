<?php

namespace App\Services\Recipes;

use App\Exceptions\InventoryRuleException;
use App\Models\Recipe;
use App\Models\RecipeApproval;
use App\Models\RecipeCostSnapshot;
use App\Models\RecipeVersion;
use App\Models\StockItem;
use App\Models\StockUnit;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Inventory\Decimal;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Support\Facades\DB;

/**
 * Phase 22 — immutable, numbered recipe versions.
 *
 * R3: an approver may not be the version author or the submitter, even when they
 * hold both permissions. R4: an approved version is never edited; a change opens
 * a new draft version and applies prospectively.
 */
class RecipeVersionService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly StockLedgerService $ledger,
        private readonly RecipeCostingService $costing,
    ) {}

    /**
     * Create the next draft version. When `$copyFrom` is given its content is
     * copied as the starting point; the source version is never modified.
     */
    public function createDraft(Recipe $recipe, User $actor, ?RecipeVersion $copyFrom = null): RecipeVersion
    {
        if ($recipe->status === Recipe::STATUS_ARCHIVED) {
            throw new InventoryRuleException('This recipe is archived and cannot be versioned.');
        }

        $next = (int) $recipe->versions()->max('version_number') + 1;

        return DB::transaction(function () use ($recipe, $actor, $copyFrom, $next): RecipeVersion {
            $version = RecipeVersion::create([
                'recipe_id' => $recipe->id,
                'version_number' => $next,
                'status' => RecipeVersion::STATUS_DRAFT,
                'yield_quantity' => $copyFrom?->yield_quantity,
                'yield_unit_id' => $copyFrom?->yield_unit_id,
                'portion_count' => $copyFrom?->portion_count,
                'preparation_minutes' => $copyFrom?->preparation_minutes,
                'cooking_minutes' => $copyFrom?->cooking_minutes,
                'notes' => $copyFrom?->notes,
                'contains_allergens' => $copyFrom?->contains_allergens,
                'allergens_verified' => $copyFrom?->allergens_verified ?? false,
                'dietary_tags' => $copyFrom?->dietary_tags,
                'vegetarian_status' => $copyFrom?->vegetarian_status ?? RecipeVersion::TRI_STATE_UNKNOWN,
                'vegan_status' => $copyFrom?->vegan_status ?? RecipeVersion::TRI_STATE_UNKNOWN,
                'handling_notes' => $copyFrom?->handling_notes,
                'author_id' => $actor->id,
            ]);

            if ($copyFrom) {
                foreach ($copyFrom->ingredients as $ingredient) {
                    $version->ingredients()->create([
                        'stock_item_id' => $ingredient->stock_item_id,
                        'quantity' => $ingredient->quantity,
                        'unit_id' => $ingredient->unit_id,
                        'base_quantity' => $ingredient->base_quantity,
                        'preparation_note' => $ingredient->preparation_note,
                        'sort_order' => $ingredient->sort_order,
                    ]);
                }

                foreach ($copyFrom->steps as $step) {
                    $version->steps()->create([
                        'step_number' => $step->step_number,
                        'instruction' => $step->instruction,
                    ]);
                }
            }

            // A new draft becomes the newest version, so the recipe's lifecycle
            // status follows it. The approved current version is untouched.
            $recipe->forceFill(['status' => Recipe::STATUS_DRAFT])->save();

            $this->audit->log($actor, 'recipes.version_opened', "Opened version v{$version->version_number} of {$recipe->reference}", $version, null, [
                'version_number' => $version->version_number,
                'copied_from' => $copyFrom?->id,
            ]);

            return $version->refresh();
        });
    }

    /** Return the latest editable version, opening a draft when none exists. */
    public function editableVersion(Recipe $recipe, User $actor): RecipeVersion
    {
        $latest = $recipe->versions()->first();

        if ($latest && $latest->isEditable()) {
            return $latest;
        }

        if ($latest && $latest->status === RecipeVersion::STATUS_SUBMITTED) {
            throw new InventoryRuleException('This version is awaiting approval. It must be rejected before it can be edited.');
        }

        return $this->createDraft($recipe, $actor, $recipe->currentVersion);
    }

    public function saveDraft(RecipeVersion $version, User $actor, array $data): RecipeVersion
    {
        if (! $version->isEditable()) {
            throw new InventoryRuleException('Only a draft or rejected version can be edited.');
        }

        return DB::transaction(function () use ($version, $actor, $data): RecipeVersion {
            $old = $version->only(['yield_quantity', 'yield_unit_id', 'portion_count', 'allergens_verified']);

            $version->fill(array_filter([
                'yield_quantity' => $data['yield_quantity'] ?? null,
                'yield_unit_id' => $data['yield_unit_id'] ?? null,
                'portion_count' => $data['portion_count'] ?? null,
                'preparation_minutes' => $data['preparation_minutes'] ?? null,
                'cooking_minutes' => $data['cooking_minutes'] ?? null,
                'notes' => $data['notes'] ?? null,
                'vegetarian_status' => $data['vegetarian_status'] ?? null,
                'vegan_status' => $data['vegan_status'] ?? null,
                'handling_notes' => $data['handling_notes'] ?? null,
            ], fn ($value) => $value !== null));

            if (array_key_exists('contains_allergens', $data)) {
                $version->contains_allergens = $data['contains_allergens'] ?? [];
            }

            if (array_key_exists('allergens_verified', $data)) {
                $version->allergens_verified = (bool) $data['allergens_verified'];
            }

            if (array_key_exists('dietary_tags', $data)) {
                $version->dietary_tags = $data['dietary_tags'] ?? [];
            }

            if (array_key_exists('notes', $data) && $data['notes'] === null) {
                $version->notes = null;
            }

            if (array_key_exists('handling_notes', $data) && $data['handling_notes'] === null) {
                $version->handling_notes = null;
            }

            $version->save();

            if (array_key_exists('ingredients', $data)) {
                $this->syncIngredients($version, $data['ingredients'] ?? []);
            }

            if (array_key_exists('steps', $data)) {
                $this->syncSteps($version, $data['steps'] ?? []);
            }

            $this->audit->log($actor, 'recipes.version_saved', "Saved version v{$version->version_number}", $version, $old, $version->only(array_keys($old)));

            return $version->refresh();
        });
    }

    public function submit(RecipeVersion $version, User $actor): RecipeVersion
    {
        if (! in_array($version->status, [RecipeVersion::STATUS_DRAFT, RecipeVersion::STATUS_REJECTED], true)) {
            throw new InventoryRuleException('Only a draft or rejected version can be submitted.');
        }

        if ($version->ingredients()->count() === 0) {
            throw new InventoryRuleException('A recipe version needs at least one ingredient before it can be submitted.');
        }

        if ($version->yield_quantity === null || Decimal::compare($version->yield_quantity, '0') <= 0) {
            throw new InventoryRuleException('A yield quantity greater than zero is required before submission.');
        }

        if ($version->yield_unit_id === null) {
            throw new InventoryRuleException('A yield unit is required before submission.');
        }

        return DB::transaction(function () use ($version, $actor): RecipeVersion {
            $version->forceFill([
                'status' => RecipeVersion::STATUS_SUBMITTED,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
                'rejection_reason' => null,
            ])->save();

            RecipeApproval::create([
                'recipe_version_id' => $version->id,
                'action' => RecipeApproval::ACTION_SUBMITTED,
                'actor_id' => $actor->id,
            ]);

            $version->recipe->forceFill(['status' => Recipe::STATUS_SUBMITTED])->save();

            $this->audit->log($actor, 'recipes.version_submitted', "Submitted version v{$version->version_number}", $version);

            return $version->refresh();
        });
    }

    public function approve(RecipeVersion $version, User $actor, ?string $note = null): RecipeVersion
    {
        if ($version->status !== RecipeVersion::STATUS_SUBMITTED) {
            throw new InventoryRuleException('Only a submitted version can be approved.');
        }

        if ((int) $actor->id === (int) $version->author_id || (int) $actor->id === (int) $version->submitted_by) {
            throw new InventoryRuleException('A version cannot be approved by its author or submitter.');
        }

        return DB::transaction(function () use ($version, $actor, $note): RecipeVersion {
            $version->forceFill([
                'status' => RecipeVersion::STATUS_APPROVED,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ])->save();

            RecipeApproval::create([
                'recipe_version_id' => $version->id,
                'action' => RecipeApproval::ACTION_APPROVED,
                'actor_id' => $actor->id,
                'reason' => $note,
            ]);

            // R4: the approved version becomes current prospectively.
            $version->recipe->forceFill([
                'status' => Recipe::STATUS_APPROVED,
                'current_version_id' => $version->id,
            ])->save();

            // R10: freeze the estimated cost at approval.
            $this->costing->snapshot($version->refresh(), $actor, RecipeCostSnapshot::REASON_APPROVAL);

            $this->audit->log($actor, 'recipes.version_approved', "Approved version v{$version->version_number}", $version);

            return $version->refresh();
        });
    }

    public function reject(RecipeVersion $version, User $actor, string $reason): RecipeVersion
    {
        if ($version->status !== RecipeVersion::STATUS_SUBMITTED) {
            throw new InventoryRuleException('Only a submitted version can be rejected.');
        }

        if ((int) $actor->id === (int) $version->author_id || (int) $actor->id === (int) $version->submitted_by) {
            throw new InventoryRuleException('A version cannot be rejected by its author or submitter.');
        }

        if (trim($reason) === '') {
            throw new InventoryRuleException('A rejection reason is required.');
        }

        return DB::transaction(function () use ($version, $actor, $reason): RecipeVersion {
            $version->forceFill([
                'status' => RecipeVersion::STATUS_REJECTED,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ])->save();

            RecipeApproval::create([
                'recipe_version_id' => $version->id,
                'action' => RecipeApproval::ACTION_REJECTED,
                'actor_id' => $actor->id,
                'reason' => $reason,
            ]);

            // A rejected new version leaves the approved current version working.
            $version->recipe->forceFill([
                'status' => $version->recipe->current_version_id !== null
                    ? Recipe::STATUS_APPROVED
                    : Recipe::STATUS_REJECTED,
            ])->save();

            $this->audit->log($actor, 'recipes.version_rejected', "Rejected version v{$version->version_number}", $version, null, [
                'reason' => $reason,
            ]);

            return $version->refresh();
        });
    }

    private function syncIngredients(RecipeVersion $version, array $ingredients): void
    {
        $version->ingredients()->delete();

        $seen = [];

        foreach ($ingredients as $ingredient) {
            $itemId = (int) $ingredient['stock_item_id'];

            if (isset($seen[$itemId])) {
                throw new InventoryRuleException('The same stock item cannot appear twice in one version.');
            }
            $seen[$itemId] = true;

            /** @var StockItem|null $item */
            $item = StockItem::query()->find($itemId);

            if (! $item) {
                throw new InventoryRuleException('A recipe ingredient references a stock item that does not exist.');
            }

            if (! $item->is_active) {
                throw new InventoryRuleException("{$item->name} is inactive and cannot be added to a recipe.");
            }

            /** @var StockUnit|null $unit */
            $unit = StockUnit::query()->find($ingredient['unit_id']);

            if (! $unit) {
                throw new InventoryRuleException('A recipe ingredient references a unit that does not exist.');
            }

            $quantity = Decimal::of($ingredient['quantity']);

            if (Decimal::compare($quantity, '0') <= 0) {
                throw new InventoryRuleException('An ingredient quantity must be greater than zero.');
            }

            $base = $this->ledger->toBaseQuantity($item, $unit, $quantity);

            $version->ingredients()->create([
                'stock_item_id' => $item->id,
                'quantity' => Decimal::quantity($quantity),
                'unit_id' => $unit->id,
                'base_quantity' => $base,
                'preparation_note' => $ingredient['preparation_note'] ?? null,
                'sort_order' => (int) ($ingredient['sort_order'] ?? 0),
            ]);
        }
    }

    private function syncSteps(RecipeVersion $version, array $steps): void
    {
        $version->steps()->delete();

        foreach (array_values($steps) as $index => $step) {
            $instruction = trim((string) ($step['instruction'] ?? ''));

            if ($instruction === '') {
                continue;
            }

            $version->steps()->create([
                'step_number' => $index + 1,
                'instruction' => $instruction,
            ]);
        }
    }
}
