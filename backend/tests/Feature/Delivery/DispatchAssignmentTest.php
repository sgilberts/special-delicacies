<?php

namespace Tests\Feature\Delivery;

use App\Models\DeliveryAssignmentEvent;
use App\Models\DeliveryVehicle;
use App\Models\DriverProfile;
use App\Models\ProductionJob;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesDeliveryFixtures;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 24 (P24.4) — eligible discovery, manual assignment, reassignment,
 * capacity, vehicle conflicts, cancellation and authorization.
 */
class DispatchAssignmentTest extends TestCase
{
    use RefreshDatabase, CreatesDeliveryFixtures, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function vehicle(array $overrides = []): DeliveryVehicle
    {
        return DeliveryVehicle::create(array_merge([
            'reference' => 'VEH-T'.str_pad((string) (DeliveryVehicle::query()->count() + 1), 4, '0', STR_PAD_LEFT),
            'vehicle_type' => 'Motorbike',
            'registration_number' => 'GT-'.random_int(1000, 9999).'-24',
            'is_active' => true,
            'operational_status' => DeliveryVehicle::STATUS_AVAILABLE,
        ], $overrides));
    }

    public function test_the_board_lists_only_packaged_deliveries_ready_to_leave_the_kitchen(): void
    {
        $job = $this->packagedDelivery();
        $dispatcher = $this->dispatcher();

        Sanctum::actingAs($dispatcher);
        $response = $this->getJson('/api/v1/admin/delivery/board')->assertOk();

        $this->assertSame($job->reference, $response->json('data.0.reference'));
        $this->assertSame(ProductionJob::DISPATCH_AWAITING, $response->json('data.0.dispatch_status'));
        $this->assertGreaterThanOrEqual(1, $response->json('counts.ready_to_assign'));
    }

    public function test_an_unpackaged_delivery_cannot_be_assigned(): void
    {
        $order = $this->productionOrder(['status' => 'confirmed']);
        $job = app(\App\Services\ProductionJobService::class)->generateForOrder($order);
        $driver = $this->driverProfile();

        Sanctum::actingAs($this->dispatcher());
        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/assign", [
            'driver_profile_id' => $driver->id,
        ])->assertStatus(422)
            ->assertJsonPath('message', 'A delivery can only be assigned once the kitchen has packaged and handed it over.');
    }

    public function test_a_dispatcher_assigns_a_delivery_to_an_available_driver_and_vehicle(): void
    {
        $job = $this->packagedDelivery();
        $driver = $this->driverProfile();
        $vehicle = $this->vehicle();
        $dispatcher = $this->dispatcher();

        Sanctum::actingAs($dispatcher);
        $response = $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/assign", [
            'driver_profile_id' => $driver->id,
            'delivery_vehicle_id' => $vehicle->id,
        ])->assertOk();

        $this->assertSame(ProductionJob::DISPATCH_ASSIGNED, $response->json('data.dispatch_status'));
        $this->assertSame($driver->reference, $response->json('data.driver.reference'));

        $job->refresh();
        $this->assertSame($driver->id, $job->driver_profile_id);
        $this->assertSame($vehicle->id, $job->delivery_vehicle_id);
        $this->assertSame($driver->user_id, $job->dispatch_assigned_to);

        // The driver is now shown as assigned, and the history records the act.
        $this->assertSame(DriverProfile::AVAILABILITY_ASSIGNED, $driver->fresh()->availability);
        $this->assertDatabaseHas('delivery_assignment_events', [
            'production_job_id' => $job->id,
            'event' => DeliveryAssignmentEvent::EVENT_ASSIGNED,
            'driver_profile_id' => $driver->id,
            'actor_id' => $dispatcher->id,
        ]);
    }

    public function test_the_same_driver_cannot_be_assigned_the_same_delivery_twice(): void
    {
        $job = $this->packagedDelivery();
        $driver = $this->driverProfile();

        Sanctum::actingAs($this->dispatcher());
        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/assign", ['driver_profile_id' => $driver->id])->assertOk();
        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/assign", ['driver_profile_id' => $driver->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This delivery is already assigned to that driver.');
    }

    public function test_reassignment_requires_a_reason_and_keeps_the_history(): void
    {
        $job = $this->packagedDelivery();
        $first = $this->driverProfile();
        $second = $this->driverProfile();

        Sanctum::actingAs($this->dispatcher());
        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/assign", ['driver_profile_id' => $first->id])->assertOk();

        // No reason: refused.
        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/reassign", ['driver_profile_id' => $second->id])
            ->assertStatus(422);

        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/reassign", [
            'driver_profile_id' => $second->id,
            'reason' => 'First driver called in unavailable',
        ])->assertOk();

        $this->assertSame($second->id, $job->fresh()->driver_profile_id);
        $this->assertSame(
            [DeliveryAssignmentEvent::EVENT_ASSIGNED, DeliveryAssignmentEvent::EVENT_REASSIGNED],
            DeliveryAssignmentEvent::query()->where('production_job_id', $job->id)->orderBy('id')->pluck('event')->all(),
        );
        // The driver freed by the reassignment is available again.
        $this->assertSame(DriverProfile::AVAILABILITY_AVAILABLE, $first->fresh()->availability);
    }

    public function test_an_unavailable_or_suspended_driver_cannot_be_assigned(): void
    {
        $job = $this->packagedDelivery();
        $suspended = $this->driverProfile(['status' => DriverProfile::STATUS_SUSPENDED]);
        $onBreak = $this->driverProfile(['availability' => DriverProfile::AVAILABILITY_ON_BREAK]);

        Sanctum::actingAs($this->dispatcher());
        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/assign", ['driver_profile_id' => $suspended->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'That driver is not available for a new delivery.');

        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/assign", ['driver_profile_id' => $onBreak->id])
            ->assertStatus(422);
    }

    public function test_a_driver_cannot_exceed_the_approved_active_delivery_limit(): void
    {
        config(['delivery.driver_active_delivery_limit' => 1]);

        $first = $this->packagedDelivery();
        $second = $this->packagedDelivery();
        $driver = $this->driverProfile();

        Sanctum::actingAs($this->dispatcher());
        $this->postJson("/api/v1/admin/delivery/deliveries/{$first->id}/assign", ['driver_profile_id' => $driver->id])->assertOk();
        $this->postJson("/api/v1/admin/delivery/deliveries/{$second->id}/assign", ['driver_profile_id' => $driver->id])
            ->assertStatus(422);
    }

    public function test_a_vehicle_cannot_carry_two_active_deliveries(): void
    {
        config(['delivery.driver_active_delivery_limit' => 5]);

        $first = $this->packagedDelivery();
        $second = $this->packagedDelivery();
        $driverA = $this->driverProfile();
        $driverB = $this->driverProfile();
        $vehicle = $this->vehicle();

        Sanctum::actingAs($this->dispatcher());
        $this->postJson("/api/v1/admin/delivery/deliveries/{$first->id}/assign", [
            'driver_profile_id' => $driverA->id, 'delivery_vehicle_id' => $vehicle->id,
        ])->assertOk();

        $this->postJson("/api/v1/admin/delivery/deliveries/{$second->id}/assign", [
            'driver_profile_id' => $driverB->id, 'delivery_vehicle_id' => $vehicle->id,
        ])->assertStatus(422);
    }

    public function test_an_assignment_can_be_cancelled_with_a_reason(): void
    {
        $job = $this->packagedDelivery();
        $driver = $this->driverProfile();

        Sanctum::actingAs($this->dispatcher());
        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/assign", ['driver_profile_id' => $driver->id])->assertOk();

        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/cancel-assignment", ['reason' => ''])
            ->assertStatus(422);

        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/cancel-assignment", ['reason' => 'Kitchen recalled the order'])
            ->assertOk();

        $job->refresh();
        $this->assertSame(ProductionJob::DISPATCH_AWAITING, $job->dispatch_status);
        $this->assertNull($job->driver_profile_id);
        $this->assertNull($job->dispatch_assigned_to);
        $this->assertSame(DriverProfile::AVAILABILITY_AVAILABLE, $driver->fresh()->availability);
    }

    public function test_dispatch_actions_require_the_dispatch_permissions(): void
    {
        $job = $this->packagedDelivery();
        $driver = $this->driverProfile();
        $outsider = $this->productionStaff(['orders.view']);

        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/admin/delivery/board')->assertStatus(403);
        $this->postJson("/api/v1/admin/delivery/deliveries/{$job->id}/assign", ['driver_profile_id' => $driver->id])
            ->assertStatus(403);
    }
}
