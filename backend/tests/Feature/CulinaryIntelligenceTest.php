<?php

namespace Tests\Feature;

use App\Models\RestaurantSetting;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * AI Culinary Intelligence — the offline reference, the configured restaurant
 * locality, and recipe serving-size scaling.
 *
 * The suite pins the provider to "not configured" so every assertion runs
 * against the shipped offline reference and never calls an external service.
 */
class CulinaryIntelligenceTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config([
            'services.culinary.api_key' => null,
            'services.culinary.base_url' => null,
            'services.culinary.model' => null,
        ]);
    }

    public function test_context_reports_the_configured_restaurant_location_and_offline_reference(): void
    {
        RestaurantSetting::setValue('restaurant_city', 'Accra');
        RestaurantSetting::setValue('restaurant_country', 'Ghana');

        $context = $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/intelligence/culinary/context')
            ->assertOk()
            ->json('data');

        $this->assertTrue($context['location']['configured']);
        $this->assertSame('Accra, Ghana', $context['location']['label']);
        $this->assertSame('offline', $context['provider']['mode']);
        $this->assertFalse($context['provider']['external_research']);
        $this->assertGreaterThan(0, $context['knowledge_base']['recipes']);
        $this->assertNotEmpty($context['cuisines']);
        $this->assertNotEmpty($context['suggested_prompts']);
    }

    public function test_context_asks_for_the_locality_instead_of_guessing_it(): void
    {
        $context = $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/intelligence/culinary/context')
            ->assertOk()
            ->json('data');

        $this->assertFalse($context['location']['configured']);
        $this->assertNull($context['location']['label']);
        $this->assertStringContainsString('Restaurant Settings', $context['location']['note']);
    }

    public function test_recommendations_return_grounded_dishes_with_their_reference_servings(): void
    {
        RestaurantSetting::setValue('restaurant_city', 'Accra');
        RestaurantSetting::setValue('restaurant_country', 'Ghana');

        $result = $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/v1/admin/intelligence/culinary/recommend', ['scope' => 'any', 'count' => 3])
            ->assertOk()
            ->json('data');

        $this->assertSame('offline', $result['mode']);
        $this->assertNotEmpty($result['dishes']);

        foreach ($result['dishes'] as $dish) {
            $this->assertGreaterThan(0, $dish['servings']);
            $this->assertSame('offline_knowledge_base', $dish['origin']);
            $this->assertFalse($dish['verified']);
            $this->assertNotEmpty($dish['ingredients']);
        }
    }

    public function test_recipe_returns_the_reference_servings_and_quantities_by_default(): void
    {
        $recipe = $this->recipe('gh-smoky-jollof');

        $this->assertSame(6, $recipe['servings']);
        $this->assertSame(6, $recipe['base_servings']);
        $this->assertEqualsWithDelta(1.0, (float) $recipe['scale_factor'], 0.0001);
        $this->assertStringContainsString('reference quantities for 6 servings', $recipe['scaling_note']);
        $this->assertSame('3 cups', $this->quantity($recipe, 'Long-grain parboiled rice, rinsed'));
        $this->assertSame('3 1/2 cups', $this->quantity($recipe, 'Chicken or vegetable stock'));
        $this->assertArrayNotHasKey('reference_quantity', $recipe['ingredients'][0]);
    }

    public function test_recipe_scales_up_to_a_larger_cover_count(): void
    {
        $recipe = $this->recipe('gh-smoky-jollof', 12);

        $this->assertSame(12, $recipe['servings']);
        $this->assertSame(6, $recipe['base_servings']);
        $this->assertEqualsWithDelta(2.0, (float) $recipe['scale_factor'], 0.0001);

        $this->assertSame('6 cups', $this->quantity($recipe, 'Long-grain parboiled rice, rinsed'));
        $this->assertSame('12 medium', $this->quantity($recipe, 'Plum tomatoes'));
        $this->assertSame('4', $this->quantity($recipe, 'Red bell peppers'));
        $this->assertSame('6 tbsp', $this->quantity($recipe, 'Tomato paste'));
        // 1/2 cup doubled is one whole cup, not "1/1".
        $this->assertSame('1 cup', $this->quantity($recipe, 'Vegetable oil'));
        // A mixed number doubles as a whole number.
        $this->assertSame('7 cups', $this->quantity($recipe, 'Chicken or vegetable stock'));
        // A quantity with no number is never invented.
        $this->assertSame('to taste', $this->quantity($recipe, 'Salt'));
        // The reference quantity is kept alongside the scaled one.
        $this->assertSame('3 cups', $recipe['ingredients'][0]['reference_quantity']);
    }

    public function test_recipe_scales_down_and_keeps_fractional_quantities(): void
    {
        $recipe = $this->recipe('gh-smoky-jollof', 3);

        $this->assertSame(3, $recipe['servings']);
        $this->assertEqualsWithDelta(0.5, (float) $recipe['scale_factor'], 0.0001);
        $this->assertSame('1.5 cups', $this->quantity($recipe, 'Long-grain parboiled rice, rinsed'));
        $this->assertSame('3 medium', $this->quantity($recipe, 'Plum tomatoes'));
        $this->assertSame('0.25 cup', $this->quantity($recipe, 'Vegetable oil'));
        $this->assertSame('1.75 cups', $this->quantity($recipe, 'Chicken or vegetable stock'));
    }

    public function test_recipe_never_scales_preparation_or_cooking_times(): void
    {
        $reference = $this->recipe('gh-smoky-jollof');
        $scaled = $this->recipe('gh-smoky-jollof', 30);

        $this->assertSame(30, $scaled['servings']);
        $this->assertSame($reference['prep_minutes'], $scaled['prep_minutes']);
        $this->assertSame($reference['cook_minutes'], $scaled['cook_minutes']);
        $this->assertSame($reference['total_minutes'], $scaled['total_minutes']);
        // The instructions are untouched as well.
        $this->assertSame($reference['steps'], $scaled['steps']);
    }

    public function test_recipe_accepts_the_maximum_serving_count_and_rejects_values_outside_the_range(): void
    {
        $maximum = $this->recipe('gh-smoky-jollof', 60);
        $this->assertSame(60, $maximum['servings']);

        foreach ([0, -1, 61, 500] as $invalid) {
            $this->actingAs($this->superAdmin(), 'sanctum')
                ->getJson('/api/v1/admin/intelligence/culinary/recipes/gh-smoky-jollof?servings='.$invalid)
                ->assertStatus(422);
        }

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/intelligence/culinary/recipes/gh-smoky-jollof?servings=abc')
            ->assertStatus(422);
    }

    public function test_repeated_serving_changes_never_compound(): void
    {
        $this->recipe('gh-smoky-jollof', 12);
        $this->recipe('gh-smoky-jollof', 30);

        // Each request rescales from the reference recipe, never from the
        // previous response.
        $back = $this->recipe('gh-smoky-jollof', 6);

        $this->assertSame(6, $back['servings']);
        $this->assertSame('3 cups', $this->quantity($back, 'Long-grain parboiled rice, rinsed'));
        $this->assertSame('3 1/2 cups', $this->quantity($back, 'Chicken or vegetable stock'));
    }

    public function test_recipe_returns_not_found_for_an_unknown_reference(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/intelligence/culinary/recipes/not-a-real-recipe')
            ->assertNotFound();
    }

    public function test_culinary_endpoints_require_the_assistant_permission(): void
    {
        $staff = $this->staffWith(['business_intelligence.view']);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/admin/intelligence/culinary/context')
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/admin/intelligence/culinary/recipes/gh-smoky-jollof')
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/admin/intelligence/culinary/recommend', [])
            ->assertForbidden();
    }

    /** @return array<string, mixed> */
    private function recipe(string $id, ?int $servings = null): array
    {
        $query = $servings === null ? '' : '?servings='.$servings;

        return $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/intelligence/culinary/recipes/'.$id.$query)
            ->assertOk()
            ->json('data');
    }

    /** @param array<string, mixed> $recipe */
    private function quantity(array $recipe, string $item): string
    {
        $row = collect($recipe['ingredients'])->firstWhere('item', $item);

        $this->assertNotNull($row, 'Missing ingredient: '.$item);

        return (string) $row['quantity'];
    }
}
