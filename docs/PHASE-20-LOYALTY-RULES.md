# Phase 20 — Loyalty Rules

**Scope:** the earning, reversal, expiry and redemption rules the loyalty programme actually implements.
**Companion documents:** `PHASE-20-DISCOVERY-AND-DESIGN.md` (design), `PHASE-20-OWNER-DECISIONS.md` (decision register),
`PHASE-20-IMPLEMENTATION-REPORT.md` (files, tests, verification).
**Last updated:** 2026-12-01

Two owner decisions are approved and implemented: **L2** (earning rate and basis) and **L8** (no reward
catalogue, so redemption stays off). Every other loyalty decision (L1, L3, L4, L5, L6, L7, L11) remains
open; where a value would be an invented business rule the code uses the restrictive default recorded in
the register and **fails closed**. Nothing in this document was invented by the implementation: each row
below either points at an approved decision or at an explicit restrictive default.

---

## 1. What a point is

- A point is **not money**. The loyalty ledger is a separate append-only table
  (`loyalty_ledger_entries`) and never touches `customer_credit_ledger_entries`, `payment_transactions`,
  `orders.total`, invoices or allocations. There is no points-to-currency conversion anywhere in the code.
- The balance lives on `loyalty_accounts.points_balance`, alongside lifetime totals
  (`lifetime_earned`, `lifetime_reversed`, `lifetime_redeemed`).
- The programme is in one currency, `GHS` (`config/loyalty.php → currency`).

## 2. Earning rules

| Rule | Value | Source |
|---|---|---|
| Rate | **10 points per GHS 1.00** of eligible spend | L2, owner approved |
| Basis | **Verified receipt** — a `succeeded` `payment_transactions` row with `verified_at` set | L2, owner approved |
| Qualifying services | Restaurant orders only (`config/loyalty.php → earning.scope = ['order']`) | L1, restrictive default |
| Delivery fee | Not eligible spend (deducted from the receipt amount before the rate is applied) | L1, restrictive default |
| Rounding | Floor to whole points | L3, restrictive default |
| Minimum qualifying amount | None | L3, restrictive default |
| Maximum points per receipt | None | L3, restrictive default |
| Timing | At the moment the receipt is verified | L4, restrictive default |
| Guest orders | Never earn; points require an attributable, signed-in customer | L11, restrictive default |

The rate is stored in `loyalty_programme_settings.points_per_unit` (decimal 10,4). `config/loyalty.php`
only supplies the value used when that row is first created — the database row is the single source of
truth, so a change needs no deploy.

**Awarding is idempotent.** Every award carries an `idempotency_key` derived from the receipt; the column
is unique, so the same receipt can never be awarded twice, even when two gateway callbacks race. The
unique-key loser is logged and skipped, never retried as a duplicate award.

**Awarding never breaks a payment.** `LoyaltyEarningService::awardForReceiptSafely()` runs after the
receipt has been recorded and swallows (and logs) its own failures, so a loyalty problem can never fail,
roll back or alter a payment.

Hooks (all inside the existing financial services, after the authoritative record is written):

- `PaymentTransactionService` — gateway verification, staff-verified cash receipts and delivery-fee receipts.

## 3. Reversal rules

| Rule | Value | Source |
|---|---|---|
| Trigger | A **confirmed** refund against the receipt | L5, restrictive default |
| Amount | Proportional to the refunded portion of the receipt, floored to whole points | L5, restrictive default |
| Ledger effect | A **new** `reverse` entry linked to the original award; the original entry is never edited or deleted | L5, restrictive default |
| Balance floor | The balance never goes below zero; any shortfall is recorded on the entry | L5, restrictive default |
| Repeat safety | Cumulative confirmed refunds are the basis, so a second confirmation cannot double-reverse | L5, restrictive default |
| Failure isolation | A loyalty reversal failure is logged and never affects the confirmed refund | — |

Hook: `RefundService` calls `LoyaltyReversalService::reverseForRefundSafely()` after the refund is confirmed.

## 4. Expiry and adjustments

- **Expiry:** none (`config/loyalty.php → expiry.months = null`). L6 remains open.
- **Manual adjustments:** not exposed. The `loyalty.adjust_points` permission exists in the catalogue so a
  future approved workflow can be granted it, but no endpoint writes an `adjust` entry
  (`config/loyalty.php → adjustments.enabled = false`, L7 open).

## 5. Redemption

- **No reward catalogue is redeemable** (L8 owner approved: the owner must supply each reward and its
  points cost). `config/loyalty.php → redemption.enabled = false`, so the backend rejects every redemption
  attempt with a clear message and the customer portal states that points are being collected.
- Staff with `loyalty.manage_rewards` may record reward definitions (`loyalty_rewards`) so the catalogue is
  ready, but a reward never becomes redeemable until the flag is switched on through an approved change.
- One redemption per transaction and no combining with vouchers is the restrictive default
  (`redemption.max_per_transaction = 1`, `combine_with_vouchers = false`, L9 open).

## 6. Changing the rate

`PUT /api/v1/admin/loyalty/settings` requires `loyalty.manage_program` (super-admin by default) and writes:

- the new value on `loyalty_programme_settings` (with `updated_by`), and
- an `admin_audit_logs` row containing the **previous and new** values, the acting staff member, IP and
  user agent.

A change is **prospective only**: existing `loyalty_ledger_entries` keep the rate that produced them
(`rate_points_per_unit` is stored on each entry), so history is never rewritten. The settings response
returns the recent rate history from that audit trail.

## 6. Data model

| Table | Purpose |
|---|---|
| `loyalty_programme_settings` | Single configuration row: enabled flag, currency, basis, rate, rounding, limits, trigger, expiry, delivery-fee inclusion, `updated_by` |
| `loyalty_accounts` | One row per customer: balance, lifetime earned/reversed/redeemed, status |
| `loyalty_ledger_entries` | Append-only ledger: `entry_type` (`earn`/`reverse`/`adjust`/`redeem`/`expire`), points, balance before/after, source type/id, idempotency key, rate snapshot, metadata |
| `loyalty_rewards` | Reward definitions (not redeemable while redemption is off) |
| `loyalty_redemptions` | Redemption records (no redemption can be created while redemption is disabled) |

Migration: `2026_12_02_000002_create_loyalty_tables`. Nothing existing is altered.

## 7. API surface

| Method | Endpoint | Permission | Purpose |
|---|---|---|---|
| GET | `/api/v1/customer/loyalty` | authenticated customer | Own balance, programme summary, reward availability |
| GET | `/api/v1/customer/loyalty/history` | authenticated customer | Own paginated ledger |
| GET | `/api/v1/admin/loyalty/settings` | `loyalty.view` | Current programme configuration and rate history |
| PUT | `/api/v1/admin/loyalty/settings` | `loyalty.manage_program` | Change enabled flag, rate, basis, delivery-fee eligibility |
| GET | `/api/v1/admin/loyalty/accounts` | `loyalty.view` | Accounts by balance, searchable |
| GET | `/api/v1/admin/loyalty/accounts/{customer_id}` | `loyalty.view_ledger` | One customer's ledger |
| GET/POST/PUT | `/api/v1/admin/loyalty/rewards` | `loyalty.manage_rewards` | Reward definitions (not redeemable while L8 is open) |

A customer only ever reads their own account — the customer id is the authenticated user and is never read
from the request.

## 8. Tests

| Suite | File | Covers |
|---|---|---|
| Earning | `tests/Feature/Loyalty/LoyaltyEarningTest.php` | Rate and basis, delivery fee exclusion, pending/failed/cancelled receipts, guest orders, non-order receipts, duplicate-receipt safety, rate change is prospective, credit ledger untouched, disabled programme, full and partial refund reversal, own-account isolation |
| Redemption | `tests/Feature/Loyalty/LoyaltyRedemptionTest.php` | Redemption rejected while L8 is closed |
| Settings | `tests/Feature/Loyalty/LoyaltySettingsTest.php` | Permission gating, validation, prospective rate change with audit history |

Run: `docker compose … exec -T backend vendor/bin/phpunit tests/Feature/Loyalty`.

## 8. Still open

| Decision | Open question | What ships until answered |
|---|---|---|
| L1 | Catering, reservations, corporate and school receipts | They earn nothing |
| L3 | Rounding, minimum spend, per-receipt cap | Floor, no minimum, no cap |
| L4 | Award timing | On verified receipt |
| L5 | Reversal on credit notes and reversals (not only refunds) | Refunds only |
| L6 | Expiry | Never expires |
| L7 | Manual adjustment workflow and approver | Not exposed |
| L8 | Reward catalogue and points cost | Redemption disabled |
| L9–L11 | Redemption limits, cancellation of a redemption, guest earning | Redemption disabled; guests never earn |
