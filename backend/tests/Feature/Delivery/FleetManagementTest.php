<?php

namespace Tests\Feature\Delivery;

use App\Models\DeliveryVehicle;
use App\Models\DriverProfile;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesDeliveryFixtures;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 24 (P24.3) — delivery fleet administration and authorization.
 */
class FleetManagementTest extends TestCase
{
    use RefreshDatabase, CreatesDeliveryFixtures, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_driver_profile_is_created_for_an_existing_staff_account(): void
    {
        $dispatcher = $this->dispatcher();
        $staff = User::factory()->create(['is_active' => true, 'name' => 'Kofi Driver']);

        Sanctum::actingAs($dispatcher);
        $response = $this->postJson('/api/v1/admin/fleet/drivers', [
            'user_id' => $staff->id,
            'contact_phone' => '0244000911',
        ])->assertOk();

        $this->assertSame('DRV-0001', $response->json('data.reference'));
        $this->assertSame('active', $response->json('data.status'));
        $this->assertSame('available', $response->json('data.availability'));

        // The staff account keeps its own identity; no credential is copied.
        $this->assertDatabaseHas('driver_profiles', ['user_id' => $staff->id, 'display_name' => 'Kofi Driver']);
        $this->assertDatabaseMissing('driver_profiles', ['user_id' => $staff->id, 'contact_phone' => '0244000911', 'status' => 'inactive']);
    }

    public function test_a_staff_account_cannot_have_two_driver_profiles(): void
    {
        $dispatcher = $this->dispatcher();
        $driver = $this->driverProfile();

        Sanctum::actingAs($dispatcher);
        $this->postJson('/api/v1/admin/fleet/drivers', ['user_id' => $driver->user_id])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_driver_status_and_availability_are_separate(): void
    {
        $dispatcher = $this->dispatcher();
        $driver = $this->driverProfile();

        Sanctum::actingAs($dispatcher);
        $this->patchJson("/api/v1/admin/fleet/drivers/{$driver->id}/availability", ['availability' => 'on_break'])
            ->assertOk()->assertJsonPath('data.availability', 'on_break');

        $this->patchJson("/api/v1/admin/fleet/drivers/{$driver->id}/status", ['status' => 'suspended'])
            ->assertOk()->assertJsonPath('data.status', 'suspended');

        // Suspension makes the driver unavailable for work while keeping the
        // account status and the driver's delivery history intact.
        $this->assertSame('unavailable', $driver->fresh()->availability);
        $this->assertFalse($driver->fresh()->canReceiveDeliveries());
        $this->assertNotNull($driver->fresh()->user_id);
    }

    public function test_operational_availability_cannot_be_set_by_hand(): void
    {
        $dispatcher = $this->dispatcher();
        $driver = $this->driverProfile();

        Sanctum::actingAs($dispatcher);
        $this->patchJson("/api/v1/admin/fleet/drivers/{$driver->id}/availability", ['availability' => 'on_delivery'])
            ->assertStatus(422);
    }

    public function test_vehicles_are_created_and_registration_numbers_stay_unique(): void
    {
        $dispatcher = $this->dispatcher();
        Sanctum::actingAs($dispatcher);

        $vehicle = $this->postJson('/api/v1/admin/fleet/vehicles', [
            'vehicle_type' => 'Motorbike',
            'registration_number' => 'GT-1234-24',
        ])->assertOk()->json('data');

        $this->assertSame('VEH-0001', $vehicle['reference']);
        $this->assertTrue($vehicle['is_active']);

        $this->postJson('/api/v1/admin/fleet/vehicles', [
            'vehicle_type' => 'Van',
            'registration_number' => 'GT-1234-24',
        ])->assertStatus(422);

        $this->putJson("/api/v1/admin/fleet/vehicles/{$vehicle['id']}", ['operational_status' => 'maintenance'])
            ->assertOk()->assertJsonPath('data.operational_status', 'maintenance');

        $this->assertSame(1, DeliveryVehicle::query()->count());
    }

    public function test_the_fleet_dashboard_reports_database_backed_figures(): void
    {
        $dispatcher = $this->dispatcher();
        $this->driverProfile();
        $this->driverProfile(['availability' => DriverProfile::AVAILABILITY_ON_BREAK]);
        DeliveryVehicle::create([
            'reference' => 'VEH-0009', 'vehicle_type' => 'Van', 'registration_number' => 'GT-9999-24',
            'is_active' => true, 'operational_status' => DeliveryVehicle::STATUS_AVAILABLE,
        ]);

        Sanctum::actingAs($dispatcher);
        $data = $this->getJson('/api/v1/admin/fleet/dashboard')->assertOk()->json('data');

        $this->assertSame(2, $data['drivers']['active']);
        $this->assertSame(1, $data['drivers']['available']);
        $this->assertSame(1, $data['drivers']['unavailable']);
        $this->assertSame(1, $data['vehicles']['active']);
    }

    public function test_fleet_management_requires_the_fleet_permissions(): void
    {
        $driver = $this->driverProfile();
        $outsider = $this->productionStaff(['orders.view']);

        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/admin/fleet/drivers')->assertStatus(403);
        $this->patchJson("/api/v1/admin/fleet/drivers/{$driver->id}/status", ['status' => 'suspended'])->assertStatus(403);
    }

    public function test_re_seeding_keeps_the_phase_24_permissions_on_the_roles(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $dispatchRole = \App\Models\Role::where('slug', 'dispatch-manager')->firstOrFail();
        $this->assertTrue($dispatchRole->permissions()->where('slug', 'fleet.manage_drivers')->exists());
        $this->assertTrue($dispatchRole->permissions()->where('slug', 'delivery.dispatch.reassign')->exists());

        $driverRole = \App\Models\Role::where('slug', 'delivery-staff')->firstOrFail();
        $this->assertTrue($driverRole->permissions()->where('slug', 'driver.deliveries.complete')->exists());

        // Dispatch authority never implies financial authority.
        $this->assertFalse($dispatchRole->permissions()->where('slug', 'deliveries.confirm_cash_collection')->exists());
    }
}
