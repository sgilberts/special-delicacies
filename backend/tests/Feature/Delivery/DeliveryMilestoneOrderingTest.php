<?php

namespace Tests\Feature\Delivery;

use App\Models\DeliveryException;
use App\Models\Order;
use App\Models\ProductionJob;
use App\Services\Delivery\DeliveryDispatchService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesDeliveryFixtures;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 24 — the customer delivery timeline follows the authoritative delivery
 * lifecycle: preparation and kitchen handover, driver assignment, arrival for
 * collection, collection, delivery start, completion and exceptions.
 *
 * A milestone is shown only when the service that owns that state recorded it,
 * and never before the event it depends on. Milestones recorded in the same
 * second still read in lifecycle order.
 */
class DeliveryMilestoneOrderingTest extends TestCase
{
    use RefreshDatabase, CreatesDeliveryFixtures, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    /** @return array<int, array<string, mixed>> */
    private function timeline(Order $order): array
    {
        return $this->getJson("/api/v1/orders/track/{$order->order_number}")
            ->assertOk()
            ->json('data.timeline');
    }

    /** @param  array<int, array<string, mixed>>  $timeline */
    private function labels(array $timeline): array
    {
        return array_map(fn (array $event) => $event['label'], $timeline);
    }

    public function test_the_customer_timeline_presents_the_delivery_lifecycle_in_order(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $job = $this->packagedDelivery();
        $order = $job->sourceOrder;
        $driver = $this->driverProfile();

        Carbon::setTestNow('2026-12-01 09:10:00');
        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);

        Sanctum::actingAs($driver->user);
        Carbon::setTestNow('2026-12-01 09:12:00');
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/accept")->assertOk();
        Carbon::setTestNow('2026-12-01 09:14:00');
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/arrive")->assertOk();
        Carbon::setTestNow('2026-12-01 09:16:00');
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/collect")->assertOk();
        Carbon::setTestNow('2026-12-01 09:18:00');
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/start")->assertOk();
        Carbon::setTestNow('2026-12-01 09:40:00');
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/complete", ['recipient_name' => 'Ama Mensah'])->assertOk();

        $timeline = $this->timeline($order->fresh());
        $labels = $this->labels($timeline);

        $this->assertSame([
            'Order received',
            'Being prepared',
            'Ready for dispatch',
            'Delivery assigned to a driver',
            'Driver accepted the delivery',
            'Driver arrived for collection',
            'Collected from the restaurant',
            'On the way to you',
            'Delivered',
        ], $labels);

        // The order mirrors the same delivery steps; the timeline shows each
        // delivery fact once, from the delivery's own record.
        $this->assertNotContains('Out for delivery', $labels);
        $this->assertSame(1, count(array_keys($labels, 'Delivered', true)));

        $moments = array_map(fn (array $event) => Carbon::parse($event['at'])->getTimestamp(), $timeline);
        $sorted = $moments;
        sort($sorted);
        $this->assertSame($sorted, $moments, 'The timeline must read chronologically.');
    }

    public function test_a_delivery_that_is_only_assigned_shows_no_later_milestone(): void
    {
        $job = $this->packagedDelivery();
        $driver = $this->driverProfile();

        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);

        $labels = $this->labels($this->timeline($job->sourceOrder->fresh()));

        $this->assertContains('Delivery assigned to a driver', $labels);
        foreach ([
            'Driver accepted the delivery',
            'Driver arrived for collection',
            'Collected from the restaurant',
            'On the way to you',
            'Delivered',
        ] as $later) {
            $this->assertNotContains($later, $labels, "{$later} has not happened yet.");
        }
    }

    public function test_a_packaged_delivery_shows_preparation_and_handover_but_no_dispatch_milestone(): void
    {
        $job = $this->packagedDelivery();

        $labels = $this->labels($this->timeline($job->sourceOrder->fresh()));

        $this->assertContains('Being prepared', $labels);
        $this->assertContains('Ready for dispatch', $labels);
        $this->assertLessThan(
            array_search('Ready for dispatch', $labels, true),
            array_search('Being prepared', $labels, true),
            'Kitchen handover follows preparation.',
        );
        $this->assertNotContains('Delivery assigned to a driver', $labels);
        $this->assertNotContains('Collected from the restaurant', $labels);
        $this->assertNotContains('Delivered', $labels);
    }

    public function test_milestones_recorded_in_the_same_second_still_read_in_lifecycle_order(): void
    {
        // Every action in one second: MySQL timestamps have second precision, so
        // the lifecycle sequence — not insertion order — decides the display.
        Carbon::setTestNow('2026-12-01 10:00:00');

        $job = $this->packagedDelivery();
        $order = $job->sourceOrder;
        $driver = $this->driverProfile();
        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);

        Sanctum::actingAs($driver->user);
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/accept")->assertOk();
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/arrive")->assertOk();
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/collect")->assertOk();
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/start")->assertOk();
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/complete", ['recipient_name' => 'Ama Mensah'])->assertOk();

        $labels = $this->labels($this->timeline($order->fresh()));

        $expectedOrder = [
            'Being prepared',
            'Ready for dispatch',
            'Delivery assigned to a driver',
            'Driver accepted the delivery',
            'Driver arrived for collection',
            'Collected from the restaurant',
            'On the way to you',
            'Delivered',
        ];

        $positions = array_map(fn (string $label) => array_search($label, $labels, true), $expectedOrder);
        $this->assertNotContains(false, $positions, 'Every lifecycle milestone is present.');

        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'Same-second milestones keep their lifecycle order.');
    }

    public function test_an_exception_is_shown_without_marking_the_delivery_complete(): void
    {
        Carbon::setTestNow('2026-12-01 11:00:00');
        $job = $this->packagedDelivery();
        $order = $job->sourceOrder;
        $driver = $this->driverProfile();
        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);

        Sanctum::actingAs($driver->user);
        Carbon::setTestNow('2026-12-01 11:05:00');
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/collect")->assertOk();
        Carbon::setTestNow('2026-12-01 11:10:00');
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/start")->assertOk();
        Carbon::setTestNow('2026-12-01 11:20:00');
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/exception", [
            'category' => DeliveryException::CATEGORY_ACCESS_RESTRICTION,
            'description' => 'The estate gate is locked and the guard is away.',
        ])->assertOk();

        $labels = $this->labels($this->timeline($order->fresh()));

        $this->assertContains('A delivery problem was reported', $labels);
        $this->assertNotContains('Delivered', $labels);
        $this->assertLessThan(
            array_search('A delivery problem was reported', $labels, true),
            array_search('On the way to you', $labels, true),
        );
    }

    public function test_a_failed_delivery_shows_the_failure_after_the_delivery_started(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');
        $job = $this->packagedDelivery();
        $order = $job->sourceOrder;
        $driver = $this->driverProfile();
        app(DeliveryDispatchService::class)->assign($this->dispatcher(), $job, $driver->id);

        Sanctum::actingAs($driver->user);
        Carbon::setTestNow('2026-12-01 12:05:00');
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/collect")->assertOk();
        Carbon::setTestNow('2026-12-01 12:10:00');
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/start")->assertOk();
        Carbon::setTestNow('2026-12-01 12:30:00');
        $this->postJson("/api/v1/driver/deliveries/{$job->id}/exception", [
            'category' => DeliveryException::CATEGORY_CUSTOMER_UNAVAILABLE,
            'description' => 'Nobody answered the door after three attempts.',
            'fail' => true,
        ])->assertOk();

        $labels = $this->labels($this->timeline($order->fresh()));

        $this->assertContains('The delivery could not be completed', $labels);
        $this->assertNotContains('Delivered', $labels);
        $this->assertLessThan(
            array_search('The delivery could not be completed', $labels, true),
            array_search('Collected from the restaurant', $labels, true),
        );
    }
}
