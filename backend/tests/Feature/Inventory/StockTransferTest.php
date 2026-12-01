<?php

namespace Tests\Feature\Inventory;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\InventoryRuleException;
use App\Models\StockMovement;
use App\Services\Inventory\StockLedgerService;
use App\Services\Inventory\StockTransferService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (T1, owner approved) — a transfer is atomic, shares one reference and
 * can never make the source negative.
 */
class StockTransferTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_transfer_creates_both_movements_with_one_reference(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');
        $kitchen = $this->location('kitchen-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000', $actor);

        $result = app(StockTransferService::class)->transfer(
            $item, $main, $kitchen, '250', $this->unit('g'), null, $actor, 'Transfer for service'
        );

        $this->assertSame(StockMovement::TYPE_TRANSFER_OUT, $result['out']->movement_type);
        $this->assertSame(StockMovement::TYPE_TRANSFER_IN, $result['in']->movement_type);
        $this->assertSame($result['reference'], $result['out']->source_reference);
        $this->assertSame($result['reference'], $result['in']->source_reference);

        $ledger = app(StockLedgerService::class);
        $this->assertSame('750.000', $ledger->balanceFor($item->id, $main->id));
        $this->assertSame('250.000', $ledger->balanceFor($item->id, $kitchen->id));
        $this->assertSame([], $ledger->verifyAll());
    }

    public function test_an_insufficient_source_rolls_back_both_movements(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');
        $kitchen = $this->location('kitchen-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '100', $actor);

        try {
            app(StockTransferService::class)->transfer($item, $main, $kitchen, '500', $this->unit('g'), null, $actor);
            $this->fail('An overdrawing transfer was accepted.');
        } catch (InsufficientStockException $exception) {
            $this->assertStringContainsString('Insufficient stock', $exception->getMessage());
        }

        $this->assertSame(1, StockMovement::query()->count());
        $this->assertSame('100.000', app(StockLedgerService::class)->balanceFor($item->id, $main->id));
        $this->assertSame('0.000', app(StockLedgerService::class)->balanceFor($item->id, $kitchen->id));
    }

    public function test_a_transfer_to_the_same_location_or_an_ineligible_destination_is_rejected(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item([], ['main-store']);
        $main = $this->location('main-store');
        $kitchen = $this->location('kitchen-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '100', $actor);

        try {
            app(StockTransferService::class)->transfer($item, $main, $main, '10', $this->unit('g'), null, $actor);
            $this->fail('A same-location transfer was accepted.');
        } catch (InventoryRuleException $exception) {
            $this->assertStringContainsString('must differ', $exception->getMessage());
        }

        try {
            app(StockTransferService::class)->transfer($item, $main, $kitchen, '10', $this->unit('g'), null, $actor);
            $this->fail('A transfer to an ineligible destination was accepted.');
        } catch (InventoryRuleException $exception) {
            $this->assertStringContainsString('not accepted at', $exception->getMessage());
        }
    }

    public function test_a_batch_transfer_requires_the_source_batch_and_moves_it(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item(['tracks_batches' => true, 'tracks_expiry' => true]);
        $main = $this->location('main-store');
        $kitchen = $this->location('kitchen-store');
        $batch = $this->batch($item, $main, 'BATCH-A', '0');

        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '500', $actor, ['batch_id' => $batch->id]);

        try {
            app(StockTransferService::class)->transfer($item, $main, $kitchen, '100', $this->unit('g'), null, $actor);
            $this->fail('A batch transfer without a batch was accepted.');
        } catch (InventoryRuleException $exception) {
            $this->assertStringContainsString('batch tracked', $exception->getMessage());
        }

        app(StockTransferService::class)->transfer($item, $main, $kitchen, '100', $this->unit('g'), $batch, $actor);

        $this->assertSame('400.000', $batch->fresh()->remaining_quantity);
        $this->assertSame(1, $item->batches()->where('stock_location_id', $kitchen->id)->count());
    }

    public function test_a_duplicate_transfer_request_does_not_move_stock_twice(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');
        $kitchen = $this->location('kitchen-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000', $actor);

        $service = app(StockTransferService::class);
        $service->transfer($item, $main, $kitchen, '200', $this->unit('g'), null, $actor, null, 'transfer-request-1');
        $service->transfer($item, $main, $kitchen, '200', $this->unit('g'), null, $actor, null, 'transfer-request-1');

        $ledger = app(StockLedgerService::class);
        $this->assertSame('800.000', $ledger->balanceFor($item->id, $main->id));
        $this->assertSame('200.000', $ledger->balanceFor($item->id, $kitchen->id));
    }
}
