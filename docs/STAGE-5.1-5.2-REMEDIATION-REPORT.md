# Stage 5.1 and 5.2 — Remediation and Acceptance Preparation Report

**Project:** Special Delicacies
**Scope:** remediation of audit findings D1, D2, D3, D5, D6, D7 and D8 for Stage 5.1 (Reservation
Database Foundation) and Stage 5.2 (Venue and Table Configuration)
**Date:** 28 November 2026 (Africa/Accra)
**Status:** submitted for owner review. Stage 5.1 and 5.2 are **not** declared accepted here; nothing was
merged, deployed or published.

---

## 1. Branch and commit

| Item | Value |
|---|---|
| Branch | `audit-stage-five` |
| Base of this work | `b2d5a221205ba06ff566c9325e8d7f2e65212a70` — PR #6 head (`feature/stage-4b-completion`), “Update branch from main” |
| How it was reached | The branch was a direct ancestor of PR #6’s head, so it was fast-forwarded with `git merge --ff-only origin/pr-6` — no history rewrite, no merge commit, no reset |
| Remote tracking | `origin/audit-stage-five` reported `[gone]`; the branch is pushed by the workspace at the end of the turn |
| Remediation commits | none yet at the time of writing; the changes below were in the working tree and are pushed with this turn |

The Stage 5.1/5.2 implementation was confirmed present before any change: the four Stage 5 migrations, the
reservation and venue models, `VenueController`, `VenueScheduleController`, `RestaurantTableController`,
`TableUnavailabilityController`, the two Stage 5 feature suites, and the Stage 5 documentation set.

## 2. Working-tree status

Before remediation the tree was clean (no uncommitted or stashed work). After remediation:

```
 M backend/app/Http/Controllers/Api/V1/Admin/RestaurantTableController.php
 M backend/app/Http/Controllers/Api/V1/Admin/VenueScheduleController.php
 M backend/database/migrations/2026_11_28_000004_add_reservation_configuration_permissions.php
 M backend/database/seeders/RoleAndPermissionSeeder.php
 M backend/tests/Feature/Stage5VenueTableConfigurationTest.php
 M frontend/package.json
 M frontend/src/pages/admin/AdminVenuesPage.tsx
?? backend/database/migrations/2026_11_28_000005_grant_reservation_configuration_permissions_to_admin.php
?? frontend/src/lib/apiErrorMessage.ts
?? frontend/tests/venue-configuration.test.mjs
```

No file was deleted, reset or force-updated. The `restaurant_tables` registry, QR ordering, order
lifecycle, payment, refund, credit-note, deposit and customer code paths were not modified.

## 3. Files changed and why

| File | Change |
|---|---|
| `backend/app/Http/Controllers/Api/V1/Admin/RestaurantTableController.php` | D5 — the operational-status guard now rejects any transition to a non-available status while an active dine-in order exists, regardless of the previous status |
| `backend/app/Http/Controllers/Api/V1/Admin/VenueScheduleController.php` | D6 — same-day service-window validation for operating hours and special hours, with a field-level message |
| `backend/database/seeders/RoleAndPermissionSeeder.php` | D3 — the six Stage 5.2 permissions added to the durable catalogue so `admin` receives them through the existing non-financial filter and `super-admin` through the full catalogue |
| `backend/database/migrations/2026_11_28_000004_…` | D3 — docblock corrected to point at the assignment paths (no behaviour change) |
| `backend/database/migrations/2026_11_28_000005_grant_reservation_configuration_permissions_to_admin.php` | D3 — new idempotent migration that brings already-migrated databases to the seeded state |
| `backend/tests/Feature/Stage5VenueTableConfigurationTest.php` | D1 assertion fix, plus nine new tests for D3, D5 and D6 |
| `frontend/src/pages/admin/AdminVenuesPage.tsx` | D8 — persistent inline delete error plus the backend message in the toast |
| `frontend/src/lib/apiErrorMessage.ts` | D8 — small helper resolving the message a user should see from a rejected API call |
| `frontend/tests/venue-configuration.test.mjs`, `frontend/package.json` | D8 — frontend test for the message resolution and venue navigation gating, wired as `npm run test:venues` |

## 4. Root cause and correction for each finding

### D1 — SQLite date assertion — **VERIFIED**

**Root cause.** `assertDatabaseHas('venue_special_hours', ['date' => '2026-12-25'])` compared a date-only
literal with the stored column. MySQL stores the value in a `DATE` column, so the comparison matched;
SQLite has no date type and keeps the datetime string Eloquent writes for a `date` cast
(`2026-12-25 00:00:00`), so the row never matched. The application behaviour was correct — the assertion
was not driver-portable.

**Correction.** The raw column comparison was replaced by a model read that asserts the cast attribute:
`$specialHour->date->toDateString()` equals `2026-12-25`, plus the reason and the `is_closed` flag. This
is at least as strict as the original, uses no driver-specific branch, and does not touch application
code.

### D2 — Test documentation — **VERIFIED**

**Root cause.** `docs/STAGE-5-TEST-RESULTS.md` reported “16 tests, 89 assertions, 0 failures” for the
SQLite run, which contradicted the audit (15 passed, 1 failed). It also reported a full-suite figure that
did not distinguish drivers.

**Correction.** The document was rewritten to record the pre-remediation figures separately from the final
re-run figures, per driver, with the failing assertion quoted, the correction explained, and an explicit
statement that results from different drivers are never combined. Final figures are in §5 and §6.

### D3 — Administrative RBAC provisioning — **VERIFIED**

**Root cause.** Migration `2026_11_28_000004` registered the six capabilities and deliberately granted
nothing, while `RoleAndPermissionSeeder` — the durable authority, run on every deploy — did not list them
in its catalogue. A fresh seed therefore gave `admin` none of them, and the Venues & Booking section was
invisible to every non-super-admin administrator. This differed from the financial-permission precedent,
where the seeder and the migration agree on the resulting state.

**Correction.**
1. The six permissions were added to the `RoleAndPermissionSeeder` catalogue. The existing `admin` filter
   (everything except `financials.*`, `chat.*`, `customers.*` and `reverb.monitor`) grants them, because
   venue and table configuration is restaurant configuration rather than finance. `super-admin` continues
   to receive every permission.
2. A new idempotent migration, `2026_11_28_000005_grant_reservation_configuration_permissions_to_admin`,
   uses `syncWithoutDetaching` to bring already-migrated databases to the same state; its `down()` removes
   only the `admin` grants.
3. No other staff role is granted anything: `waiter-waitress`, `kitchen-staff` and `delivery-staff` keep
   their previous sets, and the route middleware is unchanged.

**Evidence.** `test_admin_role_holds_reservation_configuration_permissions_and_can_use_them`,
`test_unrelated_staff_roles_are_not_granted_reservation_configuration_permissions` (asserts 403 for
kitchen staff) and `test_reservation_configuration_permission_seeding_is_repeatable` (re-seeds twice and
asserts the permission set is unchanged). On MySQL the grants were also checked after
`migrate:fresh` + `db:seed`, after `migrate:rollback --step=1`, and after re-applying.

### D5 — Active dine-in table protection — **VERIFIED**

**Root cause.** The guard in `RestaurantTableController::update()` required the table’s current status to
be `available`. A table already in `maintenance` (or any other non-available status) with a live dine-in
order could therefore be moved to another non-available status, and an available table could be moved to
`out_of_service` only because of the status check — the rule was a status-transition rule, not an
occupancy rule.

**Correction.** The previous-status condition was removed. The guard is now the active order alone: any
requested `operational_status` other than `available` is rejected with HTTP 422 and the existing message
while `hasActiveDineInOrder()` is true. `hasActiveDineInOrder()` already uses the authoritative
`Order::ACTIVE_STATUSES`; elapsed estimated durations are still never used, and there is no override.
`is_active` (QR ordering) semantics are untouched.

**Evidence.** Five tests: available → maintenance, available → out of service, maintenance → out of
service, out of service → maintenance, and a cancellation/completion release, plus an unrestricted
no-active-order case. All pass on SQLite and MySQL 8.4.13.

### D6 — Operating-hours validation — **VERIFIED**

**Root cause.** `updateOperatingHours()` validated only the `H:i` format; a closing time equal to or
earlier than the opening time was accepted and stored. No decision on overnight service was recorded, so
an overnight schedule would have been stored as an interval no availability calculation could read.

**Decision (documented).** Overnight opening hours are **not supported in Stage 5.2**. The stage has no
availability engine and no consumer of cross-midnight semantics, so supporting them would require
inventing behaviour. Closing times equal to or earlier than the opening time are therefore rejected with
a clear message: *“The closing time must be later than the opening time. Overnight opening hours are not
supported.”*

**Correction.** A single private helper, `invalidServiceWindow()`, is applied to every operating-hours row
(keyed `hours.{index}.closes_at`) and to special hours (keyed `closes_at`). Rows with no times, and rows
marked closed, carry no window and are skipped. Nothing else about operating hours, special hours or
closures changed.

**Evidence.** `test_operating_hours_reject_a_closing_time_that_is_not_after_the_opening_time` (overnight
and equal-time rejected, nothing persisted, valid same-day window accepted) and
`test_closed_days_and_special_hours_validate_service_windows`. In the browser the rejected save returned
`422` and displayed the message; the accepted window persisted.

### D7 — Shared-environment build failure — **PARTIALLY VERIFIED (fix built and used; configuration revision pending validation)**

**Root cause.** `docker-compose.base44.yml` builds the PHP services with
`build: { context: ${BASE44_CONFIG_ROOT}, dockerfile: docker/php.Dockerfile }`, but the configuration
repository never contained that file. Its history has exactly one commit adding `docker/vite.preview.config.mts`;
`docker/php.Dockerfile` was never committed, so it was omitted rather than renamed or lost. Every
`docker compose build` of the PHP services failed with `failed to read dockerfile`, which is why the shared
environment could not start the API.

**Correction.** `docker/php.Dockerfile` was authored in the environment configuration repository
(`FROM php:8.4-cli-bookworm`, source not copied — the repository is bind-mounted). Extensions:
`bcmath`, `exif`, `gd` (freetype, jpeg, webp), `intl`, `pcntl`, `pdo_mysql`, `sockets`, `zip`; the base
image supplies `pdo_sqlite`/`sqlite3`. `curl` supports the backend healthcheck and
`default-mysql-client` supports the disposable MySQL verification schema. Composer 2 is copied from the
official image. `SETUP.md` documents the file, the extensions, the root cause and the rebuild command.

**Validation performed (non-publishing).** The image builds, `php -m` reports
`bcmath exif gd intl pdo_mysql sockets zip`, and the full stack (db → backend-deps → migrate → backend)
came up healthy on that image; both test suites ran on it. The compose reference resolves.

**Boundary.** Publishing the configuration is a shared-environment mutation. The revision was submitted
through the environment configuration tool and is **queued for validation against Main in a separate
sandbox**; it is not published and no other environment variable or service setting was changed. No
approval is requested for anything beyond publishing that revision.

### D8 — Delete-guard frontend feedback — **VERIFIED**

**Root cause.** The backend correctly refused the delete with HTTP 422 and a clear message, and the
handler did pass that message to a toast — but the toast auto-dismisses after 4.5 s, the dialog’s only
feedback was that toast, and there was no persistent indication that the refusal was deliberate. A user
who looked away saw a dialog that simply did nothing.

**Correction.** The delete handler now resolves the message through a small helper
(`apiErrorMessage`, which prefers a field-level validation error, then the backend message, then a
fallback) and stores it in component state. The delete dialog renders it as a persistent `role="alert"`
line beneath the warning, in addition to the toast. The dialog stays open, the list is not refetched, and
the success path is unchanged.

**Evidence.** Frontend test `tests/venue-configuration.test.mjs` (message resolution and venue navigation
gating). In the browser: dialog open, inline red message “This venue cannot be deleted while it has tables
or reservations. Deactivate it instead.”, matching toast, venue still listed, no “deleted” success message.

### Findings not in this remediation brief

**D4 — allocation period overlap exclusion.** The audit’s D4 (no database-level exclusion of overlapping
table allocation periods) is not part of this remediation brief’s sections and was **not** changed. It
remains open for a separate decision.

## 5. Final SQLite test results — **VERIFIED**

| Suite | Result |
|---|---|
| Stage 5.1 + 5.2 (`Stage5ReservationFoundationTest`, `Stage5VenueTableConfigurationTest`) | **25 passed, 167 assertions, 0 failures** |
| Full backend suite | **534 passed, 3 063 assertions, 0 failures** |

One warning per test is the phpdotenv notice about the absent `/workspace/backend/.env`; it is an
environment notice, not a failure. Pre-remediation figures for comparison: 15 passed / 1 failed of 16 in
the Stage 5 suites, 524 passed / 1 failed of 525 in the full suite.

## 6. Final MySQL 8.4.13 test results — **VERIFIED**

Disposable schema `sd_stage5_verify`, temporary PHPUnit configuration forcing `DB_CONNECTION=mysql`; the
application database was not touched.

| Suite | Result |
|---|---|
| Stage 5.1 + 5.2 | **25 passed, 167 assertions, 0 failures** |
| Full backend suite | **534 passed, 3 063 assertions, 0 failures** |

## 7. Frontend test results — **VERIFIED**

| Check | Result |
|---|---|
| `npm run lint` | 0 errors, 64 pre-existing warnings |
| `npm run build` (TypeScript + Vite + postbuild) | PASS |
| `npm run test:rbac` | 12 passed |
| `npm run test:customers` | 19 passed |
| `npm run test:venues` | 4 passed |

## 8. Browser verification results

Driven in the running application at port 3000 through the app’s own admin sign-in form, as the seeded
super-admin, a temporary `admin`-role account, and the seeded waiter.

| Check | Status |
|---|---|
| Venue creation through the form | VERIFIED |
| Operating-hours configuration (valid window saved, 7 rows persisted) | VERIFIED |
| Overnight window refused with the clear message (422) | VERIFIED |
| Special hours added and listed | VERIFIED |
| Closure / maintenance period added and listed | VERIFIED |
| Table creation attached to the venue | VERIFIED |
| Venue delete guard: backend message shown inline and in a toast, dialog stays open, venue kept, no false success | VERIFIED |
| Venue deletion once the table was removed | VERIFIED |
| Administrator (`admin` role) access to Venues & Booking | VERIFIED |
| Waiter denial: nav item absent, `GET /admin/venues` → 403, no management controls | VERIFIED |
| Responsive venues page (mobile) | VERIFIED — no sideways scroll, readable |
| Responsive tables page (mobile) | VERIFIED — no sideways scroll, readable |
| Browser console errors | VERIFIED — none |
| Venue edit dialog, table edit dialog, table maintenance-period dialog | NOT TESTED in the browser (covered by backend tests) |
| Active-order status refusal in the browser | NOT TESTED in the browser (covered by five backend tests; needs a live order fixture) |

All records created for these checks were removed through the UI; the database was confirmed to contain no
venues, tables, special hours, closures or operating hours afterwards, and the temporary `admin`-role
account was deleted.

## 9. Migration status — **VERIFIED**

| Item | Status |
|---|---|
| `2026_11_28_000001` … `000004` | applied, unchanged in behaviour |
| `2026_11_28_000005_grant_reservation_configuration_permissions_to_admin` (new) | applied to the application database; apply → rollback → re-apply verified on the disposable MySQL schema |
| Full migration set on MySQL 8.4.13 | 48 migrations apply from scratch; rollback of the Stage 5 set keeps existing dine-in table rows intact |
| SQLite | migrations run from scratch for every test |

## 10. Shared-environment validation status — **PARTIALLY VERIFIED**

The environment configuration revision (new `docker/php.Dockerfile`, updated `SETUP.md`, unchanged
`docker-compose.base44.yml` and `docker/vite.preview.config.mts`) is **queued for validation** against
Main in a separate sandbox. It is not published; the current shared revision is unchanged until that
validation succeeds. Nothing else in the environment was altered.

## 11. Remaining risks and untested areas

1. **Configuration revision not yet published.** Until validation succeeds, the shared environment still
   lacks `docker/php.Dockerfile`; the fix is proven locally (image built, stack healthy, suites run) but
   the published revision is pending.
2. **D4 remains open.** Table allocation periods still have no database-level overlap exclusion; the
   application-level checks are unchanged by this work.
3. **Three UI dialogs not driven in the browser** (venue edit, table edit, table maintenance periods).
   Their backend paths are covered by tests, but the dialogs themselves were not exercised this session.
4. **Active-order refusal verified only by backend tests.** Reproducing it in the browser needs a live
   dine-in order on a table, which this session did not create.
5. **Waiter experience on a direct visit to `/admin/venues`** shows the generic “Unable to connect to the
   venues service. Retry” box rather than an access-specific message, although the API returns 403 and no
   management control is rendered. This is pre-existing page behaviour and outside the D1–D8 brief; it is
   recorded here as a UX observation.
6. **Pre-remediation full-suite figures** (524/1 SQLite, 525 MySQL) are the audit’s recorded numbers. The
   single Stage 5 SQLite failure was reproduced directly before the fix; the pre-remediation full suites
   were not re-run.
7. **Stage 5.3 was not started**, and no merge, deployment or publication was performed.

---

### Completion statement

Remediation and reporting only. Stage 5.1 and Stage 5.2 are submitted for owner review and are **not**
declared accepted. No pull request was merged, nothing was deployed or published, and the shared
environment change is limited to the queued configuration revision described in §10.
