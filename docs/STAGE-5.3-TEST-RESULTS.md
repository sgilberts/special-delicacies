# Stage 5.3 — Test Results

**Run date:** 28 November 2026
**Branch:** `stage-5.3-availability-engine` (stacked on `audit-stage-five`)
**PHP:** 8.4.28 · **Laravel:** as pinned in `composer.lock` · **PHPUnit:** 12.5.45
**Databases:** in-memory SQLite (default suite) and **MySQL 8.4.13** (`special_delicacies_stage53_test`)

---

## 1. Summary

| Run | Tests | Assertions | Failures | Errors | Skipped |
| --- | --- | --- | --- | --- | --- |
| Full backend suite — SQLite | 577 | 3 178 | 0 | 0 | 1 |
| Full backend suite — MySQL 8.4 | 577 | 3 184 | 0 | 0 | 0 |
| Stage 5.3 only — SQLite | 43 | 112 | 0 | 0 | 1 |
| Stage 5.3 only — MySQL 8.4 | 43 | 116 | 0 | 0 | 0 |

The single skip on SQLite is the concurrency test, which requires MySQL row locking. It runs — and passes — in the MySQL run.

Commands:

```
vendor/bin/phpunit
BASE44_MYSQL_TEST_DATABASE=special_delicacies_stage53_test vendor/bin/phpunit
vendor/bin/phpunit --filter="Stage53"
```

Both full runs were executed with `APP_KEY` supplied from the container's `/var/lib/base44/app.key`. The sandbox has no `.env` file, so without an app key the suite aborts on encryption — an environment condition, not a Stage 5.3 defect.

---

## 2. Scenario coverage

### A. Basic availability — `Stage53AvailabilityEngineTest`

| # | Scenario | Test |
| --- | --- | --- |
| 1 | Eligible table with sufficient capacity returned | `test_eligible_table_with_sufficient_capacity_is_returned` |
| 2 | Insufficient capacity excluded | `test_table_with_insufficient_capacity_is_excluded` |
| 3 | Table marked unavailable excluded | `test_table_marked_unavailable_is_excluded` |
| 4 | Out-of-service table excluded | `test_out_of_service_table_is_excluded` |
| 5 | Table of another venue excluded | `test_table_belonging_to_another_venue_is_excluded` |

### B. Operating hours

| # | Scenario | Test |
| --- | --- | --- |
| 6 | Within regular hours accepted | `test_reservation_within_regular_opening_hours_is_accepted` |
| 7 | Outside operating hours rejected | `test_reservation_outside_operating_hours_is_rejected` |
| 8 | Crossing closing time rejected | `test_reservation_crossing_closing_time_is_rejected` |
| 9 | Special hours respected (narrower window and closed day) | `test_special_operating_hours_are_respected`, `test_special_hours_marked_closed_block_availability` |
| 10 | Venue closure blocks | `test_venue_closure_blocks_availability` |

### C. Maintenance

| # | Scenario | Test |
| --- | --- | --- |
| 11 | Overlapping maintenance blocks | `test_maintenance_overlapping_the_requested_period_blocks_the_table` |
| 12 | Ending exactly at start does not block | `test_maintenance_ending_exactly_at_reservation_start_does_not_block` |
| 13 | Beginning exactly at end does not block | `test_maintenance_beginning_exactly_at_reservation_end_does_not_block` |

### D. Reservation conflicts

| # | Scenario | Test |
| --- | --- | --- |
| 14 | Full overlap blocks | `test_fully_overlapping_reservation_blocks_the_table` |
| 15 | Partial overlap blocks | `test_partially_overlapping_reservation_blocks_the_table` |
| 16 | Ending exactly at start does not block | `test_existing_reservation_ending_exactly_at_requested_start_does_not_block` |
| 17 | Beginning exactly at end does not block | `test_existing_reservation_beginning_exactly_at_requested_end_does_not_block` |
| 18 | Terminal status does not block | `test_reservation_in_a_terminal_status_does_not_block_availability` (covers `cancelled`, `completed`, `no_show`), `test_released_allocation_does_not_block_availability` |

### E. Dine-in protection

| # | Scenario | Test |
| --- | --- | --- |
| 19 | Active dine-in order blocks | `test_active_dine_in_order_blocks_availability` |
| 20 | Elapsed estimated duration does not release | `test_elapsed_estimated_duration_does_not_release_the_block` |
| 21 | Completed order releases | `test_completed_dine_in_order_releases_the_block` |
| 22 | Cancelled order releases | `test_cancelled_dine_in_order_releases_the_block` |
| 23 | QR dine-in unaffected | `test_availability_evaluation_does_not_write_or_change_dine_in_state` (evaluation performs no writes and leaves order status untouched) plus the pre-existing QR/table suites in the full run |

### F. Transactional allocation guard

| # | Scenario | Test |
| --- | --- | --- |
| 24 | Overlapping reservation rejected | `Stage53AllocationGuardTest::test_guard_rejects_an_overlapping_reservation_allocation` |
| 25 | Active dine-in rejected | `…::test_guard_rejects_an_active_dine_in_order_conflict` |
| 26 | Maintenance rejected | `…::test_guard_rejects_a_maintenance_conflict` |
| 27 | Valid non-overlapping allocation permitted | `…::test_guard_permits_a_valid_non_overlapping_allocation` |
| 28 | Concurrent attempts cannot both succeed | `Stage53ConcurrentAllocationTest::test_concurrent_allocations_cannot_both_succeed_for_the_same_table_and_overlap` |

Additional guard tests: terminal-status allocation ignored (`test_guard_ignores_a_terminal_reservation_allocation`), invalid period rejected (`test_guard_rejects_an_invalid_period`).

### G. Security and API — `Stage53AvailabilityApiTest`

| # | Scenario | Test |
| --- | --- | --- |
| 29 | Unauthenticated rejected | `test_unauthenticated_access_is_rejected` (401) |
| 30 | Staff without permission denied | `test_staff_without_the_availability_permission_are_denied` (waiter → 403) |
| 31 | Authorised staff allowed | `test_authorised_staff_can_retrieve_availability` (admin role → 200) |
| 32 | Invalid input rejected | `test_invalid_input_is_rejected` (8 cases), `test_end_time_not_after_start_time_is_rejected`, `test_ineligible_venue_is_rejected` |
| 33 | Sensitive data not exposed | `test_response_does_not_expose_customer_or_order_information` |

---

## 3. MySQL concurrency evidence (item 28)

`Stage53ConcurrentAllocationTest` runs only on MySQL. It opens a **second, independent PDO connection** (`mysql_concurrent`), disables the suite's wrapping transaction for this class, and:

1. Starts a transaction on connection A, runs the guard and inserts an allocation **without committing**.
2. On connection B, sets `innodb_lock_wait_timeout = 1` and calls the guard for the same table and period. The assertion requires a `QueryException` whose message contains **“Lock wait timeout”** — i.e. connection B was stopped by the row lock itself, not by an unrelated error.
3. Commits connection A and asserts exactly **one** allocation row exists.
4. Opens a fresh transaction on connection B, calls the guard again and asserts it is refused with `reservation_conflict` — proving the re-check reads committed data rather than a stale snapshot.

Result: `OK (1 test, 6 assertions)`.

This is the only place concurrency safety is claimed, and it was exercised on MySQL 8.4.13 with independent connections.

---

## 4. Frontend

| Check | Result |
| --- | --- |
| `npm run lint` (oxlint) | 0 errors, 64 warnings — all pre-existing in other files; **0 warnings in `VenueAvailabilityPanel.tsx`** |
| `npm run build` (`tsc -b` + Vite) | Success, `✓ built in 685ms`, postbuild route fallbacks generated |
| `npm run test:rbac` | 12 pass, 0 fail |
| `npm run test:venues` | 4 pass, 0 fail |
| `npm run test:customers` | 19 pass, 0 fail |

No new frontend unit test was added: the repository's node test suite covers pure helpers only (no DOM/React renderer is configured), and the panel's behaviour is verified end to end in the browser instead.

---

## 5. Browser verification

Performed against the running stack (Vite on 3000, API on 8000, MySQL 8.4) in the platform preview browser, signed in with the repository's seeded super-admin account, against a temporary venue (`S53VERIFY`, 3 tables, 11:00–22:00 daily). The fixture was deleted afterwards (venue, tables and hours all back to 0).

| Check | Status | Evidence |
| --- | --- | --- |
| Availability panel renders for an authorised staff user | **Passing** | Panel visible with venue/date/start/end/party inputs |
| Check returns results for a real request (19:00–21:00, 4 guests) | **Passing** | Summary “1 of 3 tables available”; eligible list shows Table S53-B (seats 6) |
| Exclusion reasons shown without sensitive data | **Passing** | S53-A: “Table seats 2 guests; the party has 4.”; S53-C: “Table is marked out of service.”; no order/customer data |
| Client-side validation (end before start) | **Passing** | Inline “The end time must be after the start time.” |
| Responsive layout (mobile 375 px) | **Passing** | No horizontal overflow (`scrollWidth 375` = `clientWidth 375`), form stacks |
| Console errors during the flow | **Passing** | 0 entries |
| Dark theme rendering of the panel | **Not automatically verified** | The preview session expired before the dark-theme capture; the panel uses only existing colour tokens, but this was not visually confirmed |
| Network/error state of the panel | **Not automatically verified** | The error branch is implemented; it was not triggered in the browser (it would require forcing an API failure) |

---

## 6. Unrelated findings (reported, not fixed)

1. The sandbox backend has no `.env`; `php artisan test` therefore reports every test as a warning (`file_get_contents(.../.env)`). Running `vendor/bin/phpunit` with `APP_KEY` set avoids it.
2. Unauthenticated API calls without an `Accept: application/json` header return **500** (`Route [login] not defined`) instead of 401 — pre-existing behaviour of the `auth:sanctum` middleware stack, reproduced on `/api/v1/admin/venues` as well as the new endpoint. With the JSON `Accept` header both return 401.
