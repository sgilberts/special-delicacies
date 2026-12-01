<?php

namespace Tests\Feature\Recipes;

use App\Models\StockMovement;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\Feature\Concerns\CreatesRecipeFixtures;
use Tests\TestCase;

/**
 * Phase 22 (P22.4/P22.5) — requirements from confirmed work only, portion
 * scaling, per-location availability and read-only shortages.
 */
class IngredientRequirementTest extends TestCase
{
    use CreatesInventoryFixtures, CreatesRecipeFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_only_confirmed_orders_and_accepted_production_are_required(): void
    {
        $user = $this->superAdmin();
        $item = $this->item();
        $menuItem = $this->menuItem('Jollof Rice');

        $this->approveVersion($this->recipeFor($menuItem, $user)->versions()->firstOrFail(), [
            $this->ingredient($item->id, '250'),
        ]);

        $this->confirmedOrder('Jollof Rice', 30);
        $this->confirmedOrder('Jollof Rice', 50, \App\Models\Order::STATUS_PENDING);
        $this->confirmedOrder('Jollof Rice', 70, \App\Models\Order::STATUS_CANCELLED);
        $this->productionJob('Jollof Rice', 20);

        $run = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/ingredient-requirements/calculate')
            ->assertCreated()
            ->json('data');

        $this->assertSame(1, $run['summary']['confirmed_orders']);
        $this->assertSame(1, $run['summary']['approved_production_jobs']);
        $this->assertContains('unconfirmed (pending) orders', $run['excluded']);
        $this->assertContains('cancelled orders', $run['excluded']);

        // 30 order portions + 20 production portions = 50 portions at 25 g each.
        $line = $this->lineFor($run, $item->id, $this->location('main-store')->id);
        $this->assertEqualsWithDelta(1250.0, (float) $line['required_base_quantity'], 0.001);
        $this->assertCount(2, $line['sources']);
    }

    public function test_requirements_report_per_location_availability_and_shortage_without_moving_stock(): void
    {
        $user = $this->superAdmin();
        $item = $this->item();
        $menuItem = $this->menuItem('Jollof Rice');

        $this->approveVersion($this->recipeFor($menuItem, $user)->versions()->firstOrFail(), [
            $this->ingredient($item->id, '250'),
        ]);

        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '1000');
        $this->confirmedOrder('Jollof Rice', 60);

        $movementCount = StockMovement::query()->count();

        $run = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/ingredient-requirements/calculate')
            ->assertCreated()
            ->json('data');

        $line = $this->lineFor($run, $item->id, $this->location('main-store')->id);

        $this->assertEqualsWithDelta(1500.0, (float) $line['required_base_quantity'], 0.001);
        $this->assertEqualsWithDelta(1000.0, (float) $line['available_quantity'], 0.001);
        $this->assertEqualsWithDelta(500.0, (float) $line['shortage_quantity'], 0.001);

        $summaryItem = collect($run['summary']['ingredients'])->firstWhere('stock_item_id', $item->id);
        $this->assertEqualsWithDelta(500.0, (float) $summaryItem['overall_shortage'], 0.001);
        $this->assertSame(1, $run['summary']['shortages']);

        // A calculation never posts a movement or reserves stock.
        $this->assertSame($movementCount, StockMovement::query()->count());
        $this->assertSame('1000.000', app(\App\Services\Inventory\StockLedgerService::class)
            ->balanceFor($item->id, $this->location('main-store')->id));
    }

    public function test_a_menu_item_without_an_approved_recipe_is_reported_as_unresolved(): void
    {
        $user = $this->superAdmin();
        $this->menuItem('Waakye');
        $this->confirmedOrder('Waakye', 12);

        $run = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/ingredient-requirements/calculate')
            ->assertCreated()
            ->json('data');

        $this->assertCount(1, $run['unresolved']);
        $this->assertSame('Waakye', $run['unresolved'][0]['item_name']);
        $this->assertStringContainsString('No approved current recipe', $run['unresolved'][0]['reason']);
        $this->assertSame(0, $run['summary']['items']);
    }

    public function test_a_production_line_whose_name_matches_no_menu_item_is_reported(): void
    {
        $user = $this->superAdmin();
        $this->productionJob('Unlisted Dish', 5);

        $run = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/ingredient-requirements/calculate')
            ->assertCreated()
            ->json('data');

        $this->assertCount(1, $run['unresolved']);
        $this->assertStringContainsString('matches no menu item', $run['unresolved'][0]['reason']);
    }

    private function lineFor(array $run, int $itemId, int $locationId): array
    {
        $line = collect($run['lines'])->first(
            fn (array $row) => (int) $row['stock_item_id'] === $itemId && (int) $row['location_id'] === $locationId
        );

        $this->assertNotNull($line, 'Expected a requirement line for the item and location.');

        return $line;
    }
}
