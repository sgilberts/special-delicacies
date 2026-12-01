<?php

namespace Tests\Feature\Inventory;

use App\Exceptions\InventoryRuleException;
use App\Models\StockCountSession;
use App\Models\StockMovement;
use App\Services\Inventory\StockCountService;
use App\Services\Inventory\StockLedgerService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (S14, owner approved) — stock counts with a snapshot, backend variance,
 * stale-count protection and independent approval.
 */
class StockCountTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_count_snapshots_the_system_quantity_and_calculates_variance(): void
    {
        $counter = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000', $counter);

        $service = app(StockCountService::class);
        $session = $service->create($main, [$item->id], $counter);

        $this->assertSame(StockCountSession::STATUS_COUNTING, $session->status);
        $line = $session->lines()->firstOrFail();
        $this->assertSame('1000.000', $line->system_quantity);

        // A client-supplied variance is ignored; the backend calculates it.
        $service->recordCounts($session, [
            ['line_id' => $line->id, 'physical_quantity' => '940', 'variance' => '9999'],
        ], $counter);

        $line->refresh();
        $this->assertSame('940.000', $line->physical_quantity);
        $this->assertSame('-60.000', $line->variance);
        $this->assertSame($counter->id, $line->counted_by);
    }

    public function test_a_count_cannot_be_submitted_with_uncounted_lines(): void
    {
        $counter = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');

        $session = app(StockCountService::class)->create($main, [$item->id], $counter);

        $this->expectException(InventoryRuleException::class);
        app(StockCountService::class)->submit($session, $counter);
    }

    public function test_the_counter_cannot_approve_their_own_count(): void
    {
        $counter = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000', $counter);

        $service = app(StockCountService::class);
        $session = $service->create($main, [$item->id], $counter);
        $service->recordCounts($session, [['line_id' => $session->lines()->first()->id, 'physical_quantity' => '900']], $counter);
        $session = $service->submit($session, $counter);

        try {
            $service->approve($session, $counter);
            $this->fail('The counter approved their own count.');
        } catch (InventoryRuleException $exception) {
            $this->assertStringContainsString('cannot approve it', $exception->getMessage());
        }

        $this->assertSame(StockCountSession::STATUS_SUBMITTED, $session->fresh()->status);
    }

    public function test_an_independent_approval_posts_reconciliation_movements(): void
    {
        $counter = $this->superAdmin();
        $reviewer = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000', $counter);

        $service = app(StockCountService::class);
        $session = $service->create($main, [$item->id], $counter);
        $service->recordCounts($session, [['line_id' => $session->lines()->first()->id, 'physical_quantity' => '930']], $counter);
        $session = $service->submit($session, $counter);
        $session = $service->approve($session, $reviewer, 'Counted after stocktake');

        $this->assertSame(StockCountSession::STATUS_APPROVED, $session->status);
        $this->assertSame($reviewer->id, $session->reviewed_by);
        $this->assertSame('930.000', app(StockLedgerService::class)->balanceFor($item->id, $main->id));

        $movement = StockMovement::query()->where('source_type', 'stock_count_session')->firstOrFail();
        $this->assertSame(StockMovement::TYPE_STOCK_COUNT_RECONCILIATION, $movement->movement_type);
        $this->assertSame(StockMovement::DIRECTION_OUT, $movement->direction);
        $this->assertSame('70.000', $movement->base_quantity);
        $this->assertSame($session->reference, $movement->source_reference);
    }

    public function test_a_movement_after_the_snapshot_blocks_approval_until_reviewed(): void
    {
        $counter = $this->superAdmin();
        $reviewer = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000', $counter);

        $service = app(StockCountService::class);
        $session = $service->create($main, [$item->id], $counter);
        $service->recordCounts($session, [['line_id' => $session->lines()->first()->id, 'physical_quantity' => '1000']], $counter);
        $session = $service->submit($session, $counter);

        // A legitimate receipt arrives after the snapshot.
        $this->postMovement($item, $main, StockMovement::TYPE_ADJUSTMENT_INCREASE, '500', $reviewer, ['reason' => 'Late delivery']);

        try {
            $service->approve($session, $reviewer);
            $this->fail('A stale count overwrote a later movement.');
        } catch (InventoryRuleException $exception) {
            $this->assertStringContainsString('Stock moved after this count was snapshotted', $exception->getMessage());
            $this->assertNotEmpty($exception->context['intervening_movements'] ?? []);
        }

        $this->assertSame(StockCountSession::STATUS_SUBMITTED, $session->fresh()->status);
        $this->assertSame('1500.000', app(StockLedgerService::class)->balanceFor($item->id, $main->id));
    }

    public function test_a_rejected_count_is_preserved_with_its_reason(): void
    {
        $counter = $this->superAdmin();
        $reviewer = $this->superAdmin();
        $item = $this->item();
        $main = $this->location('main-store');

        $service = app(StockCountService::class);
        $session = $service->create($main, [$item->id], $counter);
        $service->recordCounts($session, [['line_id' => $session->lines()->first()->id, 'physical_quantity' => '5']], $counter);
        $session = $service->submit($session, $counter);
        $session = $service->reject($session, $reviewer, 'Recount required');

        $this->assertSame(StockCountSession::STATUS_REJECTED, $session->status);
        $this->assertSame('Recount required', $session->review_notes);
        $this->assertSame(0, StockMovement::query()->where('source_type', 'stock_count_session')->count());
        $this->assertSame(1, $session->lines()->count());
    }

    public function test_the_count_api_requires_the_manage_and_approve_permissions(): void
    {
        $counter = $this->staffWith(['inventory.view', 'inventory.manage_stock_counts']);
        $approver = $this->staffWith(['inventory.view', 'inventory.approve_stock_counts']);
        $item = $this->item();
        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '100');

        $this->actingAs($counter, 'sanctum');
        $created = $this->postJson('/api/v1/admin/inventory/stock-counts', [
            'stock_location_id' => $this->location('main-store')->id,
            'item_ids' => [$item->id],
        ])->assertCreated()->json('data');

        $lineId = $created['lines'][0]['id'];

        $this->postJson('/api/v1/admin/inventory/stock-counts/'.$created['id'].'/record', [
            'lines' => [['line_id' => $lineId, 'physical_quantity' => 100]],
        ])->assertOk();

        // The counter holds no approval permission.
        $this->postJson('/api/v1/admin/inventory/stock-counts/'.$created['id'].'/approve')->assertForbidden();

        $this->postJson('/api/v1/admin/inventory/stock-counts/'.$created['id'].'/submit')->assertOk();

        $this->actingAs($approver, 'sanctum');
        $this->postJson('/api/v1/admin/inventory/stock-counts/'.$created['id'].'/approve', ['review_notes' => 'Reviewed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
    }
}
