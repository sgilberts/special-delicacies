<?php

namespace Tests\Feature\Procurement;

use App\Exceptions\InventoryRuleException;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Services\Procurement\PurchaseOrderService;
use App\Services\Procurement\PurchaseRequisitionService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (P3, owner approved) — purchase orders, approval, immutability,
 * cancellation and replacement.
 */
class PurchaseOrderTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_purchase_order_is_created_from_an_approved_requisition(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $supplier = $this->supplier();

        $requisitionService = app(PurchaseRequisitionService::class);
        $requisition = $requisitionService->create($actor, [
            'reason' => 'Restock',
            'lines' => [['stock_item_id' => $item->id, 'quantity' => '10', 'unit_id' => $item->base_unit_id]],
        ]);
        $requisition = $requisitionService->submit($requisition, $actor);
        $requisition = $requisitionService->approve($requisition, $this->superAdmin());

        $order = app(PurchaseOrderService::class)->create($actor, [
            'supplier_id' => $supplier->id,
            'purchase_requisition_id' => $requisition->id,
            'currency' => 'GHS',
            'lines' => [[
                'stock_item_id' => $item->id,
                'quantity' => '10',
                'unit_id' => $item->base_unit_id,
                'unit_price' => '2.5000',
            ]],
        ]);

        $this->assertSame('25.00', $order->total_amount);
        $this->assertSame('25.00', $order->lines()->firstOrFail()->line_total);
        $this->assertSame(PurchaseOrder::STATUS_DRAFT, $order->status);
    }

    public function test_a_purchase_order_cannot_reference_an_unapproved_requisition(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $requisition = app(PurchaseRequisitionService::class)->create($actor, [
            'reason' => 'Draft only',
            'lines' => [['stock_item_id' => $item->id, 'quantity' => '10', 'unit_id' => $item->base_unit_id]],
        ]);

        $this->expectException(InventoryRuleException::class);
        app(PurchaseOrderService::class)->create($actor, [
            'supplier_id' => $this->supplier()->id,
            'purchase_requisition_id' => $requisition->id,
            'lines' => [['stock_item_id' => $item->id, 'quantity' => '10', 'unit_id' => $item->base_unit_id, 'unit_price' => '1']],
        ]);
    }

    public function test_an_approved_order_is_immutable_and_is_cancelled_then_replaced(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $item = $this->item();
        $supplier = $this->supplier();
        $order = $this->approvedPurchaseOrder($item, $supplier, '10', '2.5000');

        // Editing an approved order is refused, through the API and the service.
        $this->putJson('/api/v1/admin/purchase-orders/'.$order->id, [
            'supplier_id' => $supplier->id,
            'lines' => [['stock_item_id' => $item->id, 'quantity' => '99', 'unit_id' => $item->base_unit_id, 'unit_price' => '9']],
        ])->assertStatus(422);

        $this->assertSame('10.000', $order->fresh()->lines()->firstOrFail()->quantity);

        $cancelled = $this->postJson('/api/v1/admin/purchase-orders/'.$order->id.'/cancel', [
            'reason' => 'Supplier changed the price',
        ])->assertOk()->json('data');
        $this->assertSame('cancelled', $cancelled['status']);

        $replacement = $this->postJson('/api/v1/admin/purchase-orders/'.$order->id.'/replacement', [
            'lines' => [['stock_item_id' => $item->id, 'quantity' => '10', 'unit_id' => $item->base_unit_id, 'unit_price' => '3.0000']],
        ])->assertCreated()->json('data');

        $this->assertSame('draft', $replacement['status']);
        $this->assertSame($order->id, $replacement['replaces_purchase_order_id']);
        $this->assertSame('30.00', $replacement['total_amount']);
        // The original record is untouched.
        $this->assertSame('25.00', $order->fresh()->total_amount);
    }

    public function test_an_order_that_is_not_cancelled_cannot_be_replaced(): void
    {
        $item = $this->item();
        $order = $this->approvedPurchaseOrder($item, $this->supplier());

        $this->expectException(InventoryRuleException::class);
        app(PurchaseOrderService::class)->create($this->superAdmin(), [
            'supplier_id' => $order->supplier_id,
            'lines' => [['stock_item_id' => $item->id, 'quantity' => '1', 'unit_id' => $item->base_unit_id, 'unit_price' => '1']],
        ], $order);
    }

    public function test_order_approval_requires_its_own_permission(): void
    {
        $manager = $this->staffWith(['procurement.view', 'procurement.manage_purchase_orders']);
        $approver = $this->staffWith(['procurement.view', 'procurement.approve_purchase_orders']);
        $item = $this->item();
        $supplier = $this->supplier();

        $this->actingAs($manager, 'sanctum');
        $created = $this->postJson('/api/v1/admin/purchase-orders', [
            'supplier_id' => $supplier->id,
            'lines' => [['stock_item_id' => $item->id, 'quantity' => '5', 'unit_id' => $item->base_unit_id, 'unit_price' => '1.2500']],
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/admin/purchase-orders/'.$created['id'].'/submit')->assertOk();
        $this->postJson('/api/v1/admin/purchase-orders/'.$created['id'].'/approve')->assertForbidden();

        $this->actingAs($approver, 'sanctum');
        $this->postJson('/api/v1/admin/purchase-orders/'.$created['id'].'/approve')->assertOk()
            ->assertJsonPath('data.status', 'approved');
    }
}
