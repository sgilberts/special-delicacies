<?php

namespace Tests\Feature\Inventory;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\InventoryRuleException;
use App\Models\StockMovement;
use App\Services\Inventory\StockLedgerService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (P21.2) — the append-only ledger, derived balances, idempotency,
 * negative-stock prevention and the ledger-based balance rebuild.
 */
class StockLedgerTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_an_opening_balance_posts_a_movement_and_updates_the_balance(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');

        $movement = $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '2500', $actor, [
            'reason' => 'Owner opening count',
        ]);

        $this->assertSame(StockMovement::DIRECTION_IN, $movement->direction);
        $this->assertSame('2500.000', $movement->base_quantity);
        $this->assertSame('2500.000', app(StockLedgerService::class)->balanceFor($item->id, $main->id));
        $this->assertSame('2500.000', app(StockLedgerService::class)->ledgerQuantity($item->id, $main->id));
    }

    public function test_an_issue_reduces_the_balance_and_an_overdraw_is_rejected(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');

        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000', $actor);
        $this->postMovement($item, $main, StockMovement::TYPE_MANUAL_ISSUE, '400', $actor);

        $this->assertSame('600.000', app(StockLedgerService::class)->balanceFor($item->id, $main->id));

        try {
            $this->postMovement($item, $main, StockMovement::TYPE_MANUAL_ISSUE, '601', $actor);
            $this->fail('An overdraw should have been rejected.');
        } catch (InsufficientStockException $exception) {
            $this->assertStringContainsString('Insufficient stock', $exception->getMessage());
        }

        // The rejected movement left nothing behind.
        $this->assertSame(2, StockMovement::query()->count());
        $this->assertSame('600.000', app(StockLedgerService::class)->balanceFor($item->id, $main->id));
    }

    public function test_a_replayed_idempotency_key_returns_the_original_movement(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');

        $first = $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000', $actor, ['idempotency_key' => 'opening-1']);
        $second = $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000', $actor, ['idempotency_key' => 'opening-1']);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, StockMovement::query()->count());
        $this->assertSame('1000.000', app(StockLedgerService::class)->balanceFor($item->id, $main->id));
    }

    public function test_adjustments_wastage_and_spoilage_keep_their_own_movement_types(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');

        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000', $actor);
        $this->postMovement($item, $main, StockMovement::TYPE_ADJUSTMENT_DECREASE, '100', $actor, ['reason' => 'Damaged sack']);
        $this->postMovement($item, $main, StockMovement::TYPE_WASTAGE, '50', $actor, ['reason' => 'Spilled']);
        $this->postMovement($item, $main, StockMovement::TYPE_SPOILAGE, '25', $actor, ['reason' => 'Spoiled']);

        $this->assertSame(
            [StockMovement::TYPE_WASTAGE, StockMovement::TYPE_SPOILAGE],
            StockMovement::query()->whereIn('movement_type', [StockMovement::TYPE_WASTAGE, StockMovement::TYPE_SPOILAGE])
                ->orderBy('id')->pluck('movement_type')->all()
        );
        $this->assertSame('825.000', app(StockLedgerService::class)->balanceFor($item->id, $main->id));
    }

    public function test_posted_movements_cannot_be_updated_or_deleted(): void
    {
        $item = $this->item();
        $movement = $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '100');

        try {
            $movement->forceFill(['quantity' => '999'])->save();
            $this->fail('A posted movement must not be updatable.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }

        try {
            $movement->delete();
            $this->fail('A posted movement must not be deletable.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }

        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_the_derived_balance_can_be_verified_and_rebuilt_from_the_ledger(): void
    {
        $item = $this->item();
        $main = $this->location('main-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '700');
        $this->postMovement($item, $main, StockMovement::TYPE_MANUAL_ISSUE, '200');

        $ledger = app(StockLedgerService::class);
        $this->assertSame([], $ledger->verifyAll());

        // Simulate drift, then rebuild through the controlled mechanism.
        \App\Models\StockBalance::query()->update(['quantity' => '999.000']);
        $this->assertCount(1, $ledger->verifyAll());

        $rebuilt = $ledger->rebuildBalance($item->id, $main->id);
        $this->assertSame('500.000', $rebuilt);
        $this->assertSame([], $ledger->verifyAll());
    }

    public function test_a_movement_requires_a_reason_and_a_positive_quantity(): void
    {
        $item = $this->item();
        $main = $this->location('main-store');
        $ledger = app(StockLedgerService::class);

        foreach ([['quantity' => '10', 'reason' => '  '], ['quantity' => '0', 'reason' => 'Zero'], ['quantity' => '-5', 'reason' => 'Negative']] as $case) {
            try {
                $ledger->post([
                    'item_id' => $item->id,
                    'location_id' => $main->id,
                    'movement_type' => StockMovement::TYPE_OPENING_BALANCE,
                    'quantity' => $case['quantity'],
                    'unit_id' => $item->base_unit_id,
                    'reason' => $case['reason'],
                ], $this->superAdmin());
                $this->fail('Invalid movement was accepted: '.json_encode($case));
            } catch (InventoryRuleException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }

        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_an_inactive_item_or_an_ineligible_location_is_rejected(): void
    {
        $item = $this->item([], ['main-store']);
        $ledger = app(StockLedgerService::class);

        try {
            $ledger->post([
                'item_id' => $item->id,
                'location_id' => $this->location('kitchen-store')->id,
                'movement_type' => StockMovement::TYPE_OPENING_BALANCE,
                'quantity' => '10',
                'unit_id' => $item->base_unit_id,
                'reason' => 'Not eligible here',
            ], $this->superAdmin());
            $this->fail('An ineligible location was accepted.');
        } catch (InventoryRuleException $exception) {
            $this->assertStringContainsString('not configured to be held', $exception->getMessage());
        }

        $item->forceFill(['is_active' => false])->save();

        $this->expectException(InventoryRuleException::class);
        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '10');
    }
}
