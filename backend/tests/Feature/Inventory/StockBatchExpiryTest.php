<?php

namespace Tests\Feature\Inventory;

use App\Exceptions\InventoryRuleException;
use App\Models\StockMovement;
use App\Services\Inventory\StockLedgerService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (S9/S10) — batch tracking, expiry and explicit batch selection.
 */
class StockBatchExpiryTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_batch_tracked_item_requires_an_explicit_batch(): void
    {
        $item = $this->item(['tracks_batches' => true, 'tracks_expiry' => true]);

        $this->expectException(InventoryRuleException::class);
        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '100');
    }

    public function test_an_issue_reduces_the_selected_batch_remaining_quantity(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item(['tracks_batches' => true]);
        $main = $this->location('main-store');
        $batch = $this->batch($item, $main, 'LOT-1', '0', now()->addMonth()->toDateString());

        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '800', $actor, ['batch_id' => $batch->id]);
        $this->postMovement($item, $main, StockMovement::TYPE_MANUAL_ISSUE, '300', $actor, ['batch_id' => $batch->id]);

        $this->assertSame('500.000', $batch->fresh()->remaining_quantity);
    }

    public function test_an_expired_batch_cannot_be_issued(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item(['tracks_batches' => true, 'tracks_expiry' => true]);
        $main = $this->location('main-store');
        $batch = $this->batch($item, $main, 'LOT-EXPIRED', '0', now()->subDay()->toDateString());

        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '500', $actor, ['batch_id' => $batch->id]);

        try {
            $this->postMovement($item, $main, StockMovement::TYPE_MANUAL_ISSUE, '100', $actor, ['batch_id' => $batch->id]);
            $this->fail('Expired stock was issued.');
        } catch (InventoryRuleException $exception) {
            $this->assertStringContainsString('expired', $exception->getMessage());
        }

        $this->assertSame('500.000', app(StockLedgerService::class)->balanceFor($item->id, $main->id));
    }

    public function test_no_batch_is_selected_automatically(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item(['tracks_batches' => true]);
        $main = $this->location('main-store');
        $older = $this->batch($item, $main, 'LOT-OLDER', '0', now()->addDays(3)->toDateString());
        $newer = $this->batch($item, $main, 'LOT-NEWER', '0', now()->addYear()->toDateString());

        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '100', $actor, ['batch_id' => $older->id]);
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '100', $actor, ['batch_id' => $newer->id]);

        // Issuing against the newer batch must leave the older, nearer-expiry
        // batch untouched: nothing applied FIFO or FEFO.
        $this->postMovement($item, $main, StockMovement::TYPE_MANUAL_ISSUE, '40', $actor, ['batch_id' => $newer->id]);

        $this->assertSame('100.000', $older->fresh()->remaining_quantity);
        $this->assertSame('60.000', $newer->fresh()->remaining_quantity);
    }

    public function test_a_non_batch_item_rejects_a_batch_reference(): void
    {
        $item = $this->item();
        $main = $this->location('main-store');
        $batch = $this->batch($item, $main, 'STRAY', '0');

        $this->expectException(InventoryRuleException::class);
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '10', null, ['batch_id' => $batch->id]);
    }

    public function test_the_expiry_report_separates_expired_and_expiring_batches(): void
    {
        $actor = $this->superAdmin();
        $item = $this->item(['tracks_batches' => true, 'tracks_expiry' => true]);
        $main = $this->location('main-store');

        $expired = $this->batch($item, $main, 'EXPIRED-1', '0', now()->subDays(2)->toDateString());
        $expiring = $this->batch($item, $main, 'EXPIRING-1', '0', now()->addDays(10)->toDateString());
        $valid = $this->batch($item, $main, 'VALID-1', '0', now()->addYear()->toDateString());

        foreach ([$expired, $expiring, $valid] as $batch) {
            $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '10', $actor, ['batch_id' => $batch->id]);
        }

        $this->actingAs($actor, 'sanctum');

        $expiredRows = $this->getJson('/api/v1/admin/inventory/reports/batches?status=expired')->assertOk()->json('data');
        $this->assertSame(['EXPIRED-1'], collect($expiredRows)->pluck('batch_reference')->all());

        $expiringRows = $this->getJson('/api/v1/admin/inventory/reports/batches?status=expiring&expiring_days=30')->assertOk()->json('data');
        $this->assertSame(['EXPIRING-1'], collect($expiringRows)->pluck('batch_reference')->all());

        $this->assertSame('valid', collect($this->getJson('/api/v1/admin/inventory/batches?item_id='.$item->id)->assertOk()->json('data'))
            ->firstWhere('batch_reference', 'VALID-1')['status']);
    }
}
