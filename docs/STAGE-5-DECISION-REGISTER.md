# Stage 5 — Decision Register

**Project:** Special Delicacies
**Scope:** Phase 11B.2 Stage 5 (Bookings, Reservations and Future Module Integration)
**Opened:** 28 November 2026
**Owner:** Project owner (final authority on business policy and stage acceptance)

Each entry records a decision that Stage 5 cannot make on its own. Nothing below is treated as approved until its status reads `DECIDED`; every `OPEN` entry still stops the work it blocks rather than inventing a policy.

**Status values:** `OPEN` (blocking), `OPEN (non-blocking)`, `DECIDED` (recorded with date and owner answer).

---

## D-1 — Refund policy and refund workflow

**Status:** OPEN — blocks Stage 5.6 and the refund portions of 5.8/5.9.

**What was verified:** No refund table, model, service, endpoint, permission, or UI exists. `refunded` is only a `payment_transactions.status` value counted by `FinancialController` reporting. No credit-note functionality exists. Cancellation policy (windows, forfeiture, partial refunds) is not defined anywhere in the repository.

**Why it blocks:** Stage 5.6 requires cancellation refunds to "use the existing refund workflow and permissions", and Stage 5.9 requires audit of "refund initiation and outcome". There is nothing to integrate with, and the mandate forbids inventing a financial policy.

**Options**
- **A (recommended):** Stage 5 delivers cancellation that preserves records and *requests* a refund, with no money movement. A refund record, permission and workflow are authorised as a separate additive piece of work (Stage 5.6b or Stage 6), after the owner defines the cancellation/refund policy.
- **B:** Stage 5 includes a minimal additive refund record (status, amount, actor, reason, provider reference) with `financials.reservation_refunds.initiate`, still requiring manual execution in the gateway dashboard — no automatic refunds.
- **C:** No refund handling in Stage 5; staff resolve cancellations outside the system and the reservation only records the cancellation.

**Decision needed:** which option, plus the cancellation/refund policy (deposit refundable until when, partial retention, approval authority).

---

## D-2 — Reservation deposit percentages

**Status:** OPEN — blocks Stage 5.5 configuration and any reservation that requires a deposit.

**What was verified:** No deposit percentage, amount, or policy is stored or configured anywhere in the application.

**Decision needed:** the three default percentages required by Stage 5.5A:
1. Single-table reservations — ____ %
2. Multiple-table reservations — ____ %
3. Exclusive venue reservations — ____ %

Also: whether any category is exempt from a deposit (0 %), and whether a minimum/maximum absolute deposit amount applies.

**Behaviour until decided:** the deposit-settings table ships empty, and confirmation of a deposit-bearing reservation is refused with an explicit "deposit configuration missing" error, as the mandate requires. No placeholder percentage will be seeded.

---

## D-3 — Quotation-derived reservations

**Status:** OPEN (non-blocking for 5.1–5.4).

**What was verified:** `commercial_documents` has no deposit field, deposit percentage, or deposit schedule. `terms` and `notes` are free text.

**Decision needed:**
1. Confirm that a reservation created from an approved quotation uses `commercial_documents.total` as the booking value. (Recommended: yes.)
2. Confirm that the deposit percentage comes from the category default / staff override, and that no deposit term is parsed out of free-text `terms`. (Recommended: yes — parsing prose would create an unauditable financial term.)
3. Confirm that no second financial obligation is created when a quotation already exists (the reservation references the document; it does not duplicate it).

---

## D-4 — Temporary holds

**Status:** OPEN (non-blocking for 5.1–5.3).

**What was verified:** nothing in the application models temporary capacity holds.

**Decision needed:** whether an `awaiting_deposit` reservation should hold its tables/venue for a limited period.
- **A (recommended for v1):** no holds. Capacity is consumed only by persisted allocations created at approval; an unpaid request never permanently blocks a resource, and staff can release allocations manually.
- **B:** holds with an explicit expiry (single nullable `hold_expires_at` on the reservation plus a scheduled expiry command), after which allocations are released and the reservation moves to `expired`.

If B: the hold duration per category, and whether staff may extend it.

---

## D-5A — Shared table architecture

**Status:** APPROVED — 28 November 2026 (project-owner instruction authorising Stages 5.1 and 5.2).

**Decision:** The existing `restaurant_tables` model is extended directly and remains the central physical-table record for both dine-in QR ordering and reservations. No separate physical-table registry is created.

**Implementation:** additive nullable/defaulted columns only (`venue_id`, `table_type`, `operational_status`, `reservation_eligible`, `seating_configuration`, `admin_notes`). Existing identifiers, `table_number` global uniqueness, `capacity`, `is_active`, QR codes and order relationships are unchanged. Reservation allocations reference `restaurant_tables` rows directly.

## D-5B — Active dine-in order occupancy

**Status:** APPROVED — 28 November 2026 (project-owner instruction authorising Stages 5.1 and 5.2).

**Decision:** An active dine-in order blocks reservation allocation of its physical table for an overlapping occupancy period, until the order reaches a completed or cancelled state. An estimated dining duration must never end occupancy.

**Implementation (foundation only):** authoritative active statuses are recorded as `Order::ACTIVE_STATUSES` (`pending`, `confirmed`, `preparing`, `ready`, `out_for_delivery`, `delivered`); terminal statuses are `Order::TERMINAL_STATUSES` (`completed`, `cancelled`). `RestaurantTable::hasActiveDineInOrder()` exposes the read-only occupancy signal. Stage 5.1/5.2 additionally refuse to take a table out of reservation service while it holds an active dine-in order. The blocking/allocation enforcement itself belongs to the Stage 5.3 availability engine, which must apply it inside a transaction with row locking.

**Superseded:** the earlier open questions in this register (separate registry vs extension; whether live orders block availability; per-venue table-number uniqueness). The owner resolved the first two by approving D-5A/D-5B. Table `table_number` remains globally unique in Stages 5.1/5.2 to avoid changing existing QR behaviour.

**Implemented in Stage 5.3:** `ReservationAvailabilityService` excludes any table holding an active dine-in order and reports `dine_in_occupancy`; `ReservationAllocationGuard` re-checks the same condition inside the allocating transaction with a `FOR UPDATE` read. Elapsed time never releases the block — only `completed` or `cancelled` does. No override or API bypass exists. The remaining scoping question is recorded as D-5C.

---

## D-5C — Availability engine modelling assumptions

**Status:** OPEN (non-blocking) — Stage 5.3 is implemented on the assumptions below; the owner should confirm or amend them.

Stage 5.3 could not derive these from existing code or from D-5A/D-5B, so it chose the conservative reading and documented it rather than inventing a business policy silently.

**1. Dine-in occupancy is scoped to its service date.**
A dine-in order carries no scheduled end. The engine treats an active order as occupying its table for the remainder of the venue-local date on which it was placed: it blocks any request for that table on that date and does not block requests for later dates. The alternative — blocking every future period while the order stays open — would make a table unbookable indefinitely because one guest has not been marked completed.

**Decision needed:** confirm the service-date scoping, or define a different occupancy window (for example, until the venue closes).

**2. Venues without operating hours are not bookable.**
If no `venue_operating_hours` row exists for the requested weekday, availability returns `operating_hours_not_configured` rather than assuming the venue is open all day. This is fail-closed: staff see an explicit configuration gap instead of a booking the venue cannot honour.

**Decision needed:** confirm fail-closed, or state the default service window a venue should inherit when none is configured.

**3. Provisional reservations hold their tables.**
`requested`, `under_review` and `confirmed` reservations (`Reservation::OCCUPYING_STATUSES`) block the period they were allocated; `cancelled`, `completed` and `no_show` (`Reservation::TERMINAL_STATUSES`) do not. This prevents a provisional request from being double-booked while staff evaluate it.

**Decision needed:** confirm that an unconfirmed `requested` reservation should hold the table, or state that only `confirmed` reservations occupy.

**4. New permission.**
`reservations.availability.view` was registered as a distinct capability (granted to `admin` and `super-admin`) rather than reusing `venues.view`, because it reports live table occupancy and will be needed by front-desk staff in Stage 5.4 without granting venue configuration rights.

**Decision needed:** confirm the permission split and whether a front-desk role should receive it.

---

## D-6 — Creating invoice-purpose receipts

**Status:** OPEN (non-blocking for 5.1–5.4; relevant to 5.6).

**What was verified:** `invoice`-purpose payment transactions are read by `PaymentAllocationService` and `CustomerCreditService` but are created by no code path; every `PaymentTransaction::create()` is order-bound.

**Decision needed:** whether Stage 5 should close this pre-existing gap, and how.
- **A (recommended):** Stage 5 does **not** touch it. Reservation deposits get their own `payment_purpose = 'reservation_deposit'` and a `reservation_id` link, so they are financially visible without depending on a creation path that does not exist.
- **B:** Authorise a small additive staff "record a received invoice payment" path (cash/bank) as separate work, since it also unblocks the Stage 4B/4C screens.

---

## D-7 — Stage 4D scope confirmation

**Status:** OPEN — blocks the "integrate with Stage 4D" acceptance criteria of 5.6/5.10.

**What was verified:** reporting and reconciliation exist in substance (`FinancialController` snapshot/reports/transactions/export, permissions `financials.reports.view`, `financials.reconciliation.view`, `financials.reports.export`, `financials.payments.confirm_cash`), but nothing in the repository names Stage 4D, and `/admin/financials/reconciliation` reuses the transactions handler rather than a distinct reconciliation workflow.

**Decision needed:** confirm that the accepted Stage 4D scope is exactly the existing financial reporting/reconciliation foundation in `FinancialController` plus the financial permissions, and that Stage 5 satisfies "integrate with Stage 4D" by making reservation deposits visible in those existing reports (via payment purpose and reservation link) **without** changing 4D behaviour.

---

## D-8 — Payable extension for reservation deposits

**Status:** OPEN — blocks Stage 5.6 implementation.

**What was verified:** `GatewayPaymentService` is hard-bound to `Order` (`initialize(Order)`, `verify()` resolves by `orders.payment_reference`, all webhook branches resolve an `Order`, amount checks compare to `orders.total`). There is no payable abstraction, and a second gateway engine would violate the one-financial-engine rule.

**Options**
- **A (recommended):** additive payable extension — nullable `reservation_id` on `payment_transactions`, a `reservation_deposit` purpose, a `ReservationPaymentService` that reuses the existing `PaymentGateway` records and `PaymentTransaction` table, and extraction of the provider signature verification into a shared verifier used by both order and reservation paths. Order behaviour is unchanged and covered by existing tests.
- **B:** generalise the existing service around a `Payable` interface implemented by `Order` and `Reservation`. Cleaner long-term, but it refactors accepted order-payment code.
- **C:** reservations only accept staff-recorded deposits (no online deposit). Simplest, but does not meet the online-deposit requirement of 5.6.

**Decision needed:** A, B, or C. If A or B, confirm that extracting the signature verifier is acceptable as a no-behaviour-change refactor with regression tests.

---

## D-9 — Organisation reservation permissions

**Status:** OPEN (non-blocking for 5.1–5.6).

**What was verified:** `OrganisationAuthorization` grants a fixed permission set per role (`owner`, `administrator`, member). Organisation members can act only within those grants.

**Decision needed:** which organisation roles may (a) view organisation reservations, (b) create/cancel organisation reservations. Recommended: `owner` and `administrator` get `reservations.view` and `reservations.manage`; plain members get neither until the owner says otherwise.

---

## D-10 — Notification delivery

**Status:** OPEN (non-blocking; affects 5.9 acceptance).

**What was verified:** the application has transactional mail (`AccountOtpMail`, `PasswordRecoveryMail`), Reverb broadcast events, and chat notifications. There is no `Notification` class, no `notifications` table, and no queued job class; `.env.example` sets `MAIL_MAILER=log`.

**Decision needed:** confirm that reservation notifications extend the existing mail + broadcast infrastructure (recommended), and state which events are email versus in-app only. Real customer email requires a configured mail transport, which is outside Stage 5.

---

## D-5D — Staff roles for the reservation lifecycle permissions

**Status:** OPEN (non-blocking; Stage 5.4 ships with the conservative grant).

**What was implemented:** the eight Stage 5.4 slugs (`reservations.view`, `reservations.create`, `reservations.update`, `reservations.review`, `reservations.confirm`, `reservations.allocate.modify`, `reservations.cancel`, `reservations.complete`) are granted to `admin` and `super-admin` only, matching Stages 5.2 and 5.3. No other staff role's access was widened, so waiters currently cannot see the reservation register even though §8 of the Stage 5.0 design suggested they might.

**Decision needed:** whether `waiter-waitress` (or any other operational role) should receive any of these. Granting `reservations.view`, `.create` or `.cancel` widens who can see guest contact details and move bookings. Recommended, not applied: `reservations.view`, `reservations.create` and `reservations.cancel` for `waiter-waitress`, leaving confirm, allocate and complete with administrators.

---

## D-5E — Deposit calculation basis

**Status:** OPEN — blocks any deposit calculation.

**What was implemented (foundation only):** `reservation_deposit_policies.basis` supports `percentage` (basis points of `booking_value`) and `fixed_amount` (integer pesewas). Per-person and other bases are not implemented. No policy exists, so nothing is calculated.

**Options**
- **A (recommended):** percentage of the reservation's booking value. Reuses the agreed `booking_value`, scales with the booking, and matches the Stage 5.0 design. Implication: a deposit-bearing reservation needs a booking value; a reservation without one cannot produce a percentage deposit.
- **B:** fixed amount per reservation. Simple and predictable, but unrelated to booking size, so a large booking can carry a trivial deposit.
- **C:** amount per guest. Needs `guest_count` only; not implemented, but `guest_count` is snapshotted on every obligation so it can be added additively.
- **D:** another owner-defined basis.

**Decision needed:** the basis, and for a percentage basis the percentages themselves (D-2).

---

## D-5F — Deposit applicability

**Status:** OPEN — blocks activating any policy.

**What was implemented (foundation only):** each policy carries an optional `category` and an optional `venue_id` (`NULL` = any) plus an effective window. The resolver refuses to choose when more than one active policy matches. Party-size thresholds and other criteria are not modelled.

**Options**
- **A (recommended):** category-based, with an optional venue override. Category is derived from the tables actually allocated, so it is stable at confirmation.
- **B:** all reservations.
- **C:** selected venues only.
- **D:** party-size thresholds, alone or combined.

**Decision needed:** which criteria, and their precedence if several could apply. Until decided, a policy must not be activated.

---

## D-5G — Deposit timing

**Status:** OPEN — blocks wiring deposit creation into the lifecycle.

**What was implemented (foundation only):** nothing is wired. The obligation table has a `trigger` column (`manual`, `confirmation`) so a confirmation hook can be added without a schema change. No deadline field exists and none was invented.

**Options**
- **A (recommended):** obligation created at confirmation; confirmation is not blocked by an unpaid deposit in Stage 5.5.
- **B:** within a specified period after confirmation (needs the period, and what happens when it elapses — D-4).
- **C:** by a specified date before the reservation.
- **D:** another approved rule.

**Decision needed:** the trigger and, for B/C, the deadline and the consequence of missing it.

---

## D-5H — Cancellation and deposit treatment

**Status:** OPEN — blocks any refund, forfeiture, transfer or credit behaviour.

**What was implemented (foundation only):** an obligation has `open`, `superseded` and `cancelled` lifecycle states only. Cancelling a reservation does **not** change its obligation. No refund, forfeiture, partial retention or transfer exists.

**Decision needed:** whether deposits are refundable and until when; whether cancellation fees apply; whether a deposit may be partially retained; whether it may be transferred to another reservation. Refunds, forfeitures and credit adjustments require approved rules and the existing financial workflow.

---

## D-5I — Deposit exceptions and waivers

**Status:** OPEN — blocks any waiver capability.

**What was implemented (foundation only):** no waiver field, endpoint, permission or audit event exists, and no role has been granted waiver authority.

**Decision needed:** whether staff may waive a deposit; which roles may approve a waiver; whether a reason is mandatory; how the waiver is audited. Recommended, not applied: `super-admin` only, mandatory reason, audited as `reservation.deposit.waiver_approved`, obligation moved to `cancelled` with the reason.

---

## D-5J — Deposit policy permission grants

**Status:** OPEN — blocks granting the new permissions to any role.

**What was implemented:** the migration creates `reservations.deposits.policy.view` and `reservations.deposits.policy.manage` and writes **no** `permission_role` row. Because `super-admin` holds implicit access, only a super-admin can reach the policy endpoints today; `admin` and every operational role are denied. Viewing a reservation's deposit position uses the existing `reservations.view` permission.

**Decision needed:** confirm that `super-admin` is the only role that may view and manage deposit policies, or name the additional roles and the approval requirement.

---

## D-5K — Deposit policy effective window

**Status:** DECIDED — approved by the owner on 28 November 2026.

**Owner decision:** the effective window of a reservation deposit policy is measured against the **reservation date**. The date the reservation was created, the date a staff member processes it, and the policy's activation date are never substitutes. Activating a policy must not automatically generate obligations for existing reservations, and changing a policy must not silently alter historical obligations.

**Exact implementation rule**

1. A policy is eligible for a reservation only when the reservation's `reservation_date` falls inside `[effective_from, effective_to]`, both boundaries inclusive, with a `NULL` boundary meaning "open-ended".
2. Eligibility reads `reservations.reservation_date` only. No resolver, service or presenter reads `reservations.created_at`, `reservation_deposit_policies.activated_at` or any staff-processing timestamp when deciding eligibility.
3. Activation (`ReservationDepositPolicyService::activate`) changes policy lifecycle state only: it writes no obligation and does not touch any reservation.
4. An obligation snapshots the policy configuration — including `effective_from` and `effective_to` — at the moment it is recorded. An activated policy is immutable, so a window change is a new policy plus deactivation of the old one, and the recorded obligation keeps the window it was calculated under.

**Technical implications**

- Implemented in `App\Services\ReservationDepositPolicyResolver`.
- Verified by `Tests\Feature\Stage55DepositDecisionTest`: reservation date inside / before / after the window, inclusive boundaries, the creation date never overriding the reservation date in either direction, activation creating no obligation for an existing reservation, and a replacement window not rewriting a recorded obligation.
- Both the reservation date and the policy window are `DATE` columns, so no timezone conversion is involved in the comparison.
- Consequence to keep in mind: a policy activated today can still apply to a reservation dated inside its window that was created earlier — eligibility is a property of the reservation date, not of when the booking was made.

---

## D-5L — Ambiguous policy resolution

**Status:** DECIDED — approved by the owner on 28 November 2026.

**Owner decision:** the system must refuse an ambiguous policy match. It must never select the newest, oldest or highest-value policy, never combine matching policies, and never apply an undocumented precedence rule. The refusal is a controlled error, and policy-conflict diagnostics reach only appropriately authorised administrators.

**Exact implementation rule**

1. A policy is resolved only when **exactly one** active policy matches. Zero matches means no deposit: the obligation service refuses with a validation error and no amount is produced.
2. Two or more matches raise `App\Exceptions\AmbiguousDepositPolicyException`. There is no tie-break: `orderBy('id')` orders the diagnostic list only, it never selects a row, and no code path sums or averages matching policies.
3. The API renders that exception as `409 Conflict` with `code: deposit_policy_ambiguous` and a stable message — never a 500 and never a silently chosen policy.
4. `diagnostics.candidates` (id, name, category, venue, effective window) is included only when the authenticated caller holds `reservations.deposits.policy.view` or `reservations.deposits.policy.manage`; `super-admin` has implicit access. Every other caller receives the message with an empty candidate list.
5. The read-only position endpoint reports the conflict as `policy_conflict` with `policy_applies: false`, `required: false` and no obligation, so an ambiguous configuration can never display an amount.
6. Activation still refuses to create a second overlapping active policy, so ambiguity is normally prevented before it occurs; the resolver refusal remains the second line of defence for rows written outside the service.

**Technical implications**

- Implemented in `ReservationDepositPolicyResolver`, `AmbiguousDepositPolicyException`, `ReservationDepositObligationService::position()`, `ReservationDepositController::show()` and the exception renderer in `bootstrap/app.php`.
- Candidate diagnostics deliberately exclude amounts and percentages: they are not needed to resolve the conflict, and D-5E remains undecided.
- Verified by `Tests\Feature\Stage55DepositDecisionTest`: no match, one match, two matching active policies, overlapping effective windows, the position payload with and without diagnostics, and the controlled conflict response with and without diagnostics.
- No role grant was needed or made. The diagnostics reuse the D-5J permission slugs, which no role holds yet, so D-5J remains pending.

---

## Summary

| ID | Topic | Blocking | Affected stages |
|---|---|---|---|
| D-1 | Refund policy and workflow | Yes | 5.6, 5.8, 5.9 |
| D-2 | Deposit percentages per category | Yes | 5.5, 5.6 |
| D-3 | Quotation-derived reservations | No | 5.5 |
| D-4 | Temporary holds | No | 5.3, 5.4 |
| D-5 | Table registry and dine-in interaction | Yes (5.2) | 5.2, 5.3 |
| D-5E | Deposit calculation basis | Yes | 5.5, 5.6 |
| D-5F | Deposit applicability | Yes | 5.5, 5.6 |
| D-5G | Deposit timing | Yes | 5.5, 5.6 |
| D-5H | Cancellation and deposit treatment | Yes | 5.5, 5.6 |
| D-5I | Deposit exceptions and waivers | Yes | 5.5, 5.6 |
| D-5J | Deposit policy permission grants | Yes (grants only) | 5.5 |
| D-5K | Deposit policy effective window — **DECIDED** | No | 5.5 |
| D-5L | Ambiguous policy resolution — **DECIDED** | No | 5.5 |
| D-6 | Invoice-purpose receipt creation | No | 5.6 |
| D-7 | Stage 4D scope confirmation | Yes (5.6) | 5.6, 5.10 |
| D-8 | Payable extension approach | Yes | 5.6 |
| D-9 | Organisation reservation permissions | No | 5.7 |
| D-10 | Notification delivery | No | 5.9 |

**Recommended sequence:** answer D-5 to unblock 5.1/5.2, then D-2/D-3/D-4 before 5.5, and D-1/D-7/D-8 before 5.6. Stages 5.1–5.4 can begin on approval of this report and D-5 alone.

**Stage 5.5 status:** the discovery report (`docs/STAGE-5.5-DISCOVERY-REPORT.md`) and a policy-neutral foundation are complete. **D-5K and D-5L are decided and enforced** (see `docs/STAGE-5.5-FINAL-VERIFICATION-REPORT.md`). D-5E to D-5J remain `OPEN` and must be answered before any deposit policy can be created, activated or calculated, and before any role receives the deposit policy permissions. No policy is configured and no obligation can be created while they are open.
