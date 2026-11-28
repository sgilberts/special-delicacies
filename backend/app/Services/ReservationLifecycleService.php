<?php

namespace App\Services;

use App\Exceptions\InvalidReservationTransitionException;
use App\Exceptions\ReservationPeriodUnavailableException;
use App\Models\Customer;
use App\Models\Reservation;
use App\Models\ReservationStatusHistory;
use App\Models\ReservationTableAllocation;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Models\Venue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stage 5.4 — the single write path for the reservation lifecycle.
 *
 * Every status change, allocation write and allocation release goes through
 * this service. It is the only caller of ReservationAllocationGuard, so the
 * Stage 5.3 guard is part of the real booking flow rather than a test-only
 * helper.
 *
 * Transaction boundaries:
 *  - creation:      one transaction holding the guard locks and the insert;
 *  - confirmation:  one transaction that re-runs the guard for the held
 *                   allocation before the status changes;
 *  - reschedule:    one transaction that proves the replacement period, then
 *                   releases the old allocation, writes the new one and the
 *                   header together;
 *  - cancellation / completion / no-show: one transaction that changes the
 *                   status, releases allocations and writes history + audit.
 *
 * Availability is advisory and runs before the transaction. The guard is the
 * authority and runs inside it, so two staff members booking the same table
 * cannot both succeed.
 */
class ReservationLifecycleService
{
    public const ACTION_CREATED = 'created';
    public const ACTION_REVIEWED = 'reviewed';
    public const ACTION_CONFIRMED = 'confirmed';
    public const ACTION_UPDATED = 'updated';
    public const ACTION_RESCHEDULED = 'rescheduled';
    public const ACTION_CANCELLED = 'cancelled';
    public const ACTION_COMPLETED = 'completed';
    public const ACTION_NO_SHOW = 'no_show';

    /** Fields a modification may change without touching the allocation. */
    private const EDITABLE_FIELDS = [
        'customer_id',
        'organisation_id',
        'guest_count',
        'special_instructions',
        'internal_notes',
    ];

    public function __construct(
        protected ReservationAvailabilityService $availability,
        protected ReservationAllocationGuard $guard,
        protected AuditService $audit
    ) {}

    /**
     * Create a reservation for an existing customer and hold its tables.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): Reservation
    {
        $customer = Customer::query()->find((int) $data['customer_id']);

        if (! $customer || $customer->isArchived()) {
            throw ValidationException::withMessages([
                'customer_id' => 'Choose an active customer for this reservation.',
            ]);
        }

        $venue = $this->venueOrFail((int) $data['venue_id']);

        $period = $this->period(
            (string) $data['reservation_date'],
            (string) $data['start_time'],
            (string) $data['end_time']
        );

        $guestCount = (int) $data['guest_count'];
        $tables = $this->selectTables($venue, (array) $data['table_ids'], $guestCount);

        $this->assertPeriodAvailable($venue, $period, $guestCount);

        return DB::transaction(function () use ($actor, $data, $venue, $period, $guestCount, $tables): Reservation {
            $reservation = Reservation::create([
                'reference' => $this->reference(),
                'customer_id' => (int) $data['customer_id'],
                'organisation_id' => $data['organisation_id'] ?? null,
                'venue_id' => $venue->id,
                'category' => $this->categoryFor($tables),
                'reservation_date' => $period['date'],
                'start_time' => $period['start_time'],
                'end_time' => $period['end_time'],
                'guest_count' => $guestCount,
                'requested_table_count' => count($tables),
                'status' => Reservation::STATUS_REQUESTED,
                'special_instructions' => $data['special_instructions'] ?? null,
                'internal_notes' => $data['internal_notes'] ?? null,
                'created_by' => $actor->id,
            ]);

            $this->allocate($reservation, $tables, $period);

            $this->record(
                $reservation,
                null,
                Reservation::STATUS_REQUESTED,
                $actor,
                self::ACTION_CREATED,
                null,
                [],
                [
                    'status' => Reservation::STATUS_REQUESTED,
                    'venue_id' => $venue->id,
                    'reservation_date' => $period['date'],
                    'start_time' => $period['start_time'],
                    'end_time' => $period['end_time'],
                    'guest_count' => $guestCount,
                    'tables' => array_map(fn (RestaurantTable $table): string => (string) $table->table_number, $tables),
                ]
            );

            return $reservation;
        });
    }

    /**
     * Take a request into review.
     */
    public function review(User $actor, Reservation $reservation, ?string $reason = null): Reservation
    {
        return $this->transition($actor, $reservation, Reservation::STATUS_UNDER_REVIEW, self::ACTION_REVIEWED, $reason);
    }

    /**
     * Confirm a reservation, re-proving the allocation it already holds.
     */
    public function confirm(User $actor, Reservation $reservation, ?string $reason = null): Reservation
    {
        return $this->transition(
            $actor,
            $reservation,
            Reservation::STATUS_CONFIRMED,
            self::ACTION_CONFIRMED,
            $reason,
            fn (Reservation $locked) => $this->assertHeldAllocationsStillSafe($locked)
        );
    }

    /**
     * Modify the details that do not move the reservation's period or tables.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, Reservation $reservation, array $data): Reservation
    {
        $this->assertEditable($reservation);

        $changes = [];

        foreach (self::EDITABLE_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = $data[$field];
            }
        }

        if ($changes === []) {
            return $reservation;
        }

        if (array_key_exists('guest_count', $changes)) {
            $this->assertCapacityHolds($reservation, (int) $changes['guest_count']);
        }

        return DB::transaction(function () use ($actor, $reservation, $changes, $data): Reservation {
            $locked = Reservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();
            $this->assertEditable($locked);

            $old = array_intersect_key($locked->getAttributes(), $changes);

            $locked->update($changes);

            // The status did not move, but the change is still part of the
            // reservation's trail: same-status row plus a full audit entry.
            $this->record(
                $locked,
                $locked->status,
                $locked->status,
                $actor,
                self::ACTION_UPDATED,
                $data['reason'] ?? null,
                $old,
                $changes
            );

            return $locked;
        });
    }

    /**
     * Reschedule a reservation onto a new period, venue or set of tables.
     *
     * The replacement is proved before the previous allocation is released, and
     * the whole move is one transaction, so a refused reschedule leaves the
     * original allocation exactly as it was.
     *
     * @param  array<string, mixed>  $data
     */
    public function reschedule(User $actor, Reservation $reservation, array $data): Reservation
    {
        $this->assertEditable($reservation);

        $venue = array_key_exists('venue_id', $data) && $data['venue_id'] !== null
            ? $this->venueOrFail((int) $data['venue_id'])
            : $reservation->venue;

        if (! $venue) {
            throw ValidationException::withMessages([
                'venue_id' => 'This reservation has no venue to reschedule into.',
            ]);
        }

        $period = $this->period(
            (string) ($data['reservation_date'] ?? $reservation->reservation_date?->toDateString()),
            (string) ($data['start_time'] ?? $this->timeString($reservation->start_time)),
            (string) ($data['end_time'] ?? $this->timeString($reservation->end_time))
        );

        $guestCount = (int) ($data['guest_count'] ?? $reservation->guest_count);

        $tableIds = $data['table_ids'] ?? $this->heldTableIds($reservation);

        $tables = $this->selectTables($venue, (array) $tableIds, $guestCount);

        $this->assertPeriodAvailable($venue, $period, $guestCount, $reservation->getKey());

        return DB::transaction(function () use ($actor, $reservation, $data, $venue, $period, $guestCount, $tables): Reservation {
            $locked = Reservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();
            $this->assertEditable($locked);

            $previous = [
                'venue_id' => $locked->venue_id,
                'reservation_date' => $locked->reservation_date?->toDateString(),
                'start_time' => $this->timeString($locked->start_time),
                'end_time' => $this->timeString($locked->end_time),
                'guest_count' => (int) $locked->guest_count,
                'tables' => $this->heldTableIds($locked),
            ];

            // 1. Prove the replacement while the current allocation still holds
            //    the table. A conflict here aborts before anything is released.
            foreach ($tables as $table) {
                $this->guard->assertTableAvailableInTransaction(
                    $table->id,
                    $period['starts_at'],
                    $period['ends_at'],
                    $locked->getKey()
                );
            }

            // 2. Only now release what the reservation held.
            $this->releaseAllocations($locked);

            // 3. Write the replacement allocation and header atomically.
            $locked->update([
                'venue_id' => $venue->id,
                'category' => $this->categoryFor($tables),
                'reservation_date' => $period['date'],
                'start_time' => $period['start_time'],
                'end_time' => $period['end_time'],
                'guest_count' => $guestCount,
                'requested_table_count' => count($tables),
            ]);

            $this->writeAllocations($locked, $tables, $period);

            $this->record(
                $locked,
                $locked->status,
                $locked->status,
                $actor,
                self::ACTION_RESCHEDULED,
                $data['reason'] ?? null,
                $previous,
                [
                    'venue_id' => $venue->id,
                    'reservation_date' => $period['date'],
                    'start_time' => $period['start_time'],
                    'end_time' => $period['end_time'],
                    'guest_count' => $guestCount,
                    'tables' => array_map(fn (RestaurantTable $table): string => (string) $table->table_number, $tables),
                ]
            );

            return $locked;
        });
    }

    public function cancel(User $actor, Reservation $reservation, ?string $reason = null): Reservation
    {
        return $this->transition($actor, $reservation, Reservation::STATUS_CANCELLED, self::ACTION_CANCELLED, $reason);
    }

    public function complete(User $actor, Reservation $reservation, ?string $reason = null): Reservation
    {
        return $this->transition($actor, $reservation, Reservation::STATUS_COMPLETED, self::ACTION_COMPLETED, $reason);
    }

    public function markNoShow(User $actor, Reservation $reservation, ?string $reason = null): Reservation
    {
        return $this->transition($actor, $reservation, Reservation::STATUS_NO_SHOW, self::ACTION_NO_SHOW, $reason);
    }

    /**
     * Run one permitted transition, its side effects, history and audit inside
     * a single transaction.
     */
    private function transition(
        User $actor,
        Reservation $reservation,
        string $toStatus,
        string $action,
        ?string $reason = null,
        ?callable $before = null
    ): Reservation {
        $this->assertTransitionAllowed($reservation, $toStatus);

        return DB::transaction(function () use ($actor, $reservation, $toStatus, $action, $reason, $before): Reservation {
            $locked = Reservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();

            // Re-checked under the row lock: a competing request may have moved
            // the reservation to a terminal status while this one waited.
            $this->assertTransitionAllowed($locked, $toStatus);

            if ($before !== null) {
                $before($locked);
            }

            $previous = $locked->status;

            $locked->update(['status' => $toStatus]);

            if (in_array($toStatus, Reservation::TERMINAL_STATUSES, true)) {
                $this->releaseAllocations($locked);
            }

            $this->record(
                $locked,
                $previous,
                $toStatus,
                $actor,
                $action,
                $reason,
                ['status' => $previous],
                ['status' => $toStatus]
            );

            return $locked;
        });
    }

    private function assertTransitionAllowed(Reservation $reservation, string $toStatus): void
    {
        if ($reservation->isTerminal() || ! $reservation->canTransitionTo($toStatus)) {
            throw new InvalidReservationTransitionException(
                $reservation->status,
                $toStatus,
                "A {$reservation->status} reservation cannot be changed to {$toStatus}."
            );
        }
    }

    private function assertEditable(Reservation $reservation): void
    {
        if ($reservation->isTerminal()) {
            throw new InvalidReservationTransitionException(
                $reservation->status,
                null,
                "A {$reservation->status} reservation cannot be modified."
            );
        }
    }

    /**
     * Confirmation keeps the allocation the reservation already holds, so the
     * guard is re-run for each of them under lock: a table since put into
     * maintenance, taken out of service or occupied by a live dine-in order
     * refuses confirmation instead of double-booking.
     */
    private function assertHeldAllocationsStillSafe(Reservation $reservation): void
    {
        $allocations = $reservation->allocations()
            ->whereNull('released_at')
            ->orderBy('restaurant_table_id')
            ->get();

        if ($allocations->isEmpty()) {
            throw ValidationException::withMessages([
                'tables' => 'This reservation holds no table allocation and cannot be confirmed.',
            ]);
        }

        foreach ($allocations as $allocation) {
            $this->guard->assertTableAvailableInTransaction(
                $allocation->restaurant_table_id,
                $allocation->occupancy_start,
                $allocation->occupancy_end,
                $reservation->getKey()
            );
        }
    }

    /**
     * Run the guard for every table, then write the allocations.
     *
     * Tables are locked in ascending id order so two concurrent bookings take
     * the row locks in the same order and cannot deadlock each other.
     *
     * @param  list<RestaurantTable>  $tables
     * @param  array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}  $period
     */
    private function allocate(Reservation $reservation, array $tables, array $period): void
    {
        foreach ($tables as $table) {
            $this->guard->assertTableAvailableInTransaction(
                $table->id,
                $period['starts_at'],
                $period['ends_at'],
                $reservation->getKey()
            );
        }

        $this->writeAllocations($reservation, $tables, $period);
    }

    /**
     * @param  list<RestaurantTable>  $tables
     * @param  array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}  $period
     */
    private function writeAllocations(Reservation $reservation, array $tables, array $period): void
    {
        foreach ($tables as $table) {
            ReservationTableAllocation::create([
                'reservation_id' => $reservation->id,
                'restaurant_table_id' => $table->id,
                'occupancy_start' => $period['starts_at']->format('Y-m-d H:i:s'),
                'occupancy_end' => $period['ends_at']->format('Y-m-d H:i:s'),
            ]);
        }
    }

    private function releaseAllocations(Reservation $reservation): void
    {
        $reservation->allocations()->whereNull('released_at')->update(['released_at' => now()]);
    }

    /**
     * Write the reservation's own transition trail and the audit entry.
     *
     * Both happen inside the caller's transaction, so an audit failure rolls
     * the reservation and its allocation back instead of leaving them
     * unrecorded.
     *
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     */
    private function record(
        Reservation $reservation,
        ?string $previousStatus,
        string $newStatus,
        User $actor,
        string $action,
        ?string $reason,
        array $oldValues = [],
        array $newValues = []
    ): void {
        ReservationStatusHistory::create([
            'reservation_id' => $reservation->id,
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'changed_by' => $actor->id,
            'reason' => $reason,
            'metadata' => ['action' => $action] + ($newValues === [] ? [] : ['changes' => $newValues]),
        ]);

        $this->audit->log(
            $actor,
            'reservation.'.$action,
            $this->describe($action, $reservation),
            $reservation,
            $oldValues === [] ? null : $oldValues,
            $newValues === [] ? null : $newValues
        );
    }

    private function describe(string $action, Reservation $reservation): string
    {
        return match ($action) {
            self::ACTION_CREATED => "Created reservation {$reservation->reference}.",
            self::ACTION_REVIEWED => "Moved reservation {$reservation->reference} into review.",
            self::ACTION_CONFIRMED => "Confirmed reservation {$reservation->reference}.",
            self::ACTION_UPDATED => "Updated reservation {$reservation->reference}.",
            self::ACTION_RESCHEDULED => "Rescheduled reservation {$reservation->reference}.",
            self::ACTION_CANCELLED => "Cancelled reservation {$reservation->reference}.",
            self::ACTION_COMPLETED => "Completed reservation {$reservation->reference}.",
            self::ACTION_NO_SHOW => "Marked reservation {$reservation->reference} as a no-show.",
            default => "Changed reservation {$reservation->reference}.",
        };
    }

    /**
     * @return array{date: string, start_time: string, end_time: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable}
     */
    private function period(string $date, string $startTime, string $endTime): array
    {
        $timezone = (string) config('app.timezone', 'Africa/Accra');

        $startsAt = CarbonImmutable::createFromFormat('Y-m-d H:i', trim($date.' '.$startTime), $timezone);
        $endsAt = CarbonImmutable::createFromFormat('Y-m-d H:i', trim($date.' '.$endTime), $timezone);

        if (! $startsAt || ! $endsAt || $endsAt <= $startsAt) {
            throw ValidationException::withMessages([
                'end_time' => 'The end time must be after the start time.',
            ]);
        }

        return [
            'date' => $startsAt->toDateString(),
            'start_time' => $startsAt->format('H:i'),
            'end_time' => $endsAt->format('H:i'),
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ];
    }

    /**
     * @param  array<int, int|string>  $tableIds
     * @return list<RestaurantTable>
     */
    private function selectTables(Venue $venue, array $tableIds, int $guestCount): array
    {
        $ids = array_values(array_unique(array_map('intval', $tableIds)));

        if ($ids === []) {
            throw ValidationException::withMessages([
                'table_ids' => 'Choose at least one table for this reservation.',
            ]);
        }

        $tables = RestaurantTable::query()->whereIn('id', $ids)->get()->keyBy('id');
        $problems = [];

        foreach ($ids as $id) {
            $table = $tables->get($id);

            if (! $table) {
                $problems[] = "Table {$id} does not exist.";
                continue;
            }

            if ((int) $table->venue_id !== (int) $venue->id) {
                $problems[] = "Table {$table->table_number} belongs to another venue.";
            }

            if (! $table->is_active) {
                $problems[] = "Table {$table->table_number} is not active for service.";
            }

            if (! $table->reservation_eligible) {
                $problems[] = "Table {$table->table_number} is not offered to reservations.";
            }

            if ($table->operational_status !== RestaurantTable::OPERATIONAL_AVAILABLE) {
                $problems[] = "Table {$table->table_number} is not available for service.";
            }
        }

        if ($problems !== []) {
            throw ValidationException::withMessages(['table_ids' => $problems]);
        }

        // Capacity is consumed by the tables actually allocated: one table must
        // seat the whole party, several tables together must.
        $capacity = (int) $tables->sum('capacity');

        if ($capacity < $guestCount) {
            throw ValidationException::withMessages([
                'guest_count' => "The selected tables seat {$capacity} guests; the party has {$guestCount}.",
            ]);
        }

        return array_values($tables->sortBy('id')->all());
    }

    private function assertCapacityHolds(Reservation $reservation, int $guestCount): void
    {
        $capacity = (int) $reservation->allocations()
            ->whereNull('released_at')
            ->with('table')
            ->get()
            ->sum(fn (ReservationTableAllocation $allocation): int => (int) ($allocation->table->capacity ?? 0));

        if ($capacity < $guestCount) {
            throw ValidationException::withMessages([
                'guest_count' => "The allocated tables seat {$capacity} guests; the party has {$guestCount}.",
            ]);
        }
    }

    /**
     * Ask the Stage 5.3 engine whether the venue can serve the period. Table
     * level verdicts are advisory here; the guard decides them under lock.
     *
     * @param  array{starts_at: CarbonImmutable, ends_at: CarbonImmutable}  $period
     */
    private function assertPeriodAvailable(Venue $venue, array $period, int $guestCount, ?int $ignoreReservationId = null): void
    {
        $result = $this->availability->check(
            $venue,
            $period['starts_at'],
            $period['ends_at'],
            $guestCount,
            $ignoreReservationId
        );

        if ($result['blockers'] !== []) {
            throw new ReservationPeriodUnavailableException(
                $result['blockers'],
                'This venue cannot take a reservation for the requested period.'
            );
        }
    }

    /**
     * @param  list<RestaurantTable>  $tables
     */
    private function categoryFor(array $tables): string
    {
        return count($tables) > 1
            ? Reservation::CATEGORY_MULTIPLE_TABLES
            : Reservation::CATEGORY_SINGLE_TABLE;
    }

    /**
     * @return list<int>
     */
    private function heldTableIds(Reservation $reservation): array
    {
        return $reservation->allocations()
            ->whereNull('released_at')
            ->orderBy('restaurant_table_id')
            ->pluck('restaurant_table_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    private function venueOrFail(int $venueId): Venue
    {
        $venue = Venue::query()->find($venueId);

        if (! $venue) {
            throw ValidationException::withMessages([
                'venue_id' => 'The selected venue does not exist.',
            ]);
        }

        return $venue;
    }

    private function reference(): string
    {
        do {
            $reference = 'RES-'.now()->format('Ymd').'-'.strtoupper(bin2hex(random_bytes(3)));
        } while (Reservation::query()->where('reference', $reference)->exists());

        return $reference;
    }

    private function timeString(?string $time): string
    {
        return $time === null ? '' : substr($time, 0, 5);
    }
}
