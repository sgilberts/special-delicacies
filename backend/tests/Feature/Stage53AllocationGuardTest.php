<?php

namespace Tests\Feature;

use App\Exceptions\TableAllocationConflictException;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\ReservationTableAllocation;
use App\Models\RestaurantTable;
use App\Models\TableUnavailabilityPeriod;
use App\Models\Venue;
use App\Services\ReservationAllocationGuard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stage 5.3 — transactional allocation guard (9F, items 24–27).
 *
 * The concurrency rule (item 28) needs independent connections and lives in
 * Stage53ConcurrentAllocationTest, which runs against MySQL only.
 */
class Stage53AllocationGuardTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-24';

    private ReservationAllocationGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->guard = app(ReservationAllocationGuard::class);
    }

    private function venue(): Venue
    {
        return Venue::create([
            'name' => 'Main Dining Room',
            'code' => 'MAIN',
            'venue_type' => Venue::TYPE_DINING_AREA,
            'operational_status' => Venue::STATUS_ACTIVE,
            'reservation_enabled' => true,
        ]);
    }

    private function table(Venue $venue, string $number = 'T1'): RestaurantTable
    {
        return RestaurantTable::create([
            'table_number' => $number,
            'venue_id' => $venue->id,
            'capacity' => 4,
            'is_active' => true,
        ]);
    }

    private function reservation(Venue $venue): Reservation
    {
        return Reservation::create([
            'reference' => 'RES-'.strtoupper(bin2hex(random_bytes(5))),
            'venue_id' => $venue->id,
            'category' => Reservation::CATEGORY_SINGLE_TABLE,
            'reservation_date' => self::DATE,
            'start_time' => '19:00',
            'end_time' => '21:00',
            'guest_count' => 4,
            'requested_table_count' => 1,
            'status' => Reservation::STATUS_CONFIRMED,
        ]);
    }

    private function start(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i', self::DATE.' 19:00', (string) config('app.timezone'));
    }

    private function end(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i', self::DATE.' 21:00', (string) config('app.timezone'));
    }

    private function assertConflict(string $expectedReason, callable $attempt): void
    {
        try {
            $attempt();
            $this->fail("Expected a {$expectedReason} conflict.");
        } catch (TableAllocationConflictException $exception) {
            $this->assertSame($expectedReason, $exception->reasonCode());
        }
    }

    public function test_guard_rejects_an_overlapping_reservation_allocation(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        ReservationTableAllocation::create([
            'reservation_id' => $this->reservation($venue)->id,
            'restaurant_table_id' => $table->id,
            'occupancy_start' => self::DATE.' 20:00:00',
            'occupancy_end' => self::DATE.' 22:00:00',
        ]);

        $this->assertConflict(
            ReservationAllocationGuard::REASON_RESERVATION_CONFLICT,
            fn () => $this->guard->assertTableAvailable($table->id, $this->start(), $this->end())
        );
    }

    public function test_guard_rejects_an_active_dine_in_order_conflict(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        $order = Order::create([
            'order_number' => 'ORD-'.strtoupper(bin2hex(random_bytes(4))),
            'order_type' => Order::TYPE_DINE_IN,
            'restaurant_table_id' => $table->id,
            'customer_name' => 'Walk-in Guest',
            'customer_phone' => '0209000009',
            'status' => Order::STATUS_CONFIRMED,
            'subtotal' => 40,
            'total' => 40,
        ]);

        // Placed on the requested service day, still active.
        $order->forceFill([
            'created_at' => self::DATE.' 18:00:00',
            'updated_at' => self::DATE.' 18:00:00',
        ])->save();

        $this->assertConflict(
            ReservationAllocationGuard::REASON_DINE_IN_OCCUPANCY,
            fn () => $this->guard->assertTableAvailable($table->id, $this->start(), $this->end())
        );
    }

    public function test_guard_rejects_a_maintenance_conflict(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        TableUnavailabilityPeriod::create([
            'restaurant_table_id' => $table->id,
            'starts_at' => self::DATE.' 20:00:00',
            'ends_at' => self::DATE.' 21:00:00',
            'reason' => 'Repair',
        ]);

        $this->assertConflict(
            ReservationAllocationGuard::REASON_MAINTENANCE_PERIOD,
            fn () => $this->guard->assertTableAvailable($table->id, $this->start(), $this->end())
        );
    }

    public function test_guard_permits_a_valid_non_overlapping_allocation(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        // Ends exactly when the requested period starts.
        ReservationTableAllocation::create([
            'reservation_id' => $this->reservation($venue)->id,
            'restaurant_table_id' => $table->id,
            'occupancy_start' => self::DATE.' 17:00:00',
            'occupancy_end' => self::DATE.' 19:00:00',
        ]);

        // Begins exactly when the requested period ends.
        ReservationTableAllocation::create([
            'reservation_id' => $this->reservation($venue)->id,
            'restaurant_table_id' => $table->id,
            'occupancy_start' => self::DATE.' 21:00:00',
            'occupancy_end' => self::DATE.' 22:00:00',
        ]);

        $this->guard->assertTableAvailable($table->id, $this->start(), $this->end());

        $this->assertSame(2, ReservationTableAllocation::query()->count());
    }

    public function test_guard_ignores_a_terminal_reservation_allocation(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        ReservationTableAllocation::create([
            'reservation_id' => $this->cancelledReservation($venue)->id,
            'restaurant_table_id' => $table->id,
            'occupancy_start' => self::DATE.' 19:00:00',
            'occupancy_end' => self::DATE.' 21:00:00',
        ]);

        $this->guard->assertTableAvailable($table->id, $this->start(), $this->end());

        $this->assertSame(1, ReservationTableAllocation::query()->count());
    }

    public function test_guard_rejects_an_invalid_period(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        $this->assertConflict(
            ReservationAllocationGuard::REASON_INVALID_PERIOD,
            fn () => $this->guard->assertTableAvailable($table->id, $this->end(), $this->start())
        );
    }

    private function cancelledReservation(Venue $venue): Reservation
    {
        $reservation = $this->reservation($venue);
        $reservation->update(['status' => Reservation::STATUS_CANCELLED]);

        return $reservation;
    }
}
