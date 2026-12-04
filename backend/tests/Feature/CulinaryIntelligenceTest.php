<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\RestaurantSetting;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * AI Culinary Intelligence.
 *
 * The workspace is local and deterministic: it reads the restaurant's
 * configured location, answers from the shipped reference set and never
 * contacts an external provider.
 */
class CulinaryIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_context_requires_a_configured_location_before_local_cuisine_is_offered(): void
    {
        Sanctum::actingAs($this->staff('culinary-manager', ['business_intelligence.view']));

        $before = $this->getJson('/api/v1/admin/intelligence/culinary/context')->assertOk();
        $this->assertFalse($before->json('data.location.configured'));
        $this->assertFalse($before->json('data.provider.external'));
        $this->assertFalse($before->json('data.provider.research.external_enabled'));
        $this->assertFalse(collect($before->json('data.cuisines'))->firstWhere('slug', 'ghanaian')['local']);

        // The administrator configures the real location; nothing is hardcoded.
        RestaurantSetting::setValue('restaurant_city', 'Accra', 'general');
        RestaurantSetting::setValue('restaurant_country', 'Ghana', 'general');

        $after = $this->getJson('/api/v1/admin/intelligence/culinary/context')->assertOk();
        $this->assertSame('Accra, Ghana', $after->json('data.location.label'));
        $this->assertTrue(collect($after->json('data.cuisines'))->firstWhere('slug', 'ghanaian')['local']);
        $this->assertFalse(collect($after->json('data.cuisines'))->firstWhere('slug', 'chinese')['local']);
    }

    public function test_recommendations_are_filtered_by_cuisine_and_local_scope(): void
    {
        RestaurantSetting::setValue('restaurant_city', 'Accra', 'general');
        RestaurantSetting::setValue('restaurant_country', 'Ghana', 'general');
        Sanctum::actingAs($this->staff('culinary-manager', ['business_intelligence.view']));

        $local = $this->getJson('/api/v1/admin/intelligence/culinary/recommendations?local_only=1')->assertOk();
        $this->assertNotEmpty($local->json('data.dishes'));
        foreach ($local->json('data.dishes') as $dish) {
            $this->assertSame('ghanaian', $dish['cuisine']);
            $this->assertTrue($dish['local']);
        }

        $chinese = $this->getJson('/api/v1/admin/intelligence/culinary/recommendations?cuisine=chinese')->assertOk();
        $this->assertNotEmpty($chinese->json('data.dishes'));
        foreach ($chinese->json('data.dishes') as $dish) {
            $this->assertSame('chinese', $dish['cuisine']);
        }

        $italian = $this->getJson('/api/v1/admin/intelligence/culinary/recommendations?cuisine=italian')->assertOk();
        $this->assertNotEmpty($italian->json('data.dishes'));
        $this->assertSame('italian', $italian->json('data.dishes.0.cuisine'));

        $vegetarian = $this->getJson('/api/v1/admin/intelligence/culinary/recommendations?dietary=vegetarian')->assertOk();
        foreach ($vegetarian->json('data.dishes') as $dish) {
            $this->assertContains('vegetarian', $dish['dietary']);
        }
    }

    public function test_a_recipe_returns_ingredients_quantities_method_and_references(): void
    {
        Sanctum::actingAs($this->staff('culinary-manager', ['business_intelligence.view']));

        $recipe = $this->getJson('/api/v1/admin/intelligence/culinary/recipes/kung-pao-chicken')->assertOk();

        $this->assertSame('kung-pao-chicken', $recipe->json('data.slug'));
        $this->assertNotEmpty($recipe->json('data.full.ingredients'));
        $this->assertNotEmpty($recipe->json('data.full.steps'));
        $this->assertNotEmpty($recipe->json('data.full.equipment'));
        $this->assertSame('estimate', $recipe->json('data.full.nutrition_estimate.status'));
        $this->assertTrue($recipe->json('data.full.verification_required'));
        $this->assertNotEmpty($recipe->json('data.full.sources'));

        $this->getJson('/api/v1/admin/intelligence/culinary/recipes/not-a-real-dish')->assertNotFound();
    }

    public function test_recipe_quantities_scale_to_the_requested_serving_count(): void
    {
        Sanctum::actingAs($this->staff('culinary-manager', ['business_intelligence.view']));

        $base = $this->getJson('/api/v1/admin/intelligence/culinary/recipes/ghanaian-jollof-rice')->assertOk();
        $baseServings = $base->json('data.servings');
        $this->assertSame($baseServings, $base->json('data.base_servings'));
        $this->assertSame(1.0, (float) $base->json('data.scale_factor'));

        $rice = collect($base->json('data.full.ingredients'))->firstWhere('item', 'Long-grain rice');
        $this->assertSame('3 cups', $rice['quantity']);

        // Doubling the covers doubles every numeric quantity and keeps the units.
        $doubled = $this->getJson('/api/v1/admin/intelligence/culinary/recipes/ghanaian-jollof-rice?servings='.($baseServings * 2))->assertOk();
        $this->assertSame($baseServings * 2, $doubled->json('data.servings'));
        $this->assertSame(2.0, (float) $doubled->json('data.scale_factor'));
        $this->assertSame('6 cups', collect($doubled->json('data.full.ingredients'))->firstWhere('item', 'Long-grain rice')['quantity']);
        $this->assertSame('240 ml', collect($doubled->json('data.full.ingredients'))->firstWhere('item', 'Vegetable oil')['quantity']);
        $this->assertStringContainsString('6 servings', (string) $doubled->json('data.scaling_note'));

        // A quantity with no number is never invented.
        $this->assertSame('to taste', collect($doubled->json('data.full.ingredients'))->firstWhere('item', 'Salt and black pepper')['quantity']);

        // Halving rounds to a usable kitchen number and scales ranges.
        $halved = $this->getJson('/api/v1/admin/intelligence/culinary/recipes/ghanaian-jollof-rice?servings='.max(1, $baseServings / 2))->assertOk();
        $this->assertSame('1.5 cups', collect($halved->json('data.full.ingredients'))->firstWhere('item', 'Long-grain rice')['quantity']);

        // Out-of-range and malformed values are rejected, not silently clamped.
        $this->getJson('/api/v1/admin/intelligence/culinary/recipes/ghanaian-jollof-rice?servings=0')->assertStatus(422);
        $this->getJson('/api/v1/admin/intelligence/culinary/recipes/ghanaian-jollof-rice?servings=500')->assertStatus(422);
        $this->getJson('/api/v1/admin/intelligence/culinary/recipes/ghanaian-jollof-rice?servings=two')->assertStatus(422);
    }

    public function test_a_follow_up_question_resolves_the_second_dish_from_the_conversation(): void
    {
        RestaurantSetting::setValue('restaurant_city', 'Accra', 'general');
        RestaurantSetting::setValue('restaurant_country', 'Ghana', 'general');
        Sanctum::actingAs($this->staff('culinary-manager', ['business_intelligence.view', 'business_intelligence.ai_assistant.use']));

        $first = $this->postJson('/api/v1/admin/intelligence/culinary/ask', [
            'question' => 'Suggest a Ghanaian lunch menu',
        ])->assertOk();

        $dishes = $first->json('data.dishes');
        $this->assertGreaterThanOrEqual(2, count($dishes));

        $second = $this->postJson('/api/v1/admin/intelligence/culinary/ask', [
            'question' => 'Give me the recipe for the second dish',
            'context' => [
                'dishes' => array_map(fn (array $dish): array => ['slug' => $dish['slug'], 'name' => $dish['name']], $dishes),
            ],
        ])->assertOk();

        $this->assertSame($dishes[1]['slug'], $second->json('data.dish.slug'));
        $this->assertSame('answered', $second->json('data.status'));
    }

    public function test_a_cheaper_alternative_answers_in_the_context_of_the_named_recipe(): void
    {
        Sanctum::actingAs($this->staff('culinary-manager', ['business_intelligence.view', 'business_intelligence.ai_assistant.use']));

        $answer = $this->postJson('/api/v1/admin/intelligence/culinary/ask', [
            'question' => 'Suggest a cheaper alternative for the groundnut soup',
        ])->assertOk();

        $this->assertSame('groundnut-soup-fufu', $answer->json('data.dish.slug'));
        $this->assertNotEmpty($answer->json('data.sections.0.lines'));
        $this->assertStringContainsString('cheaper', strtolower((string) $answer->json('data.summary')));
    }

    public function test_food_safety_questions_are_not_answered_with_invented_limits(): void
    {
        Sanctum::actingAs($this->staff('culinary-manager', ['business_intelligence.view', 'business_intelligence.ai_assistant.use']));

        $answer = $this->postJson('/api/v1/admin/intelligence/culinary/ask', [
            'question' => 'How long can I store cooked chicken at room temperature?',
        ])->assertOk();

        $this->assertSame('answered', $answer->json('data.status'));
        $this->assertStringContainsString('food-safety', strtolower((string) $answer->json('data.summary')));
        $this->assertNotEmpty($answer->json('data.limitations'));
    }

    public function test_the_culinary_workspace_enforces_existing_intelligence_permissions(): void
    {
        $viewer = $this->staff('culinary-viewer', ['business_intelligence.view']);
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/admin/intelligence/culinary/context')->assertOk();
        // Reading the workspace never grants the assistant endpoint.
        $this->postJson('/api/v1/admin/intelligence/culinary/ask', ['question' => 'Suggest a menu'])->assertForbidden();

        Sanctum::actingAs($this->staff('no-intelligence', []));
        $this->getJson('/api/v1/admin/intelligence/culinary/context')->assertForbidden();
        $this->getJson('/api/v1/admin/intelligence/culinary/recommendations')->assertForbidden();
    }

    public function test_the_management_assistant_answers_culinary_questions_through_the_local_reference_set(): void
    {
        Sanctum::actingAs($this->staff('culinary-manager', [
            'business_intelligence.view',
            'business_intelligence.ai_assistant.use',
        ]));

        $answer = $this->postJson('/api/v1/admin/intelligence/assistant/ask', [
            'question' => 'Give me a recipe for Kung Pao chicken',
        ])->assertOk();

        $this->assertSame('answered', $answer->json('data.status'));
        $this->assertSame('culinary.recipe', $answer->json('data.tool'));
        $this->assertStringContainsString('Kung Pao', (string) $answer->json('data.answer'));
        $this->assertFalse((bool) $answer->json('data.provider.external'));
    }

    private function staff(string $slug, array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => ucfirst($slug), 'slug' => $slug]);

        foreach ($permissions as $permission) {
            $role->permissions()->attach(Permission::where('slug', $permission)->firstOrFail());
        }

        $user->roles()->attach($role);

        return $user;
    }
}
