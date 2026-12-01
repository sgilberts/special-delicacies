<?php

namespace Tests\Feature\Kitchen;

use App\Models\KitchenStation;
use App\Models\MenuCategory;
use App\Models\Order;
use App\Models\ProductionAlert;
use App\Models\ProductionBatch;
use App\Models\ProductionJob;
use App\Models\ProductionJobDietaryWarning;
use App\Models\User;
use App\Services\Kitchen\KitchenQueueService;
use App\Services\ProductionChannelAccess;
use App\Services\ProductionJobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 23 — kitchen display queue, stations, preparation workflow, batches and
 * delay alerts.
 */
class KitchenDisplayTest extends TestCase
{
    use RefreshDatabase, CreatesProductionFixtures;

    private const KITCHEN_PERMISSIONS = [
        'kitchen.view', 'kitchen.operate', 'kitchen.stations.manage', 'kitchen.assign',
        'kitchen.batches.manage', 'kitchen.quality_check', 'kitchen.packaging', 'kitchen.handover',
        'kitchen.alerts.manage', 'kitchen.history.view', 'kitchen.dietary.view',
        'production.view', 'production.manage', 'production.update_status', 'production.assign_station',
        'production.view_dietary_warnings', 'production.acknowledge_safety_warnings',
        'production.packaging.view', 'production.packaging.manage', 'production.packaging.verify',
        'production.labels.generate', 'production.labels.reprint',
        'orders.view', 'orders.prepare', 'orders.ready',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);
    }

    private function cook(array $extra = []): User
    {
        return $this->productionStaff(array_merge(self::KITCHEN_PERMISSIONS, $extra));
    }

    private function job(array $overrides = []): ProductionJob
    {
        return app(ProductionJobService::class)->generateForOrder($this->productionOrder($overrides));
    }

    // ------------------------------------------------------------------
    // Queue and dashboard
    // ---------------------------------------------------------------------

    public function test_the_command_centre_and_queue_show_eligible_work(): void
    {
        Sanctum::actingAs($this->cook());
        $job = $this->job();

        $this->getJson('/api/v1/admin/kitchen/dashboard')
            ->assertOk()
            ->assertJsonPath('data.counts.new', 1)
            ->assertJsonStructure(['data' => ['counts', 'by_source', 'by_station', 'alerts']]);

        $this->getJson('/api/v1/admin/kitchen/queue')
            ->assertOk()
            ->assertJsonPath('data.0.reference', $job->reference);
    }

    public function test_cancelled_work_and_cancelled_source_work_are_excluded_from_the_active_queue(): void
    {
        $cook = $this->cook();
        Sanctum::actingAs($cook);

        $cancelled = $this->job();
        $cancelled->forceFill(['status' => ProductionJob::STATUS_CANCELLED, 'cancelled_at' => now()])->save();

        $sourceCancelled = $this->job();
        $sourceCancelled->sourceOrder->forceFill(['status' => Order::STATUS_CANCELLED])->save();

        $live = $this->job();

        $response = $this->getJson('/api/v1/admin/kitchen/queue')->assertOk();
        $references = collect($response->json('data'))->pluck('reference');

        $this->assertTrue($references->contains($live->reference));
        $this->assertFalse($references->contains($cancelled->reference));
        $this->assertFalse($references->contains($sourceCancelled->reference));
    }

    public function test_dashboard_counts_reflect_recorded_work_only(): void
    {
        Sanctum::actingAs($this->cook());
        $job = $this->job();

        $response = $this->getJson('/api/v1/admin/kitchen/dashboard')->assertOk();
        $this->assertGreaterThanOrEqual(1, $response->json('data.counts.new'));

        $response = $this->getJson('/api/v1/admin/kitchen/queue?stage=new')->assertOk();
        $references = collect($response->json('data'))->pluck('reference');
        $this->assertTrue($references->contains($job->reference));
    }

    public function test_a_user_without_kitchen_permission_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_active' => true]));

        $this->getJson('/api/v1/admin/kitchen/dashboard')->assertForbidden();
    }

    public function test_preparation_transitions_are_persisted_with_history(): void
    {
        $cook = $this->cook();
        Sanctum::actingAs($cook);
        $job = $this->job();

        $this->postJson("/api/v1/admin/kitchen/jobs/{$job->id}/acknowledge")->assertOk()
            ->assertJsonPath('data.status', ProductionJob::STATUS_ACCEPTED);
        $this->postJson("/api/v1/admin/kitchen/jobs/{$job->id}/start")->assertOk()
            ->assertJsonPath('data.status', ProductionJob::STATUS_PREPARING);
        $this->postJson("/api/v1/admin/kitchen/jobs/{$job->id}/progress", ['note' => 'Half plated.'])->assertOk();
        $this->postJson("/api/v1/admin/kitchen/jobs/{$job->id}/complete")->assertOk()
            ->assertJsonPath('data.status', ProductionJob::STATUS_PREPARATION_COMPLETED);

        $job = $job->fresh();
        $this->assertNotNull($job->preparation_completed_at);
        $this->assertTrue($job->events()->where('event_type', 'progress_note')->exists());
        $this->assertTrue($job->events()->where('event_type', 'status_changed')->exists());
    }

    public function test_an_invalid_status_jump_is_refused(): void
    {
        Sanctum::actingAs($this->cook());
        $job = $this->job();

        $this->postJson("/api/v1/admin/kitchen/jobs/{$job->id}/complete")
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_stations_can_be_configured_with_categories_and_staff(): void
    {
        $cook = $this->cook();
        Sanctum::actingAs($cook);
        $category = MenuCategory::create(['name' => 'Grills', 'slug' => 'grill-'.uniqid(), 'is_active' => true]);

        $station = $this->postJson('/api/v1/admin/kitchen/stations', [
            'name' => 'Grill Station',
            'menu_category_ids' => [$category->id],
            'staff_ids' => [$cook->id],
        ])->assertOk()->json('data');

        $this->assertSame('Grill Station', $station['name']);
        $this->assertSame($cook->id, $station['staff'][0]['id']);

        $id = $station['id'];
        $this->patchJson("/api/v1/admin/kitchen/stations/{$id}", ['is_active' => false])->assertOk();
        $this->assertFalse(KitchenStation::find($id)->is_active);

        $this->putJson("/api/v1/admin/kitchen/stations/{$id}/categories", ['menu_category_ids' => []])->assertOk();
        $this->putJson("/api/v1/admin/kitchen/stations/{$id}/staff", ['staff_ids' => []])->assertOk();
    }

    public function test_station_queue_requires_station_membership(): void
    {
        $station = KitchenStation::create(['name' => 'Grill', 'code' => 'grill', 'is_active' => true]);
        $this->job();

        $outsider = $this->productionStaff([
            'kitchen.view', 'production.view', 'production.update_status',
            'orders.view', 'orders.prepare', 'orders.ready',
        ]);
        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/admin/kitchen/stations/{$station->id}/queue")->assertForbidden();

        $station->staff()->attach($outsider->id);
        $this->getJson("/api/v1/admin/kitchen/stations/{$station->id}/queue")->assertOk();
    }

    public function test_a_batch_keeps_traceability_to_every_source_commitment(): void
    {
        $cook = $this->cook();
        Sanctum::actingAs($cook);

        $first = $this->job();
        $second = $this->job();

        $response = $this->postJson('/api/v1/admin/kitchen/batches', [
            'allocations' => [
                ['production_job_id' => $first->id, 'allocated_quantity' => 2],
                ['production_job_id' => $second->id, 'allocated_quantity' => 1],
            ],
        ])->assertOk();

        $batch = ProductionBatch::query()->findOrFail($response->json('data.id'));
        $this->assertSame(3.0, (float) $batch->planned_quantity);
        $this->assertSame(2, $batch->allocations()->count());
        $this->assertSame(
            [$first->reference, $second->reference],
            $batch->allocations()->with('job')->get()->pluck('job.reference')->sort()->values()->all(),
        );

        // Completing more than planned needs a recorded exception reason.
        $this->postJson("/api/v1/admin/kitchen/batches/{$batch->id}/start")->assertOk();
        $this->postJson("/api/v1/admin/kitchen/batches/{$batch->id}/complete", ['actual_quantity' => 5])->assertStatus(422);
        $this->postJson("/api/v1/admin/kitchen/batches/{$batch->id}/complete", [
            'actual_quantity' => 5, 'exception_notes' => 'Extra guests arrived.',
        ])->assertOk();
    }

    public function test_a_batch_cannot_exceed_the_approved_quantity(): void
    {
        $cook = $this->cook();
        Sanctum::actingAs($cook);
        $job = $this->job();

        $this->postJson('/api/v1/admin/kitchen/batches', [
            'allocations' => [['production_job_id' => $job->id, 'allocated_quantity' => 99]],
        ])->assertStatus(422);

        // A second batch cannot re-consume quantity the first one already took.
        $this->postJson('/api/v1/admin/kitchen/batches', [
            'allocations' => [['production_job_id' => $job->id, 'allocated_quantity' => 2]],
        ])->assertOk();
        $this->postJson('/api/v1/admin/kitchen/batches', [
            'allocations' => [['production_job_id' => $job->id, 'allocated_quantity' => 1]],
        ])->assertStatus(422);
    }

    public function test_incompatible_safety_critical_dietary_variants_cannot_be_batched(): void
    {
        $cook = $this->cook();
        Sanctum::actingAs($cook);

        $nutFree = $this->job();
        $dairyFree = $this->job();

        foreach ([[$nutFree, 'nuts'], [$dairyFree, 'milk']] as [$job, $allergen]) {
            ProductionJobDietaryWarning::create([
                'production_job_id' => $job->id,
                'restriction_type' => 'allergy',
                'allergen' => $allergen,
                'severity' => ProductionJobDietaryWarning::SEVERITY_SAFETY_CRITICAL,
                'subject_label' => 'Guest',
            ]);
        }

        $this->postJson('/api/v1/admin/kitchen/batches', [
            'allocations' => [
                ['production_job_id' => $nutFree->id, 'allocated_quantity' => 1],
                ['production_job_id' => $dairyFree->id, 'allocated_quantity' => 1],
            ],
        ])->assertStatus(422);
    }

    public function test_delay_alerts_are_raised_once_and_can_be_acknowledged(): void
    {
        $cook = $this->cook();
        Sanctum::actingAs($cook);

        $job = $this->job();
        $job->forceFill(['required_ready_at' => now()->subMinutes(30)])->save();

        $this->artisan('kitchen:scan-delays')->assertSuccessful();
        $this->assertSame(1, ProductionAlert::query()->count());

        $this->artisan('kitchen:scan-delays')->assertSuccessful();
        $this->assertSame(1, ProductionAlert::query()->count());

        $alert = ProductionAlert::query()->firstOrFail();
        $this->postJson("/api/v1/admin/kitchen/alerts/{$alert->id}/acknowledge", ['note' => 'Calling the pass.'])
            ->assertOk();

        $alert->refresh();
        $this->assertSame(ProductionAlert::STATUS_ACKNOWLEDGED, $alert->status);
        $this->assertSame($cook->id, $alert->acknowledged_by);
    }

    public function test_kitchen_channels_reject_unauthorized_subscribers(): void
    {
        $access = app(ProductionChannelAccess::class);
        $station = KitchenStation::create(['name' => 'Cold', 'code' => 'cold', 'is_active' => true]);

        $member = $this->cook();
        $outsider = $this->productionStaff(['kitchen.view', 'production.view']);

        $this->assertTrue($access->kitchen($member));
        $this->assertFalse($access->kitchen($outsider));
        $this->assertFalse($access->station($outsider, $station->id));

        $station->staff()->attach($member->id);
        $this->assertTrue($access->station($member, $station->id));

        $member->forceFill(['is_active' => false])->save();
        $this->assertFalse($access->kitchen($member->fresh()));
    }

    public function test_queue_scope_hides_sources_the_viewer_cannot_see(): void
    {
        $orderJob = $this->job();
        $schoolJobs = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder());
        $schoolJob = $schoolJobs[0];

        $orderOnly = $this->productionStaff([
            'kitchen.view', 'orders.view', 'orders.prepare', 'orders.ready',
            'production.view', 'production.update_status',
        ]);
        Sanctum::actingAs($orderOnly);

        $references = collect(
            $this->getJson('/api/v1/admin/kitchen/queue')->assertOk()->json('data')
        )->pluck('reference');

        $this->assertTrue($references->contains($orderJob->reference));
        $this->assertFalse($references->contains($schoolJob->reference));
    }
}
