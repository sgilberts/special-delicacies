<?php

namespace Tests\Feature;

use App\Models\ProductionJob;
use App\Models\ProductionJobDietaryWarning;
use App\Models\SchoolMealGroup;
use App\Models\SchoolMealOrderItem;
use App\Models\User;
use App\Services\ProductionJobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 17 (P17.5) — dietary and allergen safety in production: immutable
 * snapshots, visible warnings, enforced acknowledgement and post-acceptance
 * changes held for review.
 */
class ProductionDietarySafetyTest extends TestCase
{
    use RefreshDatabase, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);
    }

    private function kitchen(): User
    {
        return $this->productionStaff([
            'production.view', 'production.manage', 'production.update_status',
            'production.view_dietary_warnings', 'production.acknowledge_safety_warnings',
            // Module scope: this cook works the school kitchen.
            'school_orders.production.view',
        ]);
    }

    public function test_the_production_snapshot_preserves_severity_allergens_and_cross_contact_instructions(): void
    {
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder())[0];

        $warning = $job->warnings->first();
        $this->assertSame(ProductionJobDietaryWarning::SEVERITY_SAFETY_CRITICAL, $warning->severity);
        $this->assertSame('peanuts', $warning->allergen);
        $this->assertSame('peanuts, groundnut oil', $warning->ingredients_to_avoid);
        $this->assertSame('Clean the surface before packing', $warning->cross_contact_instructions);
        $this->assertSame('Seal and label separately', $warning->packaging_instructions);
        $this->assertSame(1, $job->safety_critical_count);
        $this->assertTrue($job->has_safety_warnings);
    }

    public function test_a_later_school_edit_never_rewrites_the_production_snapshot(): void
    {
        $school = $this->productionSchoolOrder();
        $job = app(ProductionJobService::class)->generateForSchool($school)[0];

        $item = SchoolMealOrderItem::query()->firstOrFail();
        $item->forceFill(['item_name' => 'Renamed Dish'])->save();
        SchoolMealGroup::query()->firstOrFail()->forceFill(['label' => 'Renamed Group'])->save();
        $job->warnings->first()->forceFill(['allergen' => 'peanuts'])->save();

        $fresh = $job->fresh(['items', 'warnings']);
        $this->assertSame('Jollof Rice with Chicken', $fresh->items->first()->item_name);
        $this->assertSame('Primary 3', $fresh->items->first()->meal_group_label);
        $this->assertSame('peanuts', $fresh->warnings->first()->allergen);
    }

    public function test_missing_dietary_data_is_presented_as_unrecorded_not_safe(): void
    {
        $staff = $this->kitchen();
        Sanctum::actingAs($staff);
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder([], false))[0];

        $payload = $this->getJson("/api/v1/admin/production/{$job->id}")->assertOk()->json('data');

        $this->assertFalse($payload['dietary_recorded']);
        $this->assertSame([], $payload['dietary']);
        $this->assertStringContainsString('No dietary information was recorded', $payload['dietary_notice']);
        $this->assertStringNotContainsString('allergy-safe', $payload['dietary_notice']);
        $this->assertFalse($payload['has_safety_warnings']);
    }

    public function test_preparation_cannot_complete_before_critical_warnings_are_acknowledged(): void
    {
        $staff = $this->kitchen();
        Sanctum::actingAs($staff);
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder())[0];

        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_ACCEPTED])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_PREPARING])->assertOk();

        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_PREPARATION_COMPLETED])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->postJson("/api/v1/admin/production/{$job->id}/acknowledge", [])->assertOk();

        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_PREPARATION_COMPLETED])
            ->assertOk();
    }

    public function test_acknowledgement_records_the_staff_member_and_time(): void
    {
        $staff = $this->kitchen();
        Sanctum::actingAs($staff);
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder())[0];

        $this->postJson("/api/v1/admin/production/{$job->id}/acknowledge", ['note' => 'Read the peanut instruction'])
            ->assertOk();

        $warning = $job->fresh()->warnings->first();
        $this->assertNotNull($warning->acknowledged_at);
        $this->assertSame($staff->id, $warning->acknowledged_by);
        $this->assertFalse($job->fresh()->hasUnacknowledgedCriticalWarnings());
        $this->assertSame(1, $job->events()->where('event_type', 'safety_acknowledged')->count());
    }

    public function test_staff_without_the_dietary_permission_do_not_receive_dietary_detail(): void
    {
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder())[0];

        // Read scope for the school source, but no dietary permission: the job
        // opens and the dietary block stays withheld.
        $limited = $this->productionStaff(['production.view', 'school_orders.production.view']);
        Sanctum::actingAs($limited);
        $payload = $this->getJson("/api/v1/admin/production/{$job->id}")->assertOk()->json('data');
        $this->assertNull($payload['dietary']);

        $allowed = $this->kitchen();
        Sanctum::actingAs($allowed);
        $payload = $this->getJson("/api/v1/admin/production/{$job->id}")->assertOk()->json('data');
        $this->assertIsArray($payload['dietary']);
        $this->assertSame('peanuts', $payload['dietary'][0]['allergen']);
    }

    public function test_a_late_dietary_change_flags_review_and_blocks_progress_until_decided(): void
    {
        $staff = $this->kitchen();
        Sanctum::actingAs($staff);
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder())[0];
        $originalWarningCount = $job->warnings()->count();

        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_ACCEPTED])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_PREPARING])->assertOk();

        $this->postJson("/api/v1/admin/production/{$job->id}/dietary-change", [
            'reason' => 'Parent reported a new shellfish allergy by phone',
            'subject_label' => 'A.M.',
            'allergen' => 'shellfish',
            'severity' => 'safety_critical',
        ])->assertOk();

        $fresh = $job->fresh();
        $this->assertTrue($fresh->requires_review);
        $this->assertSame($originalWarningCount + 1, $fresh->warnings()->count());
        $this->assertSame(1, $fresh->warnings()->where('requires_review', true)->count());

        // The original acknowledged-safety data is preserved untouched.
        $this->assertSame('peanuts', $fresh->warnings()->where('allergen', 'peanuts')->first()->allergen);

        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_PREPARATION_COMPLETED])
            ->assertStatus(422);

        $this->postJson("/api/v1/admin/production/{$job->id}/review", [
            'decision' => 'continue',
            'note' => 'Kitchen can plate without shellfish; new instruction applied',
        ])->assertOk();

        $this->assertFalse($job->fresh()->requires_review);
        $this->assertSame(1, $job->events()->where('event_type', 'review_continue')->count());
    }

    public function test_a_hold_decision_keeps_the_job_blocked(): void
    {
        $staff = $this->kitchen();
        Sanctum::actingAs($staff);
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder())[0];

        $this->postJson("/api/v1/admin/production/{$job->id}/dietary-change", [
            'reason' => 'Conflicting instructions received',
        ])->assertOk();

        $this->postJson("/api/v1/admin/production/{$job->id}/review", ['decision' => 'hold', 'note' => 'Wait for the school'])
            ->assertOk();

        $this->assertTrue($job->fresh()->requires_review);
        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_ACCEPTED])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_PREPARING])->assertStatus(422);
    }

    public function test_staff_without_the_acknowledgement_permission_cannot_acknowledge(): void
    {
        $job = app(ProductionJobService::class)->generateForSchool($this->productionSchoolOrder())[0];
        $viewer = $this->productionStaff(['production.view', 'production.view_dietary_warnings']);

        Sanctum::actingAs($viewer);
        $this->postJson("/api/v1/admin/production/{$job->id}/acknowledge", [])->assertStatus(403);
        $this->assertTrue($job->fresh()->hasUnacknowledgedCriticalWarnings());
    }
}
