<?php

namespace Tests\Feature\Recipes;

use App\Models\Recipe;
use App\Models\RecipeCostSnapshot;
use App\Models\RecipeVersion;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\Feature\Concerns\CreatesRecipeFixtures;
use Tests\TestCase;

/**
 * Phase 22 (P22.2/P22.3) — recipe catalogue, lifecycle, versioning, approval
 * separation, immutability and food-safety claims.
 */
class RecipeLifecycleTest extends TestCase
{
    use CreatesInventoryFixtures, CreatesRecipeFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_recipe_is_created_with_a_draft_first_version_and_base_quantities_are_computed(): void
    {
        $user = $this->superAdmin();
        $item = $this->item();
        $menuItem = $this->menuItem();

        $created = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/recipes', [
                'name' => 'Jollof Rice Base',
                'recipe_category_id' => $this->recipeCategory()->id,
                'menu_item_id' => $menuItem->id,
            ])
            ->assertCreated()
            ->json('data');

        $this->assertSame('draft', $created['status']);
        $this->assertSame(1, $created['versions_count']);

        $show = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/recipes/'.$created['id'])
            ->assertOk()
            ->json('data');

        $versionId = $show['latest_version']['id'];
        $this->assertSame(1, $show['latest_version']['version_number']);
        $this->assertSame('draft', $show['latest_version']['status']);

        $saved = $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/admin/recipe-versions/'.$versionId, [
                'yield_quantity' => '5.000',
                'yield_unit_id' => $this->unit('kg')->id,
                'portion_count' => 10,
                'ingredients' => [
                    $this->ingredient($item->id, '0.250', 'kg', 'washed'),
                ],
                'steps' => [
                    ['instruction' => 'Rinse the rice.'],
                    ['instruction' => 'Steam until tender.'],
                ],
            ])
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $saved['ingredients']);
        $this->assertEqualsWithDelta(250.0, (float) $saved['ingredients'][0]['base_quantity'], 0.0001);
        $this->assertEqualsWithDelta(0.25, (float) $saved['ingredients'][0]['quantity'], 0.0001);
        $this->assertSame('kg', $saved['ingredients'][0]['unit']);
        $this->assertCount(2, $saved['steps']);
    }

    public function test_approval_requires_an_independent_approver_and_freezes_the_version(): void
    {
        $author = $this->staffWith([
            'recipes.view', 'recipes.create', 'recipes.update',
            'recipes.manage_ingredients', 'recipes.submit', 'recipes.approve',
        ]);
        $approver = $this->staffWith(['recipes.view', 'recipes.approve']);
        $item = $this->item();
        $menuItem = $this->menuItem();

        $recipeId = $this->actingAs($author, 'sanctum')
            ->postJson('/api/v1/admin/recipes', [
                'name' => 'Peanut Soup',
                'recipe_category_id' => $this->recipeCategory()->id,
                'menu_item_id' => $menuItem->id,
            ])
            ->assertCreated()
            ->json('data.id');

        $versionId = $this->actingAs($author, 'sanctum')
            ->getJson('/api/v1/admin/recipes/'.$recipeId)
            ->json('data.latest_version.id');

        $this->actingAs($author, 'sanctum')
            ->putJson('/api/v1/admin/recipe-versions/'.$versionId, [
                'yield_quantity' => '2.500',
                'yield_unit_id' => $this->unit('kg')->id,
                'portion_count' => 10,
                'ingredients' => [$this->ingredient($item->id, '500')],
            ])
            ->assertOk();

        $this->actingAs($author, 'sanctum')
            ->postJson('/api/v1/admin/recipe-versions/'.$versionId.'/submit')
            ->assertOk();

        // R3: holding recipes.approve is not enough when you are the author.
        $this->actingAs($author, 'sanctum')
            ->postJson('/api/v1/admin/recipe-versions/'.$versionId.'/approve')
            ->assertStatus(422);

        $approved = $this->actingAs($approver, 'sanctum')
            ->postJson('/api/v1/admin/recipe-versions/'.$versionId.'/approve')
            ->assertOk()
            ->json('data');

        $this->assertSame('approved', $approved['status']);
        $this->assertNotNull($approved['approved_at']);

        $recipe = Recipe::query()->findOrFail($recipeId);
        $this->assertSame($versionId, (int) $recipe->current_version_id);
        $this->assertSame('approved', $recipe->status);
        $this->assertTrue($recipe->isActive());

        // R10: approval freezes an estimated cost snapshot.
        $this->assertDatabaseHas('recipe_cost_snapshots', [
            'recipe_version_id' => $versionId,
            'reason' => RecipeCostSnapshot::REASON_APPROVAL,
        ]);

        // R4: an approved version is immutable.
        $this->actingAs($author, 'sanctum')
            ->putJson('/api/v1/admin/recipe-versions/'.$versionId, [
                'ingredients' => [$this->ingredient($item->id, '600')],
            ])
            ->assertStatus(422);

        $this->assertEqualsWithDelta(
            500.0,
            (float) RecipeVersion::query()->findOrFail($versionId)->ingredients()->first()->base_quantity,
            0.0001
        );
    }

    public function test_editing_an_approved_recipe_opens_a_new_version_and_applies_prospectively(): void
    {
        $user = $this->superAdmin();
        $item = $this->item();
        $menuItem = $this->menuItem();
        $recipe = $this->recipeFor($menuItem, $user);
        $first = $this->approveVersion($recipe->versions()->firstOrFail(), [$this->ingredient($item->id, '500')]);

        $second = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/recipes/'.$recipe->id.'/versions')
            ->assertCreated()
            ->json('data');

        $this->assertSame(2, $second['version_number']);
        $this->assertSame('draft', $second['status']);
        $this->assertCount(1, $second['ingredients']);

        // The approved first version is untouched and still current.
        $this->assertSame('approved', RecipeVersion::query()->findOrFail($first->id)->status);
        $this->assertSame($first->id, (int) $recipe->refresh()->current_version_id);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/recipe-versions/'.$second['id'].'/submit')
            ->assertOk();

        $this->actingAs($this->staffWith(['recipes.approve']), 'sanctum')
            ->postJson('/api/v1/admin/recipe-versions/'.$second['id'].'/approve')
            ->assertOk();

        $recipe->refresh();
        $this->assertSame($second['id'], (int) $recipe->current_version_id);
        $this->assertSame('approved', RecipeVersion::query()->findOrFail($first->id)->status);
        $this->assertSame(2, $recipe->versions()->count());
    }

    public function test_allergen_information_is_never_presented_as_free_from_until_verified(): void
    {
        $user = $this->superAdmin();
        $menuItem = $this->menuItem();
        $recipe = $this->recipeFor($menuItem, $user);
        $version = $recipe->versions()->firstOrFail();

        $unverified = $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/admin/recipe-versions/'.$version->id, [
                'contains_allergens' => [],
                'allergens_verified' => false,
            ])
            ->assertOk()
            ->json('data');

        $this->assertSame('Allergen information not verified', $unverified['allergen_statement']);

        $verified = $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/admin/recipe-versions/'.$version->id, [
                'contains_allergens' => ['milk', 'peanuts'],
                'allergens_verified' => true,
                'vegetarian_status' => 'yes',
            ])
            ->assertOk()
            ->json('data');

        $this->assertStringContainsString('contains milk', $verified['allergen_statement']);
        $this->assertStringContainsString('peanuts', $verified['allergen_statement']);
        $this->assertSame('yes', $verified['vegetarian_status']);
    }

    public function test_a_recipe_is_archived_and_its_history_remains_readable(): void
    {
        $user = $this->superAdmin();
        $menuItem = $this->menuItem();
        $recipe = $this->recipeFor($menuItem, $user);

        $archived = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/recipes/'.$recipe->id.'/archive', ['reason' => 'Dish discontinued'])
            ->assertOk()
            ->json('data');

        $this->assertSame('archived', $archived['status']);
        $this->assertNotNull($archived['archived_at']);

        $this->assertDatabaseHas('recipes', ['id' => $recipe->id, 'status' => 'archived']);
        $this->assertSame(1, RecipeVersion::query()->where('recipe_id', $recipe->id)->count());

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/recipes/'.$recipe->id)
            ->assertOk();

        // An archived recipe cannot be edited.
        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/admin/recipes/'.$recipe->id, ['name' => 'Renamed'])
            ->assertStatus(422);
    }

    public function test_recipe_permissions_are_enforced(): void
    {
        $reader = $this->staffWith(['recipes.view']);
        $nobody = $this->staffWith([]);
        $menuItem = $this->menuItem();

        $this->actingAs($nobody, 'sanctum')
            ->getJson('/api/v1/admin/recipes')
            ->assertForbidden();

        $this->actingAs($reader, 'sanctum')
            ->getJson('/api/v1/admin/recipes')
            ->assertOk();

        $this->actingAs($reader, 'sanctum')
            ->postJson('/api/v1/admin/recipes', [
                'name' => 'Unauthorised',
                'recipe_category_id' => $this->recipeCategory()->id,
                'menu_item_id' => $menuItem->id,
            ])
            ->assertForbidden();
    }
}
