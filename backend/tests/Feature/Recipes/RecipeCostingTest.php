<?php

namespace Tests\Feature\Recipes;

use App\Models\MenuItem;
use App\Models\RecipeCostSnapshot;
use App\Models\StockMovement;
use App\Services\Procurement\PurchaseOrderService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\Feature\Concerns\CreatesRecipeFixtures;
use Tests\TestCase;

/**
 * Phase 22 (P22.6) — estimated costing from accepted receipt costs, the
 * approved-PO fallback, missing-cost handling, margins and snapshot behaviour.
 */
class RecipeCostingTest extends TestCase
{
    use CreatesInventoryFixtures, CreatesRecipeFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_the_latest_accepted_receipt_cost_is_converted_to_the_base_unit(): void
    {
        $user = $this->superAdmin();
        $item = $this->item();
        $menuItem = $this->menuItem('Jollof Rice', '10.00');

        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_GOODS_RECEIPT, '1', $user, [
            'unit_id' => $this->unit('kg')->id,
            'unit_cost' => '12.0000',
        ]);

        $recipe = $this->recipeFor($menuItem, $user);
        $this->approveVersion($recipe->versions()->firstOrFail(), [$this->ingredient($item->id, '250')]);

        $cost = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/recipes/'.$recipe->id.'/cost')
            ->assertOk()
            ->json('data');

        $estimate = $cost['estimate'];

        $this->assertSame('complete', $estimate['status']);
        $this->assertEqualsWithDelta(3.00, (float) $estimate['batch_cost'], 0.001);
        $this->assertEqualsWithDelta(0.30, (float) $estimate['cost_per_portion'], 0.001);
        $this->assertEqualsWithDelta(9.70, (float) $estimate['margin_amount'], 0.001);
        $this->assertEqualsWithDelta(97.00, (float) $estimate['margin_percentage'], 0.01);
        $this->assertEqualsWithDelta(3.00, (float) $estimate['food_cost_percentage'], 0.01);

        // R16: costing never writes a menu price.
        $this->assertSame('10.00', (string) MenuItem::query()->findOrFail($menuItem->id)->price);

        // The approval snapshot is present and matches the estimate.
        $this->assertSame('approval', $cost['approved_snapshot']['reason']);
        $this->assertEqualsWithDelta(3.00, (float) $cost['approved_snapshot']['batch_cost'], 0.001);
    }

    public function test_an_approved_purchase_order_price_is_the_fallback_cost(): void
    {
        $user = $this->superAdmin();
        $item = $this->item();
        $menuItem = $this->menuItem('Fried Rice', '12.00');

        $this->approvedPurchaseOrder($item, $this->supplier(), '10.000', '0.0100');

        $recipe = $this->recipeFor($menuItem, $user);
        $this->approveVersion($recipe->versions()->firstOrFail(), [$this->ingredient($item->id, '250')]);

        $estimate = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/recipes/'.$recipe->id.'/cost')
            ->assertOk()
            ->json('data.estimate');

        $this->assertSame('complete', $estimate['status']);
        $this->assertSame('purchase_order', $estimate['lines'][0]['source']);
        $this->assertEqualsWithDelta(2.50, (float) $estimate['batch_cost'], 0.001);
    }

    public function test_an_ingredient_with_no_verified_cost_makes_the_total_unavailable(): void
    {
        $user = $this->superAdmin();
        $item = $this->item();
        $menuItem = $this->menuItem('Banku', '15.00');

        $recipe = $this->recipeFor($menuItem, $user);
        $this->approveVersion($recipe->versions()->firstOrFail(), [$this->ingredient($item->id, '250')]);

        $estimate = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/recipes/'.$recipe->id.'/cost')
            ->assertOk()
            ->json('data.estimate');

        $this->assertSame('incomplete', $estimate['status']);
        $this->assertNull($estimate['batch_cost']);
        $this->assertNull($estimate['cost_per_portion']);
        $this->assertNull($estimate['margin_amount']);
        $this->assertCount(1, $estimate['missing_items']);
    }

    public function test_recalculation_writes_a_new_snapshot_without_rewriting_the_approval_snapshot(): void
    {
        $user = $this->superAdmin();
        $item = $this->item();
        $menuItem = $this->menuItem('Waakye', '8.00');

        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_GOODS_RECEIPT, '1', $user, [
            'unit_id' => $this->unit('kg')->id,
            'unit_cost' => '10.0000',
        ]);

        $recipe = $this->recipeFor($menuItem, $user);
        $version = $this->approveVersion($recipe->versions()->firstOrFail(), [$this->ingredient($item->id, '500')]);

        $approvalSnapshot = RecipeCostSnapshot::query()->where('reason', 'approval')->firstOrFail();
        $this->assertEqualsWithDelta(5.00, (float) $approvalSnapshot->batch_cost, 0.001);

        $recalculated = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/recipes/'.$recipe->id.'/cost/recalculate')
            ->assertOk()
            ->json('data');

        $this->assertSame('recalculation', $recalculated['reason']);
        $this->assertSame(2, RecipeCostSnapshot::query()->where('recipe_version_id', $version->id)->count());
        $this->assertEqualsWithDelta(5.00, (float) $approvalSnapshot->refresh()->batch_cost, 0.001);
    }

    public function test_costs_in_different_currencies_are_never_summed(): void
    {
        $user = $this->superAdmin();
        $ghsItem = $this->item();
        $usdItem = $this->item();
        $menuItem = $this->menuItem('Continental Plate', '20.00');

        $this->postMovement($ghsItem, $this->location('main-store'), StockMovement::TYPE_GOODS_RECEIPT, '1', $user, [
            'unit_id' => $this->unit('kg')->id,
            'unit_cost' => '10.0000',
        ]);

        $po = app(PurchaseOrderService::class)->create($user, [
            'supplier_id' => $this->supplier()->id,
            'currency' => 'USD',
            'lines' => [[
                'stock_item_id' => $usdItem->id,
                'quantity' => '1.000',
                'unit_id' => $this->unit('kg')->id,
                'unit_price' => '5.0000',
            ]],
        ]);
        $po = app(PurchaseOrderService::class)->submit($po, $user);
        app(PurchaseOrderService::class)->approve($po, $user);

        $recipe = $this->recipeFor($menuItem, $user);
        $this->approveVersion($recipe->versions()->firstOrFail(), [
            $this->ingredient($ghsItem->id, '250'),
            $this->ingredient($usdItem->id, '250'),
        ]);

        $estimate = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/recipes/'.$recipe->id.'/cost')
            ->assertOk()
            ->json('data.estimate');

        $this->assertSame('incomplete', $estimate['status']);
        $this->assertNull($estimate['batch_cost']);
        $this->assertNotEmpty($estimate['missing_items']);
        $this->assertStringContainsString('cannot be combined', $estimate['missing_items'][0]['reason']);
    }
}
