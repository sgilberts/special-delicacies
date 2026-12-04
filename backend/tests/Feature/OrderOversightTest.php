<?php

namespace Tests\Feature;

use App\Events\OrderStatusUpdated;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Order Oversight — the status summary on the admin order list and the
 * realtime event that keeps the panel current.
 */
class OrderOversightTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());
    }

    private function order(array $overrides = []): Order
    {
        static $sequence = 0;
        $sequence++;

        return Order::create(array_merge([
            'order_number' => 'SD-OVERSIGHT-'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT),
            'order_type' => Order::TYPE_PICKUP,
            'customer_name' => 'Oversight Guest',
            'customer_phone' => '0244000222',
            'status' => Order::STATUS_CONFIRMED,
            'subtotal' => '45.00',
            'delivery_fee' => '0.00',
            'total' => '45.00',
            'grand_total' => '45.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PAID,
        ], $overrides));
    }

    private function staffWith(array $permissionSlugs): User
    {
        $role = Role::create(['name' => 'Oversight Role '.Str::random(6), 'slug' => 'oversight-role-'.Str::random(8)]);
        $permissionIds = collect($permissionSlugs)->map(fn (string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => Str::headline($slug), 'description' => $slug],
        )->id);
        $role->permissions()->sync($permissionIds);
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    public function test_the_order_list_summarises_statuses_and_financial_totals(): void
    {
        $this->order(['status' => Order::STATUS_CONFIRMED, 'total' => '45.00', 'grand_total' => '45.00']);
        $this->order([
            'status' => Order::STATUS_PREPARING,
            'total' => '55.00',
            'grand_total' => '55.00',
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);
        $this->order([
            'status' => Order::STATUS_CANCELLED,
            'total' => '30.00',
            'grand_total' => '30.00',
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);

        Sanctum::actingAs($this->admin);
        $response = $this->getJson('/api/v1/admin/orders')->assertOk();

        $response->assertJsonPath('stats.total_orders', 3)
            ->assertJsonPath('stats.by_status.confirmed', 1)
            ->assertJsonPath('stats.by_status.preparing', 1)
            ->assertJsonPath('stats.by_status.cancelled', 1)
            ->assertJsonPath('stats.by_status.ready', 0)
            ->assertJsonPath('stats.currency', 'GHS')
            ->assertJsonPath('stats.financials_visible', true)
            ->assertJsonPath('stats.order_value', '100.00')
            ->assertJsonPath('stats.paid_amount', '45.00')
            ->assertJsonPath('stats.outstanding_amount', '55.00');
    }

    public function test_the_summary_follows_the_applied_filters(): void
    {
        $this->order(['status' => Order::STATUS_CONFIRMED]);
        $this->order(['status' => Order::STATUS_COMPLETED]);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/orders?status=confirmed')
            ->assertOk()
            ->assertJsonPath('stats.total_orders', 1)
            ->assertJsonPath('stats.by_status.confirmed', 1)
            ->assertJsonPath('stats.by_status.completed', 0);
    }

    public function test_financial_totals_are_hidden_without_financial_visibility(): void
    {
        $this->order();

        Sanctum::actingAs($this->staffWith(['orders.view']));
        $this->getJson('/api/v1/admin/orders')
            ->assertOk()
            ->assertJsonPath('stats.financials_visible', false)
            ->assertJsonPath('stats.total_orders', 1)
            ->assertJsonPath('stats.order_value', null)
            ->assertJsonPath('stats.paid_amount', null)
            ->assertJsonPath('stats.outstanding_amount', null);
    }

    public function test_a_status_change_event_carries_operational_facts_only(): void
    {
        $order = $this->order();

        $event = new OrderStatusUpdated($order->fresh(), Order::STATUS_PENDING, 'Kitchen started', $this->admin->id, $this->admin->name);
        $payload = $event->broadcastWith();

        $this->assertSame($order->id, $payload['order_id']);
        $this->assertSame($order->order_number, $payload['order_number']);
        $this->assertSame(Order::STATUS_PENDING, $payload['previous_status']);
        $this->assertSame(Order::STATUS_CONFIRMED, $payload['new_status']);
        $this->assertSame('Kitchen started', $payload['note']);
        $this->assertSame($this->admin->id, $payload['actor']['id']);
        $this->assertArrayNotHasKey('total', $payload);
        $this->assertArrayNotHasKey('customer_phone', $payload);

        $channels = array_map(fn ($channel) => (string) $channel, $event->broadcastOn());
        $this->assertContains('private-orders.admin', $channels);
        $this->assertContains('private-orders.kitchen', $channels);
        $this->assertSame('order.status.updated', $event->broadcastAs());
    }

    public function test_the_admin_order_channel_requires_order_visibility(): void
    {
        $channels = Broadcast::driver()->getChannels();
        $this->assertArrayHasKey('orders.admin', $channels);

        $this->assertTrue((bool) $channels['orders.admin']($this->staffWith(['orders.view'])));
        $this->assertTrue((bool) $channels['orders.admin']($this->staffWith(['orders.status.update'])));
        $this->assertFalse((bool) $channels['orders.admin']($this->staffWith(['inventory.view'])));
    }
}
