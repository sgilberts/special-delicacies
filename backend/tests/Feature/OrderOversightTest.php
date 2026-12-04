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
        $paid = $this->order(['status' => Order::STATUS_CONFIRMED, 'total' => '45.00', 'grand_total' => '45.00']);
        $this->receipt($paid, 'succeeded', '45.00');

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

    public function test_receipts_come_only_from_succeeded_payments(): void
    {
        $order = $this->order(['total' => '200.00', 'grand_total' => '200.00']);

        $this->receipt($order, 'succeeded', '120.00');
        $this->receipt($order, 'failed', '40.00');
        $this->receipt($order, 'cancelled', '25.00');
        $this->receipt($order, 'pending', '15.00');

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/orders')
            ->assertOk()
            ->assertJsonPath('stats.order_value', '200.00')
            ->assertJsonPath('stats.paid_amount', '120.00')
            ->assertJsonPath('stats.outstanding_amount', '80.00');
    }

    public function test_a_cancelled_order_contributes_neither_value_nor_receipts(): void
    {
        $live = $this->order(['total' => '60.00', 'grand_total' => '60.00']);
        $this->receipt($live, 'succeeded', '60.00');

        $cancelled = $this->order([
            'status' => Order::STATUS_CANCELLED,
            'total' => '90.00',
            'grand_total' => '90.00',
        ]);
        $this->receipt($cancelled, 'succeeded', '90.00');

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/orders')
            ->assertOk()
            ->assertJsonPath('stats.total_orders', 2)
            ->assertJsonPath('stats.by_status.cancelled', 1)
            ->assertJsonPath('stats.order_value', '60.00')
            ->assertJsonPath('stats.paid_amount', '60.00')
            ->assertJsonPath('stats.outstanding_amount', '0.00');
    }

    public function test_the_summary_is_independent_of_pagination(): void
    {
        foreach (['40.00', '50.00', '60.00'] as $index => $total) {
            $this->order([
                'order_number' => 'SD-PAGE-'.$index,
                'total' => $total,
                'grand_total' => $total,
            ]);
        }

        Sanctum::actingAs($this->admin);
        $response = $this->getJson('/api/v1/admin/orders?per_page=1')->assertOk();

        $response->assertJsonPath('stats.total_orders', 3)
            ->assertJsonPath('stats.order_value', '150.00')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 3);
    }

    public function test_date_filters_scope_the_summary(): void
    {
        $recent = $this->order(['total' => '20.00', 'grand_total' => '20.00']);
        $old = $this->order(['total' => '70.00', 'grand_total' => '70.00']);
        $old->forceFill(['created_at' => now()->subDays(20), 'updated_at' => now()->subDays(20)])->save();

        Sanctum::actingAs($this->admin);
        $from = now()->subDays(5)->toDateString();

        $this->getJson('/api/v1/admin/orders?from_date='.$from)
            ->assertOk()
            ->assertJsonPath('stats.total_orders', 1)
            ->assertJsonPath('stats.order_value', '20.00');

        $this->getJson('/api/v1/admin/orders?to_date='.now()->subDays(10)->toDateString())
            ->assertOk()
            ->assertJsonPath('stats.total_orders', 1)
            ->assertJsonPath('stats.order_value', '70.00');
    }

    public function test_search_filters_the_summary(): void
    {
        $this->order(['customer_name' => 'Ama Boateng', 'total' => '25.00', 'grand_total' => '25.00']);
        $this->order(['customer_name' => 'Kojo Mensah', 'total' => '75.00', 'grand_total' => '75.00']);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/orders?search=Boateng')
            ->assertOk()
            ->assertJsonPath('stats.total_orders', 1)
            ->assertJsonPath('stats.order_value', '25.00')
            ->assertJsonCount(1, 'data');
    }

    public function test_an_empty_dataset_returns_zeroed_statistics(): void
    {
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/orders')
            ->assertOk()
            ->assertJsonPath('stats.total_orders', 0)
            ->assertJsonPath('stats.order_value', '0.00')
            ->assertJsonPath('stats.paid_amount', '0.00')
            ->assertJsonPath('stats.outstanding_amount', '0.00')
            ->assertJsonPath('stats.currency', 'GHS')
            ->assertJsonCount(0, 'data');
    }

    private function receipt(Order $order, string $status, string $amount): PaymentTransaction
    {
        return PaymentTransaction::create([
            'order_id' => $order->id,
            'payment_purpose' => 'order',
            'transaction_reference' => 'PT-'.Str::upper(Str::random(12)),
            'provider' => 'cash',
            'payment_method' => 'cash',
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => $status,
            'verified_at' => now(),
            'received_at' => now(),
            'reporting_date' => now()->toDateString(),
        ]);
    }
}
