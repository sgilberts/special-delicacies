# Stage 5.4 — Implementation Report

**Base:** `stage-5.3-availability-engine` @ `66767fe699ab19a875df711089568025616b0feb` (PR #8 head), whose base is `audit-stage-five` @ `df502cdf0b81fdf94a75fe433b336e9d1201ebd9` (PR #7 head, base `main`).
**Working branch:** `stage-5.4-reservation-lifecycle`. The stage commit is created on this branch when the session ends.
**No merge, no deploy, no shared-environment publication** was performed.

---

## 1. What was built

A complete, permission-guarded reservation lifecycle on top of the existing Stage 5.1 schema and the Stage 5.3 availability engine and allocation guard. The guard moved from latent code into the only write path.

### Added — backend

| File | Purpose |
|---|---|
| `app/Services/ReservationLifecycleService.php` | The single write path: create, review, confirm, update, reschedule, cancel, complete, no-show. Owns the transition table enforcement, allocation writes/releases, history and audit. |
| `app/Services/ReservationPresenter.php` | Staff-facing detail/summary shape |
| `app/Http/Controllers/Api/V1/Admin/ReservationController.php` | REST endpoints; validates and delegates only |
| `app/Http/Requests/Admin/StoreReservationRequest.php` | Create validation |
| `app/Http/Requests/Admin/UpdateReservationRequest.php` | Detail-modification validation |
| `app/Http/Requests/Admin/RescheduleReservationRequest.php` | Reschedule validation (at least one movable field) |
| `app/Http/Requests/Admin/CancelReservationRequest.php` | Cancellation reason validation |
| `app/Exceptions/InvalidReservationTransitionException.php` | 422 `invalid_transition` |
| `app/Exceptions/ReservationPeriodUnavailableException.php` | 422 `reservation_period_unavailable` + blockers |
| `database/migrations/2026_11_28_000008_add_reservation_lifecycle_permissions.php` | Idempotent permission creation + grant |
| `tests/Feature/Stage54ReservationLifecycleTest.php` | Service-level lifecycle and transaction tests |
| `tests/Feature/Stage54ReservationApiTest.php` | API, permissions and error-mapping tests |
| `tests/Feature/Stage54ConcurrentReservationTest.php` | MySQL 8.4 concurrency tests |
| `tests/Support/RecordingReservationAllocationGuard.php` | Proves the guard is called by the real write paths |

### Changed — backend

| File | Change |
|---|---|
| `app/Models/Reservation.php` | `TRANSITIONS` table plus `isTerminal()`, `canTransitionTo()`, `allowedTransitions()` |
| `app/Services/ReservationAllocationGuard.php` | Optional `?int $ignoreReservationId` on both guard methods (default `null` preserves Stage 5.3 behaviour) |
| `app/Services/ReservationAvailabilityService.php` | Same optional parameter, so a reschedule does not conflict with itself |
| `app/Exceptions/TableAllocationConflictException.php` | Renders as 409 with a stable `code` and a generic message |
| `app/Http/Controllers/Api/V1/Admin/ReservationAvailabilityController.php` | Accepts optional `reservation_id` |
| `routes/api.php` | Ten lifecycle routes plus two booking-form lookups |
| `database/seeders/RoleAndPermissionSeeder.php` | The eight slugs added to the catalogue |

### Added — frontend

| File | Purpose |
|---|---|
| `src/pages/admin/AdminReservationsPage.tsx` | Register, filters, pagination, detail wiring, actions |
| `src/components/admin/ReservationFormDialog.tsx` | Create / edit / reschedule with advisory availability |
| `src/components/admin/ReservationDetailPanel.tsx` | Detail, allocations, history, permitted actions |
| `src/lib/reservationStatus.ts` | Status labels, tones, date formatting |
| `tests/reservation-lifecycle.test.mjs` | Frontend unit tests |

### Changed — frontend

`src/App.tsx` (route), `src/components/admin/AdminLayout.tsx` (navigation), `src/types/api.ts` (types), `package.json` (`test:reservations`).

### Documentation

`docs/STAGE-5.4-RESERVATION-LIFECYCLE.md`, `docs/STAGE-5.4-API.md`, `docs/STAGE-5.4-TEST-RESULTS.md`, this report, and a new open decision D-5D in `docs/STAGE-5-DECISION-REGISTER.md`.

---

## 2. Migrations

One additive migration: `2026_11_28_000008_add_reservation_lifecycle_permissions.php`.

- Creates the eight permission rows with `updateOrCreate` (idempotent) and grants them to `admin` and `super-admin` with `syncWithoutDetaching`.
- `down()` detaches the grants and deletes only the permission rows it owns.
- No schema change. No existing table is altered.

---

## 3. Endpoints and permissions

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/admin/reservations` | `reservations.view` |
| POST | `/api/v1/admin/reservations` | `reservations.create` |
| GET | `/api/v1/admin/reservations/customers` | `reservations.create`, `reservations.update` |
| GET | `/api/v1/admin/reservations/venues` | `reservations.create`, `reservations.update`, `reservations.allocate.modify` |
| GET | `/api/v1/admin/reservations/{id}` | `reservations.view` |
| PUT | `/api/v1/admin/reservations/{id}` | `reservations.update` |
| POST | `/api/v1/admin/reservations/{id}/review` | `reservations.review` |
| POST | `/api/v1/admin/reservations/{id}/confirm` | `reservations.confirm` |
| POST | `/api/v1/admin/reservations/{id}/reschedule` | `reservations.allocate.modify` |
| POST | `/api/v1/admin/reservations/{id}/cancel` | `reservations.cancel` |
| POST | `/api/v1/admin/reservations/{id}/complete` | `reservations.complete` |
| POST | `/api/v1/admin/reservations/{id}/no-show` | `reservations.complete` |

All under `auth:sanctum` + `EnsureStaffAccount`. `/availability` (Stage 5.3) is unchanged in permission and now accepts an optional `reservation_id`.

**Permission changes:** eight new slugs, granted to `admin` and `super-admin` only. No existing grant was removed or widened. `reservations.update` is the one slug beyond the Stage 5.0 catalogue.

---

## 4. Lifecycle transitions implemented

`requested → under_review | confirmed | cancelled`; `under_review → confirmed | cancelled`; `confirmed → completed | cancelled | no_show`; terminal statuses accept nothing. Terminal transitions release allocations. No deposit, expiry, check-in or automatic no-show state exists.

---

## 5. Evidence the Stage 5.3 guard is on the real write paths

1. `ReservationLifecycleService` is the only caller of `ReservationAllocationGuard` outside the guard's own tests; it calls `assertTableAvailableInTransaction()` inside `DB::transaction` for creation, confirmation (re-proving held allocations) and rescheduling.
2. `Stage54ReservationLifecycleTest::test_39_the_allocation_guard_is_invoked_by_the_real_write_paths` binds a recording subclass of the guard and asserts the exact calls: create → the selected table with the reservation's own id as the self-exclusion, confirm → the held table, reschedule → the replacement table.
3. `test_37`/`test_38` show that a guard refusal aborts the whole operation: no reservation, allocation, history or audit row survives.
4. API tests show the refusal reaching HTTP as **409** with a stable code (`reservation_conflict`, `maintenance_period`, `dine_in_occupancy`).

---

## 6. MySQL concurrency results

`Stage54ConcurrentReservationTest` — `OK (2 tests, 14 assertions)` on MySQL 8.4.13 with a second independent connection:

- **Creation race:** the loser is stopped by the `restaurant_tables` row lock (`1205`, lock-wait timeout) and, after the winner commits, a fresh attempt is refused with `reservation_conflict`. Exactly one reservation and one allocation exist.
- **Reschedule race:** two reservations compete for one table; the loser blocks on the lock, and afterwards exactly one active allocation exists on that table while the loser still holds its original table.

No concurrency claim is made from SQLite or from sequential tests.

---

## 7. Backend test results

| Run | Result |
|---|---|
| Stage 5.4 only — SQLite | 44 tests, 189 assertions, 0 failures, 2 skipped (concurrency) |
| Stage 5.4 only — MySQL 8.4 | 44 tests, 203 assertions, 0 failures, 0 skipped |
| Stage 5.3 regression — SQLite | 43 tests, 112 assertions, 0 failures, 1 skipped |
| Stage 5.1–5.4 regression — SQLite | 112 tests, 468 assertions, 0 failures, 3 skipped |
| Full suite — SQLite | 621 tests, 3 350 assertions, **7 errors**, 3 skipped |
| Full suite — MySQL 8.4 | 621 tests, 3 370 assertions, **7 errors**, 0 skipped |

All 7 errors are the known GD-extension image-upload tests (`LogicException: GD extension is not installed.` at `FileFactory.php:77`), listed by name in `docs/STAGE-5.4-TEST-RESULTS.md`. They are unchanged from Stage 5.3 and no Stage 5.4 code path touches images.

`composer check-platform-reqs`: every entry `success` on PHP 8.4.28.

---

## 8. Frontend results

- `npm run lint`: **0 errors**, 65 warnings project-wide (one new warning on the new page, the same `set-state-in-effect` pattern the existing admin pages use).
- Tests: `test:rbac` 12, `test:customers` 19, `test:venues` 4, `test:reservations` 5 — 40 pass, 0 fail.
- `npm run build`: success.

---

## 9. Browser verification

Performed against the running stack with disposable records, which were deleted afterwards:

create → detail → confirm → edit → reschedule → conflicting reschedule rejected (409) → cancel → allocations released → terminal restrictions → dark theme → light theme → mobile (375 px, no overflow) → authorised vs unauthorised staff → no console errors.

One defect was found and fixed during this pass: the selected table row in the reschedule form rendered its label dark-on-dark. The selected state now uses the app's primary-button pattern (accent background, white text); re-verified in both themes.

Full detail, including what was cleaned up, is in `docs/STAGE-5.4-TEST-RESULTS.md` §6.

---

## 10. Known defects and limitations

1. Seven GD-extension upload tests error in the full suite — an image/environment gap, unchanged by this stage, not concealed.
2. Cancellation reason is optional at the API level (the UI always asks).
3. `exclusive_venue` is not selectable; category is derived as single/multiple table from the allocation.
4. No reservation deletion; cancellation is the close path and history is never removed.
5. No time-based transitions (no automatic completion or no-show).
6. Broader staff role grants are left as owner decision D-5D.
7. A burst of repeated `/api/v1/content` requests was observed while signed in as the waiter. That request comes from the shared admin layout's content hook, untouched by this stage; it was recorded, not diagnosed.
8. Stage 5.3 (PR #8) and Stage 5.2 (PR #7) are still unmerged upstream, so this stage's guard integration only reaches `main` once those land.

---

## 11. Change control

No destructive git command, history rewrite, force-push, merge, deploy or shared environment/configuration publication was performed. Existing work was preserved; the stage stops here, before Stage 5.5.
