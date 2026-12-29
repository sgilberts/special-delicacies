<?php

namespace Tests\Feature\Inventory;

use App\Models\GoodsReceipt;
use App\Models\PurchaseRequisition;
use App\Models\StockBatch;
use App\Models\StockCountSession;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Inventory\StockTransferService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Server-side sorting of the paginated inventory and procurement listings:
 * whitelisted keys only, both directions, and an unchanged default order.
 */
class ProcurementListingSortTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->admin = $this->superAdmin();
        $this->actingAs($this->admin, 'sanctum');
    }

    /**
     * @param  array<int, mixed>  $ascending  expected `$field` values, sorted ascending by `$sort`
     * @param  array<int, mixed>  $default  expected `$field` values without a sort
     */
    private function assertSorts(string $path, string $sort, string $field, array $ascending, array $default): void
    {
        $url = '/api/v1/admin/'.$path;
        $values = fn (string $query) => array_column($this->getJson($url.$query)->assertOk()->json('data'), $field);

        $this->assertSame($ascending, $values("?sort={$sort}&direction=asc"), "{$path} {$sort} asc");
        $this->assertSame(array_reverse($ascending), $values("?sort={$sort}&direction=desc"), "{$path} {$sort} desc");
        $this->assertSame($ascending, $values("?sort={$sort}&direction=sideways"), "{$path} {$sort} invalid direction");
        $this->assertSame($default, $values(''), "{$path} default");
        $this->assertSame($default, $values('?sort=id;drop&direction=asc'), "{$path} unknown key");
        $this->assertSame($default, $values('?sort[]=reference&direction[]=asc'), "{$path} array key");

        $second = $this->getJson("{$url}?sort={$sort}&direction=asc&per_page=2&page=2")->assertOk();
        $this->assertSame(array_slice($ascending, 2, 2), array_column($second->json('data'), $field), "{$path} page 2");
        $second->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', (int) ceil(count($ascending) / 2))
            ->assertJsonPath('meta.total', count($ascending));
    }

    private function requisition(string $reference, string $reason, string $required, string $status = 'draft'): PurchaseRequisition
    {
        $requisition = new PurchaseRequisition;
        $requisition->forceFill([
            'reference' => $reference,
            'status' => $status,
            'reason' => $reason,
            'required_date' => $required,
            'submitted_at' => $required.' 08:00:00',
            'requested_by' => $this->admin->id,
        ])->save();

        return $requisition;
    }

    public function test_requisition_listing_and_report_sort(): void
    {
        $item = $this->item();
        $first = $this->requisition('REQ-B', 'Zest', '2026-03-01', 'submitted');
        $this->requisition('REQ-C', 'Apples', '2026-01-01', 'approved');
        $this->requisition('REQ-A', 'Milk', '2026-02-01', 'draft');
        $first->lines()->create(['stock_item_id' => $item->id, 'quantity' => 1, 'unit_id' => $item->base_unit_id]);

        $default = ['REQ-A', 'REQ-C', 'REQ-B'];
        $this->assertSorts('purchase-requisitions', 'reference', 'reference', ['REQ-A', 'REQ-B', 'REQ-C'], $default);
        $this->assertSorts('purchase-requisitions', 'reason', 'reference', ['REQ-C', 'REQ-A', 'REQ-B'], $default);
        $this->assertSorts('purchase-requisitions', 'required_date', 'reference', ['REQ-C', 'REQ-A', 'REQ-B'], $default);
        $this->assertSorts('purchase-requisitions', 'status', 'reference', ['REQ-C', 'REQ-A', 'REQ-B'], $default);
        $this->assertSorts('purchase-requisitions', 'lines_count', 'reference', ['REQ-C', 'REQ-A', 'REQ-B'], $default);

        $this->assertSorts('procurement/reports/requisitions', 'reference', 'reference', ['REQ-A', 'REQ-B', 'REQ-C'], $default);
        $this->assertSorts('procurement/reports/requisitions', 'status', 'reference', ['REQ-C', 'REQ-A', 'REQ-B'], $default);
        $this->assertSorts('procurement/reports/requisitions', 'submitted_at', 'reference', ['REQ-C', 'REQ-A', 'REQ-B'], $default);
        $this->assertSorts('procurement/reports/requisitions', 'lines_count', 'reference', ['REQ-C', 'REQ-A', 'REQ-B'], $default);
    }

    public function test_purchase_order_receipt_and_invoice_reports_sort(): void
    {
        $item = $this->item();
        $supplier = $this->supplier();
        foreach ([['B', '100', '2026-03-01', 'submitted'], ['C', '9', '2026-01-01', 'approved'], ['A', '20', '2026-02-01', 'draft']] as [$suffix, $amount, $date, $status]) {
            $order = $this->approvedPurchaseOrder($item, $supplier);
            $order->forceFill(['reference' => 'PO-'.$suffix, 'total_amount' => $amount, 'expected_delivery_date' => $date, 'status' => $status])->save();

            (new GoodsReceipt)->forceFill([
                'reference' => 'GRN-'.$suffix,
                'purchase_order_id' => $order->id,
                'received_by' => $this->admin->id,
                'received_at' => $date.' 09:00:00',
            ])->save();

            (new SupplierInvoice)->forceFill([
                'reference' => 'SINV-'.$suffix,
                'supplier_id' => $supplier->id,
                'invoice_number' => 'N-'.$suffix,
                'normalized_invoice_number' => 'N'.$suffix,
                'invoice_date' => $date,
                'due_date' => $date,
                'currency' => 'GHS',
                'amount' => $amount,
                'recorded_by' => $this->admin->id,
            ])->save();
        }

        $orders = 'procurement/reports/purchase-orders';
        $this->assertSorts($orders, 'reference', 'reference', ['PO-A', 'PO-B', 'PO-C'], ['PO-A', 'PO-C', 'PO-B']);
        foreach (['total_amount', 'expected_delivery_date', 'status'] as $key) {
            $this->assertSorts($orders, $key, 'reference', ['PO-C', 'PO-A', 'PO-B'], ['PO-A', 'PO-C', 'PO-B']);
        }

        foreach (['procurement/reports/receipts', 'goods-receipts'] as $receipts) {
            $this->assertSorts($receipts, 'reference', 'reference', ['GRN-A', 'GRN-B', 'GRN-C'], ['GRN-A', 'GRN-C', 'GRN-B']);
            $this->assertSorts($receipts, 'received_at', 'reference', ['GRN-C', 'GRN-A', 'GRN-B'], ['GRN-A', 'GRN-C', 'GRN-B']);
        }

        $invoices = 'procurement/reports/invoices';
        foreach (['reference', 'invoice_number'] as $key) {
            $this->assertSorts($invoices, $key, 'reference', ['SINV-A', 'SINV-B', 'SINV-C'], ['SINV-A', 'SINV-C', 'SINV-B']);
        }
        foreach (['invoice_date', 'due_date', 'amount'] as $key) {
            $this->assertSorts($invoices, $key, 'reference', ['SINV-C', 'SINV-A', 'SINV-B'], ['SINV-A', 'SINV-C', 'SINV-B']);
        }
        $this->getJson("/api/v1/admin/{$invoices}?per_page=1")->assertOk()->assertJsonPath('outstanding_recorded_amount', '129.00');
    }

    public function test_supplier_report_sorts_by_name(): void
    {
        Supplier::query()->delete();
        foreach (['Bravo', 'Charlie', 'Alpha'] as $name) {
            $this->supplier(['name' => $name]);
        }

        $sorted = ['Alpha', 'Bravo', 'Charlie'];
        $this->assertSorts('procurement/reports/suppliers', 'name', 'name', $sorted, $sorted);
    }

    public function test_stock_on_hand_and_low_stock_sort(): void
    {
        $main = $this->location('main-store');
        foreach ([['Bravo', '100', 500], ['Charlie', '9', 300], ['Alpha', '20', 400]] as $index => [$name, $quantity, $minimum]) {
            $item = $this->item(['name' => $name, 'minimum_stock_quantity' => $minimum]);
            $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, $quantity, null, ['occurred_at' => now()->subDays(10 - $index)]);
        }

        $names = ['Alpha', 'Bravo', 'Charlie'];
        foreach (['stock-on-hand', 'low-stock'] as $report) {
            $path = 'inventory/reports/'.$report;
            $this->assertSorts($path, 'item', 'item', $names, $names);
            $this->assertSorts($path, 'quantity', 'item', ['Charlie', 'Alpha', 'Bravo'], $names);
            $this->assertSorts($path, 'minimum', 'item', ['Charlie', 'Alpha', 'Bravo'], $names);
            foreach (['category', 'location', 'last_movement_at'] as $key) {
                $this->getJson("/api/v1/admin/{$path}?sort={$key}&direction=desc")->assertOk()->assertJsonCount(3, 'data');
            }
        }
    }

    public function test_movement_and_wastage_reports_sort_and_totals_cover_every_page(): void
    {
        $item = $this->item();
        $main = $this->location('main-store');
        foreach ([['B', '100', '2026-03-01', 'wastage'], ['C', '9', '2026-01-01', 'spoilage'], ['A', '20', '2026-02-01', 'wastage']] as [$suffix, $quantity, $date, $type]) {
            StockMovement::query()->insert([
                'reference' => 'MOV-'.$suffix,
                'stock_item_id' => $item->id,
                'stock_location_id' => $main->id,
                'movement_type' => $type,
                'direction' => 'out',
                'quantity' => $quantity,
                'base_quantity' => $quantity,
                'unit_id' => $item->base_unit_id,
                'reason' => 'Reason '.$suffix,
                'actor_id' => $this->admin->id,
                'occurred_at' => $date.' 10:00:00',
                'created_at' => now(),
            ]);
        }

        $default = ['MOV-A', 'MOV-C', 'MOV-B'];
        foreach (['inventory/movements', 'inventory/reports/movements', 'inventory/reports/wastage'] as $path) {
            $this->assertSorts($path, 'reference', 'reference', ['MOV-A', 'MOV-B', 'MOV-C'], $default);
            $this->assertSorts($path, 'occurred_at', 'reference', ['MOV-C', 'MOV-A', 'MOV-B'], $default);
            $this->assertSorts($path, 'quantity', 'reference', ['MOV-C', 'MOV-A', 'MOV-B'], $default);
            $this->assertSorts($path, 'movement_type', 'reference', ['MOV-C', 'MOV-B', 'MOV-A'], $default);
        }
        $this->assertSorts('inventory/reports/wastage', 'reason', 'reference', ['MOV-A', 'MOV-B', 'MOV-C'], $default);

        $page = $this->getJson('/api/v1/admin/inventory/reports/wastage?per_page=1')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame([$item->sku => '129.000'], $page->json('totals_by_item'));
        $filtered = $this->getJson('/api/v1/admin/inventory/reports/wastage?per_page=1&from=2026-02-01&location_id='.$main->id)->assertOk();
        $this->assertSame([$item->sku => '120.000'], $filtered->json('totals_by_item'));
    }

    public function test_batches_sort_and_undated_batches_stay_last_by_default(): void
    {
        $item = $this->item();
        $main = $this->location('main-store');
        foreach ([['B', null, 100, '2026-03-01'], ['C', '2030-01-01', 9, '2026-01-01'], ['A', '2031-01-01', 20, '2026-02-01']] as [$reference, $expiry, $remaining, $received]) {
            $this->batch($item, $main, $reference, '0', $expiry)
                ->forceFill(['remaining_quantity' => $remaining, 'received_at' => $received])->save();
        }
        $this->assertSame(3, StockBatch::query()->count());

        $path = 'inventory/reports/batches';
        $default = ['C', 'A', 'B'];
        $this->assertSorts($path, 'batch_reference', 'batch_reference', ['A', 'B', 'C'], $default);
        $this->assertSorts($path, 'remaining_quantity', 'batch_reference', ['C', 'A', 'B'], $default);
        $this->assertSorts($path, 'received_at', 'batch_reference', ['C', 'A', 'B'], $default);
        $this->assertSorts($path, 'expiry_date', 'batch_reference', ['B', 'C', 'A'], $default);
    }

    public function test_stock_counts_sort(): void
    {
        foreach ([['B', 'submitted', '2026-03-01'], ['C', 'approved', '2026-01-01'], ['A', 'counting', '2026-02-01']] as [$suffix, $status, $date]) {
            (new StockCountSession)->forceFill([
                'reference' => 'CNT-'.$suffix,
                'stock_location_id' => $this->location('main-store')->id,
                'status' => $status,
                'snapshot_at' => $date.' 07:00:00',
                'created_by' => $this->admin->id,
            ])->save();
        }

        $default = ['CNT-A', 'CNT-C', 'CNT-B'];
        $this->assertSorts('inventory/stock-counts', 'reference', 'reference', ['CNT-A', 'CNT-B', 'CNT-C'], $default);
        $this->assertSorts('inventory/stock-counts', 'status', 'reference', ['CNT-C', 'CNT-A', 'CNT-B'], $default);
        $this->assertSorts('inventory/stock-counts', 'snapshot_at', 'reference', ['CNT-C', 'CNT-A', 'CNT-B'], $default);
        // Equal line counts fall back to the primary key, in the sorted direction.
        $this->assertSorts('inventory/stock-counts', 'lines_count', 'reference', ['CNT-B', 'CNT-C', 'CNT-A'], $default);
    }

    public function test_transfers_sort(): void
    {
        $item = $this->item();
        $main = $this->location('main-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000');
        foreach ([['B', '100', '2026-03-01'], ['C', '9', '2026-01-01'], ['A', '20', '2026-02-01']] as [$suffix, $quantity, $date]) {
            $result = app(StockTransferService::class)->transfer($item, $main, $this->location('kitchen-store'), $quantity, $item->baseUnit, null, $this->admin);
            // Movements are immutable through the model, so the fixture is dated in the table.
            StockMovement::query()->toBase()->where('source_reference', $result['reference'])
                ->update(['source_reference' => 'TRF-'.$suffix, 'occurred_at' => $date.' 10:00:00']);
        }

        $default = ['TRF-A', 'TRF-C', 'TRF-B'];
        $this->assertSorts('inventory/transfers', 'reference', 'reference', ['TRF-A', 'TRF-B', 'TRF-C'], $default);
        $this->assertSorts('inventory/transfers', 'quantity', 'reference', ['TRF-C', 'TRF-A', 'TRF-B'], $default);
        $this->assertSorts('inventory/transfers', 'transferred_at', 'reference', ['TRF-C', 'TRF-A', 'TRF-B'], $default);
    }
}
