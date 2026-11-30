# Phase 15.10 — Reservation Business Policy Decisions

**Scope:** finalization of the Phase 15 reservation business policies, plus the outstanding acceptance verification for Phase 15 — Reservations and Venue Booking.
**Status:** prepared for the project owner's decision. No policy value in this document is approved by being recommended here.
**Phase 16 was not started. PR #28 was not modified. Nothing was deployed.**

Legend used throughout:

| Label | Meaning |
| --- | --- |
| **IMPLEMENTED** | Supported by source and verified by an executed test or browser check in this task. |
| **CONFIGURABLE** | Already supported by the existing system; changing it needs no code. |
| **REQUIRES IMPLEMENTATION** | A genuine capability that does not exist today. |
| **OWNER DECISION REQUIRED** | A business rule that cannot be inferred from the code or the existing documents. |

---

## 0. How this document was produced

1. Read the Phase 15 design and completion report, then the actual implementation: migrations `2026_11_30_400001`–`400003`, models `Reservation*`, `SeatingArea`, services `ReservationSettings`, `ReservationPricingService`, `ReservationAvailabilityService`, `ReservationService`, `ReservationPaymentService`, `ReservationNotifier`, controllers under `Api/V1` and `Api/V1/Admin`, `routes/api.php`, `routes/console.php`.
2. Read the current configuration from the running sandbox database (`restaurant_settings` where `group = reservations`, `reservation_categories`) and from the live admin screen `/admin/reservations` → Settings.
3. Verified behaviour by running the automated suites (SQLite and disposable MySQL 8.4.13) and by driving the running application in a browser as a guest, as an authenticated customer and as two staff accounts.

Nothing in this document changes a financial or operational policy value. The provisional values shipped in `ReservationSeeder` are left exactly as they are until the owner approves replacements.

---

## 1. Current policy values (as configured today)

Read from `restaurant_settings` (`group = reservations`) and `reservation_categories` in the running environment, and confirmed on the admin screen `/admin/reservations` → Settings.

| Setting | Key | Current value | Where it is used |
| --- | --- | --- | --- |
| Hold duration | `reservation_hold_minutes` | **30** | `ReservationSettings::holdMinutes()`, `ReservationService::holdMinutesFor()` |
| Setup/cleanup buffer | `reservation_buffer_minutes` | **0** | `ReservationSettings::bufferMinutes()`, availability + allocation windows |
| Minimum advance | `reservation_min_advance_minutes` | **0** | `ReservationAvailabilityService::buildWindow()` |
| Maximum days ahead | `reservation_max_days_ahead` | **365** | `ReservationAvailabilityService::buildWindow()` |
| Minimum duration | `reservation_min_duration_minutes` | **60** | `ReservationAvailabilityService::buildWindow()` |
| Maximum duration | `reservation_max_duration_minutes` | **240** | `ReservationAvailabilityService::buildWindow()` |
| Maximum venue length | `reservation_max_venue_days` | **30** | `ReservationAvailabilityService::buildWindow()` |
| Customer cancellation deadline | `reservation_cancellation_deadline_hours` | **24** | `ReservationService::cancel()` |

| Category | Pricing mode | Per-guest price | Deposit % | Requires approval |
| --- | --- | --- | --- | --- |
| `table` (ordinary table) | `quote` | — | **0.00 %** | No |
| `seating_area` (private dining / area) | `quote` | — | **0.00 %** | No |
| `whole_venue` (whole restaurant, incl. multi-day) | `quote` | — | **0.00 %** | **Yes** |

Consequence of the current values, verified live: a table booking prices at **GH₵ 0.00**, requires **no deposit**, and is **confirmed immediately** on submission. A whole-venue booking is created as **pending** and is confirmed by staff approval. **0 % is not an approved production policy** — it is the neutral starting value chosen so the implementation would not invent a financial rule.

---

## 2. Decision summary

| # | Policy | Classification | Owner decision required |
| --- | --- | --- | --- |
| A | Deposit percentages | Category defaults **CONFIGURABLE**, per-reservation override **IMPLEMENTED**, snapshot **IMPLEMENTED** | **Yes** — the percentages themselves |
| B | Hold duration | **IMPLEMENTED** + **CONFIGURABLE** | **Yes** — confirm 30 minutes or choose another |
| C | Setup/cleanup buffers | Global + per-category at booking **IMPLEMENTED**; per-resource buffers **REQUIRES IMPLEMENTATION**; search consistency **REQUIRES IMPLEMENTATION (small)** | **Yes** — whether buffers are required at all, and their size |
| D | Cancellation, refund, forfeiture | Cancellation + release **IMPLEMENTED**; refunds via Stage 4C **IMPLEMENTED**; forfeiture **REQUIRES IMPLEMENTATION** | **Yes** — refundable/forfeitable rules |
| E | Guest deposit refund linkage | Traceability **IMPLEMENTED**; guest refund **BLOCKED** by the Stage 4C identified-payer guard | **Yes** — whether guests must be linked to an account before a refund |
| F | Multi-day venue pricing | Staff quote / quotation link **IMPLEMENTED**; per-day pricing **REQUIRES IMPLEMENTATION** | **Yes** — per-day vs negotiated total |
| G | Table-combination rules | Atomic multi-table allocation **IMPLEMENTED**; cross-area combinations allowed unless an area is chosen | **Yes** — whether cross-area combinations are allowed |

---

## 3. A — Reservation deposit percentages

### 3.1 Existing implementation and current behaviour (verified)

- Deposit is a **percentage of the reservation total**, configurable per category and per reservation. No percentage is hardcoded in controllers or frontend: `ReservationPricingService::quote()` reads `reservation_categories.deposit_percentage`, and `depositFor()` computes the amount in integer minor units.
- Every category currently defaults to **0.00 %** (`ReservationSeeder`, verified on `/admin/reservations` → Settings: 0.00 / 0.00 / 0.00).
- Deposit is **mandatory for confirmation only when it is greater than zero**: `ReservationService::create()` sets `awaiting_payment` when `deposit_minor > 0` and `confirmed` when it is 0. A positive deposit therefore blocks confirmation until a provider-verified payment arrives.
- Authorized staff (`reservations.deposits.manage`) can override the percentage on a single reservation; the override writes `reservation_deposit_changes` (old/new percentage, old/new total, old/new deposit, actor, reason) plus an `admin_audit_logs` entry. Verified in the browser: 0 % → 25 % on a live booking, drawer showed `Deposit 25%` and the history entry.
- The applied percentage is **snapshotted** on the reservation (`reservations.deposit_percentage`, `deposit_required`, `price_total`, `price_breakdown`). Later category edits do not rewrite existing bookings — covered by `ReservationDepositTest::test_the_category_default_is_snapshotted_on_the_reservation`.
- Arithmetic: `deposit = round_half_up(total_minor × percentage_minor / 10 000)`, clamped to `[0, total]`; money is stored `decimal(12,2)` and computed in pesewas through `PaymentAllocationService`. Rounding case GH₵ 33.33 at 33.33 % → GH₵ 11.11 is covered by test.

### 3.2 Source, fields, configuration

| Item | Location |
| --- | --- |
| Calculation | `backend/app/Services/ReservationPricingService.php` — `quote()`, `depositFor()`, `normalisePercentage()` |
| Snapshot on create | `backend/app/Services/ReservationService.php` — `create()` |
| Staff override + audit | `ReservationService::updateDepositPercentage()`, `updatePrice()`; model `ReservationDepositChange` |
| Category defaults | `backend/app/Http/Controllers/Api/V1/Admin/ReservationCategoryController.php` — `update()`; migration `2026_11_30_400001_create_reservation_resource_tables.php` |
| Fields | `reservation_categories.deposit_percentage` (decimal 5,2), `.pricing_mode`, `.price_per_guest`, `.requires_approval`; `reservations.deposit_percentage`, `.deposit_required`, `.price_total`, `.price_breakdown`, `.amount_paid` |
| Seeded values | `backend/database/seeders/ReservationSeeder.php` (0.00 %, `quote` mode, venue requires approval) |

### 3.3 Recommendation (not approval)

| Category | Recommended deposit | Rationale |
| --- | --- | --- |
| Ordinary table reservation | **0 % or a small fixed amount** (e.g. GH₵ 0–50 equivalent per booking) | Keeps casual dining frictionless. 0 % means no commitment and no no-show cost; a small fixed deposit protects prime slots. A **fixed amount is not implemented** — today only a percentage of the total is supported, and a `quote`-priced table booking has a total of GH₵ 0, so any percentage of it is also GH₵ 0. |
| Private dining / exclusive area | **20–25 %** | Area bookings remove capacity from general sale; a deposit offsets a late cancellation. |
| Whole-restaurant booking | **25–50 %** | Exclusive use displaces all covers for the period. |
| Multi-day venue booking | **50 %**, or 25 % on approval with the balance before the event | Multi-day exclusivity is the highest commercial exposure. **Staged/staged-balance deposits are not implemented**: a reservation holds one deposit snapshot. |

### 3.4 Financial and operational implications

- **A percentage of a zero total is zero.** While every category stays in `quote` pricing mode with no per-guest price, setting a deposit percentage alone collects nothing. A working deposit policy therefore also requires either `pricing_mode = per_guest` with a price, or staff setting a price on each booking (verified: switching the table category to per-guest GH₵ 100 with 20 % produced a GH₵ 40 deposit and a live 30-minute hold).
- Deposits are recorded as `payment_transactions` rows with `payment_purpose = reservation_deposit` and `reservation_id` set, in the **existing** ledger (`order_id` nullable). They are not customer credit and do not create Stage 4B credit entries; the balance is recomputed from succeeded reservation-deposit rows only.
- Confirmation timing changes with the deposit: with 0 % a booking is confirmed at submission; with a positive percentage the slot is held for the hold duration and only a provider-verified payment confirms it. This affects staffing of the approval queue and the no-show exposure.
- Refund exposure: every collected deposit is a liability that must be refunded through the Stage 4C workflow (see §6). Guest bookings currently cannot be refunded at all until linked to a customer (see §7).

### 3.5 Implementation changes required

**None** for the percentage mechanism — it is implemented, configurable and audited.
**REQUIRES IMPLEMENTATION** if the owner wants (a) a flat-amount deposit instead of / in addition to a percentage, or (b) staged deposits for multi-day events.

### 3.6 Exact owner decision required

1. The deposit percentage for **ordinary table**, **private dining / area**, **whole venue**, and **multi-day venue** bookings.
2. Whether a deposit is **mandatory** for each of those (i.e. whether a 0 % category may remain in production).
3. Whether ordinary table reservations should instead carry a **flat deposit amount** (a new capability).
4. Whether multi-day events may use **staged deposits** (a new capability) or a single percentage.

---

## 4. B — Reservation hold duration

### 4.1 Existing implementation and current behaviour (verified)

- Hold duration is **30 minutes** (`reservation_hold_minutes`), configurable on the admin Settings tab; a category may override it through `reservation_categories.hold_minutes` (`ReservationService::holdMinutesFor()` → category value, else global setting).
- A hold exists only for `awaiting_payment` reservations and is stamped as `reservations.hold_expires_at`.
- **Release is status-derived, not a deletion**: a reservation blocks resources only when `confirmed`, `completed`, or `awaiting_payment` with an unexpired hold (`Reservation::scopeBlocking()`, `ReservationAvailabilityService::blockedResources()`). An expired hold therefore stops blocking **immediately**, even if the sweep has not run.
- `reservations:expire-holds` (`app/Console/Commands/ExpireReservationHolds.php` → `ReservationService::expireHolds()`) marks the reservation `expired`, writes a `hold_expired` status event, notifies the customer, and is idempotent (it re-locks each row and re-checks status). It is scheduled `everyMinute()->withoutOverlapping()` in `routes/console.php`.
- **Payment near/after expiry**: `ReservationPaymentService::applyVerified()` locks the transaction and the reservation; it confirms only when the hold is still in the future and the verified amount covers the deposit. A payment after expiry is **recorded but never auto-confirms**: the reservation becomes `expired`, a `late_payment` event is raised and staff and customer are notified. Money is never lost or double-counted.
- **Concurrent payment and expiry**: both paths take `lockForUpdate()` on the reservation inside a transaction, and every availability-affecting write first locks the single `reservation_locks` row. Verified on MySQL 8.4.13 with forked parallel processes (`ReservationConcurrencyTest`): 5 tests / 12 assertions pass, including duplicate payment callbacks crediting the deposit once.
- **Live hold evidence in this task**: booking `RSV-261130-XUDPCK` (GH₵ 200 total, 20 % → GH₵ 40 deposit) was created as `awaiting_payment` with `hold_expires_at = 23:16` and the customer status page showed “Your table is temporarily held until 23:16. Pay the deposit to confirm it.” The hold was then moved into the past for that test record only: availability reported the table **available again immediately**, `reservations:expire-holds` reported “Expired 1 reservation hold(s)”, the record became `expired` with a `hold_expired` event, and availability still reported the table available. The record was deleted afterwards.

### 4.2 Source, fields, configuration

| Item | Location |
| --- | --- |
| Setting read | `ReservationSettings::holdMinutes()` (`reservation_hold_minutes`) |
| Hold stamping | `ReservationService::create()`, `approve()` |
| Sweep | `ExpireReservationHolds`, `ReservationService::expireHolds()`; schedule in `routes/console.php` |
| Blocking rule | `Reservation::scopeBlocking()`, `Reservation::holdIsLive()` |
| Late payment | `ReservationPaymentService::applyVerified()` |
| Fields | `reservations.hold_expires_at`, `.expired_at`, `.status`; `reservation_categories.hold_minutes` |

### 4.3 Recommendation

Keep **30 minutes** as the default (it is already the shipped value and the acceptance evidence above is based on it), with a category override only if venue payments need longer. Do not lengthen the hold without a payment step, because a long hold removes inventory from sale.

### 4.4 Financial and operational implications

- Too short: a customer who is paying can lose the slot between checkout and provider confirmation. The late-payment path records the money but requires staff to reallocate or refund manually.
- Too long: prime slots sit unavailable while nobody pays.
- The sweep must run in production (`schedule:work` / cron). The sandbox does not run a scheduler; availability is still correct because the blocking rule is status-derived, but `expired` records and notifications depend on the command running.

### 4.5 Implementation changes required

**None.**

### 4.6 Exact owner decision required

Confirm **30 minutes**, or state the duration (and any per-category override) to configure.

---

## 5. C — Setup and cleanup buffers

### 5.1 Existing implementation and current behaviour (verified)

- Buffers **are supported**. The global `reservation_buffer_minutes` is **0** today.
- At creation, the buffer used is `reservation_categories.buffer_minutes ?? reservation_buffer_minutes` (`ReservationService::create()`), and the stored allocation window is `[starts_at − buffer, ends_at + buffer]` with `buffer_before_minutes` / `buffer_after_minutes` recorded on `reservation_allocations`. Conflict detection is a plain interval overlap on that buffered window.
- Verified by `ReservationAvailabilityTest::test_setup_and_cleanup_buffer_is_enforced()`.
- Effect by resource type: a table allocation is buffered per table; an area allocation is buffered for the whole area; a **venue** allocation is a single buffered row covering the entire period (so a multi-day venue booking blocks the venue, every table and every area for the full buffered window); multi-table reservations buffer each table independently.
- **Inconsistency found (minor, not fixed):** the availability *search* (`ReservationAvailabilityService::search()`, `stillAvailable()`) always applies the **global** buffer, while *creation* applies the category buffer when one is set. A category buffer larger than the global buffer can therefore make a slot look free in search and then be rejected on submission with a conflict error. The submission check is authoritative, so no double booking is possible — the customer simply sees a late conflict.

### 5.2 Source, fields, configuration

| Item | Location |
| --- | --- |
| Setting | `ReservationSettings::bufferMinutes()`, `publicPolicy()` |
| Applied at creation | `ReservationService::create()` (line ~101), `writeAllocations()` |
| Applied in search | `ReservationAvailabilityService::search()`, `stillAvailable()`, `buildWindow()` |
| Fields | `restaurant_settings.reservation_buffer_minutes`; `reservation_categories.buffer_minutes`; `reservation_allocations.buffer_before_minutes`, `.buffer_after_minutes`, `.starts_at`, `.ends_at` |

### 5.3 Recommendation

- Tables: keep **0** for now unless the operation actually needs turnover time. If it does, **15 minutes per side** is a common restaurant default.
- Areas and venue: buffers matter most for events (setup/cleanup). Recommend configuring them **per category** (`seating_area`, `whole_venue`) rather than globally, so ordinary tables are not shortened unnecessarily.
- Per-**resource** buffers (per table / per area) are **REQUIRES IMPLEMENTATION** — there is no field for it.

### 5.4 Financial and operational implications

Every buffered minute is unsellable inventory: a 15-minute buffer on both sides removes 30 minutes per booking from each table, which reduces covers on peak evenings. Buffers reduce turnaround risk and staff stress but directly reduce capacity.

### 5.5 Implementation changes required

- **REQUIRES IMPLEMENTATION (small):** make availability search use the same buffer as creation (category buffer when set, else global) so search results match submission.
- **REQUIRES IMPLEMENTATION:** per-resource (per table / per area) buffers, if the owner wants different turnover times by table.

### 5.6 Exact owner decision required

1. Whether buffers are required at all, and at what size, **per category**.
2. Whether buffers should be configurable **per resource** (requires implementation).
3. Whether the search/creation buffer inconsistency should be corrected now (recommended: yes, before production).

---

## 6. D — Cancellation, refund and forfeiture

### 6.1 Existing implementation and current behaviour (verified)

- **Who can cancel:** staff with `reservations.cancel` can cancel at any time from `pending`, `awaiting_payment` or `confirmed`. Customers can cancel **their own** reservations from `pending`, `awaiting_payment` or `confirmed`; for `confirmed` bookings the configured **24-hour** deadline is enforced (`ReservationService::cancel()`, `$enforceCustomerDeadline`). Verified in the browser: a signed-in customer cancelled her confirmed booking and the page reported “Your reservation has been cancelled.”
- **No staff approval is required** for a customer cancellation.
- **Resource release** is immediate and automatic: blocking is derived from status, so a cancelled reservation stops blocking at once. Verified by test and in the browser (a second booking for the same table and window succeeded after cancellation).
- **Refunds are not automatic.** No refund, credit note or forfeiture is created by a cancellation. The deposit stays recorded as a succeeded reservation-deposit transaction.
- **Refund path:** the existing **Stage 4C** refund workflow (`RefundRequest`, `RefundEvent`, `GatewayPaymentService::initiateRefund`) lists reservation deposits among eligible payments; `Stage4bcCrossStageInvariantTest::test_refund_reservation_interacts_with_allocations_and_credit` passes. No second refund system exists.
- **Forfeiture / cancellation fees are not implemented** — there is no field, ledger entry or policy setting for keeping part of a deposit.

### 6.2 Source, fields, configuration

| Item | Location |
| --- | --- |
| Cancellation | `ReservationService::cancel()`; `ReservationController::cancel()`, `CustomerReservationController::cancel()`, `AdminReservationController::cancel()` |
| Deadline | `ReservationSettings::cancellationDeadlineHours()` (`reservation_cancellation_deadline_hours`, 24) |
| Events | `reservation_status_events` (`cancelled`), `admin_audit_logs` |
| Refund reuse | `RefundController`, `RefundService`, `GatewayPaymentService::initiateRefund` (Stage 4C) |
| Fields | `reservations.status`, `.cancelled_at`, `.cancellation_reason`, `.amount_paid`, `.deposit_required` |

### 6.3 Recommendation

- Keep customer self-service cancellation with a **24–48 hour** deadline for table bookings and a **72-hour** deadline for venue bookings (a venue-specific deadline is **REQUIRES IMPLEMENTATION** — today one global deadline applies).
- Deposit refundable in full when cancelled before the deadline; refund handled by staff through Stage 4C.
- For late cancellation / no-show, the owner must decide between **full refund**, **partial forfeiture** and **no refund**. Forfeiture is **REQUIRES IMPLEMENTATION**; until it exists, the only safe behaviour is what the system does today: record the money, take no automatic financial action, and let staff decide.

### 6.4 Financial and operational implications

Automatic refunds would move real money without human review; automatic forfeiture would book revenue the customer may dispute. Both are irreversible financial behaviours and are deliberately absent. Until a policy exists, cancellations leave deposits in the ledger as collected funds that staff must refund or retain manually through the approved workflow.

### 6.5 Implementation changes required

- **REQUIRES IMPLEMENTATION:** forfeiture / cancellation fee (ledger + policy + audit), if the owner wants it.
- **REQUIRES IMPLEMENTATION:** a venue-specific cancellation deadline, if venue terms differ from table terms.

### 6.6 Exact owner decision required

1. Is a deposit **refundable**, and until when, for tables vs venue bookings?
2. Is a **cancellation fee or forfeiture** wanted (requires implementation), and at what amount/percentage?
3. Is **no-show** treated the same as late cancellation?
4. Confirm the customer cancellation deadline(s).

---

## 7. E — Guest deposit refund linkage

### 7.1 Existing implementation and current behaviour (verified)

- A reservation links to a payment through `payment_transactions.reservation_id` (nullable, `nullOnDelete`) with `payment_purpose = reservation_deposit`; the ledger row carries `transaction_reference`, `provider_reference`, `amount`, `currency`, `status`, `verified_at`.
- A signed-in booking also stores `reservations.customer_id`; a guest booking leaves it null and instead issues a **one-time access token** whose SHA-256 hash is stored in `reservations.access_token_hash`. The plaintext token is returned once to the browser and kept in `sessionStorage` for that reference.
- **Original gateway transaction is traceable**: the transaction row is created at deposit initiation and updated by server-side verification; the provider reference is retained.
- **Refund processing reuses Stage 4C**, which requires exactly one identified payer. A **guest** reservation has no customer record, so its deposit **cannot** be passed through that workflow today. This is the documented blocker, not a second refund path.
- **Guest tokens grant no financial operations**: the public endpoints are `POST /reservations/{reference}/deposit` and `POST /reservations/{reference}/payment/verify`, both scoped to the token's own reservation; there is no refund, cancellation-fee or ledger endpoint reachable with a guest token. Verified: a wrong token returns 404, no token returns 403/404, and the response never contains the contact details of another booking.
- **Refund status is verified server-side**: deposit confirmation requires the provider to report paid status with the exact reference, `GHS` and exact minor-unit amount; a frontend redirect alone confirms nothing.
- **Duplicate refunds / duplicate credits are prevented**: `applyVerified()` recomputes `amount_paid` from all succeeded reservation-deposit rows under a row lock, so replayed callbacks and duplicate verify calls credit once (verified in SQLite and MySQL concurrency tests). Refund duplication is controlled by the existing Stage 4C refund state machine.
- **Cross-customer isolation verified**: an authenticated customer's own list returned 200 and contained her booking; the same session requesting another customer's reservation returned **404** with no data leakage.

### 7.2 Source, fields, configuration

| Item | Location |
| --- | --- |
| Guest token | `ReservationService::create()` (hash stored), `findByReferenceAndToken()`, `ReservationPresenter` |
| Deposit init/verify | `ReservationPaymentService::initiate()`, `verify()`, `applyVerified()`, `markFailed()` |
| Provider calls | `GatewayPaymentService::initializeReservationDeposit()`, `verifyReservationDepositCharge()`, webhook branches |
| Refund reuse | Stage 4C `RefundController` / `RefundService` (identified-payer guard) |
| Fields | `payment_transactions.reservation_id`, `.transaction_reference`, `.provider_reference`, `.status`, `.amount`, `.currency`, `.verified_at`; `reservations.access_token_hash`, `.customer_id`, `.amount_paid`, `.payment_status` |

### 7.3 Recommendation

Require a **customer account link before a guest deposit becomes refundable**, and implement a controlled way to establish that link — for example staff attaching a guest booking to an existing customer record (matched by verified email or phone) before submitting a Stage 4C refund. Until then, the safe operational rule is: guest deposits are refundable only after the booking is linked, and staff must not promise instant refunds to guests.

### 7.4 Financial and operational implications

A guest deposit that cannot be refunded is a customer-service and compliance exposure. Linking is preferable to a bespoke guest-refund path because it keeps one refund state machine, one ledger and one approval trail.

### 7.5 Implementation changes required

**REQUIRES IMPLEMENTATION:** a staff action to link a guest reservation to a customer account (audited), so the existing Stage 4C refund workflow can process the deposit. No new refund system should be created.

### 7.6 Exact owner decision required

1. Must a guest be linked to a customer account before any deposit refund? (Recommended: yes.)
2. If not, which approved mechanism may refund a guest deposit without duplicating Stage 4C?

---

## 8. F — Multi-day venue pricing

### 8.1 Existing implementation and current behaviour (verified)

- A venue booking stores `starts_at` / `ends_at` and **one** allocation covering the whole period (`resource_type = venue`), so every affected date is blocked. Maximum length is `reservation_max_venue_days` (30). Verified by `ReservationAvailabilityTest::test_multi_day_venue_booking_covers_every_affected_date()` and in the browser (a 20–22 Dec venue request was approved and shown as `20 Dec, 11:00 – 22 Dec, 22:00 · 40 guests`).
- **Pricing**: venue categories ship in `quote` mode, so the total is **0** until authorized staff set a price (`ReservationService::updatePrice()` → `reservations.price_total` + `price_breakdown`, audited in `reservation_deposit_changes` / `admin_audit_logs`). Verified in the browser: the venue drawer exposes a price estimate and the resulting financial block.
- **Quotation link**: `reservations.quotation_id` references the existing `commercial_documents` table (`nullOnDelete`), so a venue quote/invoice can be issued through the approved commercial-document architecture and attached to the booking.
- **No per-day pricing exists**: there is no day rate, no day count multiplier and no per-day breakdown. `price_breakdown` records the pricing mode, category, party size and per-guest price only.

### 8.2 Source, fields, configuration

| Item | Location |
| --- | --- |
| Window + max days | `ReservationAvailabilityService::buildWindow()` |
| Pricing | `ReservationPricingService::quote()`, `ReservationService::updatePrice()` |
| Quotation link | `reservations.quotation_id` → `commercial_documents`; `Reservation::quotation()` |
| Fields | `reservations.price_total`, `.price_breakdown`, `.quotation_id`, `.starts_at`, `.ends_at`, `.is_multi_day` (accessor) |

### 8.3 Recommendation

Keep the **negotiated total set by staff** as the production method for venue and multi-day bookings, with the commercial-document quotation as the record of what was agreed. This is the safest option because it reuses the approved quotation architecture and does not invent a formula. If the owner wants a per-day rate, implement it as a category-level day rate that **pre-fills** the staff estimate rather than replacing it — staff must still be able to override the final figure.

### 8.4 Financial and operational implications

A negotiated total keeps pricing flexible for events but depends on staff discipline: nothing forces a price to be set before approval, and a 0-total venue booking can be confirmed. A per-day formula makes quoting predictable but cannot express setup days, minimum spends, or mid-event discounts.

### 8.5 Implementation changes required

**REQUIRES IMPLEMENTATION** only if the owner wants per-day pricing (day rate field, day count, breakdown lines, tests). The quotation-based and staff-total paths need no change.

### 8.6 Exact owner decision required

1. Multi-day venue pricing: **negotiated total** (current), **per-day rate**, or **quotation-driven**?
2. Must a price be set **before** a venue booking can be approved/confirmed (currently it is not required)?

---

## 9. G — Table-combination rules

### 9.1 Existing implementation and current behaviour (verified)

- **Multiple tables per reservation are supported**: `table_ids[]` on submission, stored as one `reservation_allocations` row per table.
- **Selection is staff- or customer-driven, with a server suggestion**: availability returns best-fit suggestions (smallest single table that fits, otherwise a smallest-first combination), and the backend **revalidates the complete allocation atomically** at submission (`ReservationService::resolveTables()`, `assertAvailable()`, `writeAllocations()`).
- **Capacity**: combined capacity must be ≥ party size; each table must be active, booking-eligible, and in an active bookable area. Verified by `ReservationAvailabilityTest::test_multiple_tables_are_validated_as_one_atomic_allocation()` and `test_insufficient_combined_capacity_is_rejected()`.
- **Overlap prevention**: all resources are checked inside a transaction that first locks `reservation_locks`; the multi-table set is validated as a whole, so a partial allocation cannot be written. MySQL 8.4.13 forked-process tests prove exactly one winner in a same-table race and in a venue-vs-table race.
- **Whole-venue blocks everything**: a venue allocation conflicts with every table, area and other venue allocation in both directions. Verified by `test_whole_venue_exclusivity_blocks_every_other_allocation()` and `test_approved_whole_venue_booking_blocks_tables_and_other_venues()`.
- **Reallocation**: staff with `reservations.manage` replace the table set from the drawer; the same conflict checks re-run inside the lock, and the change is recorded as a `reallocated` event. Verified in the browser: a confirmed booking was reallocated from `Garden T-A2` to `Garden T-A1, Garden T-A2` and the drawer and history reflected it.
- **Cross-area combinations**: allowed when no area preference is chosen (any bookable tables may combine); if an area **is** chosen, every table must belong to it (`resolveTables()`).

### 9.2 Source, fields, configuration

| Item | Location |
| --- | --- |
| Resolution + capacity | `ReservationService::resolveTables()`, `resolveArea()` |
| Conflict check | `ReservationService::assertAvailable()`, `ReservationAvailabilityService::blockedResources()`, `tableIsBlocked()`, `areaIsBlocked()` |
| Suggestions | `ReservationAvailabilityService::suggestions()` |
| Allocation rows | `reservation_allocations` (`resource_type`, `restaurant_table_id`, `seating_area_id`, buffered window) |
| Reallocation | `ReservationService::reallocateTables()`; `AdminReservationController::updateTables()` |
| Fields | `restaurant_tables.booking_eligible`, `.seating_area_id`, `.is_active`; `seating_areas.is_bookable`, `.capacity` |

### 9.3 Recommendation

Keep the current server-authoritative engine unchanged. Adopt a **manageable combination policy**: combine tables only within the same seating area, and require the customer to choose an area (or let staff combine across areas deliberately) so a booking never silently spans the room. This is a policy choice expressed through the existing area filter — no engine change is required to enforce it for customer self-service.

### 9.4 Financial and operational implications

Cross-area combinations can displace two service teams and confuse floor plans; same-area combinations keep service coherent. Every combined table removes individual covers, so the combination policy affects capacity and turnover as much as pricing does.

### 9.5 Implementation changes required

**None** to the conflict engine. If the owner wants cross-area combinations **forbidden outright**, that is a small validation change in `resolveTables()`; today it is enforced only when an area is supplied.

### 9.6 Exact owner decision required

1. May a single reservation combine tables **across seating areas**?
2. Should an area preference be **required** for multi-table bookings?
3. Who may combine tables — customers self-service, staff only, or both (current: both)?

---

## 10. Configuration changes made in this task

**No business-policy value was changed.** The provisional settings (30-minute hold, 0-minute buffer, 0 % deposits, `quote` pricing, 24-hour cancellation deadline) remain exactly as they were, because each of them is an owner decision.

One **defect** was found and fixed during acceptance; it is not a policy value:

- **Defect:** a fresh install (`php artisan migrate` followed by `php artisan db:seed`, which is exactly what the environment's `setup` service runs) **removed the Phase 15 reservation permissions** from the `admin` and `waiter-waitress` roles. `RoleAndPermissionSeeder` re-syncs each role to its own hard-coded list, and that list did not contain `reservations.*`; only `super-admin` (which receives every permission in the database) kept them. In the running environment a waiter therefore received `403` on the whole reservation module, contradicting the approved permission matrix.
- **Fix:** the seven Phase 15 permissions were added to the seeder catalogue and `reservations.view`, `reservations.manage`, `reservations.cancel` to the waiter role, matching the Phase 15 migration and the design's permission matrix. Super-admin is unchanged (still every permission); admin receives the full reservation set through the existing filter.
- **Regression test added:** `ReservationAuthorizationTest::test_the_shipped_role_seeder_keeps_the_reservation_permission_matrix()`.
- **Verified after the fix** (SQLite suite and the running application): waiter `GET /admin/reservations` → `200` with financial fields stripped, `GET /admin/reservations/settings` → `200`, `PUT /admin/reservations/settings` → `403`, `PUT /admin/reservations/{id}/deposit` → `403`, `POST /admin/seating-areas` → `403`. In the browser the waiter could open the list and a reservation drawer but saw **no** financial block and **no** deposit-override controls.

Any future policy change must follow the same rule: configure it through `restaurant_settings` / `reservation_categories` (or a documented, additive migration), never hardcode it in a controller or a frontend component.

---

## 11. Evidence appendix

### 11.1 Test runs performed in this task

| Run | Command (inside the `api` service) | Result |
| --- | --- | --- |
| Full SQLite suite | `php artisan test` | **735 passed, 5 skipped, 4,256 assertions** on the final run (the 5 skips are the MySQL-only concurrency tests; the baseline before the seeder fix and its regression test was 734 / 4,248) |
| Reservation feature suite | `php artisan test --filter=Reservation` | 49 tests, 205 assertions, 0 failures |
| MySQL concurrency | `BASE44_MYSQL_TEST_DATABASE=special_delicacies_mysql_test php artisan test -c phpunit.mysql.xml --testsuite Feature --filter=ReservationConcurrencyTest` | **5 passed, 12 assertions** |
| MySQL hold / late payment | `… -c phpunit.mysql.xml --filter="expired_hold\|late_payment\|verified_deposit_confirms"` | **3 passed, 24 assertions** |
| Reservation authorization | `php artisan test --filter=ReservationAuthorizationTest` | **7 passed, 31 assertions** (includes the new seeder regression test) |

Database engine for the concurrency and hold runs: **MySQL 8.4.13** (`mysql:8.4`), disposable database `special_delicacies_mysql_test`. SQLite results are never presented as concurrency evidence.

### 11.2 Browser checks performed in this task

Preview browser against the sandbox stack (`web` on host port 3000, `api` on 8000), desktop preset and the mobile preset, plus the platform's replayed preview session.

| Check | Result |
| --- | --- |
| Staff sign-in, seating area + two bookable tables created through the UI | pass |
| `/admin/reservations` list, stats, calendar tab (day-grouped entries), settings tab | pass |
| Settings tab shows 30 / 0 / 0 / 365 / 60 / 240 / 30 / 24 and 0.00 % for all three categories | pass |
| Approve a pending whole-venue request (submitted → pending → approved → confirmed) | pass |
| Deposit override 0 % → 25 % with reason; history recorded | pass |
| Table reallocation from the drawer | pass |
| Waiter: list and drawer open, no financial block, no deposit override, settings read-only | pass |
| Waiter API denials: settings write, deposit write, seating-area create (all `403`) | pass |
| Authenticated customer: own list, detail, status, deposit status, modification request, cancellation | pass |
| Cross-customer access to another customer's reservation (`404`, no data leak); guest access without/with a wrong token | pass |
| Hold: created as `awaiting_payment` with a 30-minute deadline, status page shows the hold (not a confirmation) | pass |
| Hold expiry: forced expiry → table available immediately → sweep marks `expired` with a `hold_expired` event | pass |
| Mobile: no horizontal overflow on the public, customer and admin reservation screens | pass |
| Console errors during the reservation flows | none |

All records created for these checks (five reservations, their allocations, events, deposit changes and payment rows, one customer, two tables, one seating area) were deleted afterwards; the reservation tables are back to their pre-task state and the category configuration was restored to `quote` / 0.00 %.

### 11.3 What this task did **not** verify

- **Real gateway payments** — no Paystack/Hubtel/Korapay credentials exist in this environment. Deposit initiation, verification, failure, amount mismatch, duplicate callback and late payment are covered by automated tests using `Http::fake` provider responses; no real transaction was created and no provider sandbox was called.
- **Real-time delivery** — the sandbox runs `BROADCAST_CONNECTION=log` and **no reservation broadcast events exist at all** (there are no `Reservation*` classes under `app/Events` and no `broadcast()`/`event()` calls in the reservation services). Reservation screens refresh on demand. Reported as NOT VERIFIED / NOT IMPLEMENTED.
- **Notification delivery** — messages are composed through `Mail::raw` and written by the `log` mailer (the application log contains the composed reservation messages). No email or SMS left the sandbox, and no notification records are stored in the database.
- **Scheduler in production** — `reservations:expire-holds` is scheduled every minute in `routes/console.php`, but the sandbox does not run `schedule:work`; the command was executed manually for the evidence above.
- **Theme variants** — the reservation screens use the existing design tokens; dark and system themes were not separately captured in this task.

### 11.4 Open owner decisions

1. Deposit percentages for tables, private dining/areas, whole venue and multi-day bookings, and whether a deposit is mandatory for each (§3.6).
2. Whether ordinary tables should carry a flat deposit amount (requires implementation) and whether multi-day events may use staged deposits (requires implementation).
3. Hold duration — confirm 30 minutes or specify another value (§4.6).
4. Buffers: whether required, their size per category, whether per-resource buffers are needed, and whether to fix the search/creation buffer inconsistency first (§5.6).
5. Refundable/forfeitable cancellation rules, no-show treatment, and the cancellation deadline(s) (§6.6).
6. Whether a guest must be linked to a customer account before a deposit refund, and the mechanism for that link (§7.6).
7. Multi-day venue pricing method, and whether a price must be set before approval (§8.6).
8. Whether table combinations may span seating areas, and whether an area preference is mandatory (§9.6).

**No policy in this document is approved by this document.** The completion report (`docs/PHASE-15-RESERVATIONS-AND-VENUE-BOOKING-COMPLETION-REPORT.md`) records the technical acceptance status that accompanies these decisions.
