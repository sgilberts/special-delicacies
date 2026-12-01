<?php

namespace Tests\Feature\Recipes;

use App\Models\ProductionIngredientIssue;
use App\Models\StockMovement;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\Feature\Concerns\CreatesRecipeFixtures;
use Tests\TestCase;

/**
 * Phase 22 (P22.7) — manual production ingredient issues through the existing
 * ledger, with idempotency, planned-quantity and stock guards.
 */
class ProductionIngredientIssueTest extends TestCase
{
    use CreatesInventoryFixtures, CreatesRecipeFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_an_authorised_issue_posts_one_manual_issue_movement(): void
    {
        [$user, $item, $job, $version] = $this->scenario();

        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '1000', $user);

        $issue = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/production-ingredient-issues', [
                'production_job_id' => $job->id,
                'recipe_version_id' => $version->id,
                'stock_item_id' => $item->id,
                'stock_location_id' => $this->location('main-store')->id,
                'quantity' => '100',
                'unit_id' => $this->unit('g')->id,
                'idempotency_key' => 'issue-'.uniqid(),
            ])
            ->assertCreated()
            ->json('data');

        $this->assertNotNull($issue['movement_reference']);
        $this->assertEqualsWithDelta(100.0, (float) $issue['base_quantity'], 0.001);

        $this->assertDatabaseHas('stock_movements', [
            'id' => ProductionIngredientIssue::query()->findOrFail($issue['id'])->movement_id,
            'movement_type' => StockMovement::TYPE_MANUAL_ISSUE,
            'source_type' => 'production_job',
            'source_id' => $job->id,
        ]);

        $this->assertSame('900.000', app(\App\Services\Inventory\StockLedgerService::class)
            ->balanceFor($item->id, $this->location('main-store')->id));
    }

    public function test_a_repeated_submission_returns_the_original_issue(): void
    {
        [$user, $item, $job, $version] = $this->scenario();
        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '1000', $user);

        $payload = [
            'production_job_id' => $job->id,
            'recipe_version_id' => $version->id,
            'stock_item_id' => $item->id,
            'stock_location_id' => $this->location('main-store')->id,
            'quantity' => '50',
            'unit_id' => $this->unit('g')->id,
            'idempotency_key' => 'duplicate-key',
        ];

        $first = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/production-ingredient-issues', $payload)
            ->assertCreated()
            ->json('data.id');

        $second = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/production-ingredient-issues', $payload)
            ->assertCreated()
            ->json('data.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, ProductionIngredientIssue::query()->count());
        $this->assertSame(1, StockMovement::query()->where('movement_type', StockMovement::TYPE_MANUAL_ISSUE)->count());
        $this->assertSame('950.000', app(\App\Services\Inventory\StockLedgerService::class)
            ->balanceFor($item->id, $this->location('main-store')->id));
    }

    public function test_an_issue_beyond_the_planned_requirement_is_rejected(): void
    {
        [$user, $item, $job, $version] = $this->scenario();
        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '1000', $user);

        // 4 portions against a 10-portion recipe using 250 g = 100 g planned.
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/production-ingredient-issues', [
                'production_job_id' => $job->id,
                'recipe_version_id' => $version->id,
                'stock_item_id' => $item->id,
                'stock_location_id' => $this->location('main-store')->id,
                'quantity' => '150',
                'unit_id' => $this->unit('g')->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'planned requirement'));

        $this->assertSame(0, ProductionIngredientIssue::query()->count());
        $this->assertSame(0, StockMovement::query()->where('movement_type', StockMovement::TYPE_MANUAL_ISSUE)->count());
    }

    public function test_issuing_beyond_available_stock_is_rejected_by_the_ledger(): void
    {
        [$user, $item, $job, $version] = $this->scenario(8);
        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '50', $user);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/production-ingredient-issues', [
                'production_job_id' => $job->id,
                'recipe_version_id' => $version->id,
                'stock_item_id' => $item->id,
                'stock_location_id' => $this->location('main-store')->id,
                'quantity' => '200',
                'unit_id' => $this->unit('g')->id,
            ])
            ->assertStatus(422);

        $this->assertSame(0, ProductionIngredientIssue::query()->count());
    }

    public function test_issuing_requires_its_own_permission(): void
    {
        [$user, $item, $job, $version] = $this->scenario();
        $reader = $this->staffWith(['production_ingredients.view']);

        $this->actingAs($reader, 'sanctum')
            ->postJson('/api/v1/admin/production-ingredient-issues', [
                'production_job_id' => $job->id,
                'recipe_version_id' => $version->id,
                'stock_item_id' => $item->id,
                'stock_location_id' => $this->location('main-store')->id,
                'quantity' => '10',
                'unit_id' => $this->unit('g')->id,
            ])
            ->assertForbidden();
    }

    /**
     * @return array{0:\App\Models\User,1:\App\Models\StockItem,2:\App\Models\ProductionJob,3:\App\Models\RecipeVersion}
     */
    private function scenario(int $portions = 4): array
    {
        $user = $this->superAdmin();
        $item = $this->item();
        $menuItem = $this->menuItem('Jollof Rice');

        $version = $this->approveVersion($this->recipeFor($menuItem, $user)->versions()->firstOrFail(), [
            $this->ingredient($item->id, '250'),
        ]);

        return [$user, $item, $this->productionJob('Jollof Rice', $portions), $version];
    }
}
