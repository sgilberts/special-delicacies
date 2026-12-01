<?php

namespace Tests\Feature\Inventory;

use App\Events\Inventory\LowStockReached;
use App\Events\Inventory\StockMovementPosted;
use App\Events\Procurement\ProcurementUpdated;
use App\Models\StockMovement;
use App\Services\Inventory\StockTransferService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (P21.10) — real-time events are dispatched only after a successful
 * commit, and every channel is authorised by the same permission as its API.
 */
class InventoryBroadcastTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_committed_movement_dispatches_its_event(): void
    {
        $received = [];
        Event::listen(StockMovementPosted::class, function (StockMovementPosted $event) use (&$received): void {
            $received[] = $event;
        });

        $item = $this->item();
        $movement = $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '100');

        $this->assertCount(1, $received);
        $this->assertSame($movement->id, $received[0]->movement->id);

        $payload = $received[0]->broadcastWith();
        $this->assertArrayNotHasKey('unit_cost', $payload);
        $this->assertArrayNotHasKey('supplier', $payload);
        $this->assertSame('inventory.movement.posted', $received[0]->broadcastAs());
        $this->assertSame('private-inventory.operations', (string) $received[0]->broadcastOn()[0]);
    }

    public function test_low_stock_is_announced_when_the_threshold_is_reached(): void
    {
        $lowStock = [];
        Event::listen(LowStockReached::class, function (LowStockReached $event) use (&$lowStock): void {
            $lowStock[] = $event;
        });

        $item = $this->item(['minimum_stock_quantity' => 5000]);
        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '4000');

        $this->assertCount(1, $lowStock);
        $this->assertSame('4000.000', $lowStock[0]->quantity);
        $this->assertSame('5000.000', $lowStock[0]->minimum);
    }

    public function test_a_rolled_back_transaction_dispatches_nothing(): void
    {
        $received = [];
        Event::listen(StockMovementPosted::class, function (StockMovementPosted $event) use (&$received): void {
            $received[] = $event;
        });

        $item = $this->item();

        try {
            DB::transaction(function () use ($item): void {
                $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '100');
                throw new RuntimeException('Force rollback');
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame([], $received);
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_a_failed_transfer_dispatches_no_transfer_events(): void
    {
        $received = [];
        Event::listen(StockMovementPosted::class, function (StockMovementPosted $event) use (&$received): void {
            $received[] = $event;
        });

        $item = $this->item();

        try {
            app(StockTransferService::class)->transfer(
                $item,
                $this->location('main-store'),
                $this->location('kitchen-store'),
                '10',
                $this->unit('g'),
                null,
                $this->superAdmin(),
            );
        } catch (\App\Exceptions\InsufficientStockException) {
            // expected
        }

        $this->assertSame([], $received);
    }

    public function test_the_inventory_channel_rejects_an_unauthorised_subscriber(): void
    {
        $channels = Broadcast::driver()->getChannels();
        $this->assertArrayHasKey('inventory.operations', $channels);

        $authorized = $this->staffWith(['inventory.view']);
        $unauthorized = $this->staffWith(['orders.view']);

        $this->assertTrue((bool) $channels['inventory.operations']($authorized));
        $this->assertFalse((bool) $channels['inventory.operations']($unauthorized));
    }

    public function test_the_procurement_channel_rejects_an_unauthorised_subscriber(): void
    {
        $channels = Broadcast::driver()->getChannels();
        $this->assertArrayHasKey('procurement.operations', $channels);

        $authorized = $this->staffWith(['procurement.view']);
        $unauthorized = $this->staffWith(['inventory.view']);

        $this->assertTrue((bool) $channels['procurement.operations']($authorized));
        $this->assertFalse((bool) $channels['procurement.operations']($unauthorized));
    }

    public function test_procurement_events_carry_no_amounts_or_supplier_contacts(): void
    {
        $received = [];
        Event::listen(ProcurementUpdated::class, function (ProcurementUpdated $event) use (&$received): void {
            $received[] = $event;
        });

        $item = $this->item();
        $this->actingAs($this->superAdmin(), 'sanctum');

        $this->postJson('/api/v1/admin/purchase-requisitions', [
            'reason' => 'Broadcast payload check',
            'lines' => [['stock_item_id' => $item->id, 'quantity' => '2', 'unit_id' => $item->base_unit_id]],
        ])->assertCreated();

        $this->assertCount(0, $received);

        $id = \App\Models\PurchaseRequisition::query()->firstOrFail()->id;
        $this->postJson('/api/v1/admin/purchase-requisitions/'.$id.'/submit')->assertOk();

        $this->assertCount(1, $received);
        $payload = $received[0]->broadcastWith();
        $this->assertSame(['document_type', 'reference', 'status', 'id'], array_keys($payload));
        $this->assertArrayNotHasKey('amount', $payload);
        $this->assertArrayNotHasKey('supplier_email', $payload);
    }
}
