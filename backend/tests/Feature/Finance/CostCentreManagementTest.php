<?php

namespace Tests\Feature\Finance;

use App\Models\CostCentre;
use App\Models\CostCentreEvent;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 25.8 — cost-centre registry.
 *
 * The registry is owner-defined: Phase 25 seeds no centres and attributes no
 * transaction to one.
 */
class CostCentreManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Cost Centre Manager', 'slug' => 'cost-centre-manager']);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'financials.cost_centres.view',
            'financials.cost_centres.manage',
        ])->pluck('id'));

        $this->manager = User::factory()->create(['is_active' => true]);
        $this->manager->roles()->attach($role);
    }

    public function test_the_registry_starts_empty_and_a_centre_can_be_created(): void
    {
        Sanctum::actingAs($this->manager);
        $this->assertSame(0, CostCentre::count());

        $this->postJson('/api/v1/admin/financials/cost-centres', [
            'code' => 'kitchen', 'name' => 'Kitchen', 'description' => 'Production kitchen',
        ])->assertCreated()->assertJsonPath('data.code', 'KITCHEN');

        $this->assertSame(1, CostCentre::count());
        $this->assertSame(1, CostCentreEvent::where('action', 'created')->count());
    }

    public function test_duplicate_codes_are_rejected(): void
    {
        Sanctum::actingAs($this->manager);
        $payload = ['code' => 'DELIVERY', 'name' => 'Delivery'];

        $this->postJson('/api/v1/admin/financials/cost-centres', $payload)->assertCreated();
        $this->postJson('/api/v1/admin/financials/cost-centres', $payload)->assertStatus(422);
    }

    public function test_deactivation_keeps_the_centre_for_history(): void
    {
        Sanctum::actingAs($this->manager);
        $id = $this->postJson('/api/v1/admin/financials/cost-centres', [
            'code' => 'ADMIN', 'name' => 'Administration',
        ])->json('data.id');

        $this->postJson("/api/v1/admin/financials/cost-centres/{$id}/active", [
            'is_active' => false, 'reason' => 'Merged into operations',
        ])->assertOk()->assertJsonPath('data.is_active', false);

        $this->assertSame(1, CostCentre::count());
        $this->assertSame(['created', 'deactivated'], CostCentreEvent::orderBy('id')->pluck('action')->all());
    }

    public function test_cost_centre_management_requires_permission(): void
    {
        $plain = User::factory()->create(['is_active' => true]);
        Sanctum::actingAs($plain);

        $this->getJson('/api/v1/admin/financials/cost-centres')->assertForbidden();
        $this->postJson('/api/v1/admin/financials/cost-centres', ['code' => 'X', 'name' => 'X'])->assertForbidden();
    }
}
