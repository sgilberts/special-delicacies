<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Reservation;
use App\Models\ReservationTableAllocation;
use App\Models\RestaurantTable;
use App\Models\TableUnavailabilityPeriod;
use App\Models\Venue;
use App\Models\VenueClosure;
use App\Models\VenueSpecialHour;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * Stage 5.3 — the single source of truth for reservation availability.
 *
 * Callers (controllers now, the Stage 5.4 lifecycle later) pass a venue and an
 * explicit [start, end) period and receive a structured verdict. No durations,
 * buffers, turnarounds or table-combination rules are invented here: the
 * requested period is evaluated exactly as supplied.
 *
 * All intervals use half-open semantics — a period ending at 14:00 does not
 * conflict with one starting at 14:00.
 */
class ReservationAvailabilityService
{
    public const REASON_VENUE_NOT_OPERATIONAL = 'venue_not_operational';
    public const REASON_RESERVATIONS_DISABLED = 'reservations_disabled';
    public const REASON_VENUE_CLOSURE = 'venue_closure';
    public const REASON_VENUE_MAINTENANCE = 'venue_maintenance';
    public const REASON_VENUE_CLOSED = 'venue_closed';
    public const REASON_SPECIAL_HOURS_CLOSED = 'special_hours_closed';
    public const REASON_OPERATING_HOURS_NOT_CONFIGURED = 'operating_hours_not_configured';
    public const REASON_OUTSIDE_OPERATING_HOURS = 'outside_operating_hours';
    public const REASON_BEFORE_OPENING = 'before_opening';
    public const REASON_CROSSES_CLOSING_TIME = 'crosses_closing_time';
    public const REASON_INVALID_PERIOD = 'invalid_period';

    public const REASON_TABLE_INACTIVE = 'table_inactive';
    public const REASON_NOT_RESERVATION_ELIGIBLE = 'not_reservation_eligible';
    public const REASON_TABLE_OPERATIONAL_STATUS = 'table_operational_status';
    public const REASON_INSUFFICIENT_CAPACITY = 'insufficient_capacity';
    public const REASON_MAINTENANCE_PERIOD = 'maintenance_period';
    public const REASON_RESERVATION_CONFLICT = 'reservation_conflict';
    public const REASON_DINE_IN_OCCUPANCY = 'dine_in_occupancy';

    /**
     * Evaluate availability for one venue and one requested period.
     *
     * `$ignoreReservationId` (Stage 5.4) excludes one reservation's own live
     * allocations from the overlap check, so a reschedule can evaluate the
     * period it is moving to before releasing what it already holds.
     *
     * @return array{
     *     available: bool,
     *     venue: array{id: int, name: string, code: string},
     *     period: array{date: string, start_time: string, end_time: string, starts_at: string, ends_at: string, timezone: string},
     *     party_size: int,
     *     blockers: list<array{code: string, message: string}>,
     *     eligible_tables: list<array<string, mixed>>,
     *     unavailable_tables: list<array<string, mixed>>,
     *     counts: array{eligible: int, unavailable: int, total: int}
     * }
     */
    public function check(
        Venue $venue,
        DateTimeInterface $start,
        DateTimeInterface $end,
        int $partySize,
        ?int $ignoreReservationId = null
    ): array {
        $timezone = (string) config('app.timezone', 'Africa/Accra');
        $startsAt = CarbonImmutable::instance($start)->setTimezone($timezone);
        $endsAt = CarbonImmutable::instance($end)->setTimezone($timezone);

        $venue->loadMissing(['operatingHours', 'specialHours', 'closures']);

        $tables = RestaurantTable::query()
            ->where('venue_id', $venue->id)
            ->orderBy('table_number')
            ->get();

        $blockers = $this->venueBlockers($venue, $startsAt, $endsAt);

        $result = [
            'available' => false,
            'venue' => [
                'id' => $venue->id,
                'name' => $venue->name,
                'code' => $venue->code,
            ],
            'period' => [
                'date' => $startsAt->toDateString(),
                'start_time' => $startsAt->format('H:i'),
                'end_time' => $endsAt->format('H:i'),
                'starts_at' => $startsAt->toIso8601String(),
                'ends_at' => $endsAt->toIso8601String(),
                'timezone' => $timezone,
            ],
            'party_size' => $partySize,
            'blockers' => $blockers,
            'eligible_tables' => [],
            'unavailable_tables' => [],
            'counts' => [
                'eligible' => 0,
                'unavailable' => 0,
                'total' => $tables->count(),
            ],
        ];

        // A venue-level restriction makes every table unavailable; per-table
        // reasons would only repeat the same blocker.
        if ($blockers !== []) {
            return $result;
        }

        $tableIds = $tables->pluck('id')->all();

        // Three bulk reads keep the evaluation free of per-table queries.
        $maintenance = TableUnavailabilityPeriod::query()
            ->whereIn('restaurant_table_id', $tableIds)
            ->where('starts_at', '<', $endsAt)
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $startsAt))
            ->get(['id', 'restaurant_table_id', 'starts_at', 'ends_at'])
            ->groupBy('restaurant_table_id');

        // Stage 5.4: a reservation being rescheduled must not conflict with the
        // allocation it is about to replace. Every other reservation still does.
        $reservationConflicts = ReservationTableAllocation::query()
            ->whereIn('restaurant_table_id', $tableIds)
            ->whereNull('released_at')
            ->when($ignoreReservationId !== null, fn ($query) => $query->where('reservation_id', '!=', $ignoreReservationId))
            ->where('occupancy_start', '<', $endsAt)
            ->where('occupancy_end', '>', $startsAt)
            ->whereHas('reservation', fn ($query) => $query->whereIn('status', Reservation::OCCUPYING_STATUSES))
            ->get(['id', 'restaurant_table_id', 'occupancy_start', 'occupancy_end'])
            ->groupBy('restaurant_table_id');

        $dineInOrders = Order::query()
            ->whereIn('restaurant_table_id', $tableIds)
            ->where('order_type', Order::TYPE_DINE_IN)
            ->whereIn('status', Order::ACTIVE_STATUSES)
            ->get(['id', 'restaurant_table_id', 'created_at'])
            ->groupBy('restaurant_table_id');

        $eligible = [];
        $unavailable = [];

        foreach ($tables as $table) {
            $reasons = [];

            if (! $table->is_active) {
                $reasons[] = $this->reason(self::REASON_TABLE_INACTIVE, 'Table is not active for service.');
            }

            if (! $table->reservation_eligible) {
                $reasons[] = $this->reason(self::REASON_NOT_RESERVATION_ELIGIBLE, 'Table is not offered to reservations.');
            }

            if ($table->operational_status !== RestaurantTable::OPERATIONAL_AVAILABLE) {
                $reasons[] = $this->reason(
                    self::REASON_TABLE_OPERATIONAL_STATUS,
                    'Table is marked '.str_replace('_', ' ', (string) $table->operational_status).'.'
                );
            }

            if ($table->capacity < $partySize) {
                $reasons[] = $this->reason(
                    self::REASON_INSUFFICIENT_CAPACITY,
                    "Table seats {$table->capacity} guests; the party has {$partySize}."
                );
            }

            if ($maintenance->has($table->id)) {
                $reasons[] = $this->reason(self::REASON_MAINTENANCE_PERIOD, 'Table has maintenance scheduled in this period.');
            }

            if ($reservationConflicts->has($table->id)) {
                $reasons[] = $this->reason(self::REASON_RESERVATION_CONFLICT, 'Table is already allocated to an overlapping reservation.');
            }

            if ($this->isOccupiedByActiveDineInOrder($dineInOrders->get($table->id), $startsAt, $timezone)) {
                $reasons[] = $this->reason(self::REASON_DINE_IN_OCCUPANCY, 'Table is occupied by an active dine-in order.');
            }

            $payload = [
                'id' => $table->id,
                'table_number' => $table->table_number,
                'capacity' => $table->capacity,
                'table_type' => $table->table_type,
                'operational_status' => $table->operational_status,
            ];

            if ($reasons === []) {
                $eligible[] = $payload;
            } else {
                $unavailable[] = $payload + ['reasons' => $reasons];
            }
        }

        $result['eligible_tables'] = $eligible;
        $result['unavailable_tables'] = $unavailable;
        $result['available'] = $eligible !== [];
        $result['counts'] = [
            'eligible' => count($eligible),
            'unavailable' => count($unavailable),
            'total' => $tables->count(),
        ];

        return $result;
    }

    /**
     * Venue-level restrictions: operational state, closures and the service
     * window that applies to the requested date.
     *
     * @return list<array{code: string, message: string}>
     */
    private function venueBlockers(Venue $venue, CarbonImmutable $startsAt, CarbonImmutable $endsAt): array
    {
        $blockers = [];

        if ($endsAt <= $startsAt || $startsAt->toDateString() !== $endsAt->toDateString()) {
            return [$this->reason(self::REASON_INVALID_PERIOD, 'The requested period must start and end on the same date, with the end after the start.')];
        }

        if ($venue->operational_status !== Venue::STATUS_ACTIVE) {
            $blockers[] = $this->reason(
                self::REASON_VENUE_NOT_OPERATIONAL,
                'Venue is not currently operational (status: '.str_replace('_', ' ', (string) $venue->operational_status).').'
            );
        }

        if (! $venue->reservation_enabled) {
            $blockers[] = $this->reason(self::REASON_RESERVATIONS_DISABLED, 'Reservations are disabled for this venue.');
        }

        $closure = $venue->closures->first(fn (VenueClosure $row): bool => $row->starts_at->lt($endsAt)
            && ($row->ends_at === null || $row->ends_at->gt($startsAt)));

        if ($closure) {
            $blockers[] = $closure->closure_type === VenueClosure::TYPE_MAINTENANCE
                ? $this->reason(self::REASON_VENUE_MAINTENANCE, 'Venue maintenance is scheduled in this period.')
                : $this->reason(self::REASON_VENUE_CLOSURE, 'Venue is closed during this period.');
        }

        $special = $venue->specialHours->first(
            fn (VenueSpecialHour $row): bool => $row->date->toDateString() === $startsAt->toDateString()
        );

        if ($special) {
            if ($special->is_closed) {
                $blockers[] = $this->reason(self::REASON_SPECIAL_HOURS_CLOSED, 'Venue is closed for special hours on this date.');

                return $blockers;
            }

            $opensAt = $special->opens_at;
            $closesAt = $special->closes_at;
        } else {
            $operating = $venue->operatingHours->first(
                fn ($row): bool => (int) $row->day_of_week === $startsAt->dayOfWeek
            );

            if (! $operating) {
                $blockers[] = $this->reason(self::REASON_OPERATING_HOURS_NOT_CONFIGURED, 'No operating hours are configured for this weekday.');

                return $blockers;
            }

            if ($operating->is_closed) {
                $blockers[] = $this->reason(self::REASON_VENUE_CLOSED, 'Venue is closed on this weekday.');

                return $blockers;
            }

            $opensAt = $operating->opens_at;
            $closesAt = $operating->closes_at;
        }

        $openSeconds = $this->timeToSeconds($opensAt);
        $closeSeconds = $this->timeToSeconds($closesAt);

        if ($openSeconds === null || $closeSeconds === null) {
            $blockers[] = $this->reason(self::REASON_OPERATING_HOURS_NOT_CONFIGURED, 'Operating hours for this date are incomplete.');

            return $blockers;
        }

        $startSeconds = $this->secondsSinceMidnight($startsAt);
        $endSeconds = $this->secondsSinceMidnight($endsAt);

        if ($endSeconds <= $openSeconds || $startSeconds >= $closeSeconds) {
            $blockers[] = $this->reason(self::REASON_OUTSIDE_OPERATING_HOURS, 'The requested period is outside the venue operating hours.');
        } elseif ($startSeconds < $openSeconds) {
            $blockers[] = $this->reason(self::REASON_BEFORE_OPENING, 'The requested period starts before the venue opens.');
        } elseif ($endSeconds > $closeSeconds) {
            $blockers[] = $this->reason(self::REASON_CROSSES_CLOSING_TIME, 'The requested period extends past the venue closing time.');
        }

        return $blockers;
    }

    /**
     * D-5B: an active dine-in order occupies its table from placement until it
     * reaches a terminal status; elapsed estimated durations never release it.
     * The order carries no scheduled end, so its occupancy is scoped to the
     * venue-local service date it was placed on.
     *
     * @param  Collection<int, Order>|null  $orders
     */
    private function isOccupiedByActiveDineInOrder(?Collection $orders, CarbonImmutable $startsAt, string $timezone): bool
    {
        if ($orders === null || $orders->isEmpty()) {
            return false;
        }

        $requestedDate = $startsAt->toDateString();

        return $orders->contains(
            fn (Order $order): bool => $order->created_at?->copy()->setTimezone($timezone)->toDateString() === $requestedDate
        );
    }

    private function secondsSinceMidnight(CarbonImmutable $moment): int
    {
        return ($moment->hour * 3600) + ($moment->minute * 60) + $moment->second;
    }

    private function timeToSeconds(?string $time): ?int
    {
        if ($time === null || $time === '') {
            return null;
        }

        $parts = explode(':', $time);
        if (count($parts) < 2) {
            return null;
        }

        return ((int) $parts[0] * 3600) + ((int) $parts[1] * 60) + (int) ($parts[2] ?? 0);
    }

    /**
     * @return array{code: string, message: string}
     */
    private function reason(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }
}
