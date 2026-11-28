<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Reservation;
use App\Models\ReservationTableAllocation;
use App\Models\RestaurantTable;
use App\Models\TableUnavailabilityPeriod;
use App\Models\Venue;
use App\Models\VenueClosure;
use App\Models\VenueOperatingHour;
use App\Models\VenueSpecialHour;
use App\Services\ReservationAvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stage 5.3 — availability engine rules (sections 9A–9E).
 */
class Stage53AvailabilityEngineTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-24'; // Thursday

    private ReservationAvailabilityService $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = app(ReservationAvailabilityService::class);
    }

    private function venue(array $overrides = []): Venue
    {
        return Venue::create($overrides + [
            'name' => 'Main Dining Room',
            'code' => 'MAIN',
            'venue_type' => Venue::TYPE_DINING_AREA,
            'operational_status' => Venue::STATUS_ACTIVE,
            'reservation_enabled' => true,
        ]);
    }

    /** Every weekday open 11:00–22:00 unless a test overrides the day. */
    private function openEveryDay(Venue $venue, string $opensAt = '11:00', string $closesAt = '22:00'): void
    {
        for ($day = 0; $day <= 6; $day++) {
            VenueOperatingHour::create([
                'venue_id' => $venue->id,
                'day_of_week' => $day,
                'opens_at' => $opensAt,
                'closes_at' => $closesAt,
                'is_closed' => false,
            ]);
        }
    }

    private function table(Venue $venue, string $number, int $capacity = 4, array $overrides = []): RestaurantTable
    {
        return RestaurantTable::create($overrides + [
            'table_number' => $number,
            'venue_id' => $venue->id,
            'capacity' => $capacity,
            'is_active' => true,
        ]);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function period(string $start = '19:00', string $end = '21:00', string $date = self::DATE): array
    {
        $timezone = (string) config('app.timezone');

        return [
            CarbonImmutable::createFromFormat('Y-m-d H:i', "{$date} {$start}", $timezone),
            CarbonImmutable::createFromFormat('Y-m-d H:i', "{$date} {$end}", $timezone),
        ];
    }

    private function today(): string
    {
        return CarbonImmutable::now((string) config('app.timezone'))->toDateString();
    }

    private function check(Venue $venue, int $partySize = 4, string $start = '19:00', string $end = '21:00', string $date = self::DATE): array
    {
        [$startsAt, $endsAt] = $this->period($start, $end, $date);

        return $this->engine->check($venue, $startsAt, $endsAt, $partySize);
    }

    private function reservation(Venue $venue, array $overrides = []): Reservation
    {
        return Reservation::create($overrides + [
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

    private function allocate(Reservation $reservation, RestaurantTable $table, string $start, string $end): ReservationTableAllocation
    {
        return ReservationTableAllocation::create([
            'reservation_id' => $reservation->id,
            'restaurant_table_id' => $table->id,
            'occupancy_start' => $start,
            'occupancy_end' => $end,
        ]);
    }

    private function dineInOrder(RestaurantTable $table, string $status, ?CarbonImmutable $placedAt = null): Order
    {
        $order = Order::create([
            'order_number' => 'ORD-'.strtoupper(bin2hex(random_bytes(4))),
            'order_type' => Order::TYPE_DINE_IN,
            'restaurant_table_id' => $table->id,
            'customer_name' => 'Walk-in Guest',
            'customer_phone' => '0209000009',
            'status' => $status,
            'subtotal' => 100,
            'total' => 100,
        ]);

        if ($placedAt !== null) {
            $order->forceFill(['created_at' => $placedAt, 'updated_at' => $placedAt])->save();
        }

        return $order;
    }

    private function eligibleIds(array $result): array
    {
        return array_column($result['eligible_tables'], 'id');
    }

    private function reasonCodesFor(array $result, int $tableId): array
    {
        foreach ($result['unavailable_tables'] as $row) {
            if ($row['id'] === $tableId) {
                return array_column($row['reasons'], 'code');
            }
        }

        return [];
    }

    // ---------------------------------------------------------------- A. basic

    public function test_eligible_table_with_sufficient_capacity_is_returned(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 6);

        $result = $this->check($venue, 4);

        $this->assertTrue($result['available']);
        $this->assertSame([$table->id], $this->eligibleIds($result));
        $this->assertSame(1, $result['counts']['eligible']);
        $this->assertSame('T1', $result['eligible_tables'][0]['table_number']);
        $this->assertSame(6, $result['eligible_tables'][0]['capacity']);
    }

    public function test_table_with_insufficient_capacity_is_excluded(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $small = $this->table($venue, 'T1', 2);

        $result = $this->check($venue, 4);

        $this->assertFalse($result['available']);
        $this->assertSame([], $this->eligibleIds($result));
        $this->assertContains(
            ReservationAvailabilityService::REASON_INSUFFICIENT_CAPACITY,
            $this->reasonCodesFor($result, $small->id)
        );
    }

    public function test_table_marked_unavailable_is_excluded(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $inactive = $this->table($venue, 'T1', 4, ['is_active' => false]);

        $result = $this->check($venue);

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_TABLE_INACTIVE,
            $this->reasonCodesFor($result, $inactive->id)
        );
    }

    public function test_out_of_service_table_is_excluded(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4, [
            'operational_status' => RestaurantTable::OPERATIONAL_OUT_OF_SERVICE,
        ]);

        $result = $this->check($venue);

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_TABLE_OPERATIONAL_STATUS,
            $this->reasonCodesFor($result, $table->id)
        );
    }

    public function test_table_belonging_to_another_venue_is_excluded(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $mine = $this->table($venue, 'T1', 4);

        $otherVenue = $this->venue(['name' => 'Terrace', 'code' => 'TERRACE']);
        $this->openEveryDay($otherVenue);
        $foreign = $this->table($otherVenue, 'T99', 8);

        $result = $this->check($venue);

        $this->assertSame([$mine->id], $this->eligibleIds($result));
        $this->assertSame(1, $result['counts']['total']);
        $this->assertNotContains($foreign->id, $this->eligibleIds($result));
        $this->assertSame([], $this->reasonCodesFor($result, $foreign->id));
    }

    // ------------------------------------------------------- B. operating hours

    public function test_reservation_within_regular_opening_hours_is_accepted(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $this->table($venue, 'T1', 4);

        $result = $this->check($venue, 4, '18:00', '20:00');

        $this->assertTrue($result['available']);
        $this->assertSame([], $result['blockers']);
    }

    public function test_reservation_outside_operating_hours_is_rejected(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $this->table($venue, 'T1', 4);

        $result = $this->check($venue, 4, '23:00', '23:30');

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_OUTSIDE_OPERATING_HOURS,
            array_column($result['blockers'], 'code')
        );
        $this->assertSame([], $result['eligible_tables']);
    }

    public function test_reservation_crossing_closing_time_is_rejected(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $this->table($venue, 'T1', 4);

        $result = $this->check($venue, 4, '21:00', '23:00');

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_CROSSES_CLOSING_TIME,
            array_column($result['blockers'], 'code')
        );
    }

    public function test_special_operating_hours_are_respected(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $this->table($venue, 'T1', 4);

        VenueSpecialHour::create([
            'venue_id' => $venue->id,
            'date' => self::DATE,
            'opens_at' => '12:00',
            'closes_at' => '15:00',
            'is_closed' => false,
            'reason' => 'Christmas Eve lunch only',
        ]);

        $withinSpecial = $this->check($venue, 4, '13:00', '14:00');
        $this->assertTrue($withinSpecial['available']);

        $outsideSpecial = $this->check($venue, 4, '19:00', '21:00');
        $this->assertFalse($outsideSpecial['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_OUTSIDE_OPERATING_HOURS,
            array_column($outsideSpecial['blockers'], 'code')
        );
    }

    public function test_special_hours_marked_closed_block_availability(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $this->table($venue, 'T1', 4);

        VenueSpecialHour::create([
            'venue_id' => $venue->id,
            'date' => self::DATE,
            'is_closed' => true,
            'reason' => 'Private event',
        ]);

        $result = $this->check($venue);

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_SPECIAL_HOURS_CLOSED,
            array_column($result['blockers'], 'code')
        );
    }

    public function test_venue_closure_blocks_availability(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $this->table($venue, 'T1', 4);

        VenueClosure::create([
            'venue_id' => $venue->id,
            'closure_type' => VenueClosure::TYPE_CLOSURE,
            'starts_at' => self::DATE.' 00:00:00',
            'ends_at' => self::DATE.' 23:59:59',
            'reason' => 'Public holiday',
        ]);

        $result = $this->check($venue);

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_VENUE_CLOSURE,
            array_column($result['blockers'], 'code')
        );
    }

    // ---------------------------------------------------------- C. maintenance

    public function test_maintenance_overlapping_the_requested_period_blocks_the_table(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        TableUnavailabilityPeriod::create([
            'restaurant_table_id' => $table->id,
            'starts_at' => self::DATE.' 18:00:00',
            'ends_at' => self::DATE.' 20:00:00',
            'reason' => 'Leg repair',
        ]);

        $result = $this->check($venue);

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_MAINTENANCE_PERIOD,
            $this->reasonCodesFor($result, $table->id)
        );
    }

    public function test_maintenance_ending_exactly_at_reservation_start_does_not_block(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        TableUnavailabilityPeriod::create([
            'restaurant_table_id' => $table->id,
            'starts_at' => self::DATE.' 17:00:00',
            'ends_at' => self::DATE.' 19:00:00',
            'reason' => 'Leg repair',
        ]);

        $result = $this->check($venue, 4, '19:00', '21:00');

        $this->assertTrue($result['available']);
        $this->assertSame([$table->id], $this->eligibleIds($result));
    }

    public function test_maintenance_beginning_exactly_at_reservation_end_does_not_block(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        TableUnavailabilityPeriod::create([
            'restaurant_table_id' => $table->id,
            'starts_at' => self::DATE.' 21:00:00',
            'ends_at' => self::DATE.' 22:00:00',
            'reason' => 'Leg repair',
        ]);

        $result = $this->check($venue, 4, '19:00', '21:00');

        $this->assertTrue($result['available']);
        $this->assertSame([$table->id], $this->eligibleIds($result));
    }

    // ------------------------------------------------- D. reservation conflicts

    public function test_fully_overlapping_reservation_blocks_the_table(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        $this->allocate(
            $this->reservation($venue),
            $table,
            self::DATE.' 18:00:00',
            self::DATE.' 22:00:00'
        );

        $result = $this->check($venue, 4, '19:00', '21:00');

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_RESERVATION_CONFLICT,
            $this->reasonCodesFor($result, $table->id)
        );
    }

    public function test_partially_overlapping_reservation_blocks_the_table(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        $this->allocate(
            $this->reservation($venue),
            $table,
            self::DATE.' 20:00:00',
            self::DATE.' 22:00:00'
        );

        $result = $this->check($venue, 4, '19:00', '21:00');

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_RESERVATION_CONFLICT,
            $this->reasonCodesFor($result, $table->id)
        );
    }

    public function test_existing_reservation_ending_exactly_at_requested_start_does_not_block(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        $this->allocate(
            $this->reservation($venue),
            $table,
            self::DATE.' 17:00:00',
            self::DATE.' 19:00:00'
        );

        $result = $this->check($venue, 4, '19:00', '21:00');

        $this->assertTrue($result['available']);
        $this->assertSame([$table->id], $this->eligibleIds($result));
    }

    public function test_existing_reservation_beginning_exactly_at_requested_end_does_not_block(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        $this->allocate(
            $this->reservation($venue),
            $table,
            self::DATE.' 21:00:00',
            self::DATE.' 23:00:00'
        );

        $result = $this->check($venue, 4, '19:00', '21:00');

        $this->assertTrue($result['available']);
        $this->assertSame([$table->id], $this->eligibleIds($result));
    }

    public function test_reservation_in_a_terminal_status_does_not_block_availability(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        foreach (Reservation::TERMINAL_STATUSES as $status) {
            ReservationTableAllocation::query()->delete();

            $this->allocate(
                $this->reservation($venue, ['status' => $status]),
                $table,
                self::DATE.' 19:00:00',
                self::DATE.' 21:00:00'
            );

            $result = $this->check($venue);

            $this->assertTrue($result['available'], "Status {$status} must not block availability.");
            $this->assertSame([$table->id], $this->eligibleIds($result));
        }
    }

    public function test_released_allocation_does_not_block_availability(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        $allocation = $this->allocate(
            $this->reservation($venue),
            $table,
            self::DATE.' 19:00:00',
            self::DATE.' 21:00:00'
        );
        $allocation->forceFill(['released_at' => now()])->save();

        $result = $this->check($venue);

        $this->assertTrue($result['available']);
    }

    // -------------------------------------------------------- E. dine-in orders

    public function test_active_dine_in_order_blocks_availability(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        $this->dineInOrder($table, Order::STATUS_PREPARING);

        $result = $this->check($venue, 4, '19:00', '21:00', $this->today());

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_DINE_IN_OCCUPANCY,
            $this->reasonCodesFor($result, $table->id)
        );
    }

    public function test_elapsed_estimated_duration_does_not_release_the_block(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        // Placed long before the requested period, still not terminal.
        $this->dineInOrder($table, Order::STATUS_READY, CarbonImmutable::now((string) config('app.timezone'))->setTime(9, 0));

        $result = $this->check($venue, 4, '19:00', '21:00', $this->today());

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_DINE_IN_OCCUPANCY,
            $this->reasonCodesFor($result, $table->id)
        );
    }

    public function test_completed_dine_in_order_releases_the_block(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        $this->dineInOrder($table, Order::STATUS_COMPLETED);

        $result = $this->check($venue, 4, '19:00', '21:00', $this->today());

        $this->assertTrue($result['available']);
        $this->assertSame([$table->id], $this->eligibleIds($result));
    }

    public function test_cancelled_dine_in_order_releases_the_block(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        $this->dineInOrder($table, Order::STATUS_CANCELLED);

        $result = $this->check($venue, 4, '19:00', '21:00', $this->today());

        $this->assertTrue($result['available']);
        $this->assertSame([$table->id], $this->eligibleIds($result));
    }

    public function test_availability_evaluation_does_not_write_or_change_dine_in_state(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        $order = $this->dineInOrder($table, Order::STATUS_PENDING);

        $this->check($venue, 4, '19:00', '21:00', $this->today());
        $this->check($venue, 4, '12:00', '13:00', $this->today());

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(Order::STATUS_PENDING, $order->refresh()->status);
        $this->assertSame(0, ReservationTableAllocation::query()->count());
    }

    // ------------------------------------------------------------ extra guards

    public function test_venue_without_configured_operating_hours_blocks_availability(): void
    {
        $venue = $this->venue();
        $this->table($venue, 'T1', 4);

        $result = $this->check($venue);

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_OPERATING_HOURS_NOT_CONFIGURED,
            array_column($result['blockers'], 'code')
        );
    }

    public function test_inactive_venue_blocks_availability(): void
    {
        $venue = $this->venue(['operational_status' => Venue::STATUS_INACTIVE]);
        $this->openEveryDay($venue);
        $this->table($venue, 'T1', 4);

        $result = $this->check($venue);

        $this->assertFalse($result['available']);
        $this->assertContains(
            ReservationAvailabilityService::REASON_VENUE_NOT_OPERATIONAL,
            array_column($result['blockers'], 'code')
        );
    }

    public function test_availability_reports_multiple_reasons_for_one_table(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 2, [
            'operational_status' => RestaurantTable::OPERATIONAL_MAINTENANCE,
        ]);

        $result = $this->check($venue, 6);

        $codes = $this->reasonCodesFor($result, $table->id);

        $this->assertContains(ReservationAvailabilityService::REASON_INSUFFICIENT_CAPACITY, $codes);
        $this->assertContains(ReservationAvailabilityService::REASON_TABLE_OPERATIONAL_STATUS, $codes);
    }

    public function test_availability_response_contains_no_customer_or_order_detail(): void
    {
        $venue = $this->venue();
        $this->openEveryDay($venue);
        $table = $this->table($venue, 'T1', 4);

        $this->allocate(
            $this->reservation($venue),
            $table,
            self::DATE.' 19:00:00',
            self::DATE.' 21:00:00'
        );
        $this->dineInOrder($table, Order::STATUS_PREPARING);

        $encoded = json_encode($this->check($venue));

        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('ORD-', $encoded);
        $this->assertStringNotContainsString('Walk-in Guest', $encoded);
        $this->assertStringNotContainsString('0209000009', $encoded);
        $this->assertStringNotContainsString('RES-', $encoded);
    }
}
