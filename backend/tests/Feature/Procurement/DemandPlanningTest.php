<?php

namespace Tests\Feature\Procurement;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductionJob;
use App\Models\ProductionJobItem;
use App\Models\StockMovement;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (P21.9) — read-only demand visibility from confirmed orders and
 * approved production jobs only. Nothing is reserved or deducted.
 */
class DemandPlanningTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_only_confirmed_orders_and_approved_production_are_counted(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');

        $this->order(Order::STATUS_CONFIRMED, 'Jollof Rice', 3);
        $this->order(Order::STATUS_PREPARING, 'Fried Rice', 2);
        $this->order(Order::STATUS_PENDING, 'Waakye', 9);
        $this->order(Order::STATUS_CANCELLED, 'Banku', 7);
        $this->order(Order::STATUS_COMPLETED, 'Fufu', 4);

        $this->productionJob(ProductionJob::STATUS_ACCEPTED, 'Jollof Rice', 12);
        $this->productionJob(ProductionJob::STATUS_QUEUED, 'Waakye', 30);
        $this->productionJob(ProductionJob::STATUS_CANCELLED, 'Banku', 20);

        $data = $this->getJson('/api/v1/admin/procurement/reports/demand')->assertOk()->json('data');

        $this->assertSame(2, $data['confirmed_orders']['count']);
        $this->assertEqualsCanonicalizing(['Jollof Rice', 'Fried Rice'], collect($data['confirmed_orders']['items'])->pluck('name')->all());
        $this->assertSame(5, collect($data['confirmed_orders']['items'])->sum('quantity'));

        $this->assertSame(1, $data['approved_production']['count']);
        $this->assertSame('Jollof Rice', $data['approved_production']['items'][0]['name']);
        $this->assertSame(12, $data['approved_production']['items'][0]['quantity']);

        $this->assertFalse($data['ingredient_demand']['available']);
        $this->assertStringContainsString('Phase 22', $data['ingredient_demand']['message']);
        $this->assertContains('quotations', $data['excluded']);
    }

    public function test_demand_visibility_never_reserves_or_deducts_stock(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $item = $this->item();
        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '1000');
        $this->order(Order::STATUS_CONFIRMED, 'Jollof Rice', 50);

        $this->getJson('/api/v1/admin/procurement/reports/demand')->assertOk();

        $this->assertSame(1, StockMovement::query()->count());
        $this->assertSame('1000.000', app(\App\Services\Inventory\StockLedgerService::class)->balanceFor($item->id, $this->location('main-store')->id));
    }

    private function order(string $status, string $menuItemName, int $quantity): Order
    {
        static $sequence = 0;
        $sequence++;

        $order = Order::create([
            'order_number' => 'SD-20261203-DEM'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'order_type' => Order::TYPE_PICKUP,
            'customer_name' => 'Demand Test Guest',
            'customer_phone' => '0244000888',
            'status' => $status,
            'subtotal' => '10.00',
            'delivery_fee' => '0.00',
            'total' => '10.00',
            'grand_total' => '10.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'item_name' => $menuItemName,
            'unit_price' => '10.00',
            'quantity' => $quantity,
            'line_total' => '10.00',
        ]);

        return $order;
    }

    private function productionJob(string $status, string $itemName, int $quantity): ProductionJob
    {
        static $sequence = 0;
        $sequence++;

        $job = ProductionJob::create([
            'reference' => 'PJ-DEM-'.$sequence.'-'.strtoupper(\Illuminate\Support\Str::random(4)),
            'source_type' => ProductionJob::SOURCE_ORDER,
            'source_id' => 900000 + $sequence,
            'source_reference' => 'DEM-'.$sequence,
            'fulfilment_method' => ProductionJob::FULFILMENT_PICKUP,
            'status' => $status,
        ]);

        ProductionJobItem::create([
            'production_job_id' => $job->id,
            'source_item_type' => 'order_item',
            'source_item_id' => $sequence,
            'position' => 1,
            'item_name' => $itemName,
            'quantity' => $quantity,
        ]);

        return $job;
    }
}
