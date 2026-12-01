# PHASE 28 — FINANCIAL INTEGRITY REPORT

**Phase:** 28 — Full-system integration, end-to-end QA and release-readiness validation
**Date:** 2026-12-01
**Scope:** the money paths — order payment state, receipts, allocations, credit, refunds, credit
notes and the financial reports that read them.

This report states, for each guarantee, how it was evidenced. Money paths were **not** exercised
against a live payment provider: no provider credentials exist in this environment and Phase 28
must not initiate real transactions.

---

## 1. Guarantees and their evidence

| # | Guarantee | Evidence | Verdict |
|---|---|---|---|
| F1 | A cash order creates a **pending** cash transaction, never a receipt | Pickup order `SD-20261201-DB9AC97D868D6EE4`: `payment_transactions` row with `status=pending`, `verified_at=NULL`, `received_at=NULL`, amount `90.00` GHS | **PASS** |
| F2 | Replaying an idempotency key returns the original order and creates no second transaction | Same `X-Idempotency-Key` replayed: `HTTP 200`, same order id, transaction count unchanged | **PASS** |
| F3 | Home delivery requires online payment for the food portion | `order_type=delivery` + `payment_method=cash` → `422` with the rule message; the delivery **fee** may separately be cash on delivery | **PASS** |
| F4 | A signature-less webhook is rejected | `POST /payments/paystack/webhook` with a forged `charge.success` body → `401` | **PASS** |
| F5 | A forged callback for a non-existent transaction writes nothing | `POST /payments/hubtel/webhook` → `200` (acknowledged so the provider stops retrying) and **no** transaction, order status or receipt intent changed | **PASS** |
| F6 | Verifying an unknown reference leaks nothing | `GET /payments/verify/does-not-exist-28` → `404 "Payment reference not found."` | **PASS** |
| F7 | A quotation is not an invoice and does not count as sales until issued | `CommercialDocument*` suite (SQLite **and** MySQL) | **PASS** (suite) |
| F8 | An invoice number is allocated once | `CommercialDocument*` suite | **PASS** (suite) |
| F9 | A payment is recorded once and allocated once; a reversal stops it reducing the balance | `PaymentAllocation*`, `Stage4cCreditReversalTest` | **PASS** (suite) |
| F10 | Customer credit is applied within available credit and reversed only up to unreversed credit | `CustomerCredit*`, `Stage4b*` suites | **PASS** (suite) |
| F11 | A credit note is not a cash refund | `Stage4cCreditNoteTest` | **PASS** (suite) |
| F12 | Refunds are bounded by the eligible refundable amount | `Stage4cRefundTest`, `Refund*` | **PASS** (suite) |
| F13 | Deposits are opened once per initialisation and credited once per callback | `Stage4bCustomerOnlineDepositTest` and the forked-process `ReservationConcurrencyTest::test_simultaneous_deposit_initialisation_opens_one_checkout` / `…duplicate_payment_callbacks_credit_the_deposit_once` on MySQL | **PASS** (suite, MySQL concurrency) |
| F14 | Intelligence is advisory only — no insight, forecast or assistant action mutates a business record | After running dashboard, menu planning, sales, anomalies and reservation insights, `payment_transactions`, `orders`, `menu_items`, `purchase_orders` and `recipes` were unchanged; services are `SELECT`-only plus their own audit rows | **PASS** |
| F15 | Concurrent deposits cannot double-credit under MySQL row locking | `ReservationConcurrencyTest` (forked processes, MySQL) | **PASS** |

## 2. Suites behind the money paths

Executed in the MySQL run recorded in `PHASE-28-DATABASE-AND-MIGRATION-REPORT.md` §3:

* `Stage4b*` — customer identity gating, staff-recorded deposits, online deposits, credit, security,
  cross-stage invariants.
* `Stage4c*` — refunds, credit notes, credit reversals, permissions.
* `Feature/Finance/*` — categories, cost centres, credit limits, receivables ageing, payables
  register, operational summary.
* `PaymentGatewayManagementTest`, `GatewayPayment*`, `PaymentTransaction*`, `PaymentAllocation*`,
  `CommercialDocument*`, `Deposit*`, `CustomerCredit*`, `Refund*`, `CreditNote*`, `Reporting*`.

All passed on MySQL 8.4.13 with zero failures and zero skips.

## 3. Data safety during the phase

* Every automated run targeted a disposable database; `Tests\TestCase` refuses a non-disposable
  MySQL target and the preview database is on the protected list.
* The only application data created during live API checks were QA orders and customers created for
  the check; no existing record was modified or deleted.
* No provider transaction was initiated, and no webhook with a valid signature was simulated
  against real credentials (none exist).

## 4. Not verified

* A real provider round trip (initiate → provider → return → callback) — no credentials, and
  initiating a real transaction is out of scope for Phase 28.
* A full quotation → invoice → payment → credit-note walkthrough driven through the admin UI; the
  behaviour is covered at service/API level only.
* Bank/settlement reconciliation against a provider statement.

## 5. Verdict

Every money-path guarantee the system claims is either demonstrated by a live API check (F1–F6,
F14) or asserted by a passing automated suite on the production engine (F7–F13, F15). The
unverified items are external-provider interactions that cannot exist in this environment, and they
are reported as such rather than assumed.
