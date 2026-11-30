# Phase 15 — Reservations, Table Management and Whole-Venue Booking

**Status:** Design approved for implementation; implemented in this phase. Owner decisions listed in §16 remain open.
**Scope:** P15.1 – P15.9 (discovery through acceptance). Phase 16 is explicitly out of scope.

---

## 1. Existing architecture findings

| Area | Finding |
| --- | --- |
| Backend | Laravel 13, REST API under `/api/v1`, Sanctum bearer tokens, database-driven RBAC (`permissions` / `roles` / `permission_role`), MySQL 8.4.x. |
| Frontend | React 19 + TypeScript + Vite + Tailwind v4 design tokens, React Router v7, `customerApi` (customer token) and `api` (staff token) clients. |
| Commercial documents | `CommercialDocument` / lines / payment schedules / history — quotations and invoices are central and must not be duplicated. |
| Payments | `PaymentGateway` (Paystack, Hubtel, Korapay), `GatewayPaymentService` (initialize + server-side verify + signed webhooks), shared `PaymentTransaction` ledger, `PaymentAllocation` / `DepositReceiptService` for order and invoice money. |
| Deposits/credit | Stage 4B deposit receipts and customer credit ledger exist for invoices; not reused for reservations because a reservation deposit is a booking-specific receipt, not customer credit. |
| Refunds | Stage 4C refund requests/events and Paystack refund API wrapper (`RefundService`, `GatewayPaymentService::initiateRefund`). |
| Audit | `AuditService` → `admin_audit_logs` with sensitive-key scrubbing. |
| Notifications | Laravel mail configured (`Mail::raw`/Mailables) with log/array mailers in development; no paid SMS provider is introduced. |
| Real-time | Reverb/Echo is configurable; the sandbox runs `BROADCAST_CONNECTION=log` with polling fallbacks. |
| Tables / QR | `restaurant_tables` (unique `table_number`, `capacity`, `is_active`), `table_qr_codes`, orders link to tables; table deletion is already restricted when orders/QR history exist. |
| Customers | `customers` identity, organisation memberships, secure guest access-token pattern (SHA-256 hash stored, plaintext returned once) used by Phase 12 catering. |
| Timezone | `config('app.timezone')` and the `timezone` restaurant setting are `Africa/Accra`. Operating hours live in `restaurant_settings.operating_hours` (`11:00 - 22:00`). |

## 2. Existing table and seating resource findings

- Tables exist but have **no seating area, display name, or booking eligibility**.
- No seating-area entity, no availability engine, no reservation models or routes.
- Table QR ordering is independent of reservations; nothing in Phase 15 changes QR or order behaviour.
- The table list already prevents deletion when orders/QR history exist; Phase 15 extends that guard to reservation history.

## 3. Proposed reservation data model (implemented)

| Table | Purpose |
| --- | --- |
| `seating_areas` | Configurable areas: name, description, capacity (0 = unconstrained), `is_bookable`, `is_active`, display order. |
| `restaurant_tables` (extended) | Adds `display_name`, `seating_area_id` (nullOnDelete), `booking_eligible`, `description`, `display_order`. Existing columns/rows untouched. |
| `reservation_categories` | `code` (`table`, `seating_area`, `whole_venue`), pricing mode (`per_guest` / `quote`), `price_per_guest`, `deposit_percentage` default, `requires_approval`, optional `hold_minutes` / `buffer_minutes`. |
| `reservations` | Reference, hashed guest token, category, customer/organisation, mode, status, payment status, party size, `starts_at`/`ends_at`, contact snapshot, notes, price snapshot, deposit snapshot, `amount_paid`, `hold_expires_at`, idempotency key, lifecycle timestamps. |
| `reservation_allocations` | One row per occupied resource (`table`, `seating_area`, `venue`) with the **buffered** occupancy window and buffer minutes. |
| `reservation_status_events` | Append-only lifecycle/audit trail (submitted, approved, confirmed, deposit verified, late payment, cancelled, expired, reallocated, modification requested). |
| `reservation_deposit_changes` | Every price/deposit adjustment with old/new percentage, old/new price, old/new deposit, actor and reason. |
| `reservation_locks` | Single row locked `FOR UPDATE` by every availability-affecting write (MySQL has no range exclusion constraint). |
| `payment_transactions` (extended) | `order_id` becomes nullable; new nullable `reservation_id`; purpose `reservation_deposit`. The ledger is reused, not duplicated. |

Money is stored as `decimal(12,2)` and calculated in integer pesewas through `PaymentAllocationService::toMinorUnits` / `formatMinorUnits`.

## 4. Availability and conflict rules

- The backend is authoritative. The frontend only displays results.
- Requested window is validated: future start, within `max_days_ahead`, within operating hours (table/area), duration within configured min/max, end after start.
- The allocation window stored is `[starts_at − buffer, ends_at + buffer]`; overlap is a plain `starts_at < requestedEnd AND ends_at > requestedStart`.
- A reservation occupies resources when its status is `confirmed`, `completed`, or `awaiting_payment` with a live (unexpired) hold. Pending requests do **not** occupy anything.
- Table booking conflicts with: its own table allocation, any area-level allocation for its area, any venue allocation.
- Area booking conflicts with: its own area allocation, any table allocation inside that area, any venue allocation.
- Multi-table bookings are validated as one atomic allocation: all tables must exist, be active, booking-eligible, in bookable areas, belong to the chosen area when one is given, have combined capacity ≥ party size, and be free together.
- Availability search suggests the **smallest single table** that fits, then a smallest-first combination; the backend revalidates the complete allocation at submission.

## 5. Whole-venue exclusivity

- A venue booking is a single allocation with `resource_type = venue`; it therefore conflicts with every table, area and other venue allocation.
- Any table/area request is rejected while a blocking venue allocation overlaps its window (and vice versa).
- Venue requests are `pending` by default (`requires_approval = true`) and do not block until staff approve them; approval re-checks conflicts inside the lock.
- Cancelling, declining or expiring a venue booking releases it automatically because blocking is derived from status, not a separate flag.

## 6. Multi-day booking design

- Venue bookings carry a start date/time and an end date/time and may span up to `reservation_max_venue_days` (default 30).
- One allocation covers the whole period, so every affected date is blocked and no per-day duplication is created.
- Table/area bookings are single-day; cross-midnight table reservations are rejected (documented owner decision, §16).
- The UI displays the full period and flags `is_multi_day`.

## 7. Pricing and deposit design

- **Category default** deposit percentage is configuration, never hardcoded; the seeder ships `0.00%` for every category until the owner configures it.
- Each reservation snapshots `price_total`, `price_breakdown`, `deposit_percentage`, `deposit_required` and `currency`. Later category edits never rewrite existing bookings.
- `pricing_mode = per_guest` → total = `price_per_guest × party_size`. `quote` → total is 0 until authorized staff set a price estimate on the booking (venue and bespoke table pricing).
- `Required deposit = round_half_up(total_minor × percentage_minor / 10 000)`; deposit is clamped to `[0, total]`.
- `Deposit outstanding = max(0, deposit_required − verified amount_paid)`; `Balance = max(0, price_total − verified amount_paid)`.
- Staff deposit override and price changes are recorded in `reservation_deposit_changes` plus `admin_audit_logs` with actor, reason and old/new amounts.
- A reservation-specific percentage always wins over the category default; the applied value is what is snapshotted.
- Phase 15 does not introduce a quotation engine: `reservations.quotation_id` links to the existing `CommercialDocument` for venue quotes if staff issue one; the reservation price estimate remains the booking's own snapshot.

## 8. Customer workflow

1. `/reservations` → choose type (table / seating area / whole venue), date, time/duration, party size, optional area.
2. `GET /reservations/availability` → venue availability, area availability, table availability, best-fit suggestions, category deposit preview.
3. Select a suggestion, tables, an area, or the venue.
4. Enter contact details and special requests; submit `POST /reservations` (guest or signed-in customer, idempotency key).
5. Receive reference + one-time access token (hash stored).
6. `/reservations/{reference}` shows the exact status: **confirmed**, **held awaiting deposit** (with expiry), or **request awaiting review**.
7. Deposit: `POST /reservations/{reference}/deposit` → hosted checkout → provider redirect → `POST …/payment/verify` (server-side verification only).
8. Authenticated customers use `/account/reservations` with ownership-scoped endpoints; guests use the access token.

The UI never labels a request or hold as confirmed.

## 9. Staff workflow

- `/admin/reservations` → list with filters (date, status, payment status, mode, category, area, table, search), stats (today, pending, awaiting deposit, confirmed, venue, holds expiring), 7-day calendar grouped by day, and settings.
- Detail drawer: reference, contact, allocation, hold expiry, financials, price/deposit overrides, table reallocation, internal notes, status history.
- Actions: approve, decline, confirm, cancel, complete, override deposit, set price, reallocate tables, notes. Each action revalidates availability inside the transaction.
- `/admin/seating-areas` manages areas; `/admin/tables` now assigns tables to areas and toggles booking eligibility.

## 10. Payment verification design

- A pending `payment_transactions` row is created per reservation with purpose `reservation_deposit`, amount = outstanding deposit, currency GHS, `order_id` null, `reservation_id` set.
- Checkout initialization reuses the existing gateway charge builders (`GatewayPaymentService`).
- Verification calls the provider API and requires: paid status, exact reference, `GHS`, exact amount in minor units. Only then does `ReservationPaymentService::applyVerified` credit the reservation.
- `applyVerified` locks the transaction and reservation, recomputes `amount_paid` from **all succeeded reservation-deposit transactions**, and is idempotent for duplicate callbacks/webhooks.
- Signed webhooks route reservation references through the same verification path; failed/cancelled charges are marked failed without touching the balance.
- A frontend success redirect alone never confirms anything.
- A payment received after the hold expired is recorded (money is never lost) but leaves the reservation `expired`, raises a `late_payment` event and notifies staff; it never auto-confirms or steals a reallocated slot.
- Refunds reuse the Phase 4C workflow: the reservation deposit appears in its eligible-payments list. That workflow requires exactly one identified payer, so a **guest** deposit (no customer/organisation account) cannot be refunded through it until the booking is linked to a customer; this is documented as an owner decision rather than worked around with a second refund path.
- Deposit initiation is serialised on the reservation lock, so duplicate clicks cannot open two live checkouts; a deposit change cancels the stale pending intent.

## 11. Permission design (database RBAC)

| Permission | Capability |
| --- | --- |
| `reservations.view` | View reservations, calendar, availability, settings (read). |
| `reservations.manage` | Create/modify, reallocate tables, complete, internal notes. |
| `reservations.approve` | Approve, decline, confirm requests and venue bookings. |
| `reservations.cancel` | Cancel and release resources. |
| `reservations.resources.manage` | Seating areas and booking eligibility. |
| `reservations.financials.view` | See prices, deposits, payments, balances, deposit history. |
| `reservations.deposits.manage` | Category deposit defaults, per-reservation deposit override, price estimate, reservation policy. |

Granted by migration to `admin` and `super-admin`; `waiter-waitress` receives view/manage/cancel only. Staff without `reservations.financials.view` never receive financial fields from the API.

## 12. Audit and notification design

- Every consequential staff action writes `admin_audit_logs` (actor, action, old/new, IP/UA) and a `reservation_status_events` row.
- Customer actions write events with `actor_type = customer`; system actions (expiry, verified payments) use `actor_type = system`.
- Notifications reuse the existing mail configuration via `ReservationNotifier` (`Mail::raw`, log/array mailer in development): request received, approved/declined, deposit required, deposit verified, confirmed, modified, cancelled, hold expired, late payment, completed. A mail failure is logged and never blocks the booking.
- No paid SMS provider is added. Upcoming-booking reminders are not implemented (no reservation scheduler was configured); the design notes this as a limitation.

## 13. Migration strategy

- Additive only: new tables, nullable new columns, one nullable relaxation (`payment_transactions.order_id`). No column or table is dropped or renamed.
- Tables are deactivated rather than deleted when history exists; foreign keys use `restrictOnDelete` for tables/areas and `nullOnDelete` for customer/organisation links.
- `down()` is driver-aware because MySQL will not drop an index a foreign key still needs.
- Rollback implication: dropping Phase 15 tables discards reservation history; `order_id` stays nullable (non-destructive). Migrations were never run against the protected production database.

## 14. Concurrency strategy

- Every availability-affecting write runs in a `DB::transaction` that first locks the single `reservation_locks` row `FOR UPDATE`, then re-checks conflicts and inserts allocations.
- This serialises booking writers (correctness-first for a single restaurant) and prevents the classic check-then-insert race.
- Duplicate submission is additionally protected by a unique `idempotency_key`; duplicate deposit callbacks by the transaction row lock plus recomputation from succeeded rows.
- MySQL 8.4 evidence is provided by forked parallel-process tests (§15). SQLite is used for fast unit/feature tests but is not presented as concurrency proof.

## 15. Test strategy

- Feature tests (SQLite): resources, availability/conflicts/buffers/expiry/cancellation, booking journey, guest token security, customer isolation, staff workflow, deposits/rounding/payment verification/idempotency/late payment, authorization matrix.
- MySQL 8.4 concurrency tests (disposable `special_delicacies_mysql_test`, forked processes): same-table race, venue-vs-table race, duplicate idempotency submission, duplicate deposit initiation, duplicate payment callback.
- Full regression suite (Phases 1–14) must remain green.
- Frontend: TypeScript build + lint, then browser verification of the public journey at desktop and mobile.

## 16. Missing business decisions (owner approval required)

| Decision | Current behaviour | Impact | Recommendation |
| --- | --- | --- | --- |
| Deposit percentage defaults | Seeder ships **0%** for every category; staff configure per category | No deposit is collected until configured; bookings auto-confirm | Owner sets category defaults; venue usually 25–50% |
| Hold duration | Provisional 30 minutes (`reservation_hold_minutes`) | Too short → failed payments; too long → blocked tables | 20–30 minutes |
| Setup/cleanup buffer | Provisional 0 minutes (`reservation_buffer_minutes`) | Back-to-back seating may be too tight | 15 minutes per side |
| Minimum advance booking | Provisional 0 minutes | Last-minute bookings accepted | 60 minutes |
| Maximum table duration | Provisional 240 minutes | Long dinners need staff override | 120–180 minutes |
| Maximum advance booking | Provisional 365 days | Far-future requests accepted | 90–180 days |
| Max venue booking length | Provisional 30 days | Very long exclusivity requests accepted | 7–14 days |
| Cancellation deadline | Provisional 24 hours for customer-initiated cancellations | Customers can cancel until 24h before | Confirm |
| Deposit forfeiture / refund policy | Not implemented; cancellation never auto-refunds | Staff must use the Phase 4C refund workflow | Owner must define |
| Guest deposit refunds | Phase 4C requires one identified payer; guest reservations have no customer account | Guest deposits cannot be refunded through the workflow until linked to a customer | Decide whether guests must be linked/registered before a refund |
| Whether a category needs approval | Configurable; venue defaults to approval, tables/areas do not | Auto-confirm vs manual review | Confirm |
| Whether customers may modify confirmed bookings | Modification is a request to staff; no direct self-service change | Safe, but staff workload | Confirm |
| Multi-day venue pricing | Single total set by staff (no per-day pricing) | Staff must price multi-day events manually | Define per-day or package pricing |
| Table combination rules | Any bookable tables may combine when capacity suffices | Could combine across areas unless an area filter is chosen | Define if cross-area combinations are allowed |
| Cross-midnight table reservations | Rejected | Late-night table bookings need staff handling | Define |
| Reminder timing | Not implemented | No automatic reminders | Confirm scheduler + timing |
| Pricing rules per category | `quote` mode until owner sets per-guest prices | Table reservations show GH₵ 0 until priced | Define table/area pricing |

No financial or operational rule was invented to complete a workflow; all provisional values are configurable settings documented above.

## 17. Implementation sequence (executed)

1. P15.1 discovery + this document.
2. P15.2 migrations/models for seating areas, table extensions, categories, locks.
3. P15.3 availability engine + conflict checks + concurrency lock.
4. P15.4/P15.5 reservation service, customer and venue workflows, multi-day allocation.
5. P15.6 pricing/deposit snapshots, staff override, audit trail.
6. P15.7 payment intent/verification/webhook integration on the shared ledger.
7. P15.8 admin/customer APIs, calendar, settings, notifications, UI.
8. P15.9 tests (SQLite + MySQL concurrency), build/lint, browser verification, completion report.

## 18. Risks and dependencies

- **Owner policy gaps** (§16) are the main blocker for production acceptance; provisional values must be approved.
- Gateway behaviour is reused, not reimplemented; live payments were not exercised (no real keys, no live transactions).
- Real-time updates are not demonstrated in the sandbox (`BROADCAST_CONNECTION=log`); the booking page revalidates on the server and staff views refresh on demand.
- The sandbox does not run `schedule:work`; expired holds are already ignored by availability, and `reservations:expire-holds` must be scheduled in the real environment.
- Single-row serialisation is intentionally conservative; if booking volume grows, move to per-resource advisory locks (`GET_LOCK`) while keeping the same conflict checks.
- Mail delivery is unverified in development (log/array mailer); the production mail configuration must be confirmed.
