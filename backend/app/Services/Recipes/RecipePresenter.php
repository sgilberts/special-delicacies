<?php

namespace App\Services\Recipes;

use App\Models\IngredientRequirementLine;
use App\Models\IngredientRequirementRun;
use App\Models\ProductionIngredientIssue;
use App\Models\Recipe;
use App\Models\RecipeCostSnapshot;
use App\Models\RecipeVersion;

/** Phase 22 — one place that shapes recipe API payloads. */
class RecipePresenter
{
    public function recipe(Recipe $recipe, bool $showCost): array
    {
        $current = $recipe->currentVersion;

        return [
            'id' => $recipe->id,
            'reference' => $recipe->reference,
            'name' => $recipe->name,
            'description' => $recipe->description,
            'status' => $recipe->status,
            'status_label' => Recipe::STATUS_LABELS[$recipe->status] ?? $recipe->status,
            'is_active' => $recipe->isActive(),
            'category_id' => $recipe->recipe_category_id,
            'category' => $recipe->category?->name,
            'menu_item_id' => $recipe->menu_item_id,
            'menu_item' => $recipe->menuItem ? [
                'id' => $recipe->menuItem->id,
                'name' => $recipe->menuItem->name,
                'price' => (string) $recipe->menuItem->price,
            ] : null,
            'current_version' => $current ? [
                'id' => $current->id,
                'version_number' => $current->version_number,
                'status' => $current->status,
                'ingredients_count' => $current->ingredients_count ?? $current->ingredients()->count(),
            ] : null,
            'versions_count' => $recipe->versions_count ?? $recipe->versions()->count(),
            'archived_at' => $recipe->archived_at?->toIso8601String(),
            'archive_reason' => $recipe->archive_reason,
            'created_at' => $recipe->created_at?->toIso8601String(),
            'can_view_costs' => $showCost,
        ];
    }

    public function version(RecipeVersion $version): array
    {
        return [
            'id' => $version->id,
            'recipe_id' => $version->recipe_id,
            'version_number' => $version->version_number,
            'status' => $version->status,
            'status_label' => RecipeVersion::STATUS_LABELS[$version->status] ?? $version->status,
            'yield_quantity' => $version->yield_quantity === null ? null : (string) $version->yield_quantity,
            'yield_unit_id' => $version->yield_unit_id,
            'yield_unit' => $version->yieldUnit?->code,
            'portion_count' => $version->portion_count,
            'preparation_minutes' => $version->preparation_minutes,
            'cooking_minutes' => $version->cooking_minutes,
            'notes' => $version->notes,
            'contains_allergens' => $version->contains_allergens ?? [],
            'allergens_verified' => $version->allergens_verified,
            'allergen_statement' => $version->allergenStatement(),
            'dietary_tags' => $version->dietary_tags ?? [],
            'vegetarian_status' => $version->vegetarian_status,
            'vegan_status' => $version->vegan_status,
            'handling_notes' => $version->handling_notes,
            'author' => $version->author?->only(['id', 'name']),
            'submitted_by' => $version->submitter?->only(['id', 'name']),
            'submitted_at' => $version->submitted_at?->toIso8601String(),
            'approved_by' => $version->approver?->only(['id', 'name']),
            'approved_at' => $version->approved_at?->toIso8601String(),
            'rejected_by' => $version->rejecter?->only(['id', 'name']),
            'rejected_at' => $version->rejected_at?->toIso8601String(),
            'rejection_reason' => $version->rejection_reason,
            'ingredients' => $version->ingredients->map(fn ($ingredient) => [
                'id' => $ingredient->id,
                'stock_item_id' => $ingredient->stock_item_id,
                'item' => $ingredient->item?->only(['id', 'sku', 'name']),
                'base_unit' => $ingredient->item?->baseUnit?->code,
                'quantity' => (string) $ingredient->quantity,
                'unit_id' => $ingredient->unit_id,
                'unit' => $ingredient->unit?->code,
                'base_quantity' => (string) $ingredient->base_quantity,
                'preparation_note' => $ingredient->preparation_note,
                'sort_order' => $ingredient->sort_order,
            ])->all(),
            'steps' => $version->steps->map(fn ($step) => [
                'id' => $step->id,
                'step_number' => $step->step_number,
                'instruction' => $step->instruction,
            ])->all(),
            'approvals' => $version->approvals->map(fn ($approval) => [
                'action' => $approval->action,
                'actor' => $approval->actor?->name,
                'reason' => $approval->reason,
                'created_at' => $approval->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    public function snapshot(RecipeCostSnapshot $snapshot): array
    {
        return [
            'id' => $snapshot->id,
            'recipe_version_id' => $snapshot->recipe_version_id,
            'reason' => $snapshot->reason,
            'currency' => $snapshot->currency,
            'status' => $snapshot->status,
            'batch_cost' => $snapshot->batch_cost === null ? null : (string) $snapshot->batch_cost,
            'portion_count' => $snapshot->portion_count,
            'cost_per_portion' => $snapshot->cost_per_portion === null ? null : (string) $snapshot->cost_per_portion,
            'menu_price' => $snapshot->menu_price === null ? null : (string) $snapshot->menu_price,
            'margin_amount' => $snapshot->margin_amount === null ? null : (string) $snapshot->margin_amount,
            'margin_percentage' => $snapshot->margin_percentage === null ? null : (string) $snapshot->margin_percentage,
            'food_cost_percentage' => $snapshot->food_cost_percentage === null ? null : (string) $snapshot->food_cost_percentage,
            'lines' => $snapshot->lines ?? [],
            'missing_items' => $snapshot->missing_items ?? [],
            'created_at' => $snapshot->created_at?->toIso8601String(),
        ];
    }

    public function requirementRun(IngredientRequirementRun $run, bool $withLines = false): array
    {
        $data = [
            'id' => $run->id,
            'reference' => $run->reference,
            'requested_by' => $run->requester?->only(['id', 'name']),
            'window_from' => $run->window_from?->toIso8601String(),
            'window_to' => $run->window_to?->toIso8601String(),
            'summary' => $run->summary ?? [],
            'unresolved' => $run->unresolved ?? [],
            'excluded' => $run->excluded ?? [],
            'created_at' => $run->created_at?->toIso8601String(),
        ];

        if ($withLines) {
            $data['lines'] = $run->lines->map(fn (IngredientRequirementLine $line) => [
                'id' => $line->id,
                'stock_item_id' => $line->stock_item_id,
                'item' => $line->item?->only(['id', 'sku', 'name']),
                'base_unit' => $line->item?->baseUnit?->code,
                'location_id' => $line->stock_location_id,
                'location' => $line->location?->name,
                'required_base_quantity' => (string) $line->required_base_quantity,
                'available_quantity' => (string) $line->available_quantity,
                'shortage_quantity' => (string) $line->shortage_quantity,
                'minimum_quantity' => $line->minimum_quantity === null ? null : (string) $line->minimum_quantity,
                'sources' => $line->sources ?? [],
            ])->all();
        }

        return $data;
    }

    public function issue(ProductionIngredientIssue $issue): array
    {
        return [
            'id' => $issue->id,
            'production_job_id' => $issue->production_job_id,
            'production_job' => $issue->job?->only(['id', 'reference', 'status']),
            'recipe_version_id' => $issue->recipe_version_id,
            'recipe_version_number' => $issue->version?->version_number,
            'stock_item_id' => $issue->stock_item_id,
            'item' => $issue->item?->only(['id', 'sku', 'name']),
            'base_unit' => $issue->item?->baseUnit?->code,
            'stock_location_id' => $issue->stock_location_id,
            'location' => $issue->location?->name,
            'stock_batch_id' => $issue->stock_batch_id,
            'batch' => $issue->batch?->batch_reference,
            'quantity' => (string) $issue->quantity,
            'unit_id' => $issue->unit_id,
            'unit' => $issue->unit?->code,
            'base_quantity' => (string) $issue->base_quantity,
            'movement_reference' => $issue->movement?->reference,
            'issued_by' => $issue->issuer?->only(['id', 'name']),
            'notes' => $issue->notes,
            'created_at' => $issue->created_at?->toIso8601String(),
        ];
    }
}
