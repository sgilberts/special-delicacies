<?php

namespace Tests\Feature\Delivery;

use App\Events\DeliveryAssignmentUpdated;
use App\Models\DeliveryException;
use App\Models\DriverProfile;
use App\Models\Order;
use App\Models\ProductionJob;
use App\Services\Delivery\DeliveryChannelAccess;
use App\Services\Delivery\DeliveryDispatchService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesDeliveryFixtures;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 24 (P24.6, P24.8) — customer delivery tracking and real-time safety.
 */
class DeliveryTrackingAndBroadcastTest extends TestCase
{
    use RefreshDatabase, CreatesDeliveryFixtures, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_customer_tracking_shows_delivery_milestones_without_private_data(): void
    {
        $job = $this->packagedDelivery();
        $order = $job->sourceOrder;
        $driver = $this->driverProfile(['display_name' => 'Kofi Private']);
        $dispatcher = $this->dispatcher();

        app(DeliveryDispatchService::class)->assign($dispatcher, $job, $driver->id);

        Sanctum::actingAs($driver->user);
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/collect")->assertOk();
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/start")->assertOk();

        $response = $this->getJson("/api/v1/orders/track/{$order->order_number}")->assertOk();

        $labels = collect($response->json('data.timeline'))->pluck('label')->all();
        $this->assertContains('Delivery assigned to a driver', $labels);
        $this->assertContains('Collected from the restaurant', $labels);

        $milestones = collect($response->json('data.production_progress.milestones'));
        $this->assertSame(ProductionJob::DISPATCH_IN_TRANSIT, $milestones->first()['delivery_status']);

        // No driver identity, phone number or street address in the payload.
        $payload = json_encode($response->json('data'));
        $this->assertStringNotContainsString('Kofi Private', $payload);
        $this->assertStringNotContainsString('0244000900', $payload);
        $this->assertStringNotContainsString('12 Liberation Road', $payload);
    }

    public function test_an_exception_appears_in_customer_tracking_as_a_milestone(): void
    {
        $job = $this->packagedDelivery();
        $order = $job->sourceOrder;
        $driver = $this->driverProfile();
        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);

        Sanctum::actingAs($driver->user);
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/exception", [
            'category' => DeliveryException::CATEGORY_ACCESS_RESTRICTION,
            'description' => 'The estate gate is locked and the guard is away.',
        ])->assertOk();

        $labels = collect($this->getJson("/api/v1/orders/track/{$order->order_number}")->json('data.timeline'))
            ->pluck('label')->all();

        $this->assertContains('A delivery problem was reported', $labels);
    }

    public function test_delivery_events_publish_only_after_commit_on_private_channels(): void
    {
        $job = $this->packagedDelivery();
        $driver = $this->driverProfile();
        $assigned = app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);

        $event = new DeliveryAssignmentUpdated($assigned);
        $this->assertInstanceOf(ShouldDispatchAfterCommit::class, $event);

        $channels = collect($event->broadcastOn());
        $this->assertTrue($channels->every(fn ($channel) => $channel instanceof \Illuminate\Broadcasting\PrivateChannel));
        $this->assertTrue($channels->contains(fn ($channel) => $channel->name === 'private-delivery.operations'));
        $this->assertTrue($channels->contains(
            fn ($channel) => $channel->name === 'private-delivery.driver.'.$driver->user_id
        ));
    }

    public function test_a_rolled_back_assignment_publishes_no_success_event(): void
    {
        $job = $this->packagedDelivery();
        $suspended = $this->driverProfile(['status' => DriverProfile::STATUS_SUSPENDED]);

        Event::fake([DeliveryAssignmentUpdated::class]);

        try {
            app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $suspended->id);
            $this->fail('An unavailable driver must not be assigned.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('not available', $exception->getMessage());
        }

        Event::assertNotDispatched(DeliveryAssignmentUpdated::class);
        $this->assertNull($job->fresh()->driver_profile_id);
    }

    public function test_channel_access_is_restricted_to_dispatch_staff_and_the_driver_themselves(): void
    {
        $access = app(DeliveryChannelAccess::class);

        $dispatcher = $this->dispatcher();
        $driver = $this->driverProfile();
        $otherDriver = $this->driverProfile();
        $outsider = $this->productionStaff(['orders.view']);

        $this->assertTrue($access->operations($dispatcher));
        $this->assertFalse($access->operations($outsider));

        $this->assertTrue($access->driver($driver->user, $driver->user_id));
        $this->assertFalse($access->driver($otherDriver->user, $driver->user_id));
        $this->assertFalse($access->driver($outsider, $driver->user_id));
    }

    public function test_the_dispatch_board_does_not_leak_addresses_or_phone_numbers(): void
    {
        $job = $this->packagedDelivery();
        $driver = $this->driverProfile();
        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);

        Sanctum::actingAs($this->dispatcher());
        $payload = json_encode($this->getJson('/api/v1/admin/delivery/board')->assertOk()->json('data'));

        $this->assertStringNotContainsString('12 Liberation Road', $payload);
        $this->assertStringNotContainsString('0244000900', $payload);
    }
}
