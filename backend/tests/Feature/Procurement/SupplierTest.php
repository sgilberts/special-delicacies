<?php

namespace Tests\Feature\Procurement;

use App\Models\Supplier;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (P21.5) — supplier directory, duplicate prevention and permissions.
 */
class SupplierTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_supplier_is_created_with_a_generated_code_and_categories(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');

        $response = $this->postJson('/api/v1/admin/suppliers', [
            'name' => 'Accra Fresh Produce',
            'contact_person' => 'Ama Mensah',
            'email' => 'ama@example.test',
            'phone' => '0244000111',
            'category_ids' => [$this->category('ingredients')->id],
        ])->assertCreated();

        $this->assertStringStartsWith('SUP-', $response->json('data.code'));
        $this->assertSame(['Ingredients'], collect($response->json('data.categories'))->pluck('name')->all());
    }

    public function test_duplicate_supplier_codes_are_rejected(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->supplier(['code' => 'SUP-DUP']);

        $this->postJson('/api/v1/admin/suppliers', [
            'code' => 'SUP-DUP',
            'name' => 'Another supplier',
        ])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_a_supplier_is_updated_searched_and_deactivated(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $supplier = $this->supplier(['name' => 'Old Name']);

        $this->putJson('/api/v1/admin/suppliers/'.$supplier->id, [
            'name' => 'New Name',
            'phone' => '0302000111',
        ])->assertOk()->assertJsonPath('data.name', 'New Name');

        $this->getJson('/api/v1/admin/suppliers?search=New')->assertOk()
            ->assertJsonPath('data.0.name', 'New Name');

        $this->postJson('/api/v1/admin/suppliers/'.$supplier->id.'/deactivate')->assertOk();
        $this->assertFalse($supplier->fresh()->is_active);

        $active = $this->getJson('/api/v1/admin/suppliers?status=active')->assertOk()->json('data');
        $this->assertSame([], $active);
    }

    public function test_supplier_activity_reports_raw_operational_counts(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $item = $this->item();
        $supplier = $this->supplier();
        $this->approvedPurchaseOrder($item, $supplier, '10', '2.5000');

        $activity = $this->getJson('/api/v1/admin/suppliers/'.$supplier->id)->assertOk()->json('data.activity');

        $this->assertSame(1, $activity['purchase_orders']);
        $this->assertSame(0, $activity['completed_receipts']);
        $this->assertArrayHasKey('last_delivery_date', $activity);
        // P9: a count, never a score.
        $this->assertArrayNotHasKey('score', $activity);
        $this->assertArrayNotHasKey('rating', $activity);
    }

    public function test_supplier_management_requires_its_own_permission(): void
    {
        $viewer = $this->staffWith(['suppliers.view']);
        $this->actingAs($viewer, 'sanctum');

        $this->getJson('/api/v1/admin/suppliers')->assertOk();
        $this->postJson('/api/v1/admin/suppliers', ['name' => 'Nope'])->assertForbidden();
    }
}
