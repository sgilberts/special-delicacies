<?php

namespace Tests\Feature\Inventory;

use App\Models\StockMovement;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (R1, owner approved) — operational inventory reports carry quantities
 * only. No valuation, asset value or accounting figure appears anywhere.
 */
class InventoryReportingTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_stock_on_hand_reports_quantity_by_item_and_location(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $item = $this->item(['minimum_stock_quantity' => 5000]);
        $main = $this->location('main-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '4000');

        $rows = $this->getJson('/api/v1/admin/inventory/reports/stock-on-hand')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($item->sku, $rows[0]['sku']);
        $this->assertSame('Main Store', $rows[0]['location']);
        $this->assertSame('4000.000', $rows[0]['quantity']);
        $this->assertSame('5000.000', $rows[0]['minimum']);
        $this->assertTrue($rows[0]['low_stock']);
        $this->assertArrayNotHasKey('valuation', $rows[0]);
        $this->assertArrayNotHasKey('value', $rows[0]);
    }

    public function test_low_stock_is_measured_against_the_configured_threshold_only(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $item = $this->item(['minimum_stock_quantity' => 5000]);
        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '6000');

        $this->assertSame([], $this->getJson('/api/v1/admin/inventory/reports/low-stock')->assertOk()->json('data'));

        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_MANUAL_ISSUE, '1500');

        $low = $this->getJson('/api/v1/admin/inventory/reports/low-stock')->assertOk();
        $this->assertCount(1, $low->json('data'));
        // No reorder quantity or purchase suggestion is produced.
        $this->assertStringContainsString('No reorder quantity', $low->json('policy'));
    }

    public function test_the_movement_register_filters_by_type_and_item(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $item = $this->item();
        $main = $this->location('main-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000');
        $this->postMovement($item, $main, StockMovement::TYPE_MANUAL_ISSUE, '100');

        $all = $this->getJson('/api/v1/admin/inventory/reports/movements')->assertOk()->json('data');
        $this->assertCount(2, $all);

        $issues = $this->getJson('/api/v1/admin/inventory/reports/movements?movement_type=manual_issue')->assertOk()->json('data');
        $this->assertCount(1, $issues);
        $this->assertSame('manual_issue', $issues[0]['movement_type']);
        $this->assertSame('out', $issues[0]['direction']);
    }

    public function test_the_wastage_report_totals_quantities_by_item(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $item = $this->item();
        $main = $this->location('main-store');
        $this->postMovement($item, $main, StockMovement::TYPE_OPENING_BALANCE, '1000');
        $this->postMovement($item, $main, StockMovement::TYPE_WASTAGE, '120', null, ['reason' => 'Spilled']);
        $this->postMovement($item, $main, StockMovement::TYPE_SPOILAGE, '80', null, ['reason' => 'Spoiled']);

        $report = $this->getJson('/api/v1/admin/inventory/reports/wastage')->assertOk();

        $this->assertCount(2, $report->json('data'));
        $this->assertSame('200.000', $report->json('totals_by_item.'.$item->sku));
    }

    public function test_the_stock_count_report_lists_sessions_and_reviewers(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $item = $this->item();
        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '100');

        $this->postJson('/api/v1/admin/inventory/stock-counts', [
            'stock_location_id' => $this->location('main-store')->id,
            'item_ids' => [$item->id],
        ])->assertCreated();

        $rows = $this->getJson('/api/v1/admin/inventory/reports/stock-counts')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('counting', $rows[0]['status']);
        $this->assertSame(1, $rows[0]['lines_count']);
    }

    public function test_the_balance_check_confirms_the_derived_balance_matches_the_ledger(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $item = $this->item();
        $this->postMovement($item, $this->location('main-store'), StockMovement::TYPE_OPENING_BALANCE, '750');

        $this->getJson('/api/v1/admin/inventory/reports/balance-check')->assertOk()
            ->assertJsonPath('data.consistent', true);
    }
}
