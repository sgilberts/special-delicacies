<?php

namespace Tests\Feature;

use App\Exceptions\InvalidReservationTransitionException;
use App\Exceptions\ReservationPeriodUnavailableException;
use App\Exceptions\TableAllocationConflictException;
use App\Models\AdminAuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\ReservationStatusHistory;
use App\Models\ReservationTableAllocation;
use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\TableUnavailabilityPeriod;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueClosure;
use App\Models\VenueOperatingHour;
use App\Services\ReservationAllocationGuard;
use App\Services\ReservationLifecycleService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Support\RecordingReservationAllocationGuard;
use Tests\TestCase;

/**
 * Stage 5.4 — reservation lifecycle service.
 *
 * Covers creation, confirmation, modification, rescheduling, cancellation and
 * the terminal transitions, plus the transaction guarantees that keep the
 * Stage 5.3 allocation guard on the real write paths. Item numbers refer to the
 * Stage 5.4 instruction's required-test list.
 */
class Stage54ReservationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-24';

    private ReservationLifecycleService $lifecycle;

    private User $actor;

    private int $venueSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);

        $this->lifecycle = app(ReservationLifecycleService::class);

        $this->actor = User::factory()->create();
        $this->actor->roles()->attach(Role::where('slug', 'admin')->first());
    }

    // ---------------------------------------------------------------- helpers

    private function venue(array $overrides = []): Venue
    {
        $this->venueSequence++;

        $venue = Venue::create($overrides + [
            'name' => 'Main Dining Room '.$this->venueSequence,
            'code' => 'MAIN'.$this->venueSequence,
            'venue_type' => Venue::TYPE_DINING_AREA,
            'operational_status' => Venue::STATUS_ACTIVE,
            'reservation_enabled' => true,
        ]);

        for ($day = 0; $day <= 6; $day++) {
            VenueOperatingHour::create([
                'venue_id' => $venue->id,
                'day_of_week' => $day,
                'opens_at' => '11:00',
                'closes_at' => '22:00',
                'is_closed' => false,
            ]);
        }

        return $venue;
    }

    private function table(Venue $venue, string $number = 'T1', int $capacity = 4, array $overrides = []): RestaurantTable
    {
        return RestaurantTable::create($overrides + [
            'table_number' => $number,
            'venue_id' => $venue->id,
            'capacity' => $capacity,
            'is_active' => true,
            'operational_status' => RestaurantTable::OPERATIONAL_AVAILABLE,
            'reservation_eligible' => true,
        ]);
    }

    private function customer(string $phone = '0209000001'): Customer
    {
        return Customer::create([
            'name' => 'Ama Mensah',
            'email' => $phone.'@example.test',
            'phone' => $phone,
            'password' => 'Secret123!',
        ]);
    }

    /**
     * @param  list<int>  $tableIds
     * @return array<string, mixed>
     */
    private function payload(Venue $venue, Customer $customer, array $tableIds, array $overrides = []): array
    {
        return $overrides + [
            'customer_id' => $customer->id,
            'venue_id' => $venue->id,
            'reservation_date' => self::DATE,
            'start_time' => '19:00',
            'end_time' => '21:00',
            'guest_count' => 4,
            'table_ids' => $tableIds,
        ];
    }

    private function book(Venue $venue, RestaurantTable $table, ?Customer $customer = null): Reservation
    {
        return $this->lifecycle->create(
            $this->actor,
            $this->payload($venue, $customer ?? $this->customer('0209'.random_int(100000, 999999)), [$table->id])
        );
    }

    private function maintenance(RestaurantTable $table, string $start = '18:00', string $end = '23:00'): TableUnavailabilityPeriod
    {
        return TableUnavailabilityPeriod::create([
            'restaurant_table_id' => $table->id,
            'starts_at' => self::DATE.' '.$start.':00',
            'ends_at' => self::DATE.' '.$end.':00',
            'reason' => 'Repair',
        ]);
    }

    private function activeDineIn(RestaurantTable $table): Order
    {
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

        $order->forceFill([
            'created_at' => self::DATE.' 18:00:00',
            'updated_at' => self::DATE.' 18:00:00',
        ])->save();

        return $order;
    }

    private function assertValidationFails(string $expectedField, callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Expected a validation failure on '.$expectedField.'.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($expectedField, $exception->errors());
        }
    }

    private function assertAllocationConflict(string $expectedReason, callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Expected a '.$expectedReason.' conflict.');
        } catch (TableAllocationConflictException $exception) {
            $this->assertSame($expectedReason, $exception->reasonCode());
        }
    }

    // ------------------------------------------------------- 3.1 creation

    public function test_1_a_reservation_is_created_with_a_held_allocation_history_and_audit(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);
        $customer = $this->customer();

        $reservation = $this->lifecycle->create($this->actor, $this->payload($venue, $customer, [$table->id]));

        $this->assertSame(Reservation::STATUS_REQUESTED, $reservation->status);
        $this->assertSame(Reservation::CATEGORY_SINGLE_TABLE, $reservation->category);
        $this->assertSame($this->actor->id, (int) $reservation->created_by);
        $this->assertSame(1, (int) $reservation->requested_table_count);
        $this->assertSame(self::DATE, $reservation->reservation_date->toDateString());

        $allocation = ReservationTableAllocation::query()->where('reservation_id', $reservation->id)->sole();
        $this->assertSame($table->id, (int) $allocation->restaurant_table_id);
        $this->assertNull($allocation->released_at);
        $this->assertSame(self::DATE.' 19:00:00', $allocation->occupancy_start->format('Y-m-d H:i:s'));
        $this->assertSame(self::DATE.' 21:00:00', $allocation->occupancy_end->format('Y-m-d H:i:s'));

        $history = ReservationStatusHistory::query()->where('reservation_id', $reservation->id)->sole();
        $this->assertNull($history->previous_status);
        $this->assertSame(Reservation::STATUS_REQUESTED, $history->new_status);
        $this->assertSame($this->actor->id, (int) $history->changed_by);
        $this->assertSame('created', $history->metadata['action']);

        $audit = AdminAuditLog::query()->where('action', 'reservation.created')->sole();
        $this->assertSame($this->actor->id, (int) $audit->user_id);
        $this->assertSame((string) $reservation->id, (string) $audit->entity_id);
    }

    public function test_1b_several_tables_make_a_multiple_table_booking(): void
    {
        $venue = $this->venue();
        $first = $this->table($venue, 'T1', 4);
        $second = $this->table($venue, 'T2', 4);

        $reservation = $this->lifecycle->create(
            $this->actor,
            $this->payload($venue, $this->customer(), [$first->id, $second->id], ['guest_count' => 8])
        );

        $this->assertSame(Reservation::CATEGORY_MULTIPLE_TABLES, $reservation->category);
        $this->assertSame(2, (int) $reservation->requested_table_count);
        $this->assertSame(2, $reservation->allocations()->whereNull('released_at')->count());
    }

    public function test_3_an_invalid_period_is_rejected(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        $this->assertValidationFails('end_time', fn () => $this->lifecycle->create(
            $this->actor,
            $this->payload($venue, $this->customer(), [$table->id], ['start_time' => '21:00', 'end_time' => '19:00'])
        ));

        $this->assertSame(0, Reservation::query()->count());
    }

    public function test_4_a_table_from_another_venue_is_rejected(): void
    {
        $venue = $this->venue();
        $other = $this->venue();
        $foreignTable = $this->table($other);

        $this->assertValidationFails('table_ids', fn () => $this->lifecycle->create(
            $this->actor,
            $this->payload($venue, $this->customer(), [$foreignTable->id])
        ));
    }

    public function test_5_an_archived_customer_is_rejected(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);
        $customer = $this->customer();
        $customer->forceFill(['archived_at' => now()])->save();

        $this->assertValidationFails('customer_id', fn () => $this->lifecycle->create(
            $this->actor,
            $this->payload($venue, $customer, [$table->id])
        ));
    }

    public function test_6_a_party_larger_than_the_selected_capacity_is_rejected(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue, 'T1', 4);

        $this->assertValidationFails('guest_count', fn () => $this->lifecycle->create(
            $this->actor,
            $this->payload($venue, $this->customer(), [$table->id], ['guest_count' => 6])
        ));
    }

    public function test_7_a_table_not_offered_to_reservations_is_rejected(): void
    {
        $venue = $this->venue();
        $ineligible = $this->table($venue, 'T1', 4, ['reservation_eligible' => false]);
        $maintenance = $this->table($venue, 'T2', 4, ['operational_status' => RestaurantTable::OPERATIONAL_MAINTENANCE]);

        $this->assertValidationFails('table_ids', fn () => $this->lifecycle->create(
            $this->actor,
            $this->payload($venue, $this->customer(), [$ineligible->id])
        ));

        $this->assertValidationFails('table_ids', fn () => $this->lifecycle->create(
            $this->actor,
            $this->payload($venue, $this->customer('0209000002'), [$maintenance->id])
        ));
    }

    public function test_8_a_venue_closure_blocks_the_period(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        VenueClosure::create([
            'venue_id' => $venue->id,
            'starts_at' => self::DATE.' 12:00:00',
            'ends_at' => self::DATE.' 23:00:00',
            'closure_type' => VenueClosure::TYPE_CLOSURE,
            'reason' => 'Private event',
        ]);

        try {
            $this->lifecycle->create($this->actor, $this->payload($venue, $this->customer(), [$table->id]));
            $this->fail('A closed venue must not accept a reservation.');
        } catch (ReservationPeriodUnavailableException $exception) {
            $codes = array_column($exception->blockers(), 'code');
            $this->assertContains('venue_closure', $codes);
        }

        $this->assertSame(0, Reservation::query()->count());
    }

    public function test_8b_table_maintenance_blocks_the_allocation(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);
        $this->maintenance($table);

        $this->assertAllocationConflict(
            ReservationAllocationGuard::REASON_MAINTENANCE_PERIOD,
            fn () => $this->lifecycle->create($this->actor, $this->payload($venue, $this->customer(), [$table->id]))
        );

        $this->assertSame(0, Reservation::query()->count());
    }

    public function test_9_an_active_dine_in_order_blocks_the_allocation(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);
        $this->activeDineIn($table);

        $this->assertAllocationConflict(
            ReservationAllocationGuard::REASON_DINE_IN_OCCUPANCY,
            fn () => $this->lifecycle->create($this->actor, $this->payload($venue, $this->customer(), [$table->id]))
        );
    }

    // ---------------------------------------------------- 3.2 confirmation

    public function test_10_13_14_confirmation_records_history_and_the_authenticated_actor(): void
    {
        $venue = $this->venue();
        $reservation = $this->book($venue, $this->table($venue));

        $confirmed = $this->lifecycle->confirm($this->actor, $reservation, 'Deposit-free booking agreed by phone.');

        $this->assertSame(Reservation::STATUS_CONFIRMED, $confirmed->status);

        $history = ReservationStatusHistory::query()
            ->where('reservation_id', $reservation->id)
            ->orderBy('id')
            ->get()
            ->last();

        $this->assertSame(Reservation::STATUS_REQUESTED, $history->previous_status);
        $this->assertSame(Reservation::STATUS_CONFIRMED, $history->new_status);
        $this->assertSame('confirmed', $history->metadata['action']);
        $this->assertSame($this->actor->id, (int) $history->changed_by);
        $this->assertSame('Deposit-free booking agreed by phone.', $history->reason);
        $this->assertNotNull($history->created_at);

        $audit = AdminAuditLog::query()->where('action', 'reservation.confirmed')->sole();
        $this->assertSame($this->actor->id, (int) $audit->user_id);
        $this->assertSame(Reservation::STATUS_REQUESTED, $audit->old_values['status']);
        $this->assertSame(Reservation::STATUS_CONFIRMED, $audit->new_values['status']);
    }

    public function test_11_a_terminal_reservation_cannot_be_confirmed(): void
    {
        $venue = $this->venue();
        $reservation = $this->book($venue, $this->table($venue));
        $this->lifecycle->cancel($this->actor, $reservation, 'Guest cancelled.');

        $this->expectException(InvalidReservationTransitionException::class);

        $this->lifecycle->confirm($this->actor, $reservation->fresh());
    }

    public function test_12_an_unpermitted_transition_is_rejected(): void
    {
        $venue = $this->venue();
        $reservation = $this->book($venue, $this->table($venue));

        // requested -> completed is not in the transition table.
        try {
            $this->lifecycle->complete($this->actor, $reservation);
            $this->fail('A requested reservation must not jump straight to completed.');
        } catch (InvalidReservationTransitionException $exception) {
            $this->assertSame('invalid_transition', 'invalid_transition');
            $this->assertSame(Reservation::STATUS_REQUESTED, $exception->fromStatus());
            $this->assertSame(Reservation::STATUS_COMPLETED, $exception->toStatus());
        }

        $this->assertSame(Reservation::STATUS_REQUESTED, $reservation->fresh()->status);
        $this->assertSame(1, ReservationStatusHistory::query()->where('reservation_id', $reservation->id)->count());
    }

    public function test_12b_a_request_can_be_taken_into_review_and_then_confirmed(): void
    {
        $venue = $this->venue();
        $reservation = $this->book($venue, $this->table($venue));

        $reviewed = $this->lifecycle->review($this->actor, $reservation, 'Checking the guest list.');
        $this->assertSame(Reservation::STATUS_UNDER_REVIEW, $reviewed->status);

        $confirmed = $this->lifecycle->confirm($this->actor, $reviewed);
        $this->assertSame(Reservation::STATUS_CONFIRMED, $confirmed->status);
    }

    // ---------------------------------------------------- 3.3 modification

    public function test_15_permitted_details_can_be_updated(): void
    {
        $venue = $this->venue();
        $reservation = $this->book($venue, $this->table($venue, 'T1', 6));

        $updated = $this->lifecycle->update($this->actor, $reservation, [
            'guest_count' => 5,
            'special_instructions' => 'Window seat if possible.',
            'internal_notes' => 'Regular guest.',
        ]);

        $this->assertSame(5, (int) $updated->guest_count);
        $this->assertSame('Window seat if possible.', $updated->special_instructions);
        $this->assertSame('Regular guest.', $updated->internal_notes);

        $history = ReservationStatusHistory::query()
            ->where('reservation_id', $reservation->id)
            ->orderBy('id')
            ->get()
            ->last();

        $this->assertSame('updated', $history->metadata['action']);
        $this->assertSame($this->actor->id, (int) $history->changed_by);
    }

    public function test_16_a_party_size_beyond_the_allocated_capacity_is_rejected(): void
    {
        $venue = $this->venue();
        $reservation = $this->book($venue, $this->table($venue, 'T1', 4));

        $this->assertValidationFails('guest_count', fn () => $this->lifecycle->update(
            $this->actor,
            $reservation,
            ['guest_count' => 9]
        ));

        $this->assertSame(4, (int) $reservation->fresh()->guest_count);
    }

    public function test_17_an_allocation_affecting_change_revalidates_capacity(): void
    {
        $venue = $this->venue();
        $first = $this->table($venue, 'T1', 4);
        $second = $this->table($venue, 'T2', 4);

        $reservation = $this->lifecycle->create(
            $this->actor,
            $this->payload($venue, $this->customer(), [$first->id, $second->id], ['guest_count' => 6])
        );

        // Two tables seat 8: raising the party to 8 is accepted...
        $updated = $this->lifecycle->update($this->actor, $reservation, ['guest_count' => 8]);
        $this->assertSame(8, (int) $updated->guest_count);

        // ...and 9 is refused by the same capacity rule.
        $this->assertValidationFails('guest_count', fn () => $this->lifecycle->update(
            $this->actor,
            $reservation->fresh(),
            ['guest_count' => 9]
        ));
    }

    public function test_18_a_terminal_reservation_cannot_be_modified_or_rescheduled(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);
        $reservation = $this->book($venue, $table);
        $this->lifecycle->cancel($this->actor, $reservation, 'Guest cancelled.');

        try {
            $this->lifecycle->update($this->actor, $reservation->fresh(), ['internal_notes' => 'late note']);
            $this->fail('A cancelled reservation must not be editable.');
        } catch (InvalidReservationTransitionException $exception) {
            $this->assertNull($exception->toStatus());
        }

        $this->expectException(InvalidReservationTransitionException::class);
        $this->lifecycle->reschedule($this->actor, $reservation->fresh(), ['start_time' => '20:00', 'end_time' => '22:00']);
    }

    // ---------------------------------------------------- 3.4 rescheduling

    public function test_19_24_a_reschedule_moves_the_allocation_and_preserves_history(): void
    {
        $venue = $this->venue();
        $original = $this->table($venue, 'T1', 4);
        $replacement = $this->table($venue, 'T2', 6);
        $reservation = $this->book($venue, $original);

        $moved = $this->lifecycle->reschedule($this->actor, $reservation, [
            'reservation_date' => '2026-12-26',
            'start_time' => '18:30',
            'end_time' => '20:30',
            'guest_count' => 6,
            'table_ids' => [$replacement->id],
            'reason' => 'Guest asked to move to Friday.',
        ]);

        $this->assertSame('2026-12-26', $moved->reservation_date->toDateString());
        $this->assertSame('18:30', substr((string) $moved->start_time, 0, 5));
        $this->assertSame('20:30', substr((string) $moved->end_time, 0, 5));
        $this->assertSame(6, (int) $moved->guest_count);

        $this->assertSame(1, $moved->allocations()->whereNull('released_at')->count());
        $this->assertSame(
            $replacement->id,
            (int) $moved->allocations()->whereNull('released_at')->sole()->restaurant_table_id
        );

        // The previous allocation is kept, released, never deleted.
        $this->assertSame(2, $moved->allocations()->count());
        $released = $moved->allocations()->whereNotNull('released_at')->sole();
        $this->assertSame($original->id, (int) $released->restaurant_table_id);

        // The creation row survives; the reschedule adds its own.
        $history = ReservationStatusHistory::query()
            ->where('reservation_id', $reservation->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $history);
        $this->assertSame('created', $history[0]->metadata['action']);
        $this->assertSame('rescheduled', $history[1]->metadata['action']);
        $this->assertSame('2026-12-26', $history[1]->metadata['changes']['reservation_date']);
        $this->assertSame($this->actor->id, (int) $history[1]->changed_by);

        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'reservation.rescheduled']);
    }

    public function test_20_a_reschedule_outside_operating_hours_is_refused(): void
    {
        $venue = $this->venue();
        $reservation = $this->book($venue, $this->table($venue));

        try {
            $this->lifecycle->reschedule($this->actor, $reservation, ['start_time' => '23:00', 'end_time' => '23:30']);
            $this->fail('A period outside operating hours must be refused.');
        } catch (ReservationPeriodUnavailableException $exception) {
            $codes = array_column($exception->blockers(), 'code');
            $this->assertContains('outside_operating_hours', $codes);
        }
    }

    public function test_21_a_reschedule_into_table_maintenance_is_refused(): void
    {
        $venue = $this->venue();
        $original = $this->table($venue, 'T1', 4);
        $blocked = $this->table($venue, 'T2', 4);
        $reservation = $this->book($venue, $original);
        $this->maintenance($blocked);

        $this->assertAllocationConflict(
            ReservationAllocationGuard::REASON_MAINTENANCE_PERIOD,
            fn () => $this->lifecycle->reschedule($this->actor, $reservation, ['table_ids' => [$blocked->id]])
        );
    }

    public function test_22_a_reschedule_into_active_dine_in_occupancy_is_refused(): void
    {
        $venue = $this->venue();
        $original = $this->table($venue, 'T1', 4);
        $occupied = $this->table($venue, 'T2', 4);
        $reservation = $this->book($venue, $original);
        $this->activeDineIn($occupied);

        $this->assertAllocationConflict(
            ReservationAllocationGuard::REASON_DINE_IN_OCCUPANCY,
            fn () => $this->lifecycle->reschedule($this->actor, $reservation, ['table_ids' => [$occupied->id]])
        );
    }

    public function test_23_a_refused_reschedule_leaves_the_existing_allocation_intact(): void
    {
        $venue = $this->venue();
        $original = $this->table($venue, 'T1', 4);
        $blocked = $this->table($venue, 'T2', 4);
        $reservation = $this->book($venue, $original);
        $this->maintenance($blocked);

        try {
            // Same date, earlier period, replacement table in maintenance.
            $this->lifecycle->reschedule($this->actor, $reservation, [
                'start_time' => '17:00',
                'end_time' => '19:00',
                'table_ids' => [$blocked->id],
            ]);
            $this->fail('The reschedule should have been refused.');
        } catch (TableAllocationConflictException $exception) {
            $this->assertSame(ReservationAllocationGuard::REASON_MAINTENANCE_PERIOD, $exception->reasonCode());
        }

        $unchanged = $reservation->fresh();
        $this->assertSame(self::DATE, $unchanged->reservation_date->toDateString());
        $this->assertSame('19:00', substr((string) $unchanged->start_time, 0, 5));
        $this->assertSame(1, $unchanged->allocations()->count());
        $this->assertNull($unchanged->allocations()->sole()->released_at);
        $this->assertSame(1, ReservationStatusHistory::query()->where('reservation_id', $reservation->id)->count());
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'reservation.rescheduled']);
    }

    // -------------------------------------- 3.5 cancellation / 3.6 terminal

    public function test_26_28_a_cancellation_records_the_reason_and_releases_the_allocation(): void
    {
        $venue = $this->venue();
        $reservation = $this->book($venue, $this->table($venue));

        $cancelled = $this->lifecycle->cancel($this->actor, $reservation, 'Guest no longer travelling.');

        $this->assertSame(Reservation::STATUS_CANCELLED, $cancelled->status);
        $this->assertNotNull($cancelled->allocations()->sole()->released_at);

        $history = ReservationStatusHistory::query()
            ->where('reservation_id', $reservation->id)
            ->orderBy('id')
            ->get()
            ->last();

        $this->assertSame('cancelled', $history->metadata['action']);
        $this->assertSame('Guest no longer travelling.', $history->reason);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'reservation.cancelled']);

        // History is never deleted.
        $this->assertSame(2, ReservationStatusHistory::query()->where('reservation_id', $reservation->id)->count());
    }

    public function test_27_29_a_repeated_cancellation_is_refused_without_creating_inconsistency(): void
    {
        $venue = $this->venue();
        $reservation = $this->book($venue, $this->table($venue));

        $cancelled = $this->lifecycle->cancel($this->actor, $reservation, 'First cancellation.');
        $releasedAt = $cancelled->allocations()->sole()->released_at;

        try {
            $this->lifecycle->cancel($this->actor, $cancelled->fresh(), 'Second cancellation.');
            $this->fail('A second cancellation must be refused.');
        } catch (InvalidReservationTransitionException $exception) {
            $this->assertSame(Reservation::STATUS_CANCELLED, $exception->fromStatus());
        }

        $this->assertSame(Reservation::STATUS_CANCELLED, $reservation->fresh()->status);
        $this->assertSame(
            $releasedAt->toDateTimeString(),
            $reservation->allocations()->sole()->released_at->toDateTimeString()
        );
        $this->assertSame(2, ReservationStatusHistory::query()->where('reservation_id', $reservation->id)->count());
    }

    public function test_30_31_completion_and_no_show_are_terminal_and_release_the_allocation(): void
    {
        $venue = $this->venue();

        $completed = $this->lifecycle->confirm($this->actor, $this->book($venue, $this->table($venue, 'T1')));
        $completed = $this->lifecycle->complete($this->actor, $completed, 'Guests dined.');

        $this->assertSame(Reservation::STATUS_COMPLETED, $completed->status);
        $this->assertNotNull($completed->allocations()->sole()->released_at);

        $noShow = $this->lifecycle->confirm($this->actor, $this->book($venue, $this->table($venue, 'T2')));
        $noShow = $this->lifecycle->markNoShow($this->actor, $noShow, 'Did not arrive.');

        $this->assertSame(Reservation::STATUS_NO_SHOW, $noShow->status);
        $this->assertNotNull($noShow->allocations()->sole()->released_at);

        // A terminal reservation cannot move again.
        $this->expectException(InvalidReservationTransitionException::class);
        $this->lifecycle->complete($this->actor, $noShow->fresh());
    }

    public function test_31b_releasing_on_cancellation_frees_the_table_for_another_booking(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        $first = $this->book($venue, $table);
        $this->lifecycle->cancel($this->actor, $first, 'Freed the table.');

        $second = $this->book($venue, $table, $this->customer('0209000123'));

        $this->assertSame(1, $second->allocations()->whereNull('released_at')->count());
    }

    // ------------------------------------------------ transaction integrity

    public function test_37_a_failed_allocation_rolls_back_every_change(): void
    {
        $venue = $this->venue();
        $free = $this->table($venue, 'T1', 4);
        $blocked = $this->table($venue, 'T2', 4);
        $this->maintenance($blocked);

        try {
            $this->lifecycle->create(
                $this->actor,
                $this->payload($venue, $this->customer(), [$free->id, $blocked->id], ['guest_count' => 8])
            );
            $this->fail('The second table is in maintenance and must abort the booking.');
        } catch (TableAllocationConflictException $exception) {
            $this->assertSame(ReservationAllocationGuard::REASON_MAINTENANCE_PERIOD, $exception->reasonCode());
        }

        $this->assertSame(0, Reservation::query()->count());
        $this->assertSame(0, ReservationTableAllocation::query()->count());
        $this->assertSame(0, ReservationStatusHistory::query()->count());
        $this->assertSame(0, AdminAuditLog::query()->where('action', 'reservation.created')->count());
    }

    public function test_38_a_failed_reschedule_rolls_back_every_change(): void
    {
        $venue = $this->venue();
        $original = $this->table($venue, 'T1', 4);
        $blocked = $this->table($venue, 'T2', 4);
        $reservation = $this->book($venue, $original);
        $this->maintenance($blocked);

        try {
            $this->lifecycle->reschedule($this->actor, $reservation, [
                'start_time' => '17:00',
                'end_time' => '19:00',
                'table_ids' => [$blocked->id],
            ]);
            $this->fail('The replacement table is in maintenance and must abort the reschedule.');
        } catch (TableAllocationConflictException) {
            // expected
        }

        $unchanged = $reservation->fresh();
        $this->assertSame(self::DATE, $unchanged->reservation_date->toDateString());
        $this->assertSame('19:00', substr((string) $unchanged->start_time, 0, 5));
        $this->assertSame(1, $unchanged->allocations()->count());
        $this->assertSame($original->id, (int) $unchanged->allocations()->sole()->restaurant_table_id);
        $this->assertNull($unchanged->allocations()->sole()->released_at);
    }

    public function test_39_the_allocation_guard_is_invoked_by_the_real_write_paths(): void
    {
        $recording = new RecordingReservationAllocationGuard();
        $this->app->instance(ReservationAllocationGuard::class, $recording);

        $lifecycle = $this->app->make(ReservationLifecycleService::class);

        $venue = $this->venue();
        $original = $this->table($venue, 'T1', 4);
        $replacement = $this->table($venue, 'T2', 4);

        $reservation = $lifecycle->create(
            $this->actor,
            $this->payload($venue, $this->customer(), [$original->id])
        );

        $this->assertSame(
            [['table_id' => $original->id, 'ignored' => $reservation->id]],
            $recording->calls,
            'Creation must run the guard for the selected table.'
        );

        $recording->calls = [];
        $lifecycle->confirm($this->actor, $reservation);
        $this->assertSame(
            [['table_id' => $original->id, 'ignored' => $reservation->id]],
            $recording->calls,
            'Confirmation must re-prove the held allocation through the guard.'
        );

        $recording->calls = [];
        $lifecycle->reschedule($this->actor, $reservation->fresh(), ['table_ids' => [$replacement->id]]);
        $this->assertSame(
            [['table_id' => $replacement->id, 'ignored' => $reservation->id]],
            $recording->calls,
            'Rescheduling must prove the replacement through the guard.'
        );
    }
}
