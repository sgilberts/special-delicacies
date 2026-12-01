# Phase 15 — Reservations, Table Management and Whole-Venue Booking — Completion Report

**Branch:** `reservation-booking-module` (implementation), then `finalize-reservation-policy` (Phase 15.10 finalization)
**Baseline:** Phase 14 accepted; HEAD `17c728a` with a clean working tree at the start of this phase.
**Classification:** **CONDITIONALLY READY** (see §33 for the implementation phase and §47 for the final Phase 15.10 classification).

> **Part II (§34–§47)** records the Phase 15.10 finalization: PR #28 review, the reservation business-policy decisions, the outstanding authenticated browser acceptance, hold-expiration and payment evidence, and the final acceptance classification. Where Part II states a different verification status from §26–§30, Part II is authoritative because it was produced later against the merged code.
>
> The policy analysis itself lives in `docs/PHASE-15-RESERVATION-BUSINESS-POLICY-DECISIONS.md`.

---

## 1. Phase 15 scope

Table reservations, multi-table reservations, seating-area bookings, exclusive whole-venue bookings, multi-day venue bookings, server-authoritative availability and conflict prevention, reservation pricing estimates, configurable percentage deposits with staff override, verified online deposit payment on the existing gateway/ledger architecture, outstanding balances, customer self-service, staff administration, lifecycle/expiry workflows, permissions, notifications and audit.

Phase 16 (shared quotation/invoicing enhancements, payment orchestration, new accounting) was not started.

## 2. Repository and working-tree baseline

- Branch: `reservation-booking-module`.
- Phase 14 (school accounts, weekly menus, student/dietary records, school meal orders) present and accepted.
- Existing work preserved: Stage 1–4D financial architecture, Phases 12–14, public site, QR ordering, all payment gateways. No reset, stash or destructive change was used.

## 3. Files created and modified

**Backend — created**

- Migrations: `2026_11_30_400001_create_reservation_resource_tables.php`, `2026_11_30_400002_create_reservation_tables.php`, `2026_11_30_400003_add_reservation_permissions.php`
- Models: `SeatingArea`, `ReservationCategory`, `Reservation`, `ReservationAllocation`, `ReservationStatusEvent`, `ReservationDepositChange`, `ReservationLock`
- Services: `ReservationSettings`, `ReservationPricingService`, `ReservationAvailabilityService`, `ReservationService`, `ReservationPaymentService`, `ReservationPresenter`, `ReservationNotifier`
- Controllers: `Api/V1/ReservationController`, `Api/V1/CustomerReservationController`, `Api/V1/Admin/ReservationController`, `Api/V1/Admin/SeatingAreaController`, `Api/V1/Admin/ReservationCategoryController`
- Command: `ExpireReservationHolds`; Seeder: `ReservationSeeder`
- Tests: `ReservationResourceTest`, `ReservationAvailabilityTest`, `ReservationBookingTest`, `ReservationDepositTest`, `ReservationAuthorizationTest`, `ReservationConcurrencyTest`, `Concerns/CreatesReservationFixtures`

**Backend — modified (additive)**

- `routes/api.php` (public, customer and staff reservation routes), `routes/console.php` (hold sweep schedule)
- `Models/RestaurantTable.php` (new fields/relations), `Models/PaymentTransaction.php` (reservation link)
- `Admin/RestaurantTableController.php`, `Requests/Admin/StoreRestaurantTableRequest.php`, `Requests/Admin/UpdateRestaurantTableRequest.php` (area/eligibility fields + delete guard)
- `Services/GatewayPaymentService.php` (reservation deposit initialization/verification + webhook branches)
- `DatabaseSeeder.php` (reservation configuration)

**Frontend — created**

- `types/reservations.ts`
- `pages/public/ReservationsPage.tsx`, `pages/public/ReservationStatusPage.tsx`
- `pages/customer/CustomerReservationsPage.tsx`, `pages/customer/CustomerReservationDetailPage.tsx`
- `pages/admin/AdminReservationsPage.tsx`, `pages/admin/AdminSeatingAreasPage.tsx`

**Frontend — modified (additive)**

- `App.tsx` (routes), `components/public/PublicHeader.tsx` (Reservations link), `components/admin/AdminLayout.tsx` (Reservations section), `pages/admin/AdminTablesPage.tsx` (seating area, display name, booking eligibility), `types/api.ts`.

**Docs**

- `docs/PHASE-15-RESERVATIONS-AND-VENUE-BOOKING-DESIGN.md`
- `docs/PHASE-15-RESERVATIONS-AND-VENUE-BOOKING-COMPLETION-REPORT.md` (this file)

## 4. Existing architecture reused

Sanctum auth, database RBAC, `AuditService`, the existing `PaymentGateway` + `GatewayPaymentService` charge/verify/webhook code, the shared `PaymentTransaction` ledger, the SHA-256 guest access-token convention from Phase 12, `RestaurantSetting` for policy, `CommercialDocument` linkage for venue quotations, the Tailwind design tokens and existing page/layout patterns. No second auth, payment, ledger, quotation or refund system was created.

## 5. Table and seating-area management

- Seating areas: create/edit/deactivate/delete (delete blocked when tables or reservation history exist), capacity, bookability, display order.
- Tables: display name, seating area, booking eligibility, description, display order, all managed from the existing admin tables screen without touching QR or order behaviour.
- Deactivation is the safe path; historical tables cannot be deleted once orders, QR codes or reservations reference them.

## 6. Whole-venue resource implementation

A venue booking is a single `reservation_allocations` row with `resource_type = venue`, spanning the whole requested period. It conflicts with every table, area and venue allocation. Venue requests default to staff approval and do not block until approved.

## 7. Availability engine

`ReservationAvailabilityService` validates the window (future, operating hours, duration, max advance), reads buffered allocation windows, and returns venue/area/table availability plus a best-fit suggestion (smallest single table that fits, otherwise a smallest-first combination) and category deposit previews. Availability is always recalculated server-side at submission.

## 8. Conflict prevention

Conflicts are checked against blocking reservations only (`confirmed`, `completed`, or `awaiting_payment` with an unexpired hold). Table↔area↔venue conflicts are enforced in one query plus explicit resource checks. The complete multi-table allocation is validated atomically, not per table.

## 9. Multi-day booking implementation

Start/end date-time with a single allocation covering the full period; maximum length is configurable (default 30 days); every affected date is blocked; `is_multi_day` is surfaced to customers and staff.

## 10. Customer reservation experience

`/reservations` implements the full journey (type, date, time/duration, party size, area preference, availability, selection, contact details, special requests, review, submit). `/reservations/{reference}` shows the true status, hold expiry, financials, deposit payment, cancellation and privacy notice. Signed-in customers additionally have `/account/reservations` with ownership-scoped endpoints. Guests receive a one-time access token (only its hash is stored).

## 11. Staff administration

`/admin/reservations` provides stats, filters, a 7-day calendar grouped by day, a detail drawer (contact, allocation, hold, financials, history), approval/decline/confirm/cancel/complete actions, table reallocation, internal notes, price estimates and deposit overrides. `/admin/seating-areas` manages areas. Staff without `reservations.financials.view` receive no financial fields.

## 12. Reservation pricing

`per_guest` (total = configured rate × party size) or `quote` (staff-set estimate). Money is integer pesewas with half-up rounding; totals are snapshotted on the reservation with a breakdown.

## 13. Category deposit defaults

`reservation_categories.deposit_percentage`, editable by staff with `reservations.deposits.manage`. The seeder ships **0.00%** for every category — no percentage is hardcoded in code and no financial policy was invented.

## 14. Reservation-specific deposit configuration

Every reservation stores its own `deposit_percentage` and `deposit_required`. Editing the category later does not change existing bookings (covered by an automated test).

## 15. Staff override and audit history

Overrides and price changes write `reservation_deposit_changes` (old/new percentage, old/new price, old/new deposit, actor, reason) and an `admin_audit_logs` entry, plus a `reservation_status_events` row. Waiter-level staff are forbidden by automated test.

## 16. Deposit calculations and outstanding balances

`Required deposit = round_half_up(total × percentage)`; `Deposit outstanding = max(0, deposit − verified paid)`; `Balance = max(0, total − verified paid)`. Verified payments are summed from succeeded reservation-deposit transactions; failed/cancelled/unverified payments never reduce the balance. Rounding test: GH₵33.33 at 33.33% → GH₵11.11.

## 17. Gateway initiation and verification

Reuses `GatewayPaymentService` for Paystack/Hubtel/Korapay initialization and server-side charge verification, with signed webhook routing for reservation references. Verification requires paid status, exact reference, `GHS` and exact minor-unit amount. A frontend redirect alone cannot confirm. Deposit initialization is serialised so duplicate clicks reuse one intent.

**Automated-test verified** with `Http::fake` provider responses. **Live gateway payments were not executed** (no real keys; no live financial transactions were initiated).

## 18. Reservation hold and expiry behaviour

Holds are created only for `awaiting_payment`, with a configurable duration (provisional 30 minutes). Availability ignores an expired hold immediately; `reservations:expire-holds` marks it expired, records an event and notifies the customer. Late payments are recorded but never auto-confirm; a `late_payment` event and staff notification are raised.

## 19. Cancellation and resource release behaviour

Cancellation from pending/awaiting-payment/confirmed releases resources immediately (blocking is status-derived), preserves history, and never deletes financial transactions. Customers are subject to the configured cancellation deadline; staff can cancel at any time. Refunds/forfeiture are **not** invented: staff must use the existing Phase 4C refund workflow, which lists reservation deposits among eligible payments. That workflow requires exactly one identified payer, so a guest deposit (no customer account) cannot be refunded through it until the booking is linked to a customer — documented as an owner decision, not worked around with a second refund system.

## 20. Permissions and authorization

Seven new permissions (`reservations.view`, `.manage`, `.approve`, `.cancel`, `.resources.manage`, `.financials.view`, `.deposits.manage`), granted to admin/super-admin; waiters get view/manage/cancel. Backend middleware enforces every route; financial data is stripped server-side for staff without the financial permission. Automated tests cover guests, unpermissioned staff, waiters, financial visibility and cross-customer isolation.

## 21. Notifications

`ReservationNotifier` reuses the existing mail configuration: request received, awaiting deposit, approved, declined, confirmed, modified, cancelled, hold expired, deposit verified, late payment, completed. No paid SMS/email provider was introduced. **Live email delivery was not verified** (development uses the log/array mailer).

## 22. Database migrations

Three additive migrations were applied to the sandbox MySQL 8.4 database: resources/categories/locks, reservations/allocations/events/deposit changes + `payment_transactions` reservation link, permissions. Rollback is driver-aware and documented. `payment_transactions.order_id` became nullable; no data was destroyed.

## 23. MySQL version and test results

- Sandbox database: **MySQL 8.4** (`mysql:8.4`), migrations applied successfully.
- Disposable test database: `special_delicacies_mysql_test` (MySQL 8.4) used for concurrency evidence.
- SQLite in-memory suite: **739 tests, 4,248 assertions, 0 failures, 5 skipped** (the 5 MySQL-only concurrency tests skip on SQLite by design).

## 24. Concurrency test evidence

`ReservationConcurrencyTest` forks separate PHP processes with a shared barrier against MySQL 8.4 — **5 tests, 12 assertions, all passing**:

1. Two simultaneous bookings for the same table → exactly one succeeds, one reservation, one allocation.
2. Whole-venue booking racing a table booking → exactly one winner.
3. Duplicate submission with the same idempotency key → one reservation.
4. Simultaneous deposit initialization → one pending checkout.
5. Duplicate payment callbacks → deposit credited once, reservation confirmed once.

Loser processes reported the expected domain errors (“Table … is already reserved…”, “The whole venue is exclusively booked…”).

## 25. Frontend type-check, lint and build results

- `npm run build` (tsc + Vite + postbuild): **success**.
- `npm run lint` (oxlint): **0 errors** (89 warnings repo-wide, the same hook/style warning classes already present in the codebase).

## 26. Browser verification

Verified in the live preview as an anonymous visitor:

- `/reservations` renders, availability search returns options, best-fit suggestion selects the smallest suitable table, the form submits.
- A real guest booking was created through the UI (reference `RSV-261130-VKO69S`, status **Confirmed**, 0% deposit category) and the status page showed the confirmed state, allocation, financials and cancellation option.
- Mobile breakpoint rendered correctly; no horizontal overflow; **no console errors**.
- The verification booking was deleted afterwards; the sandbox database has no leftover test reservation.
- Admin/staff screens are login-gated and **not automatically verified** in the browser (no preview session was available); their behaviour is covered by API feature tests.
- Customer account screens are login-gated and **not automatically verified** in the browser.

## 27. Desktop, tablet and mobile results

Desktop and mobile were verified visually for the public booking and status pages. Tablet uses the same responsive layout and was **not** separately captured.

## 28. Light, Dark and System theme results

The pages use only existing design tokens, so all three themes inherit the universal theme system. Dark/System were **not separately captured** in the browser during this phase.

## 29. Regression test results (Phases 12–14 and financial foundations)

Full suite: **739 tests / 4,248 assertions, 0 failures**. This includes customer identity, authentication, RBAC, tables/QR, dine-in and delivery orders, payment gateways, allocations, deposits/credit, refunds/credit notes/reversals, catering, corporate meals, school accounts/meals, public site and order tracking. No existing test was weakened or removed.

## 30. Known limitations and missing owner decisions

Documented in §16 of the design document. Key open items: deposit percentage defaults (currently 0%), hold duration (30 min), setup/cleanup buffer (0 min), minimum advance (0), maximum duration (240 min), max advance (365 days), venue max length (30 days), cancellation deadline (24 h), deposit forfeiture/refund policy, category approval policy, customer modification policy, multi-day pricing, table combination rules, cross-midnight tables, reminder timing and table/area pricing rules.

Additional limitations: guest deposit refunds cannot pass the Phase 4C identified-payer guard until the booking is linked to a customer (owner decision); no live gateway payment was executed; webhook reservation branches are code-reviewed and share the verified path but were **not** exercised end-to-end in tests (the verify endpoint was); real-time broadcasting was not demonstrated (sandbox uses `BROADCAST_CONNECTION=log`, views refresh on demand); the sandbox does not run `schedule:work` (availability already ignores expired holds); email delivery is unverified (log mailer); admin/customer UI is behind login and not browser-verified.

## 31. Protected database confirmation

The protected database `special_delicacies_db` was **never connected to, queried, migrated, seeded, truncated or modified**. Automated tests are guarded by `TestCase` to in-memory SQLite or a disposable `special_delicacies_*_test` database; the MySQL concurrency run used only `special_delicacies_mysql_test`. The sandbox preview database (`special_delicacies`) was used for development/preview and is not the protected production database.

## 32. Existing work preserved; Phase 16 not started

All previously accepted phases remain intact (full regression suite green). Changes to existing files are additive: routes, table fields/validation, payment-ledger linkage and gateway reservation branches. No Phase 16 work (shared quotation/invoicing enhancements, payment orchestration, new accounting/reconciliation, financial reporting) was started.

## 33. Final acceptance classification

**CONDITIONALLY READY**

Core reservation workflows, availability/conflict rules, whole-venue exclusivity, multi-day bookings, configurable deposit calculation, verified-payment logic, authorization, audit and regression tests pass with evidence (SQLite feature tests, MySQL 8.4 parallel-process concurrency tests, frontend build, browser verification of the public journey). The remaining items are explicitly documented and non-blocking for owner review: owner policy decisions (§30), no live gateway transaction, login-gated admin/customer screens not browser-verified, real-time broadcasting not demonstrated, and reminders not implemented. No formal owner acceptance is claimed.

---

# Part II — Phase 15.10 finalization

**Task:** finalize the reservation business policies, complete the outstanding acceptance verification and produce the evidence for the owner's acceptance decision.
**Constraint honoured:** Phase 16 not started, PR #28 not modified or merged again, nothing deployed, no policy value changed without approval.

## 34. Repository and branch state

- Working branch: `finalize-reservation-policy`, based on `486dc0a` (`Merge pull request #28 from sgilberts/reservation-booking-module`), which is also the current `main`.
- Working tree at the start of the task: **clean**. No uncommitted work existed to preserve, and no reset, clean, stash, revert, force-push or history rewrite was used.
- The Phase 15 implementation and its report were present and unchanged; the migrations `2026_11_30_400001`–`400003` were already applied in the sandbox database.
- Stage 4A allocations, Stage 4B deposits/credit and Stage 4C refunds/credit notes are present and were exercised by the regression suite (§43).

## 35. PR #28 review

| Item | Value |
| --- | --- |
| Title | Implement Phase 15: Reservation & Venue Booking Module |
| State | **MERGED** at 2026-11-30T22:28:09Z (before this task; it was not merged, modified or reopened here) |
| Source → target | `reservation-booking-module` → `main` |
| Head commit | `d657ae05c2f4171cb585893e4bf824b2eee0d48f` — “Implement Phase 15 reservation booking system” |
| Merge commit | `486dc0a` |
| Size | 54 files, +7,426 / −19 |
| New migrations | 3, all additive (`400001` resources/categories/locks, `400002` reservations/allocations/events/deposit changes + `payment_transactions` link, `400003` reservation permissions) |
| Financial changes | `payment_transactions.order_id` relaxed to nullable, new nullable `reservation_id` + index, purpose `reservation_deposit`; `GatewayPaymentService` reservation deposit initialise/verify/webhook branches. No new ledger, no change to Stage 4A/4B/4C tables |
| Authorization changes | 7 new permissions, granted to admin/super-admin, waiter view/manage/cancel; middleware on every new route; financial fields stripped server-side |
| Phase 16 content | **None** — no quotation-engine, payment-orchestration or accounting work is present in the diff |
| Unexpected/unrelated changes | Only additive edits to existing files: `RestaurantTable` fields, table request validation, `routes/api.php`, `routes/console.php`, `DatabaseSeeder`, `App.tsx`, `AdminLayout`, `PublicHeader`, `AdminTablesPage`, `types/api.ts`. Nothing was removed or renamed |
| Remaining risk in the diff | The seeder defect in §36 (found in this task, fixed here); no reservation broadcast events; deposit percentages ship at 0 % |

## 36. Defect found and fixed in this task

**Defect — a fresh install strips the reservation permissions from the admin and waiter roles.**
`RoleAndPermissionSeeder` re-syncs every role to a hard-coded permission list. That list did not contain any `reservations.*` slug, so after `migrate` + `db:seed` (the exact sequence the environment's `setup` service runs) the `admin` and `waiter-waitress` roles lost the Phase 15 grants created by migration `400003`. Only `super-admin` kept them, because it receives every permission row in the database.

Reproduction before the fix, in the running application: the seeded waiter account received `403` on `GET /api/v1/admin/reservations`, `GET /api/v1/admin/reservations/settings` and every reservation action — i.e. the approved permission matrix did not survive deployment.

**Fix (2 files):**

- `backend/database/seeders/RoleAndPermissionSeeder.php` — the seven Phase 15 permissions added to the catalogue, and `reservations.view`, `reservations.manage`, `reservations.cancel` added to the waiter role.
- `backend/tests/Feature/ReservationAuthorizationTest.php` — `test_the_shipped_role_seeder_keeps_the_reservation_permission_matrix()` seeds the shipped seeder and asserts admin has `reservations.approve` / `reservations.deposits.manage`, waiter has view/manage/cancel, and waiter does **not** have approve, financials or deposit management.

**Verification after the fix** (`ReservationAuthorizationTest`: 7 passed, 31 assertions; and against the running application after re-seeding roles):

| Check | Result |
| --- | --- |
| Waiter `GET /admin/reservations` | `200`, 5 rows, `financials` stripped on every row |
| Waiter `GET /admin/reservations/settings` | `200` |
| Waiter `PUT /admin/reservations/settings` | `403` |
| Waiter `PUT /admin/reservations/{id}/deposit` | `403` |
| Waiter `POST /admin/seating-areas` | `403` |
| Browser: waiter opens list and reservation drawer | list and drawer open; **no** FINANCIALS block, **no** DEPOSIT OVERRIDE controls |

No permission was granted to make a screen reachable: the fix restores the matrix that the Phase 15 migration and design document already define, and the waiter is still denied approval, financials and deposit configuration.

## 37. Business policy decisions

Full analysis, source references, database fields, recommendations, financial implications and the exact owner questions are in **`docs/PHASE-15-RESERVATION-BUSINESS-POLICY-DECISIONS.md`**.

| Policy | Current value | Classification | Owner decision |
| --- | --- | --- | --- |
| Deposit percentages | 0.00 % on all three categories; `quote` pricing | Category default **CONFIGURABLE**, per-reservation override + snapshot **IMPLEMENTED** | **Required** |
| Hold duration | 30 minutes | **IMPLEMENTED** + **CONFIGURABLE** | **Required** (confirm or change) |
| Setup/cleanup buffers | 0 minutes global; per-category supported at booking | **IMPLEMENTED**; per-resource buffers **REQUIRES IMPLEMENTATION**; search/creation buffer inconsistency **REQUIRES IMPLEMENTATION (small)** | **Required** |
| Cancellation / refund / forfeiture | customer deadline 24 h; no automatic refund or forfeiture; Stage 4C reuse | Cancellation **IMPLEMENTED**; forfeiture **REQUIRES IMPLEMENTATION** | **Required** |
| Guest deposit refund | blocked by the Stage 4C identified-payer guard | Traceability **IMPLEMENTED**; linking **REQUIRES IMPLEMENTATION** | **Required** |
| Multi-day venue pricing | staff-set total, optional `quotation_id` | **IMPLEMENTED**; per-day pricing **REQUIRES IMPLEMENTATION** | **Required** |
| Table combinations | atomic multi-table allocation, cross-area allowed unless an area is chosen | **IMPLEMENTED** | **Required** |

**Configuration changes made: none.** Every provisional value (30-minute hold, 0-minute buffer, 0 % deposits, `quote` pricing, 24-hour deadline, 60/240-minute duration, 365-day advance, 30-day venue length) is unchanged. The only code change in this part is the seeder permission fix in §36.

## 38. Authenticated browser acceptance

Preview browser against the sandbox stack (`web` host port 3000, `api` host port 8000), desktop preset and mobile preset.

**Customer (authenticated test account, created through the app's own registration endpoint and signed in through `/account/login`):**

| Check | Status |
| --- | --- |
| Customer reservation list (`/account/reservations`) | **pass** — the booking appeared with type, date, guests, status and payment label |
| Reservation detail (`/account/reservations/{reference}`) | **pass** — status, allocation, financial block, manage actions |
| Reservation status page (`/reservations/{reference}`) | **pass** — `Confirmed` for a 0 % booking; `Awaiting deposit` with the hold deadline for a deposit booking |
| Deposit status | **pass** — total GH₵ 200.00, deposit 20 % = GH₵ 40.00, outstanding GH₵ 40.00, “Deposit pending” |
| Access restrictions | **pass** — own list `200`; another customer's reservation `404` with no data leak; guest lookup without a token `403/404`; wrong token `404` |
| Customer modification | **pass** — “Send request” created a modification request and showed the confirmation notice |
| Customer cancellation | **pass** — cancelled from the detail page; page reported “Your reservation has been cancelled.” and status showed `Cancelled` |
| Responsive behaviour | **pass** — mobile preset, no horizontal overflow, layout intact |

**Staff (separate accounts, existing seeded roles, no extra permissions granted):**

| Check | Status |
| --- | --- |
| Reservation administration list + stats | **pass** (super-admin and waiter) |
| Calendar (7-day, day-grouped entries) | **pass** |
| Reservation detail drawer | **pass** (contact, allocation, hold, financials, history) |
| Approval of a pending whole-venue request | **pass** — history showed `submitted → pending` then `approved → confirmed` |
| Decline / rejection | **not automatically verified** — the drawer uses a native `window.prompt` for the reason, which the automation cannot answer; the decline path is covered by `ReservationBookingTest::test_staff_approve_decline_and_complete_reservations` |
| Table allocation and reallocation | **pass** — allocation changed from `Garden T-A2` to `Garden T-A1, Garden T-A2` and the change was recorded |
| Deposit override | **pass** — 0 % → 25 % with reason, applied and recorded in the drawer's history |
| Price override | **not automatically verified in the browser** — covered by `ReservationDepositTest::test_price_and_deposit_changes_are_recorded_as_history` |
| Seating-area and resource management | **pass** — an area and two bookable tables were created through the UI and appeared on `/admin/tables` |
| Permission-denied behaviour | **pass** — waiter list/drawer open with no financial block and no deposit controls; settings write, deposit write and seating-area create all `403` |

## 39. Hold-expiration evidence

Controlled data only; the record was created for the test and deleted afterwards.

1. With the table category temporarily set to per-guest GH₵ 100 / 20 % deposit, a booking (`RSV-261130-XUDPCK`) was created for GH₵ 200 with a GH₵ 40 deposit: status `awaiting_payment`, `hold_expires_at = 23:16`, and the customer status page showed “Your table is temporarily held until 23:16. Pay the deposit to confirm it.” — the hold is never presented as a confirmation.
2. With the hold still live, the table was blocked for that window.
3. The hold was moved into the past for that record only. Availability immediately reported the table **available** again (release is status-derived, not sweep-dependent), and `reservations:expire-holds` reported “Expired 1 reservation hold(s)”.
4. After the sweep: status `expired`, `expired_at` set, events `submitted → awaiting_payment` then `hold_expired → expired`; the table remained available for a new booking.
5. Concurrent payment and expiry: covered by `ReservationConcurrencyTest::test_duplicate_payment_callbacks_credit_the_deposit_once` (MySQL 8.4.13, forked processes) and by the late-payment behaviour in `ReservationDepositTest::test_a_late_payment_is_recorded_but_never_auto_confirms_an_expired_hold` — money is recorded, the reservation never auto-confirms, and staff/customer are notified.

## 40. Payment verification evidence

| Scenario | Evidence |
| --- | --- |
| Payment initiation | `ReservationDepositTest` with `Http::fake` — one pending `reservation_deposit` transaction, checkout URL returned |
| Gateway return handling | the status page verifies server-side on return; a redirect alone confirms nothing (code + test) |
| Server-side verification | requires paid status, exact reference, `GHS`, exact minor-unit amount |
| Successful deposit recording | `test_verified_deposit_confirms_the_reservation_once_only` — status `confirmed`, `payment_status = deposit_paid`, `amount_paid = 40.00`, outstanding `0.00`, `order_id` null |
| Failed payment | `test_a_failed_provider_charge_never_reduces_the_balance` — transaction `failed`, balance unchanged |
| Amount mismatch | `test_a_provider_amount_mismatch_is_not_credited` — not credited |
| Duplicate callback / verify | credited once (SQLite and MySQL concurrency tests) |
| Correct references | reservation ↔ transaction link asserted; a deposit cannot be applied to a different reservation (`test_a_deposit_cannot_be_applied_to_a_different_reservation`) |
| Deposit balance | recomputed from succeeded reservation-deposit rows only |

**Limitation:** no gateway credentials exist in this environment (Paystack, Hubtel and Korapay keys are all absent), so no provider sandbox was called and no real transaction exists. These are **provider-fake tests**, not real gateway verification.

## 41. Real-time broadcasting findings

**NOT VERIFIED — and the capability does not exist for reservations.** There are no `Reservation*` classes under `app/Events` and no `broadcast()`, `event()` or `ShouldBroadcast` usage in any reservation service, controller or command. Reservation screens refresh on demand (list `Refresh`, calendar `Load`, status page reload on return). The sandbox additionally runs `BROADCAST_CONNECTION=log` with `VITE_BROADCAST_DRIVER=none`, so no WebSocket delivery could occur even if events existed. Nothing in this report should be read as evidence that real-time reservation updates work.

## 42. Notification findings

- **Composed:** yes — `ReservationNotifier` builds customer and staff messages for submitted, awaiting deposit, approved, declined, confirmed, modified, cancelled, hold expired, deposit verified, late payment and completed.
- **Delivered to a test transport:** the sandbox `MAIL_MAILER=log`; the application log contains the composed reservation messages (e.g. “A new reservation request is awaiting review.”).
- **Stored as records:** no — there is no notification table; notifications exist only as mail messages.
- **Delivered to a real provider:** **no**. No email or SMS left the sandbox, and no real customer notification was sent.
- A mail failure is caught and logged so it never blocks a booking.

## 43. Regression and financial integrity

| Suite | Command | Result |
| --- | --- | --- |
| Full backend suite (SQLite in-memory) | `php artisan test` | **735 passed, 5 skipped, 4,256 assertions, 0 failures** on the final run (skips = MySQL-only concurrency tests; the baseline before the seeder fix and its regression test was 734 / 4,248) |
| Reservation feature suite | `php artisan test --filter=Reservation` | 49 tests, 205 assertions, 0 failures |
| MySQL concurrency (forked processes) | `phpunit.mysql.xml` + `BASE44_MYSQL_TEST_DATABASE=special_delicacies_mysql_test`, `--filter=ReservationConcurrencyTest` | **5 passed, 12 assertions** |
| MySQL hold / late payment / single credit | same config, `--filter="expired_hold\|late_payment\|verified_deposit_confirms"` | **3 passed, 24 assertions** |
| Reservation authorization | `--filter=ReservationAuthorizationTest` | **7 passed, 31 assertions** |

Database engine for the MySQL runs: **MySQL 8.4.13** (`mysql:8.4`), disposable database `special_delicacies_mysql_test`. SQLite results are not presented as concurrency proof.

Financial-integrity properties confirmed by those tests: no duplicate payment transactions (one transaction per deposit intent, duplicate callbacks idempotent), no credit before server-side verification, no double allocation of the same funds (balance recomputed from succeeded rows), the existing payment authorization path is reused rather than bypassed, the Stage 4A allocation model is untouched, and refunds only ever go through the Stage 4C workflow (`Stage4bcCrossStageInvariantTest::test_refund_reservation_interacts_with_allocations_and_credit` passes). Concurrency protections (`reservation_locks` row lock + `lockForUpdate`) are unchanged.

Frontend checks from the implementation phase remain valid (build and lint unchanged in this part; this part changed no frontend file).

## 44. Protected database safety

- The protected database `special_delicacies_db` was **never connected to, queried, migrated, seeded or modified**. It does not even exist on the sandbox MySQL server (databases present: `information_schema`, `mysql`, `performance_schema`, `special_delicacies`, `special_delicacies_mysql_test`, `sys`).
- All destructive test work ran against in-memory SQLite or the disposable `special_delicacies_mysql_test`; `Tests\TestCase` refuses any other target.
- The sandbox preview database `special_delicacies` was used for the browser checks. Every record created for them was deleted afterwards (5 reservations and their allocations, events, deposit changes and payment rows, 1 customer and its audit row, 2 tables, 1 seating area), and the temporarily changed category configuration was restored to `quote` / 0.00 %.
- `admin_audit_logs` entries written by those staff actions were left in place deliberately: the audit trail is append-only and is not test data to be erased.

## 45. Verification status matrix

| Area | Status |
| --- | --- |
| Table/seating-area management | Implemented and browser-verified |
| Whole-venue booking, multi-day allocation | Implemented; approval browser-verified; multi-day blocking test-verified |
| Availability and conflict prevention | Implemented and test-verified (SQLite + MySQL 8.4.13) |
| Deposit percentage, override, snapshot, rounding | Implemented; override browser-verified; snapshot/rounding test-verified |
| Deposit payment initiation / verification / failure / duplicate | Implemented; tested with provider fakes only |
| Hold expiration and late payment | Implemented and verified (browser + MySQL) |
| Customer workflows (list, detail, status, deposit, modify, cancel, isolation) | Implemented and browser-verified as an authenticated customer |
| Staff workflows (list, calendar, detail, approve, reallocate, deposit override, resources, permissions) | Implemented and browser-verified as super-admin and waiter; decline and price override test-verified only |
| Real-time broadcasting | **Not implemented / NOT VERIFIED** |
| Notification delivery to a real provider | **NOT VERIFIED** (log mailer only) |
| Theme variants (dark/system) | Not separately captured |
| Protected database | Confirmed untouched |

## 46. Remaining owner decisions, defects and limitations

**Owner decisions (all eight are listed with recommendations in the policy document):** deposit percentages and whether they are mandatory; hold duration; buffers; cancellation/refund/forfeiture rules; guest refund linkage; multi-day pricing method; cross-area table combinations. No policy was changed or assumed.

**Open defects / limitations:**

1. **Availability search vs creation buffer mismatch** — search uses the global buffer, creation prefers the category buffer. Submission is authoritative, so no double booking is possible, but a category buffer larger than the global one can surface a late conflict. Requires a small fix before a category buffer is configured.
2. **Guest deposit refunds remain impossible** until a guest booking is linked to a customer account (Stage 4C identified-payer guard).
3. **Venue bookings can be confirmed with a GH₵ 0 total** because no price is required before approval.
4. **No reservation broadcast events** exist, so no screen receives live reservation updates.
5. **Minor presentation issue:** an expired hold still displays the payment label “Deposit pending” in the staff drawer next to status `Expired`.
6. **Public content polling:** the public layout re-fetches `/api/v1/content` repeatedly (11 requests in ~3 s observed during browser checks). It is unrelated to reservations and was not changed in this task.
7. No gateway credentials, no production scheduler, and no real mail provider in this environment.

## 47. Final acceptance classification

**CONDITIONALLY READY**

The core implementation is sound and now verified end to end for the areas that were previously outstanding: authenticated customer workflows (including cross-customer isolation), authenticated staff workflows with correct permission denial, hold expiration with resource release, deposit arithmetic and provider-verified crediting (provider fakes), and full financial regression on SQLite plus MySQL 8.4.13 concurrency. One real deployment defect was found and fixed (reservation permissions lost on a fresh seed) with a regression test.

The classification is not **READY FOR OWNER ACCEPTANCE** because mandatory owner policy decisions remain open (deposit percentages, hold duration confirmation, buffers, cancellation/refund/forfeiture, guest refund linkage, multi-day pricing, table-combination policy), and because real-time broadcasting does not exist for reservations and notification delivery to a real provider is unverified. No mandatory workflow, security control or financial-integrity requirement failed.

Phase 15 is **not** formally accepted on the owner's behalf. PR #28 was not modified. Phase 16 was not started.
