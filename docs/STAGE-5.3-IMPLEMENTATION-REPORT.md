# Stage 5.3 — Implementation Report

**Stage:** 5.3 — Reservation Availability Engine
**Branch:** `stage-5.3-availability-engine`, stacked on `audit-stage-five` (PR #7)
**Starting commit:** `df502cd` (audit-stage-five)
**Status:** Implemented, tested and browser-checked. **No merge, deployment or publication was performed. Stage 5.4 has not been started.**

---

## 1. What was built

A read-only availability engine, a permission-protected staff endpoint, a transactional allocation guard for the future lifecycle, one additive index, one new permission, and a minimal staff UI to exercise it.

No reservation is created, confirmed, held, cancelled or paid for. No customer booking surface exists.

---

## 2. Files created

| File | Purpose |
| --- | --- |
| `backend/app/Services/ReservationAvailabilityService.php` | Central availability engine (single source of truth) |
| `backend/app/Services/ReservationAllocationGuard.php` | Transactional allocation-conflict guard with row locking |
| `backend/app/Exceptions/TableAllocationConflictException.php` | Reason-coded conflict exception |
| `backend/app/Http/Controllers/Api/V1/Admin/ReservationAvailabilityController.php` | HTTP adapter (validation + delegation) |
| `backend/database/migrations/2026_11_28_000006_add_reservation_availability_permission.php` | Registers and grants `reservations.availability.view` |
| `backend/database/migrations/2026_11_28_000007_add_availability_query_indexes.php` | Additive, reversible availability index |
| `backend/tests/Feature/Stage53AvailabilityEngineTest.php` | Rules A–E |
| `backend/tests/Feature/Stage53AvailabilityApiTest.php` | Security and validation G |
| `backend/tests/Feature/Stage53AllocationGuardTest.php` | Guard F (24–27) |
| `backend/tests/Feature/Stage53ConcurrentAllocationTest.php` | Concurrency F (28), MySQL only |
| `frontend/src/components/admin/VenueAvailabilityPanel.tsx` | Staff availability checker |
| `docs/STAGE-5.3-AVAILABILITY-ENGINE.md` | Rules, overlap semantics, guard, concurrency |
| `docs/STAGE-5.3-API.md` | Endpoint, permissions, examples |
| `docs/STAGE-5.3-TEST-RESULTS.md` | Test evidence |
| `docs/STAGE-5.3-IMPLEMENTATION-REPORT.md` | This report |

## 3. Files modified

| File | Change |
| --- | --- |
| `backend/app/Models/Reservation.php` | Added `OCCUPYING_STATUSES` and `TERMINAL_STATUSES` constants (no behaviour change to existing code) |
| `backend/routes/api.php` | One route: `GET /admin/reservations/availability` |
| `backend/database/seeders/RoleAndPermissionSeeder.php` | Added the new permission to the catalogue |
| `frontend/src/types/api.ts` | Availability response types |
| `frontend/src/pages/admin/AdminVenuesPage.tsx` | Renders the panel for holders of `reservations.availability.view` |
| `docs/STAGE-5-DECISION-REGISTER.md` | Added decision D-5C; recorded D-5B implementation status |

The accepted Stage 5.1/5.2 architecture is unchanged: no table, column, model relationship or status value was altered.

---

## 4. Database changes

### Migrations

| Migration | Effect | Reversible |
| --- | --- | --- |
| `2026_11_28_000006_add_reservation_availability_permission` | Creates permission `reservations.availability.view`; grants it to `admin` and `super-admin` | Yes — detaches grants and deletes the permission |
| `2026_11_28_000007_add_availability_query_indexes` | Adds index `orders_table_occupancy_index` on `orders (restaurant_table_id, order_type, status)` | Yes — see note below |

### Why only one index

Existing indexes already cover the other Stage 5.3 lookups:

- `restaurant_tables_venue_reservation_index` — venue/table lookup.
- `reservation_allocations_table_period_index` — reservation-period conflict lookup.
- `table_unavailability_table_start_index` — maintenance-period lookup.
- `reservations_date_status_index` — reservation status filtering.

The dine-in query filters on `restaurant_table_id` first, which no existing index leads with. MySQL uses the new composite index to support the `orders.restaurant_table_id` foreign key, so `down()` creates a plain `orders_restaurant_table_id_index` first (guarded by `Schema::hasIndex`) before dropping the composite — otherwise MySQL refuses with error 1553. Verified by running `migrate` and `migrate:rollback` against MySQL 8.4.

No customer, organisation, order, payment, receipt or financial record was modified or deleted.

---

## 5. Service architecture

```
Controller ──► ReservationAvailabilityService ──► models / relations
                     │
                     └─ returns eligible tables + reason codes

Future lifecycle ──► ReservationAllocationGuard (inside DB::transaction)
                     └─ locks restaurant_tables row FOR UPDATE, re-checks
                        maintenance / reservation / dine-in conflicts
```

- One service, no duplicated rules in controllers or components.
- Three bulk reads per evaluation (maintenance, allocations, active dine-in orders) — no N+1 queries.
- The guard is reusable by Stage 5.4 without rewriting availability logic.

---

## 6. Permission requirements

| Capability | Permission | Roles |
| --- | --- | --- |
| Evaluate availability | `reservations.availability.view` | `admin`, `super-admin` |

No existing permission was weakened or widened; no other role received the new capability.

---

## 7. Verification

| Area | Result |
| --- | --- |
| Backend suite (SQLite) | 577 tests, 3 178 assertions, 0 failures |
| Backend suite (MySQL 8.4.13) | 577 tests, 3 184 assertions, 0 failures, 0 skips |
| MySQL concurrency test | Passing with independent connections and lock-wait evidence |
| Frontend lint / build | 0 errors; build succeeds |
| Frontend node tests | 35 passing (12 RBAC, 4 venues, 19 customers), 0 failing |
| Browser verification | Results, exclusion reasons, validation and mobile layout verified; dark theme and network-error state not automatically verified |

Details and per-scenario mapping: `docs/STAGE-5.3-TEST-RESULTS.md`.

---

## 8. Known limitations

1. **No durations, buffers or turnarounds.** The caller supplies an explicit start and end; the engine invents nothing. Stage 5.4 must decide how a requested period is derived.
2. **No slot generation** and no table-combination logic.
3. **Single-venue evaluation only** — venue-wide exclusive bookings are not enforced here.
4. **Dine-in occupancy is service-day scoped** (see D-5C): an order placed today blocks today's requests for its table, not future dates.
5. **Venues without operating hours are not bookable** (fail-closed, D-5C).
6. The availability endpoint evaluates on demand; there is no caching layer, by design at this volume.

---

## 9. Decisions requiring owner approval

Recorded as **D-5C** in `docs/STAGE-5-DECISION-REGISTER.md`:

1. Dine-in occupancy scoped to the venue-local service date of placement.
2. Fail-closed behaviour for venues with no configured operating hours.
3. `requested` and `under_review` reservations hold their tables (so provisional requests cannot be double-booked).

---

## 10. Stage boundaries

Implemented and tested: availability evaluation, exclusion reasons, permission-protected endpoint, transactional allocation guard, staff checker UI.

**Not** implemented: Stage 5.4 lifecycle, customer booking portal, reservation creation/confirmation/cancellation, deposits, reservation payments, Paystack changes, refunds, notifications, booking e-mails, automatic assignment beyond the approved rules, table-combination policies, and any other roadmap phase.

No merge, deployment or publication occurred. Stage 5.4 awaits explicit owner approval.
