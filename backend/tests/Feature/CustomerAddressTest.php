<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DeliveryZone;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 11B.5 Task B — customer-owned delivery addresses.
 */
class CustomerAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_create_an_address_and_the_first_address_becomes_default(): void
    {
        $customer = $this->customer('0201300001');
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/customer/addresses', $this->payload(['is_default' => false]))
            ->assertCreated()
            ->assertJsonPath('data.is_default', true)
            ->assertJsonPath('data.city', 'Accra');

        $this->assertDatabaseHas('customer_addresses', [
            'customer_id' => $customer->id,
            'recipient_name' => 'Ama Mensah',
            'is_default' => true,
        ]);
    }

    public function test_customer_only_sees_their_own_addresses(): void
    {
        $customer = $this->customer('0201300002');
        $other = $this->customer('0201300003');
        CustomerAddress::create($this->payload(['customer_id' => $customer->id, 'is_default' => true]));
        CustomerAddress::create($this->payload(['customer_id' => $other->id, 'label' => 'Other home', 'is_default' => true]));
        Sanctum::actingAs($customer);

        $response = $this->getJson('/api/v1/customer/addresses')->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('Home', $response->json('data.0.label'));
    }

    public function test_customer_can_update_their_own_address(): void
    {
        $customer = $this->customer('0201300004');
        $address = CustomerAddress::create($this->payload(['customer_id' => $customer->id, 'is_default' => true]));
        Sanctum::actingAs($customer);

        $this->patchJson("/api/v1/customer/addresses/{$address->id}", ['city' => 'Kumasi', 'region' => 'Ashanti'])
            ->assertOk()
            ->assertJsonPath('data.city', 'Kumasi');

        $this->assertSame('Kumasi', $address->fresh()->city);
        $this->assertSame('Ama Mensah', $address->fresh()->recipient_name);
    }

    public function test_customer_can_delete_their_own_address(): void
    {
        $customer = $this->customer('0201300005');
        $address = CustomerAddress::create($this->payload(['customer_id' => $customer->id, 'is_default' => true]));
        Sanctum::actingAs($customer);

        $this->deleteJson("/api/v1/customer/addresses/{$address->id}")->assertOk();

        $this->assertDatabaseMissing('customer_addresses', ['id' => $address->id]);
    }

    public function test_changing_the_default_address_clears_the_previous_default(): void
    {
        $customer = $this->customer('0201300006');
        $first = CustomerAddress::create($this->payload(['customer_id' => $customer->id, 'is_default' => true]));
        $second = CustomerAddress::create($this->payload(['customer_id' => $customer->id, 'label' => 'Office', 'is_default' => false]));
        Sanctum::actingAs($customer);

        $this->patchJson("/api/v1/customer/addresses/{$second->id}", ['is_default' => true])
            ->assertOk()
            ->assertJsonPath('data.is_default', true);

        $this->assertFalse($first->fresh()->is_default);
        $this->assertTrue($second->fresh()->is_default);
        $this->assertSame(1, CustomerAddress::query()->where('customer_id', $customer->id)->where('is_default', true)->count());
    }

    public function test_customer_cannot_read_or_change_another_customers_address(): void
    {
        $owner = $this->customer('0201300007');
        $intruder = $this->customer('0201300008');
        $address = CustomerAddress::create($this->payload(['customer_id' => $owner->id, 'is_default' => true]));
        Sanctum::actingAs($intruder);

        $this->patchJson("/api/v1/customer/addresses/{$address->id}", ['city' => 'Tamale'])->assertNotFound();
        $this->deleteJson("/api/v1/customer/addresses/{$address->id}")->assertNotFound();

        $this->assertSame('Accra', $address->fresh()->city);
        $this->assertDatabaseHas('customer_addresses', ['id' => $address->id]);
    }

    public function test_required_address_fields_are_validated_server_side(): void
    {
        Sanctum::actingAs($this->customer('0201300009'));

        $this->postJson('/api/v1/customer/addresses', ['label' => 'Home'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['recipient_name', 'phone', 'address_line', 'city']);

        $this->postJson('/api/v1/customer/addresses', $this->payload(['phone' => 'call me']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->assertSame(0, CustomerAddress::query()->count());
    }

    public function test_inactive_address_cannot_remain_the_default(): void
    {
        $customer = $this->customer('0201300010');
        $address = CustomerAddress::create($this->payload(['customer_id' => $customer->id, 'is_default' => true]));
        Sanctum::actingAs($customer);

        $this->patchJson("/api/v1/customer/addresses/{$address->id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_default', false);

        $this->assertFalse($address->fresh()->is_default);
    }

    public function test_staff_authentication_cannot_be_used_for_customer_addresses(): void
    {
        $staff = User::create([
            'name' => 'Staff User',
            'email' => 'address-staff@example.test',
            'password' => bcrypt('secret'),
            'is_active' => true,
        ]);
        $staff->roles()->attach(Role::create(['name' => 'Address Staff', 'slug' => 'address-staff-'.uniqid()]));
        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/customer/addresses')->assertForbidden();
        $this->postJson('/api/v1/customer/addresses', $this->payload())->assertForbidden();

        $this->assertSame(0, CustomerAddress::query()->count());
    }

    public function test_guest_checkout_still_uses_the_free_text_delivery_address(): void
    {
        $zone = DeliveryZone::create(['name' => 'Accra Central', 'delivery_fee' => '15.00', 'is_active' => true]);
        $category = MenuCategory::create(['name' => 'Mains', 'slug' => 'mains-'.uniqid(), 'sort_order' => 1, 'is_active' => true]);
        $item = MenuItem::create([
            'category_id' => $category->id,
            'name' => 'Jollof Rice',
            'slug' => 'jollof-'.uniqid(),
            'price' => '35.00',
            'is_available' => true,
        ]);

        // Home delivery is online-paid, so the public checkout needs a gateway.
        PaymentGateway::create([
            'provider' => 'paystack', 'display_name' => 'Paystack',
            'public_key' => '******', 'secret_key' => '******',
            'is_enabled' => true, 'is_default' => true,
        ]);
        Http::fake(['https://api.paystack.co/transaction/initialize' => Http::response([
            'status' => true,
            'data' => ['authorization_url' => 'https://checkout.paystack.com/guest-session'],
        ], 200)]);

        $response = $this->postJson('/api/v1/orders', [
            'order_type' => Order::TYPE_DELIVERY,
            'customer_name' => 'Guest Buyer',
            'customer_phone' => '0244000111',
            'customer_email' => 'guest.buyer@example.test',
            'payment_method' => 'gateway',
            'delivery_zone_id' => $zone->id,
            'delivery_address' => '18 Oxford Street, Osu',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('orders', [
            'order_number' => $response->json('data.order_number'),
            'delivery_address' => '18 Oxford Street, Osu',
        ]);
        $this->assertSame(0, CustomerAddress::query()->count());
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'label' => 'Home',
            'recipient_name' => 'Ama Mensah',
            'phone' => '+233 24 123 4567',
            'address_line' => '12 Ring Road',
            'area' => 'Osu',
            'city' => 'Accra',
            'region' => 'Greater Accra',
            'delivery_instructions' => 'Call on arrival',
            'is_default' => false,
        ], $overrides);
    }

    private function customer(string $phone): Customer
    {
        static $number = 0;
        $number++;

        return Customer::create([
            'name' => 'Customer '.$number,
            'phone' => $phone,
            'email' => "address{$number}@example.test",
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
    }
}
