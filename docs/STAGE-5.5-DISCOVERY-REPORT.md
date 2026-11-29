# Stage 5.5 — Reservation Deposit Engine: Discovery Report

**Project:** Special Delicacies
**Stage:** 5.5 — Reservation Deposit Engine
**Branch:** `stage-5.4-reservation-lifecycle` (the accepted Stage 5.4 branch, history preserved)
**Base commit:** `cf35325a4be8165acd2629c869b26c2c8430d38f` — "Implement reservation lifecycle and guard integration"
**Base parent:** `66767fe699ab19a875df711089568025616b0feb` — the verified Stage 5.3 implementation head (PR #8 head)
**Prepared:** 28 November 2026
**Status:** Discovery complete. A policy-neutral technical foundation is implemented and tested. **No deposit policy exists, is seeded, or is activated.** Deposit calculation is not wired into the reservation lifecycle. Payment collection is not implemented.

---

## 0. Stop condition

This report and the policy-neutral foundation it describes are the whole of Stage 5.5.

- No deposit percentage, fixed amount, deadline, refund rule, waiver rule or default policy is decided or configured.
- No reservation can acquire a deposit obligation, because no policy exists and no lifecycle transition calls the obligation service.
- Paystack collection, payment initialisation/verification, webhooks, refunds, credit notes, forfeiture, reminders, the customer payment portal and Stage 5.6 are untouched.
- Stage 5.6 must not start without further authorisation.

---

## 1. Verified base branch and commit

| Item | Verified value |
|---|---|
| Current branch | `stage-5.4-reservation-lifecycle` |
| HEAD | `cf35325a4be8165acd2629c869b26c2c8430d38f` |
| HEAD parent | `66767fe699ab19a875df711089568025616b0feb` (Stage 5.3 head) |
| Working tree before Stage 5.5 work | clean |
| PR #7 | `audit-stage-five` → `main`, **OPEN**, not merged |
| PR #8 | `stage-5.3-availability-engine` → `audit-stage-five`, **OPEN**, not merged |
| PR #9 | `stage-5.4-reservation-lifecycle` → `stage-5.3-availability-engine`, **OPEN**, not merged |

The Stage 5.4 implementation is commit `cf35325`; its documented contents match
`docs/STAGE-5.4-RESERVATION-LIFECYCLE.md`, `docs/STAGE-5.4-API.md` and
`docs/STAGE-5.4-IMPLEMENTATION-REPORT.md`. No PR was merged, no branch was switched and no history was rewritten.

**Note on branch strategy.** The Stage 5.4 branch is itself stacked on the unmerged PR #8 and PR #7 branches. Stage 5.5 therefore commits onto the same stacked branch rather than `main`, so the Stage 5.5 diff sits on top of the accepted Stage 5.4 head exactly as the instruction requires.

---

## 2. Existing reservation and payment architecture (verified in code)

### 2.1 Reservation domain

- `reservations` (Stage 5.1 migration `2026_11_28_000003`): reference, customer, organisation, venue, category (`single_table` / `multiple_tables` / `exclusive_venue`), date, start/end time, guest count, requested table count, status, optional commercial document, `booking_value` + `booking_currency`, and the latent `deposit_required`, `deposit_percentage`, `deposit_amount`, `deposit_currency`, `deposit_policy_snapshot` columns.
- `reservation_table_allocations`: one row per physical `restaurant_tables` record, with `occupancy_start` / `occupancy_end` / `released_at`.
- `reservation_status_histories`: the reservation's own transition trail (previous/new status, actor, reason, metadata).
- `Reservation::TRANSITIONS` is the authoritative status table: `requested → under_review|confirmed|cancelled`, `under_review → confirmed|cancelled`, `confirmed → completed|cancelled|no_show`, terminal states immutable.
- `ReservationLifecycleService` is the **only** write path for creation, review, confirmation, modification, rescheduling, cancellation, completion and no-show. It is the only caller of `ReservationAllocationGuard`.
- **The `deposit_*` columns are never written by any code path.** They were reserved in Stage 5.1 and remain a latent snapshot surface.

### 2.2 Payment and financial architecture

- `payment_transactions` — the only record of money received (gateway, status, verified/received timestamps, `payment_purpose`, nullable `order_id`).
- `payment_receipt_intents` (`intent` = `deposit` | `advance`) — a **classification of an existing verified receipt**, not a new money record.
- `payment_allocations`, `payment_allocation_operations`, `payment_allocation_reversals` — invoice allocation ledger.
- `customer_credit_ledger_entries` — append-only customer credit ledger (designation/application).
- `RefundRequest`, `RefundEvent`, `RefundService` — Stage 4C refund workflow (PR #2, merged).
- `CommercialDocument` — quotation/invoice/credit note with authoritative `total`.
- `GatewayPaymentService` is **hard-bound to `Order`**: `initialize(Order)`, `verify()` resolves `Order::where('payment_reference')`, every webhook branch resolves an `Order`. There is no payable abstraction.
- Stage 4D added read-only settlement reconciliation and reporting (`FinancialController`), plus Paystack webhook signing-secret storage.

### 2.3 Naming collision that Stage 5.5 must not inherit

Stage 4B's "deposit" (`DepositService`, `StaffDepositRecord`, `payment_receipt_intents.intent = 'deposit'`) means **money received and classified**. A Stage 5.5 reservation deposit is an **obligation calculated from a policy**, which may later be settled by a payment. They are different concepts:

| Concept | Owner | Record |
|---|---|---|
| Reservation deposit obligation (what is owed) | Stage 5.5 | `reservation_deposit_obligations` |
| Money received (what was paid) | Stage 4B / 5.6 | `payment_transactions` + `payment_receipt_intents` |

Stage 5.5 writes no payment row, references no payment row, and does not classify anything as a completed payment.

### 2.4 Money conventions in the codebase

- Database: `decimal(12,2)` / `decimal(14,2)` GHS.
- Services: integer minor units through `PaymentAllocationService::toMinorUnits()` / `formatMinorUnits()`. `toMinorUnits` is string-based integer parsing, not a float cast.
- No money is stored in a float column, and no new money column was added by Stage 5.5.

### 2.5 Correction to the decision register (D-1)

D-1 states that "no refund table, model, service, endpoint, permission or UI exists". That verification note predates the merged Stage 4C work: `RefundService`, `RefundRequest`, `RefundEvent`, refund endpoints and `financials.refunds.*` permissions exist on this branch. What remains genuinely undefined is the **cancellation/refund policy** (deposit refundable until when, partial retention, approval authority). D-1 stays open, but its "what was verified" paragraph should be re-read with that correction.

---

## 3. Proposed deposit-policy model

### 3.1 Shape (implemented)

One table, `reservation_deposit_policies`, one row per policy, with:

| Field | Purpose |
|---|---|
| `name`, `description` | Human identity of the policy |
| `status` | `draft` → `active` → `inactive` |
| `basis` | `percentage` or `fixed_amount` (D-5E) |
| `percentage_basis_points` | Percentage in basis points (2500 = 25.00 %), never a float |
| `fixed_amount_minor` | Fixed amount in pesewas |
| `minimum_amount_minor`, `maximum_amount_minor` | Optional clamps for a percentage policy |
| `currency` | `GHS` only |
| `category`, `venue_id` | Optional applicability selectors, `NULL` = any (D-5F) |
| `effective_from`, `effective_to` | Optional effective window (D-5G) |
| `created_by`, `updated_by`, `activated_at`, `deactivated_at` | Attribution and lifecycle |

Rules enforced by `ReservationDepositPolicyService`:

- A percentage policy must carry a percentage in `1..10000` basis points and no fixed amount.
- A fixed policy must carry a positive amount and no percentage, and cannot carry clamps.
- `minimum ≤ maximum`; `effective_to ≥ effective_from`; category must be a known reservation category; venue must exist; currency must be `GHS`.
- A policy is created as a **draft** and is editable only while a draft.
- Activation refuses when another **active** policy's category/venue scope and effective window overlap, because two matching policies would make the amount ambiguous.
- Once activated, the row is frozen at the model layer as well as the service layer: a direct `save()` of any configuration field throws. Changing an approved policy means creating a new policy and deactivating the old one.
- Policies are never deleted.

### 3.2 What was deliberately not modelled

| Option in the mandate | Decision |
|---|---|
| Percentage of booking value | **Modelled** — the natural fit for the existing `booking_value` snapshot and the Stage 5.0 design. |
| Fixed amount | **Modelled** — the second option D-5E lists; cheap to support and keeps the decision open. |
| Per-person | **Not modelled.** Requires D-5E; `guest_count` is snapshotted on each obligation so it can be added additively. |
| Venue-specific | **Selector column only.** No policy exists; whether venue should override category is D-5F. |
| Category-specific | **Selector column only.** Same reason. |
| Minimum / maximum clamps | **Modelled** for percentage policies; harmless and commonly needed with a percentage. |
| Activation / deactivation | **Modelled.** Draft → active → inactive, audited. |
| Effective dates | **Modelled**, measured against the **reservation date** (see §4.3). |

---

## 4. Proposed calculation methodology

### 4.1 Arithmetic (implemented in `ReservationDepositCalculator`)

```
percentage:  required_minor = intdiv(booking_value_minor * basis_points + 5_000, 10_000)
             then clamp to [minimum_amount_minor, maximum_amount_minor] when set
fixed:       required_minor = fixed_amount_minor
```

- All values are integers; the only conversion from the stored decimal is the existing string-based `toMinorUnits()`.
- `booking_value_minor` is parsed from the reservation's `booking_value` snapshot (the commercial document remains authoritative; the snapshot is what the booking agreed).
- A percentage policy with no booking value, or a zero booking value, refuses to calculate rather than producing a deposit of zero.
- An amount that resolves to zero or less is refused.

### 4.2 Rounding (explicit, documented)

Percentage results are rounded to the **nearest pesewa, halves rounded up**. The integer form above is exact for non-negative values: adding 5 000 before dividing by 10 000 is round-half-up at the pesewa.

Worked examples used in the tests:

| Booking value | Percentage | Exact result | Stored |
|---|---|---|---|
| GHS 1,234.50 | 25.00 % | 30,862.5 pesewas | **30,863** |
| GHS 0.01 | 50.00 % | 0.5 pesewas | **1** |
| GHS 100.00 | 10.00 %, min GHS 200.00 | 1,000 pesewas | **20,000** (clamped) |
| GHS 1,000.00 | 50.00 %, max GHS 150.00 | 50,000 pesewas | **15,000** (clamped) |

### 4.3 Selection and snapshot rules

- `ReservationDepositPolicyResolver` reads only active policies whose category is `NULL` or the reservation's category, whose venue is `NULL` or the reservation's venue, and whose effective window contains the **reservation date**.
- Zero matches → **no deposit**. The obligation service refuses to create anything.
- More than one match → the resolver **refuses** (configuration fault) instead of picking by id.
- Each obligation stores `policy_snapshot` (the full policy configuration and the calculation inputs) plus denormalised snapshot columns. Changing a policy never rewrites an existing obligation — verified by test.
- The **obligation table is the snapshot of record.** The latent `reservations.deposit_*` columns are left untouched so there is exactly one source of truth.

> **Owner decision (28 November 2026):** the two rules above — the window measured against the reservation date, and an ambiguous match refused rather than resolved — were the implementation assumptions this section proposed. The owner has now approved them as **D-5K** and **D-5L** in `docs/STAGE-5-DECISION-REGISTER.md`. Enforcement evidence is in `docs/STAGE-5.5-FINAL-VERIFICATION-REPORT.md`. Nothing else in this report is changed by that approval: D-5E to D-5J remain open.

### 4.4 Duplicate prevention

`reservation_deposit_obligations` has a unique key on `(reservation_id, policy_id, trigger)`. The service also locks the reservation row and returns the existing **open** obligation when the same event is requested twice, so a retried request cannot produce two obligations. Verified by test.

---

## 5. Required database changes (implemented, additive only)

Migration `2026_11_28_000009_create_reservation_deposit_foundation`:

- `reservation_deposit_policies` — §3.1 columns; index on `(status, category, venue_id)` and on `(effective_from, effective_to)`; FKs to `venues` (restrict) and `users` (null on delete).
- `reservation_deposit_obligations` — reservation FK (restrict), policy FK (restrict), `trigger`, `status` (`open` / `superseded` / `cancelled`), the policy snapshot columns, `booking_value_minor`, `guest_count`, `required_amount_minor`, `currency`, `policy_snapshot` JSON, actor, `superseded_at` / `cancelled_at` / `cancellation_reason`; unique `(reservation_id, policy_id, trigger)`; index `(reservation_id, status)`.

Migration `2026_11_28_000010_add_reservation_deposit_permissions` creates two permission slugs and **writes no role grant** (§7).

No existing table, column, index, endpoint or relationship was altered. The only change to accepted-stage test code is the Stage 5.1 rollback test, which now rolls back the dependent Stage 5.5 migrations first (MySQL refuses to drop a table still referenced by a foreign key); its assertions about `restaurant_tables` are unchanged.

---

## 6. Lifecycle integration points (recommendation — nothing wired)

Stage 5.4 behaviour is unchanged: no transition calls the deposit service, and a test proves that creating and confirming a reservation with an active policy present still creates **no obligation**.

| Transition | Recommendation | Why |
|---|---|---|
| Create (`requested`) | **No obligation.** | A request is not yet a commitment; D-5G decides when a deposit is due. |
| Review | **No obligation.** | Nothing financial changes. |
| Confirm | **Create the obligation** (single hook, inside the existing transaction, using `trigger = 'confirmation'`). | This is where a booking becomes a commitment. Requires D-5G. |
| Update (details) | **Recalculate only if the approved basis depends on the changed field** — booking value for a percentage policy, guest count only if a per-person basis is approved. | Avoids silent re-pricing. |
| Reschedule | **Recalculate only if the new date/venue/category changes which policy applies.** | A date move inside the same window should not re-price the booking. |
| Cancel | **No automatic forfeiture, refund or credit.** The obligation stays `open` until D-5H defines treatment. | Refunds/forfeiture are explicitly out of scope. |
| Complete / no-show | **No money movement.** Closing an obligation is a D-5H decision. | Same. |

The `trigger` column already distinguishes `manual` from `confirmation`, so the confirmation hook can be added without a schema change.

---

## 7. Required permissions

| Slug | Purpose | Intended grant |
|---|---|---|
| `reservations.deposits.policy.view` | Read policy configuration | `super-admin` only |
| `reservations.deposits.policy.manage` | Create / edit / activate / deactivate a policy | `super-admin` only (a deposit policy is financial policy) |

- Both slugs are created by migration. **No `permission_role` row is written**, so `admin` and every operational role are denied. Because `super-admin` holds implicit access in `EnsureUserHasPermission`, only a super-admin can reach the endpoints today.
- The slugs are deliberately **not** added to the `RoleAndPermissionSeeder` catalogue: that seeder grants `admin` every non-financial catalogue slug, so listing them there would silently widen access on a re-seed. `super-admin` still receives them, because it is synced with every permission row in the database.
- Viewing a reservation's deposit position is gated on the existing **`reservations.view`** permission. It exposes the reservation's own obligation, not ledger or payment detail, and adding a new slug would have widened staff access.
- The grant decision is recorded as **D-5J** and requires owner approval before any role receives these slugs.

---

## 8. Required audit events

Written through the existing `AuditService` into `admin_audit_logs`, with before/after snapshots:

| Action | When |
|---|---|
| `reservation.deposit.policy_created` | A draft policy is created |
| `reservation.deposit.policy_updated` | A draft policy is edited |
| `reservation.deposit.policy_activated` | A policy is activated |
| `reservation.deposit.policy_deactivated` | A policy is deactivated (reason recorded when supplied) |
| `reservation.deposit.obligation_created` | An obligation is recorded, with amount and snapshot |

Future events (not implemented, gated on D-5I): `reservation.deposit.waiver_requested`, `reservation.deposit.waiver_approved`, `reservation.deposit.obligation_superseded`.

---

## 9. Test strategy and executed results

### 9.1 Strategy

| Area | Covered by |
|---|---|
| Policy validation (basis, percentage range, fixed amount, clamps, dates, category, currency) | `Stage55DepositFoundationTest` |
| Activation / deactivation / frozen activated policy | same |
| Calculation in pesewas and half-up rounding | same |
| Policy selection by category, venue, effective window; ambiguity refused | same |
| No-policy behaviour | same |
| Reservation-specific snapshot; policy change does not rewrite history | same |
| Duplicate obligation prevention | same |
| Rescheduling leaves an obligation untouched | same |
| Authorisation (401 / 403 / super-admin) and audit rows | same |
| Stage 5.4 lifecycle regression (no automatic obligation) | same, plus the full suite |
| Financial ledger integrity | full suite (no payment row is touched by any Stage 5.5 test) |

### 9.2 Executed results (28 November 2026)

| Run | Command (inside the `api` container) | Result |
|---|---|---|
| New Stage 5.5 tests, SQLite | `vendor/bin/phpunit --filter=Stage55DepositFoundationTest` | **33 tests, 89 assertions — pass** |
| Full backend suite, SQLite | `vendor/bin/phpunit` | **654 tests, 3 490 assertions — pass** (3 pre-existing skips) |
| Stage 5 suites, **MySQL 8.4** (`special_delicacies_stage55_test`) | `BASE44_MYSQL_TEST_DATABASE=… vendor/bin/phpunit --filter=Stage5` | **145 tests, 581 assertions — pass** |
| Frontend reservation tests | `npm run test:reservations` | 5 / 5 pass |
| Frontend RBAC tests | `npm run test:rbac` | 12 / 12 pass |
| Frontend lint | `npm run lint` | 0 errors (66 pre-existing warnings) |
| Frontend typecheck | `npx tsc --noEmit -p tsconfig.app.json` | pass |
| Live UI | admin reservation detail, mobile and desktop | Deposit area renders "No deposit policy is configured. No deposit is required for this reservation."; no fabricated amount, no payment status, no console errors |

The MySQL run is authoritative; the SQLite run is the fast suite. The disposable database was created for the run and is not a protected application database.

---

## 10. Owner decision register — D-5E to D-5J

Full entries are in `docs/STAGE-5-DECISION-REGISTER.md`. None is decided.

| ID | Question | Recommendation (not approved) |
|---|---|---|
| **D-5E** | Calculation basis: percentage of reservation value, fixed amount, amount per guest, or another basis | **Percentage of `booking_value`.** It reuses the agreed booking value, scales with the booking, and is the basis the Stage 5.0 design anticipated. Implication: every deposit-bearing reservation needs a booking value; a reservation without one cannot produce a percentage deposit. Fixed amount is also supported; per-person is not implemented. |
| **D-5F** | Applicability: all reservations, selected categories, selected venues, party-size thresholds, other | **Category-based**, with an optional venue override. Both selectors already exist on the policy. Implication: category is derived from the tables actually allocated, so it is stable at confirmation. |
| **D-5G** | Timing: immediately on confirmation, within a period, by a date before the reservation, other | **Immediately on confirmation** (creates an obligation; it does not require payment to confirm). Implication: confirmation stays a staff action; an unpaid obligation does not block it in Stage 5.5. No deadline is invented. |
| **D-5H** | Cancellation: refundable, cancellation fees, partial retention, transferable | **No automatic treatment in Stage 5.5.** The obligation stays open; refund/forfeiture/credit rules and the workflow belong to a later approved stage. |
| **D-5I** | Exceptions: staff waiver, approving roles, mandatory reason, audit | **Not implemented and no waiver authority granted.** Recommendation for later: waiver by `super-admin` only, reason mandatory, audited as `reservation.deposit.waiver_approved`, obligation marked `cancelled` with the reason. |
| **D-5J** (new) | Role mapping for the two deposit policy permissions | **`super-admin` only.** No grant is written until approved. |

D-2 (the actual percentages per category) remains open and is the numeric input to D-5E; Stage 5.5 does not answer it.

**Decided since this report:** the two implementation assumptions recorded in §4.3 are now owner-approved as **D-5K** (the effective window is measured against the reservation date) and **D-5L** (an ambiguous match is refused, with diagnostics restricted to deposit policy administrators). Every decision in the table above — D-5E, D-5F, D-5G, D-5H, D-5I and D-5J — is still `OPEN`, so the recommendations remain recommendations and no policy may be created, activated or calculated.

---

## 11. Recommended default policy — a recommendation, not a setting

> **Nothing below is configured. No row exists in `reservation_deposit_policies`.**

1. **Basis:** percentage of the reservation's `booking_value` (D-5E).
2. **Scope:** one policy per reservation category, optional venue override (D-5F).
3. **Clamps:** an optional minimum and maximum deposit so a very small or very large booking cannot produce an absurd amount.
4. **Effective dates:** policies carry a window and are never edited once active; a change is a new policy plus deactivation of the old one.
5. **Timing:** obligation created at confirmation; no payment deadline invented until D-5G/D-5H are answered.
6. **Numbers:** **none recommended.** D-2 requires the owner's three percentages and any exempt category. Stage 5.5 deliberately ships with no percentage.

---

## 12. What was implemented, and what was not

### Implemented (policy-neutral)

- Two additive tables and two permission slugs (§5, §7).
- `ReservationDepositPolicy`, `ReservationDepositObligation` models with immutability guards.
- `ReservationDepositCalculator` (integer pesewas, half-up rounding, clamps).
- `ReservationDepositPolicyResolver` (category/venue/effective-window selection, ambiguity refused).
- `ReservationDepositPolicyService` (validate, draft-only edits, activation overlap guard, audit).
- `ReservationDepositObligationService` (idempotent obligation creation with snapshot, read-only position).
- Admin API: policy list/create/update/activate/deactivate, and `GET /admin/reservations/{id}/deposit`.
- Staff UI: a read-only **Deposit** area in the reservation detail showing whether a policy applies, the recorded obligation, its amount and status, and the outstanding amount, with the explicit statement that no payment is recorded. It never invents an amount or a payment status.

### Not implemented (and why)

| Excluded | Reason |
|---|---|
| Any deposit policy, percentage, amount or default | D-2, D-5E to D-5I unresolved |
| Lifecycle hooks (confirmation, modification, reschedule, cancel, complete) | D-5G/D-5H unresolved; Stage 5.4 behaviour must stay unchanged |
| Waivers and waiver permissions | D-5I; no authority granted |
| Paystack / any gateway collection, initialisation, verification, webhooks | Stage 5.6 |
| Refunds, credit notes, reversals, forfeiture, non-payment cancellation | Out of scope; existing Stage 4B/4C architecture untouched |
| Customer payment portal, SMS/email reminders | Stage 5.6+ |
| A policy-administration screen | No role holds the permission yet; the API is the foundation |

---

## 13. Scope confirmation

- Only Stage 5.5 was implemented. Stage 5.6 has not started.
- No payment, deposit-collection, refund, credit or notification integration was introduced.
- No existing payment or financial record was duplicated: the obligation table references a reservation and a policy only.
- The Stage 5.4 lifecycle, allocation guard, availability engine and financial ledger are unchanged.
- No merge, deployment, shared-environment publication or history rewrite was performed.

---

## 14. Return for owner review

The owner is asked to:

1. Answer **D-5E** (basis) and **D-2** (the percentages or amounts).
2. Answer **D-5F** (applicability), **D-5G** (timing), **D-5H** (cancellation treatment) and **D-5I** (waivers).
3. Approve or amend **D-5J** before any role receives the policy permissions.
4. Confirm the two implementation assumptions in §4.3: the effective window is measured against the **reservation date**, and an ambiguous policy set is refused rather than resolved by precedence.

**Status update (28 November 2026):** item 4 is answered. The owner approved both assumptions as **D-5K** and **D-5L**, and they are now enforced and tested. Items 1, 2 and 3 are still outstanding: D-5E, D-5F, D-5G, D-5H, D-5I and D-5J remain `OPEN`.

Until those answers exist, deposits remain unconfigured and disabled.
