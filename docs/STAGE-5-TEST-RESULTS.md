# Stage 5.1 and 5.2 — Test Results

**Project:** Special Delicacies
**Branch / commit:** `audit-stage-five` @ `b2d5a22` (PR #6 head) plus the remediation working tree
**Run date:** 28 November 2026 (Africa/Accra)
**Environment:** sandbox compose stack — PHP 8.4.28 / Laravel 13, MySQL 8.4.13, React 19 + Vite, Node 24.
**Database for PHPUnit:** SQLite `:memory:` (project default, pinned by `backend/phpunit.xml`).
**Database for MySQL verification:** disposable schema `sd_stage5_verify` on the sandbox MySQL 8.4.13
instance (dropped after use). The application database was never used for destructive testing.

> This file replaces the earlier version, which reported **16/16 SQLite tests passing**. That figure was
> wrong: the SQLite run was **15 passed, 1 failed**. The failure (`Stage5VenueTableConfigurationTest`
> line 245) is corrected by remediation D1, and the sections below separate the pre-remediation audit
> figures from the final, re-run results. Results from different database drivers are never combined.

---

## 1. Stage 5 test suites

### 1.1 Before remediation (audit record)

| Driver | Suite | Result |
|---|---|---|
| SQLite `:memory:` | `Stage5ReservationFoundationTest` + `Stage5VenueTableConfigurationTest` | **15 passed, 1 failed** (16 tests, 80 assertions) |
| MySQL 8.4.13 | same two suites | **16 passed** |
| SQLite `:memory:` | full backend suite | **524 passed, 1 failed** (525 tests) |
| MySQL 8.4.13 | full backend suite | **525 passed** |

The single SQLite failure was `operating hours special hours and closures are configured and audited`:

```
Failed asserting that a row in the table [venue_special_hours] matches the attributes {
    "venue_id": 1, "date": "2026-12-25", "reason": "Christmas Day hours"
}.
Found similar results: [ { "venue_id": 1, "date": "2026-12-25 00:00:00", ... } ]
```

MySQL stores `date` in a `DATE` column; SQLite keeps the datetime string Eloquent writes for a `date`
cast. The assertion was rewritten to compare the cast attribute (`toDateString()`) instead of the raw
column value, so it is equally strict on both drivers and no driver-specific exception was added.

### 1.2 After remediation (final, re-run)

| Driver | Suite | Result |
|---|---|---|
| SQLite `:memory:` | Stage 5 suites | **25 passed, 167 assertions, 0 failures** |
| MySQL 8.4.13 | Stage 5 suites | **25 passed, 167 assertions, 0 failures** |
| SQLite `:memory:` | full backend suite | **534 passed, 3 063 assertions, 0 failures** |
| MySQL 8.4.13 | full backend suite | **534 passed, 3 063 assertions, 0 failures** |

The suite grew from 16 to 25 Stage 5 tests (9 new: five table-status protection cases, two
operating-hours cases, three permission-provisioning cases). The full suite grew from 525 to 534.

Commands:

```sh
# SQLite
docker compose -f docker-compose.base44.yml exec -T backend php artisan test \
  --filter "Stage5ReservationFoundationTest|Stage5VenueTableConfigurationTest"
docker compose -f docker-compose.base44.yml exec -T backend php artisan test

# MySQL 8.4.13 (disposable schema, temporary config forcing DB_CONNECTION=mysql)
docker compose -f docker-compose.base44.yml exec -T backend \
  vendor/bin/phpunit -c /tmp/phpunit.mysql.xml \
  --filter "Stage5ReservationFoundationTest|Stage5VenueTableConfigurationTest"
docker compose -f docker-compose.base44.yml exec -T backend vendor/bin/phpunit -c /tmp/phpunit.mysql.xml
```

Every SQLite run reports one warning per test
(`file_get_contents(/workspace/backend/.env): No such file or directory`). The sandbox supplies
configuration through Compose environment variables rather than a `.env` file; it is an environment
notice emitted by phpdotenv, not an application or test failure. The MySQL runs report no warnings.

---

## 2. Stage 5.2 test inventory (18 tests)

| Test | Covers |
|---|---|
| Admin can create and update a venue with audit | D-2, D-3 |
| Venue code is unique and validated | D-2 |
| Staff without permission cannot manage venues (403) | D-3 |
| Admin can associate a table with a venue and configure reservation attributes | D-4 |
| Existing table payload still works with reservation defaults (regression) | D-4 |
| Table with active dine-in order cannot be taken out of service | D-5B |
| Available table with active dine-in order cannot become out of service | D-5 (new) |
| Non-available table with active dine-in order cannot change operational status | D-5 (new) |
| Table status change is allowed once the active order is cancelled | D-5 (new) |
| Table status changes are unrestricted without an active dine-in order | D-5 (new) |
| Operating hours, special hours and closures are configured and audited | D-6 |
| Operating hours reject a closing time that is not after the opening time | D-6 (new) |
| Closed days and special hours validate service windows | D-6 (new) |
| Table unavailability periods are managed | D-6 |
| Venue with tables cannot be deleted | D-7 |
| Admin role holds reservation configuration permissions and can use them | D-3 (new) |
| Unrelated staff roles are not granted reservation configuration permissions | D-3 (new) |
| Reservation configuration permission seeding is repeatable | D-3 (new) |

---

## 3. Existing regression suites

Covered inside the full runs above on both drivers, with no failures:

- `Phase5TableManagementTest`, `TableQrTest` — dine-in table registry, QR generation/revocation/resolution.
- `Phase6DineInOrderTest`, `OrderTest`, `DuplicateOrderTest` — dine-in ordering and order lifecycle.
- `RbacTest`, `Phase9AdministrationTest`, `Stage4cPermissionTest` — roles, permissions and staff access.
- `MigrationRollbackVerificationTest`, `Stage5ReservationFoundationTest` rollback test — migration
  apply/rollback safety.

`Phase5TableManagementTest > existing qr urls are migrated to query token format` passes on both drivers:
`backend/phpunit.xml` forces `FRONTEND_URL=https://special-delicacies.local`, so the Compose value no
longer leaks into the assertion.

---

## 4. MySQL 8.4 verification detail

1. **All 48 migrations applied** to `sd_stage5_verify` (`migrate:fresh`), including the four Stage 5
   migrations and the new `2026_11_28_000005_grant_reservation_configuration_permissions_to_admin`.
2. **Permission provisioning:** after `db:seed`, `admin` and `super-admin` each hold all six reservation
   configuration permissions (`venues.view`, `venues.create`, `venues.update`, `venues.delete`,
   `venues.configuration.manage`, `tables.availability.manage`). No other role holds any of them.
3. **Rollback:** `migrate:rollback --step=1` removes exactly the `admin` grants and leaves the
   permissions and `super-admin` access in place; `migrate` re-applies them. Both directions are
   idempotent.
4. **Dine-in registry preserved:** the rollback/re-apply test in `Stage5ReservationFoundationTest` keeps
   an existing dine-in table row with its defaults intact.
5. The disposable schema was dropped after verification.

---

## 5. Frontend checks

| Check | Command | Result |
|---|---|---|
| Lint | `npm run lint` | 0 errors, 64 pre-existing warnings |
| TypeScript build | `npm run build` | PASS (`tsc -b` + Vite build + postbuild) |
| RBAC tests | `npm run test:rbac` | 12 passed |
| Customer tests | `npm run test:customers` | 19 passed |
| Venue configuration tests | `npm run test:venues` | 4 passed |

---

## 6. Browser verification

Signed in through the app's own admin login form (seeded super-admin, a temporary `admin`-role account,
and the seeded waiter). Test records were created through the UI and removed afterwards; the database was
confirmed empty of venues, tables, special hours, closures and operating hours at the end.

| Check | Result |
|---|---|
| Venue creation through the form | PASS — card listed, audit recorded |
| Operating-hours save (valid same-day window) | PASS — 7 rows persisted, re-read from the API |
| Overnight window `18:00 → 02:00` | PASS — `PUT …/operating-hours` → 422, toast shows “The closing time must be later than the opening time. Overnight opening hours are not supported.” |
| Special hours add | PASS — persisted and listed |
| Closure / maintenance period add | PASS — persisted and listed |
| Table creation attached to the venue | PASS — table listed under the venue |
| Venue delete guard | PASS — dialog stays open, inline red message plus toast show the backend text, venue still listed, no success toast |
| Venue delete after the table was removed | PASS — deleted, list refreshed |
| `admin` role access to Venues & Booking | PASS — nav item present, page loads, Add Venue available |
| Waiter access | PASS (denial) — nav item absent, `GET /admin/venues` → 403, no management controls rendered |
| Responsive venues page | PASS — mobile capture, no sideways scroll |
| Responsive tables page | PASS — mobile capture, no sideways scroll |
| Browser console errors | None in any session |

Not driven in the browser this session (covered by backend tests only): venue edit dialog, table edit
dialog, table maintenance-period dialog, and the active-dine-in-order status refusal (needs an order
fixture on a live table).
