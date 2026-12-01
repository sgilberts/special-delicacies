<?php

namespace Tests\Feature\Inventory;

use App\Models\StockMovement;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (P21.8) — every Phase 21 endpoint enforces its own backend permission.
 *
 * Hiding a navigation link is not security, so this test drives the API directly
 * with accounts that hold exactly one permission.
 */
class InventoryPermissionTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_read_only_inventory_account_cannot_mutate_anything(): void
    {
        $viewer = $this->staffWith(['inventory.view', 'suppliers.view', 'procurement.view']);
        $item = $this->item();
        $this->actingAs($viewer, 'sanctum');

        $payloads = [
            ['/api/v1/admin/inventory/movements/opening-balance', ['stock_item_id' => $item->id, 'stock_location_id' => $this->location('main-store')->id, 'quantity' => 5, 'unit_id' => $item->base_unit_id, 'reason' => 'No permission']],
            ['/api/v1/admin/inventory/movements/issue', ['stock_item_id' => $item->id, 'stock_location_id' => $this->location('main-store')->id, 'quantity' => 5, 'unit_id' => $item->base_unit_id, 'reason' => 'No permission']],
            ['/api/v1/admin/inventory/movements/adjustment', ['stock_item_id' => $item->id, 'stock_location_id' => $this->location('main-store')->id, 'quantity' => 5, 'unit_id' => $item->base_unit_id, 'reason' => 'No permission', 'direction' => 'increase']],
            ['/api/v1/admin/inventory/movements/wastage', ['stock_item_id' => $item->id, 'stock_location_id' => $this->location('main-store')->id, 'quantity' => 5, 'unit_id' => $item->base_unit_id, 'reason' => 'No permission', 'classification' => 'wastage']],
            ['/api/v1/admin/inventory/transfers', ['stock_item_id' => $item->id, 'source_location_id' => $this->location('main-store')->id, 'destination_location_id' => $this->location('kitchen-store')->id, 'quantity' => 5, 'unit_id' => $item->base_unit_id]],
            ['/api/v1/admin/inventory/stock-counts', ['stock_location_id' => $this->location('main-store')->id]],
            ['/api/v1/admin/suppliers', ['name' => 'No permission supplier']],
            ['/api/v1/admin/purchase-requisitions', ['reason' => 'No permission', 'lines' => [['stock_item_id' => $item->id, 'quantity' => 1, 'unit_id' => $item->base_unit_id]]]],
            ['/api/v1/admin/purchase-orders', ['supplier_id' => $this->supplier()->id, 'lines' => [['stock_item_id' => $item->id, 'quantity' => 1, 'unit_id' => $item->base_unit_id, 'unit_price' => 1]]]],
            ['/api/v1/admin/supplier-invoices', ['supplier_id' => $this->supplier()->id, 'invoice_number' => 'INV-X', 'invoice_date' => now()->toDateString(), 'amount' => 1]],
        ];

        foreach ($payloads as [$url, $payload]) {
            $this->postJson($url, $payload)->assertForbidden();
        }

        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_each_operation_succeeds_for_an_account_holding_its_own_permission(): void
    {
        $item = $this->item();
        $main = $this->location('main-store');

        $cases = [
            'inventory.record_opening_balances' => ['/api/v1/admin/inventory/movements/opening-balance', ['stock_item_id' => $item->id, 'stock_location_id' => $main->id, 'quantity' => 100, 'unit_id' => $item->base_unit_id, 'reason' => 'Opening count']],
            'inventory.issue_stock' => ['/api/v1/admin/inventory/movements/issue', ['stock_item_id' => $item->id, 'stock_location_id' => $main->id, 'quantity' => 10, 'unit_id' => $item->base_unit_id, 'reason' => 'Kitchen issue']],
            'inventory.adjust_stock' => ['/api/v1/admin/inventory/movements/adjustment', ['stock_item_id' => $item->id, 'stock_location_id' => $main->id, 'quantity' => 5, 'unit_id' => $item->base_unit_id, 'reason' => 'Count correction', 'direction' => 'increase']],
            'inventory.record_wastage' => ['/api/v1/admin/inventory/movements/wastage', ['stock_item_id' => $item->id, 'stock_location_id' => $main->id, 'quantity' => 5, 'unit_id' => $item->base_unit_id, 'reason' => 'Spilled', 'classification' => 'wastage']],
            'inventory.transfer_stock' => ['/api/v1/admin/inventory/transfers', ['stock_item_id' => $item->id, 'source_location_id' => $main->id, 'destination_location_id' => $this->location('kitchen-store')->id, 'quantity' => 10, 'unit_id' => $item->base_unit_id]],
            'inventory.manage_stock_counts' => ['/api/v1/admin/inventory/stock-counts', ['stock_location_id' => $main->id, 'item_ids' => [$item->id]]],
            'suppliers.manage' => ['/api/v1/admin/suppliers', ['name' => 'Authorised Supplier']],
        ];

        foreach ($cases as $permission => [$url, $payload]) {
            $this->actingAs($this->staffWith([$permission]), 'sanctum');
            $response = $this->postJson($url, $payload);
            $this->assertContains($response->status(), [200, 201], "{$permission} failed with {$response->status()}: ".$response->getContent());
        }
    }

    public function test_report_permissions_are_separate_from_operational_permissions(): void
    {
        $this->actingAs($this->staffWith(['inventory.view']), 'sanctum');
        $this->getJson('/api/v1/admin/inventory/reports/stock-on-hand')->assertForbidden();

        $this->actingAs($this->staffWith(['inventory.view_reports']), 'sanctum');
        $this->getJson('/api/v1/admin/inventory/reports/stock-on-hand')->assertOk();
    }

    public function test_procurement_approval_is_separate_from_creation(): void
    {
        $creator = $this->staffWith(['procurement.view', 'procurement.create_requisitions']);
        $item = $this->item();

        $this->actingAs($creator, 'sanctum');
        $created = $this->postJson('/api/v1/admin/purchase-requisitions', [
            'reason' => 'Separate approval',
            'lines' => [['stock_item_id' => $item->id, 'quantity' => 2, 'unit_id' => $item->base_unit_id]],
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/admin/purchase-requisitions/'.$created['id'].'/submit')->assertOk();
        $this->postJson('/api/v1/admin/purchase-requisitions/'.$created['id'].'/approve')->assertForbidden();

        $this->actingAs($this->staffWith(['procurement.view', 'procurement.approve_requisitions']), 'sanctum');
        $this->postJson('/api/v1/admin/purchase-requisitions/'.$created['id'].'/approve')->assertOk();
    }

    public function test_an_ordinary_administrator_role_does_not_receive_phase_21_permissions(): void
    {
        $adminRole = \App\Models\Role::query()->where('slug', 'admin')->firstOrFail();
        $slugs = $adminRole->permissions()->pluck('slug');

        foreach (['inventory.view', 'procurement.view', 'suppliers.manage'] as $slug) {
            $this->assertFalse($slugs->contains($slug), "The admin role must not receive {$slug} automatically.");
        }
    }
}
