<?php

namespace App\Services\Recipes;

use App\Exceptions\InventoryRuleException;
use App\Models\Recipe;
use App\Models\RecipeCategory;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Inventory\ReferenceGenerator;
use Illuminate\Support\Facades\DB;

/**
 * Phase 22 — recipe register.
 *
 * R1: recipes are global. R2: status follows the newest version. R17: a recipe
 * is archived, never deleted.
 */
class RecipeService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly RecipeVersionService $versions,
    ) {}

    public function create(User $actor, array $data): Recipe
    {
        $category = RecipeCategory::query()->find($data['recipe_category_id']);

        if (! $category) {
            throw new InventoryRuleException('The selected recipe category does not exist.');
        }

        if (! $category->is_active) {
            throw new InventoryRuleException('The selected recipe category is inactive.');
        }

        return DB::transaction(function () use ($actor, $data): Recipe {
            $recipe = Recipe::create([
                'reference' => ReferenceGenerator::make('RCP'),
                'recipe_category_id' => $data['recipe_category_id'],
                'menu_item_id' => $data['menu_item_id'] ?? null,
                'name' => trim((string) $data['name']),
                'description' => $data['description'] ?? null,
                'scope' => Recipe::SCOPE_GLOBAL,
                'status' => Recipe::STATUS_DRAFT,
                'created_by' => $actor->id,
            ]);

            $this->versions->createDraft($recipe, $actor);

            $this->audit->log($actor, 'recipes.created', "Created recipe {$recipe->reference}", $recipe, null, [
                'reference' => $recipe->reference,
                'name' => $recipe->name,
                'menu_item_id' => $recipe->menu_item_id,
            ]);

            return $recipe->refresh();
        });
    }

    public function update(Recipe $recipe, User $actor, array $data): Recipe
    {
        $this->assertNotArchived($recipe);

        $old = $recipe->only(['recipe_category_id', 'menu_item_id', 'name', 'description']);

        $recipe->fill(array_filter([
            'recipe_category_id' => $data['recipe_category_id'] ?? null,
            'menu_item_id' => array_key_exists('menu_item_id', $data) ? $data['menu_item_id'] : null,
            'name' => isset($data['name']) ? trim((string) $data['name']) : null,
            'description' => $data['description'] ?? null,
        ], fn ($value) => $value !== null));

        if (array_key_exists('menu_item_id', $data) && $data['menu_item_id'] === null) {
            $recipe->menu_item_id = null;
        }

        $recipe->save();

        $this->audit->log($actor, 'recipes.updated', "Updated recipe {$recipe->reference}", $recipe, $old, $recipe->only(array_keys($old)));

        return $recipe->refresh();
    }

    public function archive(Recipe $recipe, User $actor, ?string $reason = null): Recipe
    {
        $this->assertNotArchived($recipe);

        if ($recipe->versions()->where('status', Recipe::STATUS_SUBMITTED)->exists()) {
            throw new InventoryRuleException('A recipe with a version awaiting approval cannot be archived.');
        }

        $recipe->forceFill([
            'status' => Recipe::STATUS_ARCHIVED,
            'archived_at' => now(),
            'archive_reason' => $reason,
        ])->save();

        $this->audit->log($actor, 'recipes.archived', "Archived recipe {$recipe->reference}", $recipe, null, [
            'reason' => $reason,
        ]);

        return $recipe->refresh();
    }

    public function assertNotArchived(Recipe $recipe): void
    {
        if ($recipe->status === Recipe::STATUS_ARCHIVED) {
            throw new InventoryRuleException('This recipe is archived and cannot be changed.');
        }
    }
}
