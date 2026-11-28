# Stage 5.3 — Reservation Availability Engine

**Status:** Implemented and tested (backend + staff UI). No reservation is created, confirmed, held or paid for in this stage.
**Depends on:** Stage 5.1 (reservation domain) and Stage 5.2 (venue, table and schedule configuration) — unchanged by this stage.
**Timezone:** all wall-clock rules are evaluated in the application timezone (`config('app.timezone')`, `Africa/Accra`).

---

## 1. Components

| Component | Responsibility |
| --- | --- |
| `App\Services\ReservationAvailabilityService` | The single source of truth for availability. Evaluates a venue, a period and a party size; returns eligible tables plus a reason for every excluded table. |
| `App\Services\ReservationAllocationGuard` | Transactional, row-locking re-check used immediately before a `reservation_table_allocations` row is written. |
| `App\Exceptions\TableAllocationConflictException` | Carries a stable reason code for the guard's refusals. |
| `App\Http\Controllers\Api\V1\Admin\ReservationAvailabilityController` | Thin HTTP adapter; validates input and delegates to the service. |
| `VenueAvailabilityPanel` (React) | Staff UI that calls the endpoint. Contains no availability logic. |

Controllers and components never re-implement availability rules. The Stage 5.4 lifecycle must call the same service and guard.

---

## 2. Inputs

The service receives exactly what the caller supplies:

- a `Venue`,
- a start and an end date-time (the requested occupancy period),
- a party size.

No duration is inferred from `venues.default_reservation_duration_minutes`, and no slot rounding, buffer, turnaround or grace period is applied. Those belong to the Stage 5.4 lifecycle, which must decide them explicitly before calling the engine.

---

## 3. Venue-level rules

Evaluated before any table. If any blocker applies, every table is unavailable and `blockers` explains why.

| Reason code | Condition |
| --- | --- |
| `invalid_period` | End is not after start, or the period does not start and end on the same date (overnight windows are not supported — Stage 5.2 rejects them at configuration time). |
| `venue_not_operational` | `venues.operational_status` is not `active`. |
| `reservations_disabled` | `venues.reservation_enabled` is false. |
| `venue_closure` | A `venue_closures` row of type `closure` overlaps the period. |
| `venue_maintenance` | A `venue_closures` row of type `maintenance` overlaps the period. |
| `special_hours_closed` | A `venue_special_hours` row for the date is marked `is_closed`. |
| `venue_closed` | The weekday's `venue_operating_hours` row is marked `is_closed`. |
| `operating_hours_not_configured` | No operating-hours row exists for the weekday, or the special/operating window has no opening or closing time. |
| `outside_operating_hours` | The requested period lies entirely outside the applicable service window. |
| `before_opening` | The period starts before the window opens. |
| `crosses_closing_time` | The period starts inside the window but ends after it closes. |

### Service window resolution

1. If a `venue_special_hours` row exists for the date, it replaces the weekday window (closed, or its own opening/closing times).
2. Otherwise the `venue_operating_hours` row for the weekday applies.

A venue with **no configured operating hours** is treated as not bookable (`operating_hours_not_configured`) rather than open all day. This is a deliberate fail-closed default — see decision **D-5C** in the Stage 5 decision register.

---

## 4. Table-level rules

Every physical table of the venue is evaluated, so staff can see *why* a table is unusable. A table is eligible only when it has no reasons at all.

| Reason code | Condition |
| --- | --- |
| `table_inactive` | `restaurant_tables.is_active` is false. |
| `not_reservation_eligible` | `restaurant_tables.reservation_eligible` is false. |
| `table_operational_status` | `operational_status` is `maintenance` or `out_of_service`. |
| `insufficient_capacity` | `capacity` is lower than the party size. |
| `maintenance_period` | A `table_unavailability_periods` row overlaps the period. |
| `reservation_conflict` | An unreleased `reservation_table_allocations` row for an occupying reservation overlaps the period. |
| `dine_in_occupancy` | The table is occupied by an active dine-in order (see §6). |

A table belonging to another venue is never considered — the query is scoped to `restaurant_tables.venue_id`.

Multiple reasons can be reported for one table (for example insufficient capacity *and* out of service).

---

## 5. Overlap semantics

All intervals are **half-open**: `[start, end)`.

An existing reservation, maintenance period or closure conflicts only when

```
existing.start < requested.end  AND  (existing.end IS NULL OR existing.end > requested.start)
```

Consequences:

- An existing reservation ending at 14:00 does **not** block a request starting at 14:00.
- An existing reservation starting at 14:00 does **not** block a request ending at 14:00.
- A maintenance period with `ends_at = NULL` is open-ended and blocks every overlapping period.

---

## 6. Dine-in order blocking (D-5B)

Authoritative statuses come from the existing order domain, not from this stage:

- **Occupying** — `Order::ACTIVE_STATUSES` (`pending`, `confirmed`, `preparing`, `ready`, `out_for_delivery`, `delivered`).
- **Terminal** — `Order::TERMINAL_STATUSES` (`completed`, `cancelled`).

Rules:

- An active dine-in order blocks its table; elapsed time never releases it. Only reaching a terminal status does.
- Completed and cancelled orders release the table immediately.
- An order carries no scheduled end, so its occupancy is scoped to the **venue-local service date on which it was placed**. An order placed today blocks today's requests for that table and does not block a request for a later date. See decision **D-5C**.
- There is no administrative override and no API bypass.

### Reservation statuses

`Reservation::OCCUPYING_STATUSES` (`requested`, `under_review`, `confirmed`) hold their allocations. `Reservation::TERMINAL_STATUSES` (`cancelled`, `completed`, `no_show`) do not block, and neither does any allocation whose `released_at` is set.

---

## 7. Transactional allocation guard

Availability results are advisory — two staff members can evaluate the same table concurrently. The guard is the authoritative check the future lifecycle must run **inside the same transaction** as the allocation write:

```php
DB::transaction(function () use ($tableId, $start, $end, $reservation) {
    $guard->assertTableAvailableInTransaction($tableId, $start, $end);

    ReservationTableAllocation::create([
        'reservation_id' => $reservation->id,
        'restaurant_table_id' => $tableId,
        'occupancy_start' => $start,
        'occupancy_end' => $end,
    ]);
});
```

`assertTableAvailable()` is a convenience wrapper that opens its own transaction for standalone checks.

### Concurrency strategy (MySQL 8.4)

1. The guard locks the physical `restaurant_tables` row with `SELECT … FOR UPDATE`. Every allocation attempt for that table serialises on this single mutex.
2. It then re-checks maintenance, reservation and dine-in conflicts with **locking reads** (`FOR UPDATE`).
3. Locking reads are MySQL *current* reads. A plain `SELECT` under `REPEATABLE READ` could read the transaction's snapshot and miss an allocation committed after the transaction started; the locking read always sees the latest committed row.
4. If the loser waited on the mutex, it either times out (`innodb_lock_wait_timeout`) or, once it acquires the lock, sees the winner's committed allocation and is refused with `reservation_conflict`.

The guard refuses with a reason code: `invalid_period`, `table_not_found`, `table_not_available`, `maintenance_period`, `reservation_conflict`, `dine_in_occupancy`.

---

## 8. Deliberately not implemented (later stages)

- Reservation creation, confirmation, cancellation and lifecycle transitions (Stage 5.4).
- Slot generation, default durations, buffers and turnarounds.
- Table-combination policies and venue-wide exclusivity.
- Deposits, payments, notifications and the customer booking portal.

These are documented as future work; nothing in this stage pretends to implement them.
