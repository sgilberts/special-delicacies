<?php

namespace Tests\Feature\Procurement;

use App\Exceptions\InventoryRuleException;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Services\Inventory\StockLedgerService;
use App\Services\Procurement\GoodsReceiptService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (P4/P5/P6, owner approved) — partial receipts, excess rejection,
 * damaged/rejected quantities and stock integration.
 */
class GoodsReceiptTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_partial_receipt_moves_only_the_accepted_quantity(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $order = $this->approvedPurchaseOrder($item, $this->supplier(), '10.000', '2.0000');
        $line = $this->orderLine($order);
        $main = $this->location('main-store');

        $receipt = app(GoodsReceiptService::class)->receive($order, $main, [
            'lines' => [[
                'purchase_order_line_id' => $line->id,
                'delivered_quantity' => '6',
                'accepted_quantity' => '4',
                'rejected_quantity' => '1',
                'damaged_quantity' => '1',
                'rejection_reason' => 'Torn bags',
            ]],
        ], $actor);

        $this->assertSame(GoodsReceipt::query()->count(), 1);
        $this->assertSame('4.000', app(StockLedgerService::class)->balanceFor($item->id, $main->id));
        $this->assertSame('4.000', $line->fresh()->received_quantity);
        $this->assertSame(PurchaseOrder::STATUS_PARTIALLY_RECEIVED, $order->fresh()->status);

        $receiptLine = $receipt->lines()->firstOrFail();
        $this->assertSame('6.000', $receiptLine->delivered_quantity);
        $this->assertSame('4.000', $receiptLine->accepted_quantity);
        $this->assertSame('1.000', $receiptLine->rejected_quantity);
        $this->assertSame('1.000', $receiptLine->damaged_quantity);

        // Rejected and damaged quantities created no stock movement.
        $this->assertSame(1, StockMovement::query()->where('movement_type', StockMovement::TYPE_GOODS_RECEIPT)->count());
    }

    public function test_delivered_quantity_must_equal_accepted_plus_rejected_plus_damaged(): void
    {
        $item = $this->item();
        $order = $this->approvedPurchaseOrder($item, $this->supplier());
        $line = $this->orderLine($order);

        $this->expectException(InventoryRuleException::class);
        app(GoodsReceiptService::class)->receive($order, $this->location('main-store'), [
            'lines' => [[
                'purchase_order_line_id' => $line->id,
                'delivered_quantity' => '10',
                'accepted_quantity' => '5',
                'rejected_quantity' => '1',
                'damaged_quantity' => '1',
            ]],
        ], $this->superAdmin());
    }

    public function test_an_excess_delivery_is_rejected(): void
    {
        $item = $this->item();
        $order = $this->approvedPurchaseOrder($item, $this->supplier(), '10', '1');
        $line = $this->orderLine($order);

        try {
            app(GoodsReceiptService::class)->receive($order, $this->location('main-store'), [
                'lines' => [[
                    'purchase_order_line_id' => $line->id,
                    'delivered_quantity' => '11',
                    'accepted_quantity' => '11',
                ]],
            ], $this->superAdmin());
            $this->fail('An excess delivery was accepted.');
        } catch (InventoryRuleException $exception) {
            $this->assertStringContainsString('exceeds the remaining approved quantity', $exception->getMessage());
        }

        $this->assertSame(0, GoodsReceipt::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_a_second_receipt_completes_the_order(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $order = $this->approvedPurchaseOrder($item, $this->supplier(), '10', '1');
        $line = $this->orderLine($order);
        $main = $this->location('main-store');
        $service = app(GoodsReceiptService::class);

        $service->receive($order, $main, [
            'lines' => [['purchase_order_line_id' => $line->id, 'delivered_quantity' => '4', 'accepted_quantity' => '4']],
        ], $actor);

        $service->receive($order->fresh(), $main, [
            'lines' => [['purchase_order_line_id' => $line->id, 'delivered_quantity' => '6', 'accepted_quantity' => '6']],
        ], $actor);

        $this->assertSame(PurchaseOrder::STATUS_FULLY_RECEIVED, $order->fresh()->status);
        $this->assertSame('10.000', app(StockLedgerService::class)->balanceFor($item->id, $main->id));
        $this->assertSame('10.000', $line->fresh()->received_quantity);
    }

    public function test_a_duplicate_receipt_submission_is_idempotent(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $order = $this->approvedPurchaseOrder($item, $this->supplier(), '10', '1');
        $line = $this->orderLine($order);
        $main = $this->location('main-store');
        $service = app(GoodsReceiptService::class);

        $payload = [
            'idempotency_key' => 'receipt-request-1',
            'lines' => [['purchase_order_line_id' => $line->id, 'delivered_quantity' => '5', 'accepted_quantity' => '5']],
        ];

        $first = $service->receive($order, $main, $payload, $actor);
        $second = $service->receive($order->fresh(), $main, $payload, $actor);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, GoodsReceipt::query()->count());
        $this->assertSame('5.000', app(StockLedgerService::class)->balanceFor($item->id, $main->id));
    }

    public function test_a_failed_line_rolls_back_the_whole_receipt(): void
    {
        $actor = $this->superAdmin();
        $itemA = $this->item();
        $itemB = $this->item();
        $supplier = $this->supplier();

        $order = app(\App\Services\Procurement\PurchaseOrderService::class)->create($actor, [
            'supplier_id' => $supplier->id,
            'lines' => [
                ['stock_item_id' => $itemA->id, 'quantity' => '10', 'unit_id' => $itemA->base_unit_id, 'unit_price' => '1'],
                ['stock_item_id' => $itemB->id, 'quantity' => '10', 'unit_id' => $itemB->base_unit_id, 'unit_price' => '1'],
            ],
        ]);
        $order = app(\App\Services\Procurement\PurchaseOrderService::class)->submit($order, $actor);
        $order = app(\App\Services\Procurement\PurchaseOrderService::class)->approve($order, $actor);
        [$lineA, $lineB] = $order->lines()->orderBy('id')->get()->all();

        try {
            app(GoodsReceiptService::class)->receive($order, $this->location('main-store'), [
                'lines' => [
                    ['purchase_order_line_id' => $lineA->id, 'delivered_quantity' => '5', 'accepted_quantity' => '5'],
                    ['purchase_order_line_id' => $lineB->id, 'delivered_quantity' => '50', 'accepted_quantity' => '50'],
                ],
            ], $actor);
            $this->fail('The invalid line did not abort the receipt.');
        } catch (InventoryRuleException $exception) {
            $this->assertStringContainsString('exceeds the remaining approved quantity', $exception->getMessage());
        }

        $this->assertSame(0, GoodsReceipt::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame('0.000', $lineA->fresh()->received_quantity);
        $this->assertSame(PurchaseOrder::STATUS_APPROVED, $order->fresh()->status);
    }

    public function test_a_draft_order_cannot_receive_goods(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $supplier = $this->supplier();
        $order = app(\App\Services\Procurement\PurchaseOrderService::class)->create($actor, [
            'supplier_id' => $supplier->id,
            'lines' => [['stock_item_id' => $item->id, 'quantity' => '5', 'unit_id' => $item->base_unit_id, 'unit_price' => '1']],
        ]);
        $line = $order->lines()->firstOrFail();

        $this->expectException(InventoryRuleException::class);
        app(GoodsReceiptService::class)->receive($order, $this->location('main-store'), [
            'lines' => [['purchase_order_line_id' => $line->id, 'delivered_quantity' => '1', 'accepted_quantity' => '1']],
        ], $actor);
    }

    public function test_a_batch_and_expiry_tracked_receipt_requires_batch_and_expiry_details(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item(['tracks_batches' => true, 'tracks_expiry' => true]);
        $order = $this->approvedPurchaseOrder($item, $this->supplier(), '10', '1');
        $line = $this->orderLine($order);
        $main = $this->location('main-store');
        $service = app(GoodsReceiptService::class);

        try {
            $service->receive($order, $main, [
                'lines' => [['purchase_order_line_id' => $line->id, 'delivered_quantity' => '5', 'accepted_quantity' => '5']],
            ], $actor);
            $this->fail('A batch-tracked receipt without a batch reference was accepted.');
        } catch (InventoryRuleException $exception) {
            $this->assertStringContainsString('batch reference', $exception->getMessage());
        }

        try {
            $service->receive($order, $main, [
                'lines' => [[
                    'purchase_order_line_id' => $line->id,
                    'delivered_quantity' => '5',
                    'accepted_quantity' => '5',
                    'batch_reference' => 'LOT-9',
                ]],
            ], $actor);
            $this->fail('An expiry-tracked receipt without an expiry date was accepted.');
        } catch (InventoryRuleException $exception) {
            $this->assertStringContainsString('expiry date', $exception->getMessage());
        }

        $receipt = $service->receive($order, $main, [
            'lines' => [[
                'purchase_order_line_id' => $line->id,
                'delivered_quantity' => '5',
                'accepted_quantity' => '5',
                'batch_reference' => 'LOT-9',
                'expiry_date' => now()->addMonths(3)->toDateString(),
            ]],
        ], $actor);

        $receiptLine = $receipt->lines()->firstOrFail();
        $this->assertNotNull($receiptLine->stock_batch_id);
        $this->assertSame('5.000', $receiptLine->batch->remaining_quantity);
        $this->assertSame(now()->addMonths(3)->toDateString(), $receiptLine->batch->expiry_date->toDateString());
    }

    public function test_receiving_requires_its_own_permission(): void
    {
        $item = $this->item();
        $order = $this->approvedPurchaseOrder($item, $this->supplier());
        $line = $this->orderLine($order);

        $this->actingAs($this->staffWith(['procurement.view']), 'sanctum');

        $this->postJson('/api/v1/admin/goods-receipts', [
            'purchase_order_id' => $order->id,
            'stock_location_id' => $this->location('main-store')->id,
            'lines' => [['purchase_order_line_id' => $line->id, 'delivered_quantity' => 1, 'accepted_quantity' => 1]],
        ])->assertForbidden();
    }
}
