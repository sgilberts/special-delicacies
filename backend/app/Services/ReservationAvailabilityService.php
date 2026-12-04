<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\ReservationAllocation;
use App\Models\ReservationCategory;
use App\Models\RestaurantTable;
use App\Models\SeatingArea;
use Carbon\CarbonImmutable;
use DomainException;

/**
 * Phase 15 (P15.3) — the authoritative availability engine.
 *
 * The frontend never decides availability. All checks read the allocation
 * table, which stores the buffered occupancy window for every resource, and
 * are re-run inside the booking transaction before anything is written.
 */
class ReservationAvailabilityService
{
    public function __construct(
        private readonly ReservationSettings $settings,
        private readonly ReservationPricingService $pricing,
    ) {}

    /**
     * Validate and resolve the requested booking window in the application
     * timezone.
     *
     * @return array{starts_at: CarbonImmutable, ends_at: CarbonImmutable, days: int}
     */
    public function buildWindow(array $input, bool $venue): array
    {
        $date = (string) ($input['date'] ?? '');
        $startTime = (string) ($input['start_time'] ?? '');
        if ($date === '' || $startTime === '') {
            throw new DomainException('Choose a booking date and start time.');
        }

        $start = $this->settings->at($date, $startTime);
        $now = $this->settings->now();

        if ($start->lessThan($now->addMinutes($this->settings->minAdvanceMinutes()))) {
            throw new DomainException('That date and time is too soon to book. Choose a later slot.');
        }
        if ($start->greaterThan($now->addDays($this->settings->maxDaysAhead()))) {
            throw new DomainException('That date is further ahead than we currently accept bookings.');
        }

        if ($venue) {
            $endDate = (string) ($input['end_date'] ?? $date);
            $endTime = (string) ($input['end_time'] ?? $startTime);
            $end = $this->settings->at($endDate, $endTime);
            if ($end->lessThanOrEqualTo($start)) {
                throw new DomainException('The booking must end after it starts.');
            }
            $days = (int) $start->startOfDay()->diffInDays($end->startOfDay()) + 1;
            if ($days > $this->settings->maxVenueDays()) {
                throw new DomainException('Venue bookings are limited to '.$this->settings->maxVenueDays().' days.');
            }

            return ['starts_at' => $start, 'ends_at' => $end, 'days' => $days];
        }

        $endTime = isset($input['end_time']) && $input['end_time'] !== ''
            ? (string) $input['end_time']
            : $start->addMinutes((int) ($input['duration_minutes'] ?? 0))->format('H:i');

        if (! isset($input['end_time']) || $input['end_time'] === '') {
            if (empty($input['duration_minutes'])) {
                throw new DomainException('Choose how long you would like the table.');
            }
        }

        $end = $this->settings->at($date, $endTime);
        if ($end->lessThanOrEqualTo($start)) {
            // Cross-midnight table reservations are not supported by the
            // current table service model; they are documented as an owner
            // decision rather than silently accepted.
            throw new DomainException('The end time must be after the start time.');
        }

        $duration = (int) $start->diffInMinutes($end);
        if ($duration < $this->settings->minDurationMinutes()) {
            throw new DomainException('Reservations must be at least '.$this->settings->minDurationMinutes().' minutes.');
        }
        if ($duration > $this->settings->maxDurationMinutes()) {
            throw new DomainException('Reservations cannot exceed '.$this->settings->maxDurationMinutes().' minutes.');
        }

        $hours = $this->settings->openingHours();
        if ($hours !== null) {
            $open = $this->settings->at($date, $hours['open']);
            $close = $this->settings->at($date, $hours['close']);
            if ($close->lessThanOrEqualTo($open)) {
                $close = $close->addDay();
            }
            if ($start->lessThan($open) || $end->greaterThan($close)) {
                throw new DomainException('Reservations are accepted between '.$hours['open'].' and '.$hours['close'].'.');
            }
        }

        return ['starts_at' => $start, 'ends_at' => $end, 'days' => 1];
    }

    /**
     * Resources currently occupied during the window.
     *
     * @return array{venue: bool, tables: array<int>, areas: array<int>}
     */
    public function blockedResources(CarbonImmutable $start, CarbonImmutable $end, ?int $excludeReservationId = null): array
    {
        $rows = ReservationAllocation::query()
            ->whereHas('reservation', fn ($query) => $query->blocking())
            ->when($excludeReservationId, fn ($query) => $query->where('reservation_id', '!=', $excludeReservationId))
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->get(['resource_type', 'restaurant_table_id', 'seating_area_id']);

        return [
            'venue' => $rows->contains(fn (ReservationAllocation $row) => $row->resource_type === ReservationAllocation::TYPE_VENUE),
            // Only table-level rows block tables; a table allocation also stores
            // its area for reporting, but must not block every table in it.
            'tables' => $rows->where('resource_type', ReservationAllocation::TYPE_TABLE)
                ->pluck('restaurant_table_id')->filter()->unique()->values()->all(),
            'areas' => $rows->where('resource_type', ReservationAllocation::TYPE_AREA)
                ->pluck('seating_area_id')->filter()->unique()->values()->all(),
        ];
    }

    /**
     * @param  array{venue: bool, tables: array<int>, areas: array<int>}  $blocked
     */
    public function tableIsBlocked(RestaurantTable $table, array $blocked): bool
    {
        return $blocked['venue']
            || in_array($table->id, $blocked['tables'], true)
            || ($table->seating_area_id !== null && in_array($table->seating_area_id, $blocked['areas'], true));
    }

    /**
     * @param  array{venue: bool, tables: array<int>, areas: array<int>}  $blocked
     * @param  array<int>  $areaTableIds  the table ids that belong to this area
     */
    public function areaIsBlocked(int $areaId, array $blocked, array $areaTableIds = []): bool
    {
        return $blocked['venue']
            || in_array($areaId, $blocked['areas'], true)
            || array_intersect($areaTableIds, $blocked['tables']) !== [];
    }

    /**
     * Public availability search. Returns bookable tables, seating areas and
     * suggested combinations for the requested party size.
     */
    public function search(array $input): array
    {
        $venueRequested = ($input['reservation_category'] ?? ReservationCategory::CODE_TABLE) === ReservationCategory::CODE_WHOLE_VENUE;
        $window = $this->buildWindow($input, $venueRequested);
        $partySize = max(1, (int) ($input['party_size'] ?? 1));
        $buffer = $this->settings->bufferMinutes();

        $checkStart = $window['starts_at']->subMinutes($buffer);
        $checkEnd = $window['ends_at']->addMinutes($buffer);
        $blocked = $this->blockedResources($checkStart, $checkEnd);

        $areas = SeatingArea::query()->bookable()->with(['tables' => fn ($query) => $query->bookable()])
            ->orderBy('display_order')->orderBy('name')->get();

        $tables = RestaurantTable::query()->bookable()->with('seatingArea:id,name,is_active,is_bookable')
            ->orderBy('display_order')->orderBy('table_number')->get();

        $areaPayload = $areas->map(function (SeatingArea $area) use ($blocked): array {
            $availableTables = $area->tables->filter(fn (RestaurantTable $table) => ! $this->tableIsBlocked($table, $blocked));
            return [
                'id' => $area->id,
                'name' => $area->name,
                'description' => $area->description,
                'capacity' => $area->capacity,
                'table_count' => $area->tables->count(),
                'available_table_count' => $availableTables->count(),
                'available' => ! $this->areaIsBlocked($area->id, $blocked, $area->tables->pluck('id')->all()),
            ];
        })->values();

        $tablePayload = $tables->map(fn (RestaurantTable $table) => [
            'id' => $table->id,
            'table_number' => $table->table_number,
            'display_name' => $table->display_name ?: 'Table '.$table->table_number,
            'capacity' => $table->capacity,
            'seating_area_id' => $table->seating_area_id,
            'seating_area' => $table->seatingArea?->name,
            'area_bookable' => $table->seating_area_id === null
                || (bool) $table->seatingArea?->is_active && (bool) $table->seatingArea?->is_bookable,
            'available' => ! $this->tableIsBlocked($table, $blocked),
        ])->values();

        $areaFilter = isset($input['seating_area_id']) && $input['seating_area_id'] !== ''
            ? (int) $input['seating_area_id']
            : null;

        $suggestions = $this->suggestions($tablePayload->all(), $partySize, $areaFilter);

        $categories = ReservationCategory::query()->active()->orderBy('display_order')->get()
            ->mapWithKeys(function (ReservationCategory $category) use ($partySize) {
                $quote = $this->pricing->quote($category, $partySize);
                return [$category->code => [
                    'code' => $category->code,
                    'name' => $category->name,
                    'description' => $category->description,
                    'pricing_mode' => $category->pricing_mode,
                    'price_per_guest' => $category->price_per_guest,
                    'deposit_percentage' => $quote['deposit_percentage'],
                    'requires_approval' => $category->requires_approval,
                    'hold_minutes' => $category->hold_minutes ?? $this->settings->holdMinutes(),
                    'estimated_total' => $quote['total'],
                    'estimated_deposit' => $quote['deposit_required'],
                ]];
            });

        return [
            'window' => [
                'starts_at' => $window['starts_at']->toIso8601String(),
                'ends_at' => $window['ends_at']->toIso8601String(),
                'days' => $window['days'],
            ],
            'party_size' => $partySize,
            'policy' => $this->settings->publicPolicy(),
            'venue' => [
                'available' => ! $blocked['venue'] && $blocked['tables'] === [] && $blocked['areas'] === [],
            ],
            'areas' => $areaPayload,
            'tables' => $tablePayload,
            'suggestions' => $suggestions,
            'categories' => $categories,
        ];
    }

    /**
     * Greedy minimal-table combinations. The backend revalidates the complete
     * allocation at submission; this list is only a convenience.
     */
    private function suggestions(array $tables, int $partySize, ?int $areaFilter): array
    {
        $available = array_values(array_filter($tables, fn (array $table) => $table['available'] && $table['area_bookable']
            && ($areaFilter === null || $table['seating_area_id'] === $areaFilter)));

        // Prefer the smallest single table that seats the party, so a booking
        // never consumes a large private room for a small group. Only when no
        // single table fits do we combine tables, smallest first.
        usort($available, fn (array $a, array $b) => [$a['capacity'], $a['id']] <=> [$b['capacity'], $b['id']]);

        foreach ($available as $table) {
            if ($table['capacity'] >= $partySize) {
                return [[
                    'table_ids' => [$table['id']],
                    'tables' => [$table],
                    'capacity' => $table['capacity'],
                ]];
            }
        }

        $chosen = [];
        $capacity = 0;
        foreach ($available as $table) {
            $chosen[] = $table;
            $capacity += $table['capacity'];
            if ($capacity >= $partySize) {
                break;
            }
        }

        return $capacity >= $partySize && $chosen !== [] ? [[
            'table_ids' => array_column($chosen, 'id'),
            'tables' => $chosen,
            'capacity' => $capacity,
        ]] : [];
    }

    /**
     * Whole-venue occupancy per calendar date, for the public booking calendar.
     *
     * A date is only reported as fully booked when a single blocking booking
     * covers the configured opening window; one occupied period leaves the date
     * partially booked. Past dates are reported separately.
     *
     * @return array<string, mixed>
     */
    public function venueCalendar(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay();
        $bookings = $this->venueBookings($from, $to->addDay());
        $hours = $this->settings->openingHours();
        $timezone = $this->settings->timezone();
        $today = $this->settings->now()->startOfDay();

        $dates = [];
        for ($cursor = $from; $cursor->lessThanOrEqualTo($to); $cursor = $cursor->addDay()) {
            $dayStart = $cursor->startOfDay();
            $dayEnd = $cursor->addDay();
            $dayBookings = $this->bookingsOnDate($bookings, $dayStart, $dayEnd, $timezone);
            $window = $this->dayWindow($cursor->toDateString(), $hours);

            $fullyBooked = $dayBookings->contains(fn (array $booking) => $booking['starts_at']->lessThanOrEqualTo($window['open'])
                && $booking['ends_at']->greaterThanOrEqualTo($window['close']));

            $dates[] = [
                'date' => $cursor->toDateString(),
                'status' => $cursor->lessThan($today)
                    ? 'past'
                    : ($fullyBooked ? 'booked' : ($dayBookings->isNotEmpty() ? 'partially_booked' : 'available')),
                'bookings' => $dayBookings->map(fn (array $booking) => [
                    'reference' => $booking['reference'],
                    'status' => $booking['status'],
                    'party_size' => $booking['party_size'],
                    'starts_at' => $booking['starts_at']->toIso8601String(),
                    'ends_at' => $booking['ends_at']->toIso8601String(),
                ])->values()->all(),
            ];
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'timezone' => $timezone,
            'opening_hours' => $hours,
            'dates' => $dates,
        ];
    }

    /**
     * Occupied and available periods for one whole-venue date.
     *
     * @return array<string, mixed>
     */
    public function venueDay(string $date): array
    {
        $timezone = $this->settings->timezone();
        $day = CarbonImmutable::parse($date, $timezone)->startOfDay();
        $hours = $this->settings->openingHours();
        $window = $this->dayWindow($date, $hours);
        $bookings = $this->bookingsOnDate($this->venueBookings($day, $day->addDay()), $day, $day->addDay(), $timezone);

        $occupied = [];
        foreach ($bookings as $booking) {
            $start = $booking['starts_at']->max($window['open']);
            $end = $booking['ends_at']->min($window['close']);
            if ($end->lessThanOrEqualTo($start)) {
                continue;
            }
            $occupied[] = ['starts_at' => $start->toIso8601String(), 'ends_at' => $end->toIso8601String(), 'reference' => $booking['reference'], 'status' => $booking['status']];
        }
        usort($occupied, fn (array $a, array $b) => $a['starts_at'] <=> $b['starts_at']);

        $available = [];
        if ($hours !== null) {
            $cursor = $window['open']->max($this->settings->now());
            foreach ($occupied as $period) {
                $periodStart = CarbonImmutable::parse($period['starts_at'], $timezone);
                if ($periodStart->greaterThan($cursor)) {
                    $available[] = ['starts_at' => $cursor->toIso8601String(), 'ends_at' => $periodStart->toIso8601String()];
                }
                $periodEnd = CarbonImmutable::parse($period['ends_at'], $timezone);
                $cursor = $periodEnd->greaterThan($cursor) ? $periodEnd : $cursor;
            }
            if ($cursor->lessThan($window['close'])) {
                $available[] = ['starts_at' => $cursor->toIso8601String(), 'ends_at' => $window['close']->toIso8601String()];
            }
        }

        return [
            'date' => $day->toDateString(),
            'timezone' => $timezone,
            'opening_hours' => $hours,
            'occupied' => $occupied,
            'available' => $available,
        ];
    }

    /** @return \Illuminate\Support\Collection<int, ReservationAllocation> */
    private function venueBookings(CarbonImmutable $from, CarbonImmutable $to): \Illuminate\Support\Collection
    {
        return ReservationAllocation::query()
            ->where('resource_type', ReservationAllocation::TYPE_VENUE)
            ->whereHas('reservation', fn ($query) => $query->blocking())
            ->where('starts_at', '<', $to)
            ->where('ends_at', '>', $from)
            ->with('reservation:id,reference,status,party_size,starts_at,ends_at')
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function bookingsOnDate(\Illuminate\Support\Collection $bookings, CarbonImmutable $dayStart, CarbonImmutable $dayEnd, string $timezone): \Illuminate\Support\Collection
    {
        return $bookings
            ->map(fn (ReservationAllocation $allocation) => [
                'reference' => $allocation->reservation?->reference,
                'status' => $allocation->reservation?->status,
                'party_size' => $allocation->reservation?->party_size,
                'starts_at' => CarbonImmutable::instance($allocation->starts_at)->setTimezone($timezone),
                'ends_at' => CarbonImmutable::instance($allocation->ends_at)->setTimezone($timezone),
            ])
            ->filter(fn (array $booking) => $booking['starts_at']->lessThan($dayEnd) && $booking['ends_at']->greaterThan($dayStart))
            ->sortBy(fn (array $booking) => $booking['starts_at']->timestamp)
            ->values();
    }

    /**
     * The bookable window of a date. Without configured opening hours the whole
     * calendar day is used and the missing rule is reported to the caller.
     *
     * @param  array{open: string, close: string}|null  $hours
     * @return array{open: CarbonImmutable, close: CarbonImmutable}
     */
    private function dayWindow(string $date, ?array $hours): array
    {
        $timezone = $this->settings->timezone();
        $dayStart = CarbonImmutable::parse($date, $timezone)->startOfDay();
        if ($hours === null) {
            return ['open' => $dayStart, 'close' => $dayStart->addDay()];
        }

        $open = $this->settings->at($date, $hours['open']);
        $close = $this->settings->at($date, $hours['close']);
        if ($close->lessThanOrEqualTo($open)) {
            $close = $close->addDay();
        }

        return ['open' => $open, 'close' => $close];
    }

    /** Does this reservation still fit its allocations without a conflict? */
    public function stillAvailable(Reservation $reservation, ?int $excludeReservationId = null): bool
    {
        $buffer = $this->settings->bufferMinutes();
        $start = CarbonImmutable::instance($reservation->starts_at)->subMinutes($buffer);
        $end = CarbonImmutable::instance($reservation->ends_at)->addMinutes($buffer);
        $blocked = $this->blockedResources($start, $end, $excludeReservationId ?? $reservation->id);

        if ($reservation->resource_mode === Reservation::MODE_VENUE) {
            return ! $blocked['venue'] && $blocked['tables'] === [] && $blocked['areas'] === [];
        }

        $reservation->loadMissing('allocations');
        foreach ($reservation->allocations as $allocation) {
            if ($allocation->resource_type === ReservationAllocation::TYPE_TABLE && $allocation->restaurant_table_id !== null) {
                if (in_array($allocation->restaurant_table_id, $blocked['tables'], true)) {
                    return false;
                }
                $table = RestaurantTable::find($allocation->restaurant_table_id);
                if ($table && $this->tableIsBlocked($table, $blocked)) {
                    return false;
                }
            }
            if ($allocation->resource_type === ReservationAllocation::TYPE_AREA && $allocation->seating_area_id !== null) {
                $areaTableIds = RestaurantTable::query()
                    ->where('seating_area_id', $allocation->seating_area_id)
                    ->pluck('id')->all();
                if ($this->areaIsBlocked($allocation->seating_area_id, $blocked, $areaTableIds)) {
                    return false;
                }
            }
        }

        return true;
    }
}
