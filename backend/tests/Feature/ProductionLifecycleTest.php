<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\ProductionJob;
use App\Models\User;
use App\Services\ProductionJobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 17 (P17.4) — the controlled production lifecycle: valid and invalid
 * transitions, packaging gates, cancellation, audit history and overdue work.
 */
class ProductionLifecycleTest extends TestCase
{
    use RefreshDatabase, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);
    }

    private function manager(): User
    {
        return $this->productionStaff([
            'production.view', 'production.manage', 'production.update_status', 'production.assign_station',
            'production.view_dietary_warnings', 'production.acknowledge_safety_warnings',
            'production.packaging.view', 'production.packaging.manage', 'production.packaging.verify',
            'production.labels.generate', 'production.labels.reprint',
            'delivery.dispatch.view', 'delivery.dispatch.assign', 'delivery.dispatch.update_status', 'delivery.dispatch.complete',
            'orders.view', 'orders.prepare', 'orders.ready', 'orders.complete', 'orders.deliver',
        ]);
    }

    private function job(): ProductionJob
    {
        return app(ProductionJobService::class)->generateForOrder($this->productionOrder());
    }

    private function advance(ProductionJob $job, string $status, array $extra = [])
    {
        return $this->patchJson("/api/v1/admin/production/{$job->id}/status", array_merge(['status' => $status], $extra));
    }

    private function toReadyForPackaging(ProductionJob $job): ProductionJob
    {
        foreach (['accepted', 'preparing', 'preparation_completed', 'quality_check', 'ready_for_packaging'] as $status) {
            $this->advance($job, $status)->assertOk();
        }

        return $job->fresh(['items']);
    }

    public function test_the_full_workflow_reaches_ready_for_dispatch_and_mirrors_the_order(): void
    {
        $staff = $this->manager();
        Sanctum::actingAs($staff);
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder());

        $this->advance($job, 'accepted')->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->advance($job, 'preparing')->assertJsonPath('data.status', 'preparing');
        $this->assertSame(Order::STATUS_PREPARING, $job->fresh()->sourceOrder->status);

        $this->advance($job, 'preparation_completed')->assertOk();
        $this->advance($job, 'quality_check')->assertOk();
        $this->advance($job, 'ready_for_packaging')->assertOk();

        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/start")->assertOk();
        $item = $job->fresh()->items->first();
        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/items/{$item->id}/verify")->assertOk();

        $this->advance($job, ProductionJob::STATUS_PACKAGED)->assertOk();
        $this->advance($job, ProductionJob::STATUS_READY_FOR_DISPATCH)->assertOk();

        $job->refresh();
        $this->assertSame(ProductionJob::STATUS_READY_FOR_DISPATCH, $job->status);
        $this->assertSame(ProductionJob::DISPATCH_AWAITING, $job->dispatch_status);
        $this->assertNotNull($job->packaged_at);
        $this->assertSame(Order::STATUS_READY, $job->sourceOrder->fresh()->status);
    }

    public function test_the_lifecycle_runs_in_order_and_records_an_auditable_history(): void
    {
        $manager = $this->manager();
        Sanctum::actingAs($manager);
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder());

        $this->advance($job, ProductionJob::STATUS_ACCEPTED)->assertOk();
        $this->advance($job, ProductionJob::STATUS_PREPARING)->assertOk();
        $this->advance($job, ProductionJob::STATUS_PREPARATION_COMPLETED)->assertOk();
        $this->advance($job, ProductionJob::STATUS_QUALITY_CHECK)->assertOk();
        $this->postJson("/api/v1/admin/production/{$job->id}/quality-check", ['passed' => true])->assertOk();
        $this->advance($job, ProductionJob::STATUS_READY_FOR_PACKAGING)->assertOk();

        $fresh = $job->fresh();
        $this->assertSame(ProductionJob::STATUS_READY_FOR_PACKAGING, $fresh->status);
        $this->assertNotNull($fresh->preparation_started_at);
        $this->assertNotNull($fresh->preparation_completed_at);

        $history = $this->getJson("/api/v1/admin/production/{$job->id}/history")->assertOk()->json('data');
        $statuses = collect($history)->where('event_type', 'status_changed')->pluck('new_status')->reverse()->values()->all();
        $this->assertSame([
            ProductionJob::STATUS_ACCEPTED,
            ProductionJob::STATUS_PREPARING,
            ProductionJob::STATUS_PREPARATION_COMPLETED,
            ProductionJob::STATUS_QUALITY_CHECK,
            ProductionJob::STATUS_READY_FOR_PACKAGING,
        ], $statuses);
        $this->assertSame($manager->name, $history[0]['actor_label']);
    }

    public function test_an_out_of_order_transition_is_rejected_by_the_backend(): void
    {
        Sanctum::actingAs($this->manager());
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder());

        $this->advance($job, ProductionJob::STATUS_PACKAGED)
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertSame(ProductionJob::STATUS_QUEUED, $job->fresh()->status);
    }

    public function test_packaging_cannot_complete_before_every_line_is_verified(): void
    {
        Sanctum::actingAs($this->manager());
        $job = app(ProductionJobService::class)->generateForOrder(
            $this->productionOrder([], [
                ['item_name' => 'Jollof Rice', 'quantity' => 2],
                ['item_name' => 'Kelewele', 'quantity' => 1],
            ])
        );

        foreach ([ProductionJob::STATUS_ACCEPTED, ProductionJob::STATUS_PREPARING, ProductionJob::STATUS_PREPARATION_COMPLETED, ProductionJob::STATUS_QUALITY_CHECK] as $status) {
            $this->advance($job, $status)->assertOk();
        }
        $this->postJson("/api/v1/admin/production/{$job->id}/quality-check", ['passed' => true])->assertOk();
        $this->advance($job, ProductionJob::STATUS_READY_FOR_PACKAGING)->assertOk();

        // Packaging cannot be completed before it has started.
        $this->advance($job, ProductionJob::STATUS_PACKAGED)->assertStatus(422);

        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/start")->assertOk();

        // One line verified is not enough.
        $first = $job->fresh()->items->first();
        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/items/{$first->id}/verify")->assertOk();
        $this->advance($job, ProductionJob::STATUS_PACKAGED)->assertStatus(422);

        foreach ($job->fresh()->items as $item) {
            $this->postJson("/api/v1/admin/production/{$job->id}/packaging/items/{$item->id}/verify")->assertOk();
        }
        $this->advance($job, ProductionJob::STATUS_PACKAGED)->assertOk();
    }

    public function test_packaging_cannot_start_before_the_job_is_ready_for_packaging(): void
    {
        Sanctum::actingAs($this->manager());
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder());

        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/start")
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_a_pickup_job_becomes_ready_for_collection_and_never_enters_dispatch(): void
    {
        Sanctum::actingAs($this->manager());
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder(['order_type' => Order::TYPE_PICKUP]));
        $this->assertSame(ProductionJob::FULFILMENT_PICKUP, $job->fulfilment_method);

        foreach ([
            ProductionJob::STATUS_ACCEPTED, ProductionJob::STATUS_PREPARING,
            ProductionJob::STATUS_PREPARATION_COMPLETED, ProductionJob::STATUS_QUALITY_CHECK,
        ] as $status) {
            $this->advance($job, $status)->assertOk();
        }
        $this->postJson("/api/v1/admin/production/{$job->id}/quality-check", ['passed' => true])->assertOk();
        $this->advance($job, ProductionJob::STATUS_READY_FOR_PACKAGING)->assertOk();
        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/start")->assertOk();
        foreach ($job->fresh()->items as $item) {
            $this->postJson("/api/v1/admin/production/{$job->id}/packaging/items/{$item->id}/verify")->assertOk();
        }
        $this->advance($job, ProductionJob::STATUS_PACKAGED)->assertOk();

        $this->advance($job, ProductionJob::STATUS_READY_FOR_DISPATCH)->assertStatus(422);
        $this->advance($job, ProductionJob::STATUS_READY_FOR_COLLECTION)->assertOk();

        $this->postJson("/api/v1/admin/production/{$job->id}/collect", ['note' => 'Collected at the counter'])->assertOk();
        $fresh = $job->fresh();
        $this->assertSame(ProductionJob::STATUS_COMPLETED, $fresh->status);
        $this->assertNotNull($fresh->collected_at);
        $this->assertNull($fresh->dispatch_status);
    }

    public function test_a_completed_job_cannot_return_to_preparation(): void
    {
        Sanctum::actingAs($this->manager());
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder(['order_type' => Order::TYPE_PICKUP]));

        $this->advance($job, ProductionJob::STATUS_ACCEPTED)->assertOk();
        $this->advance($job, ProductionJob::STATUS_PREPARING)->assertOk();
        $this->advance($job, ProductionJob::STATUS_PREPARATION_COMPLETED)->assertOk();
        $this->advance($job, ProductionJob::STATUS_QUALITY_CHECK)->assertOk();
        $this->postJson("/api/v1/admin/production/{$job->id}/quality-check", ['passed' => true])->assertOk();
        $this->advance($job, ProductionJob::STATUS_READY_FOR_PACKAGING)->assertOk();
        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/start")->assertOk();
        foreach ($job->fresh()->items as $item) {
            $this->postJson("/api/v1/admin/production/{$job->id}/packaging/items/{$item->id}/verify")->assertOk();
        }
        $this->advance($job, ProductionJob::STATUS_PACKAGED)->assertOk();
        $this->advance($job, ProductionJob::STATUS_READY_FOR_COLLECTION)->assertOk();
        $this->postJson("/api/v1/admin/production/{$job->id}/collect")->assertOk();

        $this->advance($job, ProductionJob::STATUS_PREPARING)->assertStatus(422);
        $this->advance($job, ProductionJob::STATUS_CANCELLED, ['reason' => 'Too late'])->assertStatus(422);
    }

    public function test_cancellation_requires_a_reason_and_is_recorded(): void
    {
        Sanctum::actingAs($this->manager());
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder());

        $this->advance($job, ProductionJob::STATUS_CANCELLED)->assertStatus(422);
        $this->advance($job, ProductionJob::STATUS_CANCELLED, ['reason' => 'Duplicate ticket raised by mistake'])->assertOk();

        $fresh = $job->fresh();
        $this->assertSame(ProductionJob::STATUS_CANCELLED, $fresh->status);
        $this->assertSame('Duplicate ticket raised by mistake', $fresh->cancelled_reason);
        $this->assertNotNull($fresh->cancelled_at);
    }

    public function test_a_cancelled_source_order_stops_production(): void
    {
        Sanctum::actingAs($this->manager());
        $order = $this->productionOrder();
        $job = app(ProductionJobService::class)->generateForOrder($order);

        $order->forceFill(['status' => Order::STATUS_CANCELLED])->save();

        $this->advance($job, ProductionJob::STATUS_ACCEPTED)->assertStatus(422);
        $this->assertSame(ProductionJob::STATUS_QUEUED, $job->fresh()->status);
    }

    public function test_overdue_work_is_identified_from_the_recorded_fulfilment_time(): void
    {
        Sanctum::actingAs($this->manager());
        $catering = $this->productionCateringRequest([
            'event_date' => Carbon::today()->subDay()->toDateString(),
            'service_time' => '12:00',
        ]);
        $job = app(ProductionJobService::class)->generateForCatering($catering);

        $this->assertTrue($job->isOverdue());

        $this->getJson('/api/v1/admin/production?overdue=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->getJson('/api/v1/admin/production/summary')
            ->assertOk()
            ->assertJsonPath('data.overdue', 1);
    }

    public function test_a_job_without_a_recorded_time_is_never_reported_overdue(): void
    {
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder());

        $this->assertNull($job->required_ready_at);
        $this->assertFalse($job->isOverdue());
    }

    public function test_quality_check_failure_returns_the_job_to_preparation(): void
    {
        Sanctum::actingAs($this->manager());
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder());

        foreach ([
            ProductionJob::STATUS_ACCEPTED, ProductionJob::STATUS_PREPARING,
            ProductionJob::STATUS_PREPARATION_COMPLETED, ProductionJob::STATUS_QUALITY_CHECK,
        ] as $status) {
            $this->advance($job, $status)->assertOk();
        }

        $this->postJson("/api/v1/admin/production/{$job->id}/quality-check", ['passed' => false, 'note' => 'Undercooked'])
            ->assertOk();

        $this->assertSame(ProductionJob::STATUS_PREPARING, $job->fresh()->status);
    }

    public function test_assignment_records_station_and_staff_with_history(): void
    {
        Sanctum::actingAs($this->manager());
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder());
        $cook = User::factory()->create(['is_active' => true, 'name' => 'Kwame Cook']);

        $this->patchJson("/api/v1/admin/production/{$job->id}/assign", [
            'assigned_staff_id' => $cook->id,
            'kitchen_station' => 'Grill',
        ])->assertOk()->assertJsonPath('data.kitchen_station', 'Grill');

        $fresh = $job->fresh();
        $this->assertSame($cook->id, $fresh->assigned_staff_id);
        $this->assertSame('Grill', $fresh->kitchen_station);
        $this->assertSame(1, $fresh->events()->where('event_type', 'assigned')->count());
    }
}
