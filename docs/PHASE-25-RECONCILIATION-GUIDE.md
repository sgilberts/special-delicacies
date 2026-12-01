# Phase 25 — Reconciliation Guide

## 1. Status of reconciliation in this application

Phase 25 does **not** introduce a reconciliation engine. The schema contains no
bank-statement table, no reconciliation-record table, no cash-session or
cash-count table and no gateway-settlement table. Implementing any of them
without an approved source format and matching policy would fabricate evidence.

What exists, and what Phase 25 does:

| Area | Existing record | Phase 25 treatment |
| --- | --- | --- |
| Cash received | `payment_transactions` confirmed through the cash-confirmation permission | Reported as receipts received; driver-reported cash is distinct from confirmation |
| Gateway payment | `payment_transactions` with `provider`, `provider_reference`, `verified_at` | Reported as gateway **verified**; settlement explicitly unavailable |
| Refunds | `refund_requests` + `refund_events` | Reported by lifecycle state |
| Reconciliation report | `/admin/reports/receivables`, `/payments`, `/refunds` (Stage 4D reporting) | Unchanged |
| Bank statement | **none** | Blocked (D25-10) |
| Provider settlement | **none** | Blocked (D25-11) |

## 2. The distinctions that must never collapse

1. **Payment initiated** — the customer started a payment.
2. **Payment verified** — the provider accepted it. This is not money in the bank.
3. **Payment received** — the canonical receipt has a received timestamp.
4. **Provider settlement** — the provider paid out to the business. Not recorded.
5. **Bank settlement** — the bank credited the account. Not recorded.

A gateway callback proves (2), at best. It never proves (4) or (5).

## 3. Cash

Cash is recorded through the existing cash-confirmation flow
(`financials.payments.confirm_cash`). For delivery orders, the driver reports
collection on the delivery assignment; a separate confirmation step creates the
canonical cash receipt. A driver report alone does not confirm business cash.

Phase 25 reports confirmed cash inside **Operational Summary → Receipts**,
grouped by payment method, and keeps delivery-fee cash separate from online food
payment exactly as the order records them.

A cash-count, variance and custodian workflow is **not implemented**. It needs
an approved cash-control policy (D25-09).

## 4. Gateway

`Operational Summary` shows, per provider and currency, the amount and count of
gateway-verified receipts. The settlement column is always "Not available" and
the API returns `provider_settlement.available = false` with the reason. No
settlement figure is estimated from verification.

To reconcile a gateway today, use the provider's own settlement report outside
the application and compare it with **Reports → Payments**.

## 5. Bank

Bank reconciliation requires, at minimum:

- an approved statement source (which bank, which account),
- a statement format and import contract,
- matching rules (amount, date tolerance, reference),
- duplicate-detection rules,
- an exception and review process,
- a decision on what "reconciled" means operationally.

None of these is approved. The area is blocked on D25-10 and no import endpoint
exists.

## 6. What Phase 25 does provide

- A single place to see what was received, what is verified, what is refunded
  and what remains outstanding.
- Explicit statements of what is unavailable, each naming the decision that
  blocks it — so nobody mistakes a partial view for a completed reconciliation.
- Read-only behaviour: no reconciliation status can be changed from the
  financial management screens, so no false completion can be recorded.

## 7. Before implementing reconciliation (owner checklist)

1. Which bank accounts are in scope, and how are they identified?
2. Which statement format is available (CSV columns, date format, debit/credit
   convention, reference field)?
3. Which provider settlement reports are obtainable, and in what format?
4. What tolerance is acceptable on amount and date when matching?
5. Who prepares and who reviews a reconciliation (independent review)?
6. What happens to an unmatched item — who investigates, and by when?
7. How are fees, chargebacks and reversals represented?

Answers become the design for D25-09, D25-10 and D25-11.
