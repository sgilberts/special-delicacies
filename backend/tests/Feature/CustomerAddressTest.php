<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerAuditLog;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 11B.5 — customer-owned address book.
 */
class CustomerAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_create_an_address_and_the_first_one_becomes_default(): void
    {
        $customer = $this->customer('0204000001');
        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/v1/customer/addresses', $this->payload());

        $response->assertCreated()
            ->assertJsonPath('data.label', 'Home')
            ->assertJsonPath('data.city', 'Accra')
            ->assertJsonPath('data.is_default', true)
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('customer_addresses', [
            'id' => $response->json('data.id'),
            'customer_id' => $customer->id,
            'label' => 'Home',
            'is_default' => true,
        ]);
        $this->assertDatabaseHas('customer_audit_logs', ['customer_id' => $customer->id, 'action' => 'address.created']);
    }

    public function test_customer_can_list_and_update_only_their_own_addresses(): void
    {
        $customer = $this->customer('0204000002');
        $other = $this->customer('0204000003');
        $ownId = $this->postJsonAs($customer, '/api/v1/customer/addresses', $this->payload())->json('data.id');
        $otherAddress = CustomerAddress::create([
            'customer_id' => $other->id,
            'label' => 'Other home',
            'contact_name' => 'Other Person',
            'contact_phone' => '0209999999',
            'address_line' => '9 Elsewhere',
            'city' => 'Kumasi',
        ]);

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/customer/addresses')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownId)
            ->assertJsonMissingPath('data.0.customer_id');

        $this->patchJson("/api/v1/customer/addresses/{$ownId}", ['label' => 'Parents', 'city' => 'Tema'])
            ->assertOk()
            ->assertJsonPath('data.label', 'Parents')
            ->assertJsonPath('data.city', 'Tema');

        $this->assertDatabaseHas('customer_addresses', ['id' => $ownId, 'label' => 'Parents', 'city' => 'Tema']);
        $this->assertSame('Other home', $otherAddress->fresh()->label);
    }

    public function test_customer_can_delete_their_own_address(): void
    {
        $customer = $this->customer('0204000004');
        $id = $this->postJsonAs($customer, '/api/v1/customer/addresses', $this->payload())->json('data.id');

        Sanctum::actingAs($customer);
        $this->deleteJson("/api/v1/customer/addresses/{$id}")->assertOk();

        $this->assertDatabaseMissing('customer_addresses', ['id' => $id]);
        $this->assertDatabaseHas('customer_audit_logs', ['customer_id' => $customer->id, 'action' => 'address.deleted']);
    }

    public function test_changing_the_default_address_leaves_exactly_one_default(): void
    {
        $customer = $this->customer('0204000005');
        $homeId = $this->postJsonAs($customer, '/api/v1/customer/addresses', $this->payload(['label' => 'Home']))->json('data.id');
        $officeId = $this->postJsonAs($customer, '/api/v1/customer/addresses', $this->payload(['label' => 'Office']))->json('data.id');
        $this->assertTrue(CustomerAddress::findOrFail($homeId)->is_default);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/customer/addresses/{$officeId}/default")
            ->assertOk()
            ->assertJsonPath('data.is_default', true);

        $this->assertFalse(CustomerAddress::findOrFail($homeId)->is_default);
        $this->assertSame(1, $customer->addresses()->where('is_default', true)->count());
        $this->assertDatabaseHas('customer_audit_logs', ['customer_id' => $customer->id, 'action' => 'address.default_changed']);
    }

    public function test_creating_an_address_marked_default_clears_the_previous_default(): void
    {
        $customer = $this->customer('0204000006');
        $homeId = $this->postJsonAs($customer, '/api/v1/customer/addresses', $this->payload(['label' => 'Home']))->json('data.id');

        Sanctum::actingAs($customer);
        $officeId = $this->postJson('/api/v1/customer/addresses', $this->payload(['label' => 'Office', 'is_default' => true]))
            ->assertCreated()
            ->assertJsonPath('data.is_default', true)
            ->json('data.id');

        $this->assertFalse(CustomerAddress::findOrFail($homeId)->is_default);
        $this->assertSame(1, $customer->addresses()->where('is_default', true)->count());
        $this->assertSame($officeId, $customer->addresses()->where('is_default', true)->value('id'));
    }

    public function test_customer_cannot_access_or_modify_another_customers_address(): void
    {
        $owner = $this->customer('0204000007');
        $other = $this->customer('0204000008');
        $address = CustomerAddress::create([
            'customer_id' => $owner->id,
            'label' => 'Private home',
            'contact_name' => 'Owner Person',
            'contact_phone' => '0201111111',
            'address_line' => '1 Secret Lane',
            'city' => 'Accra',
            'is_default' => true,
            'is_active' => true,
        ]);

        Sanctum::actingAs($other);
        $this->getJson('/api/v1/customer/addresses')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson("/api/v1/customer/addresses/{$address->id}", ['label' => 'Stolen'])->assertNotFound();
        $this->postJson("/api/v1/customer/addresses/{$address->id}/default")->assertNotFound();
        $this->deleteJson("/api/v1/customer/addresses/{$address->id}")->assertNotFound();

        $this->assertSame('Private home', $address->fresh()->label);
        $this->assertSame($owner->id, $address->fresh()->customer_id);
        $this->assertTrue($address->fresh()->is_default);
        $this->assertSame(0, CustomerAuditLog::where('action', 'address.updated')->count());
    }

    public function test_required_address_fields_are_validated_server_side(): void
    {
        Sanctum::actingAs($this->customer('0204000009'));

        $this->postJson('/api/v1/customer/addresses', ['label' => '', 'contact_phone' => 'abc'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['label', 'contact_name', 'contact_phone', 'address_line', 'city']);

        $this->assertSame(0, CustomerAddress::count());
    }

    public function test_guest_checkout_still_works_without_an_address_book(): void
    {
        $category = MenuCategory::create(['name' => 'Mains', 'slug' => 'mains']);
        $item = MenuItem::create([
            'category_id' => $category->id,
            'name' => 'Jollof Rice',
            'slug' => 'jollof-rice',
            'price' => 25.00,
            'is_available' => true,
        ]);

        $response = $this->postJson('/api/v1/orders', [
            'order_type' => Order::TYPE_PICKUP,
            'customer_name' => 'Walk-in Guest',
            'customer_phone' => '0201234567',
            'payment_method' => 'cash',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
        ]);

        $response->assertCreated();
        $this->assertNull($response->json('data.customer_id'));
        $this->assertSame(1, Order::count());
        $this->assertSame(0, CustomerAddress::count());
    }

    public function test_address_routes_reject_guests_and_staff_tokens(): void
    {
        $this->getJson('/api/v1/customer/addresses')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/customer/addresses')->assertForbidden();
        $this->postJson('/api/v1/customer/addresses', $this->payload())->assertForbidden();
    }

    public function test_phase_11b5_migrations_roll_back_and_reapply_cleanly(): void
    {
        $this->assertTrue(Schema::hasTable('customer_addresses'));
        $this->assertTrue(Schema::hasColumn('organisations', 'type'));

        $this->assertSame(0, Artisan::call('migrate:rollback', [
            '--path' => 'database/migrations/2026_11_30_000002_create_customer_addresses_table.php',
            '--realpath' => false,
        ]), Artisan::output());
        $this->assertFalse(Schema::hasTable('customer_addresses'));

        $this->assertSame(0, Artisan::call('migrate:rollback', [
            '--path' => 'database/migrations/2026_11_30_000001_add_type_to_organisations_table.php',
            '--realpath' => false,
        ]), Artisan::output());
        $this->assertFalse(Schema::hasColumn('organisations', 'type'));

        $this->assertSame(0, Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_11_30_000001_add_type_to_organisations_table.php',
            '--realpath' => false,
        ]), Artisan::output());
        $this->assertSame(0, Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_11_30_000002_create_customer_addresses_table.php',
            '--realpath' => false,
        ]), Artisan::output());

        $this->assertTrue(Schema::hasColumn('organisations', 'type'));
        $this->assertTrue(Schema::hasTable('customer_addresses'));
    }

    private function postJsonAs(Customer $customer, string $uri, array $payload): TestResponse
    {
        Sanctum::actingAs($customer);

        return $this->postJson($uri, $payload);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'label' => 'Home',
            'contact_name' => 'Amina Mensah',
            'contact_phone' => '0201234567',
            'address_line' => '12 Independence Avenue',
            'area' => 'Cantonments',
            'city' => 'Accra',
            'region' => 'Greater Accra',
            'delivery_instructions' => 'Call on arrival',
        ], $overrides);
    }

    private function customer(string $phone): Customer
    {
        return Customer::create([
            'name' => 'Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
    }
}
