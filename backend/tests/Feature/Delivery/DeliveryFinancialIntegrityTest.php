<?php

namespace Tests\Feature\Delivery;

use App\Models\DriverProfile;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\ProductionJob;
use App\Services\Delivery\DeliveryDispatchService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesDeliveryFixtures;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 24 (P24.13 E) — financial integrity across the delivery lifecycle.
 *
 * Dispatch, driver actions and delivery completion never change an order's food
 * amount, never mark a payment paid, and never create a gateway transaction.
 */
class DeliveryFinancialIntegrityTest extends TestCase
{
    use RefreshDatabase, CreatesDeliveryFixtures, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function paidDelivery(array $overrides = []): ProductionJob
    {
        return $this->packagedDelivery(array_merge([
            'payment_method' => Order::PAYMENT_METHOD_GATEWAY,
            'payment_status' => Order::PAYMENT_STATUS_PAID,
            'delivery_fee_payment_method' => 'cash_on_delivery',
            'delivery_fee_payment_status' => Order::DELIVERY_FEE_PENDING,
        ], $overrides));
    }

    private function deliver(ProductionJob $job, DriverProfile $driver): ProductionJob
    {
        Sanctum::actingAs($driver->user);
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/collect")->assertOk();
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/start")->assertOk();
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/complete", ['recipient_name' => 'Ama Mensah'])->assertOk();

        return $job->fresh();
    }

    public function test_assignment_does_not_change_any_order_amount_or_payment_status(): void
    {
        $job = $this->paidDelivery();
        $order = $job->sourceOrder;
        $before = $order->only(['subtotal', 'delivery_fee', 'total', 'grand_total', 'payment_status', 'delivery_fee_payment_status']);

        $driver = $this->driverProfile();
        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);

        $this->assertSame($before, $order->fresh()->only(array_keys($before)));
    }

    public function test_delivery_completion_does_not_mark_any_payment_paid(): void
    {
        $job = $this->paidDelivery();
        $order = $job->sourceOrder;
        $driver = $this->driverProfile();
        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);

        $completed = $this->deliver($job, $driver);

        $this->assertSame(ProductionJob::DISPATCH_DELIVERED, $completed->dispatch_status);
        $fresh = $order->fresh();
        // The food was already paid; completion must not touch it.
        $this->assertSame(Order::PAYMENT_STATUS_PAID, $fresh->payment_status);
        // The cash delivery fee stays outstanding until explicitly confirmed.
        $this->assertSame(Order::DELIVERY_FEE_PENDING, $fresh->delivery_fee_payment_status);
        $this->assertNull($fresh->delivery_fee_confirmed_at);
        $this->assertSame('120.00', $fresh->subtotal);
        $this->assertSame('20.00', $fresh->delivery_fee);
    }

    public function test_cash_delivery_fee_confirmation_is_separate_from_the_food_payment(): void
    {
        $job = $this->paidDelivery();
        $order = $job->sourceOrder;
        $driver = $this->driverProfile();
        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);
        $this->deliver($job, $driver);

        // The order is delivered but its cash fee is still outstanding.
        $this->assertSame(Order::STATUS_DELIVERED, $order->fresh()->status);

        $cashier = $this->productionStaff([
            'deliveries.view', 'deliveries.confirm_cash_collection',
            'delivery.dispatch.view',
        ]);
        Sanctum::actingAs($cashier);

        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/confirm-cash")->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(Order::DELIVERY_FEE_PAID, $fresh->delivery_fee_payment_status);
        $this->assertNotNull($fresh->delivery_fee_confirmed_at);
        $this->assertSame(Order::PAYMENT_STATUS_PAID, $fresh->payment_status);

        // Recorded as cash, never as a gateway payment.
        $transaction = PaymentTransaction::query()
            ->where('order_id', $order->id)
            ->where('transaction_reference', 'DELIVERY-FEE-CASH-'.$order->order_number)
            ->firstOrFail();
        $this->assertSame('cash', $transaction->payment_method);
        $this->assertSame('20.00', $transaction->amount);
        $this->assertSame('120.00', $fresh->subtotal);
    }

    public function test_a_driver_cannot_confirm_cash_collection_through_the_dispatch_route(): void
    {
        $job = $this->paidDelivery();
        $driver = $this->driverProfile();
        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);
        $this->deliver($job, $driver);

        Sanctum::actingAs($driver->user);
        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/confirm-cash")->assertStatus(403);
    }

    public function test_a_dispatcher_without_the_cash_permission_is_refused(): void
    {
        $job = $this->paidDelivery();
        $driver = $this->driverProfile();
        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);
        $this->deliver($job, $driver);

        // The dispatch-manager role deliberately has no cash authority.
        $manager = $this->productionStaff(['delivery.dispatch.view', 'deliveries.view']);
        Sanctum::actingAs($manager);
        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/confirm-cash")->assertStatus(403);

        $this->assertSame(Order::DELIVERY_FEE_PENDING, $job->sourceOrder->fresh()->delivery_fee_payment_status);
    }

    public function test_a_delivery_without_a_cash_fee_is_refused_cleanly(): void
    {
        $job = $this->packagedDelivery([
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);
        $driver = $this->driverProfile();
        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);

        $cashier = $this->productionStaff(['deliveries.view', 'deliveries.confirm_cash_collection']);
        Sanctum::actingAs($cashier);
        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/confirm-cash")->assertStatus(422);
    }
}
