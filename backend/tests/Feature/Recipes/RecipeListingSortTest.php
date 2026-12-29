<?php

namespace Tests\Feature\Recipes;

use App\Models\IngredientRequirementRun;
use App\Models\ProductionIngredientIssue;
use App\Models\Recipe;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\Feature\Concerns\CreatesRecipeFixtures;
use Tests\TestCase;

/** Whitelisted server-side sorting and page sizes on the recipe listings. */
class RecipeListingSortTest extends TestCase
{
    use CreatesInventoryFixtures, CreatesRecipeFixtures, RefreshDatabase;

    private const RECIPES = '/api/v1/admin/recipes';

    private const RUNS = '/api/v1/admin/ingredient-requirements';

    private const ISSUES = '/api/v1/admin/production-ingredient-issues';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->user = $this->superAdmin();
    }

    public function test_recipes_sort_by_whitelisted_columns_and_default_to_name(): void
    {
        [$banku, $attieke, $waakye] = $this->recipes();

        $this->assertOrder(self::RECIPES, ['sort' => 'name', 'direction' => 'asc'], [$attieke, $banku, $waakye]);
        $this->assertOrder(self::RECIPES, ['sort' => 'name', 'direction' => 'desc'], [$waakye, $banku, $attieke]);
        $this->assertOrder(self::RECIPES, ['sort' => 'status', 'direction' => 'asc'], [$waakye, $banku, $attieke]);
        $this->assertOrder(self::RECIPES, ['sort' => 'status', 'direction' => 'desc'], [$attieke, $banku, $waakye]);

        $this->assertOrder(self::RECIPES, [], [$attieke, $banku, $waakye]);
        $this->assertOrder(self::RECIPES, ['sort' => 'recipe_category_id', 'direction' => 'desc'], [$attieke, $banku, $waakye]);
    }

    public function test_recipes_sort_across_pages(): void
    {
        [$banku, $attieke, $waakye] = $this->recipes();

        $this->assertPages(self::RECIPES, ['sort' => 'name', 'direction' => 'desc'], [$waakye, $banku], [$attieke]);
    }

    public function test_requirement_runs_sort_by_whitelisted_columns_and_default_to_newest(): void
    {
        [$first, $second, $third] = $this->runs();

        $this->assertOrder(self::RUNS, ['sort' => 'reference', 'direction' => 'asc'], [$second, $first, $third]);
        $this->assertOrder(self::RUNS, ['sort' => 'reference', 'direction' => 'desc'], [$third, $first, $second]);
        $this->assertOrder(self::RUNS, ['sort' => 'created_at', 'direction' => 'asc'], [$third, $first, $second]);
        $this->assertOrder(self::RUNS, ['sort' => 'created_at', 'direction' => 'desc'], [$second, $first, $third]);
        $this->assertOrder(self::RUNS, ['sort' => 'window_from', 'direction' => 'asc'], [$first, $third, $second]);
        $this->assertOrder(self::RUNS, ['sort' => 'window_from', 'direction' => 'desc'], [$second, $third, $first]);

        $this->assertOrder(self::RUNS, [], [$third, $second, $first]);
        $this->assertOrder(self::RUNS, ['sort' => 'summary', 'direction' => 'asc'], [$third, $second, $first]);
    }

    public function test_requirement_runs_sort_across_pages(): void
    {
        [$first, $second, $third] = $this->runs();

        $this->assertPages(self::RUNS, ['sort' => 'reference', 'direction' => 'asc'], [$second, $first], [$third]);
    }

    public function test_ingredient_issues_sort_by_whitelisted_columns_and_default_to_newest(): void
    {
        [$first, $second, $third] = $this->issues();

        $this->assertOrder(self::ISSUES, ['sort' => 'base_quantity', 'direction' => 'asc'], [$second, $first, $third]);
        $this->assertOrder(self::ISSUES, ['sort' => 'base_quantity', 'direction' => 'desc'], [$third, $first, $second]);
        $this->assertOrder(self::ISSUES, ['sort' => 'created_at', 'direction' => 'asc'], [$third, $first, $second]);
        $this->assertOrder(self::ISSUES, ['sort' => 'created_at', 'direction' => 'desc'], [$second, $first, $third]);

        $this->assertOrder(self::ISSUES, [], [$third, $second, $first]);
        $this->assertOrder(self::ISSUES, ['sort' => 'idempotency_key', 'direction' => 'asc'], [$third, $second, $first]);
    }

    public function test_ingredient_issues_sort_across_pages(): void
    {
        [$first, $second, $third] = $this->issues();

        $this->assertPages(self::ISSUES, ['sort' => 'base_quantity', 'direction' => 'asc'], [$second, $first], [$third]);
    }

    /** @param array<int, int> $expected */
    private function assertOrder(string $url, array $query, array $expected): void
    {
        $ids = $this->actingAs($this->user, 'sanctum')
            ->getJson($url.'?'.http_build_query($query))
            ->assertOk()
            ->json('data.*.id');

        $this->assertSame($expected, $ids, json_encode($query));
    }

    /**
     * @param  array<int, int>  $firstPage
     * @param  array<int, int>  $secondPage
     */
    private function assertPages(string $url, array $query, array $firstPage, array $secondPage): void
    {
        foreach ([1 => $firstPage, 2 => $secondPage] as $page => $expected) {
            $response = $this->actingAs($this->user, 'sanctum')
                ->getJson($url.'?'.http_build_query($query + ['per_page' => 2, 'page' => $page]))
                ->assertOk()
                ->assertJsonPath('meta.current_page', $page)
                ->assertJsonPath('meta.per_page', 2)
                ->assertJsonPath('meta.last_page', 2)
                ->assertJsonPath('meta.total', 3);

            $this->assertSame($expected, $response->json('data.*.id'));
        }
    }

    /** @return array<int, int> */
    private function recipes(): array
    {
        $ids = [];
        foreach (['Banku' => 'rejected', 'Attieke' => 'submitted', 'Waakye' => 'draft'] as $name => $status) {
            $recipe = $this->recipeFor($this->menuItem($name), $this->user, ['name' => $name]);
            Recipe::query()->whereKey($recipe->id)->update(['status' => $status]);
            $ids[] = $recipe->id;
        }

        return $ids;
    }

    /** @return array<int, int> */
    private function runs(): array
    {
        $ids = [];
        foreach ([
            ['REQ-B', '2026-01-01 08:00:00', '2026-03-02 08:00:00'],
            ['REQ-A', '2026-01-03 08:00:00', '2026-03-03 08:00:00'],
            ['REQ-C', '2026-01-02 08:00:00', '2026-03-01 08:00:00'],
        ] as [$reference, $windowFrom, $createdAt]) {
            $run = IngredientRequirementRun::create([
                'reference' => $reference,
                'requested_by' => $this->user->id,
                'window_from' => $windowFrom,
                'summary' => [],
                'unresolved' => [],
                'excluded' => [],
            ]);
            $run->forceFill(['created_at' => $createdAt])->save();
            $ids[] = $run->id;
        }

        return $ids;
    }

    /** @return array<int, int> */
    private function issues(): array
    {
        $item = $this->item();
        $version = $this->approveVersion(
            $this->recipeFor($this->menuItem('Jollof Rice'), $this->user)->versions()->firstOrFail(),
            [$this->ingredient($item->id, '250')],
        );
        $job = $this->productionJob('Jollof Rice', 20);
        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '1000', $this->user);

        $ids = [];
        // 9 before 20 before 100 proves a numeric order rather than a text one.
        foreach ([['20', '2026-03-02 08:00:00'], ['9', '2026-03-03 08:00:00'], ['100', '2026-03-01 08:00:00']] as [$quantity, $createdAt]) {
            $id = $this->actingAs($this->user, 'sanctum')
                ->postJson(self::ISSUES, [
                    'production_job_id' => $job->id,
                    'recipe_version_id' => $version->id,
                    'stock_item_id' => $item->id,
                    'stock_location_id' => $this->location('main-store')->id,
                    'quantity' => $quantity,
                    'unit_id' => $this->unit('g')->id,
                    'idempotency_key' => 'sort-'.$quantity,
                ])
                ->assertCreated()
                ->json('data.id');
            ProductionIngredientIssue::query()->findOrFail($id)->forceFill(['created_at' => $createdAt])->save();
            $ids[] = $id;
        }

        return $ids;
    }
}
