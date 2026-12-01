<?php

namespace Tests\Feature\Delivery;

use App\Models\DeliveryException;
use App\Models\DeliveryProof;
use App\Models\DriverProfile;
use App\Models\ProductionJob;
use App\Services\Delivery\DeliveryDispatchService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesDeliveryFixtures;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 24 (P24.5, P24.7) — the driver delivery workspace: ownership, valid
 * transitions, proof of delivery and exception reporting.
 */
class DriverWorkspaceTest extends TestCase
{
    use RefreshDatabase, CreatesDeliveryFixtures, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function assignedDelivery(DriverProfile $driver, array $orderOverrides = []): ProductionJob
    {
        $job = $this->packagedDelivery($orderOverrides);

        return app(DeliveryDispatchService::class)->assign(
            $this->dispatcher(), $job, $driver->id,
        )->fresh();
    }

    public function test_a_driver_sees_only_their_own_deliveries(): void
    {
        $mine = $this->driverProfile();
        $theirs = $this->driverProfile();

        $myJob = $this->assignedDelivery($mine);
        $theirJob = $this->assignedDelivery($theirs);

        Sanctum::actingAs($mine->user);
        $board = $this->getJson('/api/v1/driver/deliveries')->assertOk();

        $references = collect($board->json('data.sections.assigned'))->pluck('reference')->all();
        $this->assertContains($myJob->reference, $references);
        $this->assertNotContains($theirJob->reference, $references);
        $this->assertSame($myJob->reference, $board->json('data.current.reference'));
    }

    public function test_a_driver_cannot_open_another_drivers_delivery(): void
    {
        $mine = $this->driverProfile();
        $theirs = $this->driverProfile();
        $theirJob = $this->assignedDelivery($theirs);

        Sanctum::actingAs($mine->user);
        $this->getJson("/api/v1/driver/deliveries/{$theirJob->id}")->assertStatus(403);
        $this->postJson("/api/v1/driver/deliveries/{$theirJob->id}/accept")->assertStatus(403);
        $this->postJson("/api/v1/driver/deliveries/{$theirJob->id}/complete", ['recipient_name' => 'Ama'])
            ->assertStatus(403);
    }

    public function test_the_driver_runs_the_full_delivery_lifecycle(): void
    {
        $driver = $this->driverProfile();
        $job = $this->assignedDelivery($driver);

        Sanctum::actingAs($driver->user);

        $this->postJson("/api/v1/driver/deliveries/{$job->id}/accept")->assertOk();
        $this->assertNotNull($job->fresh()->driver_accepted_at);

        $this->postJson("/api/v1/driver/deliveries/{$job->id}/arrive")->assertOk();
        $this->assertNotNull($job->fresh()->driver_arrived_at);

        $this->postJson("/api/v1/driver/deliveries/{$job->id}/collect")->assertOk();
        $this->assertSame(ProductionJob::DISPATCH_COLLECTED, $job->fresh()->dispatch_status);

        $this->postJson("/api/v1/driver/deliveries/{$job->id}/start")->assertOk();
        $this->assertSame(ProductionJob::DISPATCH_IN_TRANSIT, $job->fresh()->dispatch_status);

        $this->postJson("/api/v1/driver/deliveries/{$job->id}/progress", ['note' => 'At the junction'])->assertOk();

        $this->postJson("/api/v1/driver/deliveries/{$job->id}/complete", ['recipient_name' => 'Ama Mensah'])
            ->assertOk()
            ->assertJsonPath('data.dispatch_status', ProductionJob::DISPATCH_DELIVERED);

        $this->assertDatabaseHas('delivery_proofs', [
            'production_job_id' => $job->id,
            'recipient_name' => 'Ama Mensah',
            'method' => DeliveryProof::METHOD_RECIPIENT,
            'recorded_by' => $driver->user_id,
        ]);
        $this->assertSame(DriverProfile::AVAILABILITY_AVAILABLE, $driver->fresh()->availability);
    }

    public function test_invalid_transitions_and_duplicate_actions_are_refused(): void
    {
        $driver = $this->driverProfile();
        $job = $this->assignedDelivery($driver);

        Sanctum::actingAs($driver->user);

        // Completion before the delivery is in transit.
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/complete", ['recipient_name' => 'Ama'])
            ->assertStatus(422);

        $this->postJson("/api/v1/driver/deliveries/{$job->id}/accept")->assertOk();
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/accept")->assertStatus(422);

        $this->postJson("/api/v1/driver/deliveries/{$job->id}/collect")->assertOk();
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/collect")->assertStatus(422);
    }

    public function test_completion_requires_approved_evidence_and_cannot_repeat(): void
    {
        $driver = $this->driverProfile();
        $job = $this->assignedDelivery($driver);

        Sanctum::actingAs($driver->user);
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/collect")->assertOk();
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/start")->assertOk();

        // No recipient recorded.
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/complete", [])->assertStatus(422);

        // A method the owner has not approved.
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/complete", [
            'recipient_name' => 'Ama', 'method' => 'photograph',
        ])->assertStatus(422);

        $this->postJson("/api/v1/driver/deliveries/{$job->id}/complete", ['recipient_name' => 'Ama'])->assertOk();
        $this->assertSame(1, DeliveryProof::query()->where('production_job_id', $job->id)->count());

        // A second completion is refused outright.
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/complete", ['recipient_name' => 'Ama'])->assertStatus(422);
        $this->assertSame(1, DeliveryProof::query()->where('production_job_id', $job->id)->count());
    }

    public function test_a_driver_reports_an_exception_without_creating_a_financial_consequence(): void
    {
        $driver = $this->driverProfile();
        $job = $this->assignedDelivery($driver);
        $order = $job->sourceOrder;

        Sanctum::actingAs($driver->user);
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/collect")->assertOk();

        $this->postJson("/api/v1/driver/deliveries/{$job->id}/exception", [
            'category' => DeliveryException::CATEGORY_CUSTOMER_UNREACHABLE,
            'description' => 'Called three times, no answer at the gate.',
        ])->assertOk();

        $exception = DeliveryException::query()->where('production_job_id', $job->id)->firstOrFail();
        $this->assertSame(DeliveryException::RESOLUTION_OPEN, $exception->resolution_status);
        $this->assertSame(DeliveryException::CATEGORY_CUSTOMER_UNREACHABLE, $exception->category);
        $this->assertSame($driver->user_id, $exception->reported_by);
        $this->assertSame(ProductionJob::DISPATCH_COLLECTED, $exception->delivery_state);

        // Reporting an exception changes no money and cancels nothing.
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertNotSame('cancelled', $order->fresh()->status);
    }

    public function test_a_failed_delivery_is_recorded_as_failed(): void
    {
        $driver = $this->driverProfile();
        $job = $this->assignedDelivery($driver);

        Sanctum::actingAs($driver->user);
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/collect")->assertOk();
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/exception", [
            'category' => DeliveryException::CATEGORY_CUSTOMER_REFUSAL,
            'description' => 'Customer refused the order at the door.',
            'fail' => true,
        ])->assertOk();

        $this->assertSame(ProductionJob::DISPATCH_FAILED, $job->fresh()->dispatch_status);
        $this->assertNotNull($job->fresh()->delivery_failed_at);
    }

    public function test_the_workspace_requires_driver_permissions(): void
    {
        $outsider = $this->productionStaff(['orders.view']);
        $driver = $this->driverProfile();
        $job = $this->assignedDelivery($driver);

        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/driver/deliveries')->assertStatus(403);
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/accept")->assertStatus(403);
    }
}
