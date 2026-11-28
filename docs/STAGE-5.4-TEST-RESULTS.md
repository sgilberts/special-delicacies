# Stage 5.4 — Test Results

**Run date:** 28 November 2026
**Branch:** `stage-5.4-reservation-lifecycle` (from `stage-5.3-availability-engine` @ `66767fe`)
**PHP:** 8.4.28 · **PHPUnit:** 12.5.45 · **MySQL:** 8.4.13 · **Laravel:** as pinned in `composer.lock`
**Databases:** in-memory SQLite (default suite) and **MySQL 8.4.13** (`special_delicacies_stage54_test`)

All backend runs were executed inside the compose `api` service with `APP_KEY` read from the container's app-data key file. The sandbox has no `.env`, so without an app key the suite aborts on encryption — an environment condition, not a Stage 5.4 defect.

---

## 1. Summary

| Run | Tests | Assertions | Failures | Errors | Skipped |
| --- | --- | --- | --- | --- | --- |
| Stage 5.4 only — SQLite | 44 | 189 | 0 | 0 | 2 |
| Stage 5.4 only — MySQL 8.4 | 44 | 203 | 0 | 0 | 0 |
| Concurrency class only — MySQL 8.4 | 2 | 14 | 0 | 0 | 0 |
| Stage 5.3 regression — SQLite | 43 | 112 | 0 | 0 | 1 |
| Stage 5 (5.1–5.4) regression — SQLite | 112 | 468 | 0 | 0 | 3 |
| Full backend suite — SQLite | 621 | 3 350 | 0 | 7 | 3 |
| Full backend suite — MySQL 8.4 | 621 | 3 370 | 0 | 7 | 0 |

The two skips on SQLite are the Stage 5.4 concurrency tests, which need MySQL row locking. They run — and pass — in the MySQL runs.

The **7 errors in both full runs are the known GD-extension upload tests**, unchanged from the Stage 5.3 run and unrelated to this stage:

1. `AdminMenuItemTest::test_admin_can_create_menu_item_with_image`
2. `AdminMenuItemTest::test_menu_item_creation_rejects_oversized_image`
3. `AdminMenuItemTest::test_admin_can_replace_and_remove_item_photograph`
4. `AdminMenuItemTest::test_admin_can_delete_menu_item_and_cleans_up_image`
5. `ChatFeatureTest::test_image_attachment_gets_private_thumbnail_and_invalid_image_is_rejected`
6. `PaymentGatewayManagementTest::test_admin_favicon_upload_is_saved_and_returned_to_the_public_content_api`
7. `UserProfileTest::test_staff_can_upload_a_profile_photo`

Each fails with `LogicException: GD extension is not installed.` at `FileFactory.php:77`. The image is not built with GD; no Stage 5.4 code path touches image handling. They are reported, not concealed.

Commands:

```
vendor/bin/phpunit --filter=Stage54
BASE44_MYSQL_TEST_DATABASE=special_delicacies_stage54_test vendor/bin/phpunit --filter=Stage54
BASE44_MYSQL_TEST_DATABASE=special_delicacies_stage54_test vendor/bin/phpunit
vendor/bin/phpunit
```

---

## 2. Required-test coverage

Item numbers follow the Stage 5.4 instruction's list.

### Creation (1–9) — `Stage54ReservationLifecycleTest`

| # | Scenario | Test |
|---|---|---|
| 1 | Successful creation holds the table, writes history and audit | `test_1_a_reservation_is_created_with_a_held_allocation_history_and_audit` |
| 1b | Several tables → multiple-table booking | `test_1b_several_tables_make_a_multiple_table_booking` |
| 2 | Missing required fields rejected | `Stage54ReservationApiTest::test_2_missing_required_fields_are_rejected` (7 fields) |
| 3 | Invalid period rejected | `test_3_an_invalid_period_is_rejected` + API `test_3_an_invalid_period_is_rejected` |
| 4 | Invalid venue / customer / table rejected | `test_4_a_table_from_another_venue_is_rejected`, API `test_4_unknown_venue_and_customer_are_rejected` |
| 5 | Archived customer rejected | `test_5_an_archived_customer_is_rejected` |
| 6 | Party size over capacity rejected | `test_6_a_party_larger_than_the_selected_capacity_is_rejected` |
| 7 | Table not offered to reservations / out of service | `test_7_a_table_not_offered_to_reservations_is_rejected` |
| 8 | Closure / maintenance conflict | `test_8_a_venue_closure_blocks_the_period`, `test_8b_table_maintenance_blocks_the_allocation` |
| 9 | Active dine-in order conflict | `test_9_an_active_dine_in_order_blocks_the_allocation` |

### Confirmation (10–14)

| # | Scenario | Test |
|---|---|---|
| 10 | Valid confirmation | `test_10_13_14_confirmation_records_history_and_the_authenticated_actor` |
| 11 | Terminal reservation cannot be confirmed | `test_11_a_terminal_reservation_cannot_be_confirmed`, API `test_a_terminal_reservation_cannot_be_confirmed_through_the_api` |
| 12 | Invalid transition rejected | `test_12_an_unpermitted_transition_is_rejected` (`requested → completed`) |
| 13 | History row created with previous/new status | same test 10–14 |
| 14 | Audit records the authenticated actor and old/new status | same test 10–14 |
| 12b | Review path (`requested → under_review → confirmed`) | `test_12b_a_request_can_be_taken_into_review_and_then_confirmed` |

### Modification (15–18)

| # | Scenario | Test |
|---|---|---|
| 15 | Valid update of party size and notes | `test_15_permitted_details_can_be_updated` |
| 16 | Invalid party size refused | `test_16_a_party_size_beyond_the_allocated_capacity_is_rejected` |
| 17 | Allocation-affecting change revalidates capacity | `test_17_an_allocation_affecting_change_revalidates_capacity` (two 4-seat tables: 8 accepted, 9 refused) |
| 18 | Terminal reservation not modifiable or reschedulable | `test_18_a_terminal_reservation_cannot_be_modified_or_rescheduled` |

### Rescheduling (19–25)

| # | Scenario | Test |
|---|---|---|
| 19 | Successful reschedule moves the allocation | `test_19_24_a_reschedule_moves_the_allocation_and_preserves_history` |
| 20 | Unavailable period refused | `test_20_a_reschedule_outside_operating_hours_is_refused` |
| 21 | Maintenance period refused | `test_21_a_reschedule_into_table_maintenance_is_refused` |
| 22 | Dine-in occupancy refused | `test_22_a_reschedule_into_active_dine_in_occupancy_is_refused` |
| 23 | Existing allocation intact after a refused reschedule | `test_23_a_refused_reschedule_leaves_the_existing_allocation_intact` |
| 24 | History preserved (created row kept, released allocation retained) | test 19/24 |
| 25 | Concurrent double-booking prevented | `Stage54ConcurrentReservationTest::test_25_two_concurrent_reschedules_cannot_claim_the_same_table` (MySQL) |

### Cancellation and terminal states (26–31)

| # | Scenario | Test |
|---|---|---|
| 26 | Successful cancellation with reason | `test_26_28_a_cancellation_records_the_reason_and_releases_the_allocation` |
| 27 | Already-terminal cancellation refused | `test_27_29_a_repeated_cancellation_is_refused_without_creating_inconsistency` |
| 28 | Allocation released on cancellation | test 26/28 |
| 29 | Repeated cancellation safety (no second release, no extra history row) | test 27/29 |
| 30 | Completion and no-show transitions | `test_30_31_completion_and_no_show_are_terminal_and_release_the_allocation` |
| 31 | Terminal transitions release allocations | test 30/31, `test_31b_releasing_on_cancellation_frees_the_table_for_another_booking` |

### Security (32–36) — `Stage54ReservationApiTest`

| # | Scenario | Test |
|---|---|---|
| 32 | Unauthenticated rejected | `test_32_unauthenticated_requests_are_rejected` (401 on list, create, confirm) |
| 33 | Staff without permission denied | `test_33_authenticated_staff_without_the_permission_are_denied` (waiter → 403, nothing written) |
| 34 | Authorised admin runs the whole lifecycle | `test_34_an_authorised_admin_can_run_the_lifecycle` (create → show → confirm → reschedule → update → list → cancel) |
| 35 | Invalid actor / cross-customer access | `test_35_a_customer_account_cannot_reach_the_staff_endpoints` (customer token → 403) |
| 36 | No sensitive data in conflict responses | `test_36_a_conflict_response_does_not_expose_another_customers_reservation` (no reference, name or phone; payload keys are exactly `success`, `code`, `message`) |

Additional API tests: `test_a_lost_allocation_is_reported_as_409_with_a_stable_reason_code`, `test_a_conflicting_reschedule_is_reported_as_409_and_keeps_the_original_allocation`, `test_an_unknown_reservation_returns_a_json_404`.

### Transaction integrity (37–40)

| # | Scenario | Test |
|---|---|---|
| 37 | Failed allocation rolls back every change | `test_37_a_failed_allocation_rolls_back_every_change` (no reservation, allocation, history or audit row) |
| 38 | Failed reschedule rolls back every change | `test_38_a_failed_reschedule_rolls_back_every_change` |
| 39 | Guard invoked by the real write paths | `test_39_the_allocation_guard_is_invoked_by_the_real_write_paths` (recording guard: create, confirm and reschedule all call it with the right table and self-exclusion id) |
| 40 | MySQL 8.4 concurrency with independent connections | `Stage54ConcurrentReservationTest::test_40_two_concurrent_creations_cannot_double_book_the_same_table` |

---

## 3. MySQL concurrency evidence (items 25 and 40)

`Stage54ConcurrentReservationTest` runs only on MySQL. It disables the suite's wrapping transaction and opens a second, independent PDO connection (`mysql_concurrent`).

**Creation race (40)**

1. Connection A runs the real `ReservationLifecycleService::create()` and inserts the allocation **without committing**, holding the `restaurant_tables` row lock.
2. Connection B sets `innodb_lock_wait_timeout = 1` and calls `create()` for the same table and period. The assertion requires a **lock-wait timeout** (`DeadlockException`, which Laravel raises for `1205` inside a managed transaction) — i.e. the row lock itself stopped it, not an unrelated error.
3. A commits; exactly **one** reservation and **one** allocation exist.
4. A fresh transaction on B is then refused with `reservation_conflict`, proving the re-check reads committed data rather than a stale snapshot.

**Reschedule race (25)**

Reservation A (table T2) and reservation B (table T3) both reschedule onto the shared table T1. The winner's move is uncommitted; the competitor blocks on the row lock and times out. After the commit, exactly **one** active allocation exists on T1 (the winner's) and the loser still holds the table it already had.

Result: `OK (2 tests, 14 assertions)`.

This is the only place concurrency safety is claimed. No SQLite or sequential run is used as evidence.

---

## 4. Frontend checks

| Check | Result |
|---|---|
| `npm run lint` | **0 errors**, 65 warnings (project-wide; the new page contributes one `set-state-in-effect` warning, the same pattern the existing admin pages use) |
| `npm run test:rbac` | 12 pass, 0 fail |
| `npm run test:customers` | 19 pass, 0 fail |
| `npm run test:venues` | 4 pass, 0 fail |
| `npm run test:reservations` (new) | 5 pass, 0 fail |
| `npm run build` | success (`tsc -b` + `vite build`; `AdminReservationsPage` chunk emitted) |

## 5. Composer platform requirements

`composer check-platform-reqs` — every entry `success` on PHP 8.4.28 (php, composer-runtime-api, ctype, curl, dom, fileinfo, filter, hash, iconv, json, libxml, mbstring, openssl, pcre, phar, session, tokenizer, xml, xmlwriter). GD is not required by `composer.json`, which is why the platform check passes while the upload tests above still fail.

---

## 6. Browser verification

Driven against the running stack (Vite dev server on port 3000, Laravel API on 8000) with disposable records that were removed afterwards.

| Scenario | Result |
|---|---|
| Sign in as `admin` (super-admin) and open `/admin/reservations` | Register loaded with filters and pagination |
| Create via the form (customer search → venue → date/time → availability → table → notes) | `RES-20261128-98D070` created, status **Requested**, table V1 held |
| Open detail | Booking, customer, notes, allocation "Held", history "created" |
| Confirm | Status **Confirmed**; history row `requested → confirmed` with the authenticated actor |
| Edit party size 2 → 3 and internal notes | Panel shows "3 guests" and the note |
| Reschedule to 21 Dec 18:00–20:00 | Booking moved; old allocation shown as **Released**, new ones **Held**; history `rescheduled` |
| Conflicting reschedule (a rival booking took the table after the advisory check) | HTTP **409**, banner "Table is already allocated to an overlapping reservation.", dialog stays open, reservation unchanged |
| Cancel with a reason | Status **Cancelled**, all allocations **Released**, terminal notice, no action buttons remain |
| Light theme | Register and detail readable |
| Dark theme | Register and detail readable |
| Mobile (375 px) | Card register, no horizontal overflow (`scrollWidth 375 = clientWidth 375`) |
| Authorised vs unauthorised staff | A `waiter-waitress` account sees no Reservations navigation item and no "New reservation" button, and `/admin/reservations` reports "You do not have permission to view reservations." with 0 rows |
| Console | No errors logged |

**Defect found and fixed during verification:** on the selected table row the label rendered dark-on-dark and was unreadable. The selected state now uses the app's own primary-button pattern (accent background, white text) instead of relying on the ambient surface token. Re-verified: white text on the accent row with the checkmark, in both themes.

**Cleanup:** the three test reservations, the verification venue, its three tables and operating hours, the test customer and the test waiter account were deleted. The 8 `admin_audit_logs` rows written by those operations were kept, because audit history is append-only.

**Observation (not investigated, outside this stage):** while signed in as the waiter, the platform noted a burst of repeated `/api/v1/content` requests from the shared admin layout's content hook. That hook is used by every admin page and was not touched by this stage; it is recorded here rather than claimed as either pre-existing or new.
