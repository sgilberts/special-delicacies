<?php

namespace Tests\Feature\Inventory;

use App\Models\StockItem;
use App\Models\StockUnit;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (P21.1) — inventory foundation: the approved catalogue, stock items,
 * conversions, item/location configuration and permission enforcement.
 */
class InventoryFoundationTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_the_approved_catalogue_is_seeded_exactly(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');

        $units = $this->getJson('/api/v1/admin/inventory/catalogue/units')->assertOk()->json('data');
        $this->assertSame(['L', 'bag', 'bottle', 'carton', 'g', 'kg', 'ml', 'pack', 'piece'], collect($units)->pluck('code')->sort()->values()->all());
        $this->assertNull(collect($units)->firstWhere('code', 'pack')['factor_to_base']);

        $categories = $this->getJson('/api/v1/admin/inventory/catalogue/categories')->assertOk()->json('data');
        $this->assertSame(['Consumables', 'Finished Goods', 'Ingredients', 'Packaging'], collect($categories)->pluck('name')->sort()->values()->all());

        $locations = $this->getJson('/api/v1/admin/inventory/catalogue/locations')->assertOk()->json('data');
        $this->assertSame(['Kitchen Store', 'Main Store'], collect($locations)->pluck('name')->sort()->values()->all());
    }

    public function test_a_stock_item_is_created_with_conversions_and_locations(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');

        $response = $this->postJson('/api/v1/admin/inventory/items', [
            'sku' => 'rice-001',
            'name' => 'Long Grain Rice',
            'stock_category_id' => $this->category('ingredients')->id,
            'base_unit_id' => $this->unit('g')->id,
            'tracks_batches' => true,
            'tracks_expiry' => true,
            'minimum_stock_quantity' => 5000,
            'locations' => [
                ['stock_location_id' => $this->location('main-store')->id],
                ['stock_location_id' => $this->location('kitchen-store')->id, 'minimum_stock_quantity' => 2000],
            ],
            'conversions' => [
                ['from_unit_id' => $this->unit('kg')->id, 'to_unit_id' => $this->unit('g')->id, 'factor' => 1000],
                ['from_unit_id' => $this->unit('bag')->id, 'to_unit_id' => $this->unit('kg')->id, 'factor' => 25],
            ],
        ])->assertCreated();

        $this->assertSame('RICE-001', $response->json('data.sku'));
        $item = StockItem::query()->where('sku', 'RICE-001')->firstOrFail();
        $this->assertTrue($item->tracks_batches);
        $this->assertSame(2, $item->conversions()->count());
        $this->assertSame(2, $item->locationSettings()->count());
    }

    public function test_duplicate_skus_are_rejected(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->item(['sku' => 'DUP-1']);

        $this->postJson('/api/v1/admin/inventory/items', [
            'sku' => 'DUP-1',
            'name' => 'Duplicate',
            'stock_category_id' => $this->category('ingredients')->id,
            'base_unit_id' => $this->unit('g')->id,
        ])->assertStatus(422)->assertJsonValidationErrors('sku');
    }

    public function test_conflicting_and_self_conversions_are_rejected(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');

        $this->postJson('/api/v1/admin/inventory/items', [
            'sku' => 'BAD-CONV',
            'name' => 'Bad conversion',
            'stock_category_id' => $this->category('ingredients')->id,
            'base_unit_id' => $this->unit('g')->id,
            'conversions' => [
                ['from_unit_id' => $this->unit('kg')->id, 'to_unit_id' => $this->unit('g')->id, 'factor' => 900],
            ],
        ])->assertStatus(422);

        $this->postJson('/api/v1/admin/inventory/items', [
            'sku' => 'SELF-CONV',
            'name' => 'Self conversion',
            'stock_category_id' => $this->category('ingredients')->id,
            'base_unit_id' => $this->unit('g')->id,
            'conversions' => [
                ['from_unit_id' => $this->unit('g')->id, 'to_unit_id' => $this->unit('g')->id, 'factor' => 1],
            ],
        ])->assertStatus(422);
    }

    public function test_a_location_is_deactivated_and_its_history_is_preserved(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $item = $this->item();
        $this->postMovement($item, $this->location('main-store'), 'opening_balance', '1000');

        $this->postJson('/api/v1/admin/inventory/catalogue/locations/'.$this->location('main-store')->id.'/deactivate')
            ->assertOk();

        $this->assertFalse($this->location('main-store')->fresh()->is_active);
        $this->assertSame(1, $item->movements()->count());
    }

    public function test_inventory_permissions_are_enforced_on_the_backend(): void
    {
        $viewer = $this->staffWith(['inventory.view']);
        $this->actingAs($viewer, 'sanctum');

        $this->getJson('/api/v1/admin/inventory/items')->assertOk();

        // Hiding a button is not security: the create route still refuses.
        $this->postJson('/api/v1/admin/inventory/items', [
            'sku' => 'NO-PERM',
            'name' => 'No permission',
            'stock_category_id' => $this->category('ingredients')->id,
            'base_unit_id' => $this->unit('g')->id,
        ])->assertForbidden();

        $this->actingAs($this->staffWith(['orders.view']), 'sanctum');
        $this->getJson('/api/v1/admin/inventory/items')->assertForbidden();
    }

    public function test_the_base_unit_cannot_change_once_movements_exist(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $item = $this->item();
        $this->postMovement($item, $this->location('main-store'), 'opening_balance', '500');

        $this->putJson('/api/v1/admin/inventory/items/'.$item->id, [
            'sku' => $item->sku,
            'name' => $item->name,
            'stock_category_id' => $item->stock_category_id,
            'base_unit_id' => StockUnit::query()->where('code', 'kg')->firstOrFail()->id,
        ])->assertStatus(422);
    }
}
