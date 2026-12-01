<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 22 — recipe, requirement and production-issue permissions.
 *
 * Additive and non-destructive, exactly like Phase 21: new slugs are granted to
 * `super-admin` only. Separation of duties is expressed with distinct slugs and
 * re-checked in the services because the `permission:` middleware is OR-based:
 *   recipes.submit ≠ recipes.approve
 *   recipes.view   ≠ recipes.view_costs
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View Recipes', 'recipes.view', 'Open the recipe register and read recipes'],
        ['Create Recipes', 'recipes.create', 'Create a recipe and its first draft version'],
        ['Edit Recipes', 'recipes.update', 'Edit recipe details and open a new draft version'],
        ['Manage Recipe Ingredients', 'recipes.manage_ingredients', 'Edit draft ingredients, steps, yields and food-safety notes'],
        ['Submit Recipes', 'recipes.submit', 'Submit a draft version for review'],
        ['Approve Recipes', 'recipes.approve', 'Independently approve or reject a submitted version'],
        ['Archive Recipes', 'recipes.archive', 'Archive a recipe without deleting its history'],
        ['View Recipe Costs', 'recipes.view_costs', 'Read estimated ingredient costs and margins'],
        ['Calculate Recipe Costs', 'recipes.calculate_costs', 'Recalculate the current estimated cost of a recipe'],
        ['View Ingredient Requirements', 'ingredient_requirements.view', 'Read ingredient requirement runs and availability'],
        ['Calculate Ingredient Requirements', 'ingredient_requirements.calculate', 'Calculate ingredient requirements from confirmed work'],
        ['View Production Issues', 'production_ingredients.view', 'Read ingredient issues recorded against production jobs'],
        ['Issue Production Ingredients', 'production_ingredients.issue', 'Issue stock to a production job through the ledger'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$name, $slug, $description]) {
            Permission::updateOrCreate(['slug' => $slug], compact('name', 'description'));
        }

        $ids = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id')->all();

        Role::query()->where('slug', 'super-admin')->each(function (Role $role) use ($ids): void {
            $role->permissions()->syncWithoutDetaching($ids);
        });
    }

    public function down(): void
    {
        $slugs = array_column(self::PERMISSIONS, 1);

        foreach (Role::query()->where('slug', 'super-admin')->get() as $role) {
            $role->permissions()->detach(Permission::query()->whereIn('slug', $slugs)->pluck('id')->all());
        }

        Permission::query()->whereIn('slug', $slugs)->delete();
    }
};
