<?php

namespace Tests\Feature\Kitchen;

use App\Events\KitchenQueueUpdated;
use App\Models\ProductionBatch;
use App\Models\ProductionJob;
use App\Services\Kitchen\KitchenAlertService;
use App\Services\ProductionJobService;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 23 — real-time kitchen notifications and transactional integrity.
 */
class KitchenRealTimeTest extends TestCase
{
    use RefreshDatabase, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);
    }

    private function job(): ProductionJob
    {
        return app(ProductionJobService::class)->generateForOrder($this->productionOrder());
    }

    public function test_a_delay_alert_broadcasts_after_commit_without_sensitive_data(): void
    {
        Event::fake([KitchenQueueUpdated::class]);

        $job = $this->job();
        $job->forceFill(['required_ready_at' => now()->subHour()])->save();

        app(KitchenAlertService::class)->scan();

        Event::assertDispatched(KitchenQueueUpdated::class);

        $event = new KitchenQueueUpdated($job, 'alert_raised');
        $this->assertInstanceOf(ShouldDispatchAfterCommit::class, $event);

        $payload = $event->broadcastWith();
        $this->assertSame($job->reference, $payload['reference']);
        $this->assertArrayNotHasKey('customer_phone', $payload);
        $this->assertArrayNotHasKey('delivery_address', $payload);
        $this->assertArrayNotHasKey('total', $payload);
        $this->assertArrayHasKey('version', $payload);

        $channels = array_map(fn ($channel) => $channel->name, $event->broadcastOn());
        $this->assertContains('private-kitchen.operations', $channels);
    }

    public function test_a_failed_batch_creation_leaves_no_partial_batch(): void
    {
        $staff = $this->productionStaff([
            'kitchen.view', 'kitchen.batches.manage', 'production.view', 'production.update_status',
            'orders.view', 'orders.prepare', 'orders.ready',
        ]);
        Sanctum::actingAs($staff);

        $job = $this->job();
        $before = ProductionBatch::query()->count();

        $this->postJson('/api/v1/admin/kitchen/batches', [
            'allocations' => [['production_job_id' => $job->id, 'allocated_quantity' => 500]],
        ])->assertStatus(422);

        $this->assertSame($before, ProductionBatch::query()->count());
    }
}
