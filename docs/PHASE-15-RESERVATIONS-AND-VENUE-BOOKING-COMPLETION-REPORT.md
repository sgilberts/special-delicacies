# Phase 15 — Reservations, Table Management and Whole-Venue Booking — Completion Report

**Branch:** `reservation-booking-module`
**Baseline:** Phase 14 accepted; HEAD `17c728a` with a clean working tree at the start of this phase.
**Classification:** **CONDITIONALLY READY** (see §33).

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
