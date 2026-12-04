<?php

namespace Tests\Feature;

use App\Events\OrderStatusChanged;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 28 — Order Oversight totals and the real-time status transition.
 *
 * The dashboard previously read a field the API never returns (and summed only
 * the loaded page), so every figure showed zero.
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
            'order_number' => 'SD-20261204-'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT),
            'order_type' => Order::TYPE_PICKUP,
            'customer_name' => 'Oversight Guest '.$sequence,
            'customer_phone' => '0244000111',
            'status' => Order::STATUS_COMPLETED,
            'subtotal' => '50.00',
            'delivery_fee' => '0.00',
            'total' => '50.00',
            'grand_total' => '50.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PAID,
        ], $overrides));
    }

    public function test_the_summary_reports_counts_and_money_for_the_whole_filtered_set(): void
    {
        $this->order(['status' => Order::STATUS_COMPLETED, 'payment_status' => Order::PAYMENT_STATUS_PAID]);
        $this->order(['status' => Order::STATUS_COMPLETED, 'payment_status' => Order::PAYMENT_STATUS_PAID]);
        $this->order(['status' => Order::STATUS_PENDING, 'payment_status' => Order::PAYMENT_STATUS_PENDING, 'total' => '40.00', 'grand_total' => '40.00', 'subtotal' => '40.00']);

        Sanctum::actingAs($this->admin);

        $firstPage = $this->getJson('/api/v1/admin/orders?per_page=1')->assertOk()->json();
        $secondPage = $this->getJson('/api/v1/admin/orders?per_page=1&page=2')->assertOk()->json();

        $this->assertCount(1, $firstPage['data']);
        $this->assertSame(3, $firstPage['summary']['total_orders']);
        $this->assertSame(2, $firstPage['summary']['counts']['completed']);
        $this->assertSame(1, $firstPage['summary']['counts']['pending']);
        $this->assertSame('140.00', $firstPage['summary']['financials']['order_value']);
        $this->assertSame('100.00', $firstPage['summary']['financials']['paid_amount']);
        $this->assertSame('40.00', $firstPage['summary']['financials']['outstanding_amount']);

        // The summary does not move with pagination.
        $this->assertSame($firstPage['summary'], $secondPage['summary']);
    }

    public function test_cancelled_orders_are_counted_but_excluded_from_order_value(): void
    {
        $this->order(['status' => Order::STATUS_COMPLETED, 'payment_status' => Order::PAYMENT_STATUS_PAID, 'total' => '50.00']);
        $this->order(['status' => Order::STATUS_CANCELLED, 'payment_status' => Order::PAYMENT_STATUS_PENDING, 'total' => '99.00']);

        Sanctum::actingAs($this->admin);
        $summary = $this->getJson('/api/v1/admin/orders')->assertOk()->json('summary');

        $this->assertSame(2, $summary['total_orders']);
        $this->assertSame(1, $summary['counts']['cancelled']);
        $this->assertSame('50.00', $summary['financials']['order_value']);
        $this->assertSame('0.00', $summary['financials']['outstanding_amount']);
    }

    public function test_filters_apply_to_the_summary_as_well_as_the_rows(): void
    {
        $this->order(['status' => Order::STATUS_COMPLETED]);
        $this->order(['status' => Order::STATUS_PREPARING, 'payment_status' => Order::PAYMENT_STATUS_PENDING]);

        Sanctum::actingAs($this->admin);
        $summary = $this->getJson('/api/v1/admin/orders?status=preparing')->assertOk()->json('summary');

        $this->assertSame(1, $summary['total_orders']);
        $this->assertSame(1, $summary['counts']['preparing']);
        $this->assertSame('50.00', $summary['financials']['order_value']);
    }

    public function test_monetary_totals_are_withheld_from_staff_without_financial_visibility(): void
    {
        $this->order();

        $permission = Permission::firstOrCreate(['slug' => 'orders.view'], ['name' => 'View orders', 'description' => 'View orders']);
        $role = Role::create(['name' => 'Order Viewer', 'slug' => 'order-viewer']);
        $role->permissions()->sync([$permission->id]);
        $viewer = User::factory()->create(['is_active' => true]);
        $viewer->roles()->attach($role);

        Sanctum::actingAs($viewer);
        $response = $this->getJson('/api/v1/admin/orders')->assertOk()->json();

        $this->assertSame(1, $response['summary']['total_orders']);
        $this->assertNull($response['summary']['financials']);
        $this->assertArrayNotHasKey('total', $response['data'][0]);
    }

    public function test_a_status_update_returns_the_order_and_announces_it_once_after_commit(): void
    {
        $order = $this->order(['status' => Order::STATUS_PENDING, 'payment_status' => Order::PAYMENT_STATUS_PENDING]);

        Event::fake([OrderStatusChanged::class]);
        Sanctum::actingAs($this->admin);

        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => Order::STATUS_CONFIRMED])
            ->assertOk()
            ->assertJsonPath('data.status', Order::STATUS_CONFIRMED);

        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'previous_status' => Order::STATUS_PENDING,
            'new_status' => Order::STATUS_CONFIRMED,
            'changed_by' => $this->admin->id,
        ]);

        Event::assertDispatchedTimes(OrderStatusChanged::class, 1);
        Event::assertDispatched(OrderStatusChanged::class, function (OrderStatusChanged $event) use ($order) {
            return $event->order->id === $order->id
                && $event->previousStatus === Order::STATUS_PENDING
                && $event->order->status === Order::STATUS_CONFIRMED
                && $event->actorId === $this->admin->id;
        });
    }

    public function test_an_invalid_transition_is_rejected_and_announces_nothing(): void
    {
        $order = $this->order(['status' => Order::STATUS_PENDING, 'payment_status' => Order::PAYMENT_STATUS_PENDING]);

        Event::fake([OrderStatusChanged::class]);
        Sanctum::actingAs($this->admin);

        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => Order::STATUS_READY])
            ->assertStatus(422);

        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
        Event::assertNotDispatched(OrderStatusChanged::class);
    }
}
