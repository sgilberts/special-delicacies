# PHASE 11B — DEC-02 OWNER DECISION REGISTER
**Special Delicacies Restaurant Management System**
**Document Type:** Owner Decision Register (DEC-02 Scope)
**Author:** Antigravity Investigation Agent
**Date:** 30 November 2026
**Status:** ALL DECISIONS AWAITING OWNER AUTHORISATION

---

> **AUTHORISATION BOUNDARY**
> Owner approval of this read-only `DEC-02` investigation does **NOT** authorise
> implementing any code change, webhook change, or database deprecation below.
> Each decision requires explicit written approval before work begins.

---

## 1. DECISION SUMMARY MATRIX

| Decision Ref | Topic | Options | Recommended Direction | Status |
|:---:|:---|:---|:---|:---:|
| **DEC-02.1** | Sole Active Refund Architecture | **A:** Standardise exclusively on `RefundRequest` + `RefundEvent` <br> **B:** Revert to `Refund` | **Option A** (`CONFIRMED` safest) | ⏳ AWAITING |
| **DEC-02.2** | Legacy `Refund` Model & `refunds` Table Handling | **A:** Verify 0 rows in prod DB, remove dead `RefundGatewayService` refs, rename/archive `refunds` (or backfill if non-zero) <br> **B:** Leave orphaned table & model dormant | **Option A** (with verified data preservation) | ⏳ AWAITING |
| **DEC-02.3** | First Implementation Priority (Double-Spend vs Webhook) | **A:** Fix `RISK-FIN-01` (allocation/credit exclusion of refunded funds) + Paystack webhook repair together (or `RISK-FIN-01` first, webhook second) <br> **B:** Webhook repair only first | **Option A** (`RISK-FIN-01` + Paystack webhook) | ⏳ AWAITING |
| **DEC-02.4** | Hubtel & Kora Refund Validation | **A:** Keep manual-only now; commission separate API verification before enabling <br> **B:** Implement immediately without provider contract verification | **Option A** (`NOT VERIFIED` API contracts) | ⏳ AWAITING |
| **DEC-02.5** | Full vs Partial Refund Approval Policies | **A:** Retain `config/stage4c.php` toggle (`partial_allowed = true`, dual control on all) <br> **B:** Introduce threshold-based or stricter full vs partial approval rules | **Option A** (unless business policy requires thresholds) | ⏳ AWAITING |
| **DEC-02.6** | Additional Financial Controls Before Automated Refunds | **A:** Mandate `RISK-FIN-01` fix, `FinancialController` reporting alignment (`RISK-FIN-03`), and webhook tests before enabling `STAGE4C_PROVIDER_REFUNDS_ENABLED=true` <br> **B:** Enable provider refunds without additional controls | **Option A** (mandatory financial safety) | ⏳ AWAITING |

---

## 2. DETAILED OWNER DECISIONS

### DEC-02.1 — Sole Active Refund Architecture
- **Question:** Should `RefundRequest` (`refund_requests`) and `RefundEvent` (`refund_events`) become the sole authorised active refund architecture?
- **Evidence:** `RefundController`, `RefundService`, `CustomerFinancialOverviewService`, `AdminRefundsPage.tsx`, and `Stage4cRefundTest` all use `RefundRequest` + `RefundEvent` (`CONFIRMED`). `Refund` is unused except for dead methods and broken webhook lookup in `RefundGatewayService.php`.
- **Owner Action:** `[ ] Approve Option A` | `[ ] Reject / Other`

### DEC-02.2 — Legacy `Refund` Model & `refunds` Table Handling
- **Question:** How should the legacy `Refund` model and `refunds` table be handled?
- **Constraint:** No records may be deleted or table dropped without verifying production row count (`special_delicacies_db.refunds`) and maintaining a reversible archive/backfill plan.
- **Owner Action:** `[ ] Approve Option A (verify row count → isolate code → archive/backfill)` | `[ ] Keep dormant`

### DEC-02.3 — First Implementation Priority
- **Question:** Should Paystack webhook repair (`PaymentController@webhook`, `RefundGatewayService`, `RefundService::applyGatewayOutcome`) be the first implementation priority, or should closing the asymmetric double-spend vector (`RISK-FIN-01`: subtracting reserved/confirmed `refund_requests` in `PaymentAllocationService::availableMinorForPayment()` / `eligiblePayments()` and `CustomerCreditService::eligibleReceipts()`) execute first or alongside it?
- **Owner Action:** `[ ] Approve RISK-FIN-01 first, then Paystack webhook` | `[ ] Approve Paystack webhook first` | `[ ] Approve combined Remediation Task`

### DEC-02.4 — Hubtel and Kora Refund Validation
- **Question:** Do Hubtel and Kora automated refund capabilities require separate technical verification against provider contracts before any integration work is planned?
- **Evidence:** Both are explicitly manual-only in `GatewayPaymentService.php:31-39` and `config/stage4c.php:14-18,30`. Automated provider contracts are `NOT VERIFIED`.
- **Owner Action:** `[ ] Approve keeping manual-only & commission separate verification later`

### DEC-02.5 — Full vs Partial Refund Approval Policies
- **Question:** Do full and partial refunds require different approval rules (e.g., manager override, limits, or separate permissions), or does the current unified rule (`partial_allowed = true`, `separation_of_duties = true` via `financials.refunds.approve`) meet business policy?
- **Owner Action:** `[ ] Keep unified Stage 4C policy` | `[ ] Specify threshold / separate approval rules: _____`

### DEC-02.6 — Additional Financial Controls Prior to Implementation / Go-Live
- **Question:** Does the owner require:
  1. Closing `RISK-FIN-01` (blocking post-refund allocations/credit designations),
  2. Fixing `RISK-FIN-03` (`FinancialController::snapshot()` refund reporting vs `CustomerFinancialOverviewService`), and
  3. Keeping `STAGE4C_PROVIDER_REFUNDS_ENABLED=false` until Paystack webhook + concurrency tests pass?
- **Owner Action:** `[ ] Approve all three financial controls` | `[ ] Specify adjustments`

---

*Document: `docs/PHASE-11B-DEC02-OWNER-DECISION-REGISTER.md`*
*Phase: 11B — DEC-02 Refund and Financial Architecture Investigation*
