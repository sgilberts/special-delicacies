# PHASE 11B — DEC-02 IMPLEMENTATION DEPENDENCY PLAN
**Special Delicacies Restaurant Management System**
**Document Type:** Recommended Remediation Sequencing (Design Only — Not Authorised)
**Author:** Antigravity Investigation Agent
**Date:** 30 November 2026
**Status:** DESIGN PROPOSAL — Awaiting Owner Authorisation

---

> **SAFETY DECLARATION**
> This is a planning and dependency design document only. No changes have been
> implemented. Every step below requires explicit project-owner authorisation.

---

## 1. RECOMMENDED IMPLEMENTATION PRIORITY & DEPENDENCY ORDER

If the owner authorises resolving `DEC-02` and its discovered financial integrity findings, the safest execution sequence is:

### Step 1 (CRITICAL PREREQUISITE): Close Asymmetric Refund Reservation Double-Spend (`RISK-FIN-01`)
- **Files Likely Affected:** `PaymentAllocationService.php` (`availableMinorForPayment()`, `allocatedForPayment()`, `eligiblePayments()`), `CustomerCreditService.php` (`eligibleReceipts()`).
- **Goal:** Deduct live/confirmed `refund_requests` (`requested`, `approved`, `submitting`, `submitted`, `confirmed`) when computing unallocated/credit-eligible funds for a `PaymentTransaction`, matching `RefundService::refundableMinor()` (`RefundService.php:408-425`).
- **Why First:** Closes an active double-spend exposure where a refunded receipt could still be allocated to an invoice or designated as customer credit.
- **DB Schema Impact:** None (query & service logic only).

### Step 2 (HIGH PRIORITY): Repair Paystack Refund Webhook Pipeline (`RISK-FIN-02`)
- **Files Likely Affected:** `RefundGatewayService.php`, `RefundService.php`, `PaymentController.php`.
- **Goal:**
  1. Re-point `RefundGatewayService::parsePaystackRefundWebhook()` from legacy `Refund` to `RefundRequest` (`provider_refund_reference`, `metadata->provider_idempotency_key`, and `'Refund '.$refund_reference`).
  2. Implement `RefundService::applyGatewayOutcome(...)` under `lockForUpdate()` inside `DB::transaction()` (supporting nullable webhook `actor` in `RefundService::event()`, strict minor-unit amount & currency match, idempotent replay, and `submitting` reconciliation).
  3. Add feature tests covering `refund.processed`, `refund.failed`, `refund.pending`, invalid signature, replay idempotency, amount/currency mismatch, and `submitting` recovery.
- **Why Second:** Restores automated Paystack webhook processing and prevents runtime failure on `PaymentController::webhook()` line 90.
- **DB Schema Impact:** None (`refund_events` actor columns are already nullable).

### Step 3 (HIGH PRIORITY): Fix `FinancialController` Refund Reporting Reconciliation (`RISK-FIN-03`)
- **Files Likely Affected:** `FinancialController.php` (`snapshot()`), `AdminFinancialsPage.tsx` (if payload structure changes — verify UI contract).
- **Goal:** Align `FinancialController` refund totals (`refunded_amount`, `refunded_count`) with confirmed `refund_requests` (like `CustomerFinancialOverviewService.php:64-73`) rather than relying solely on `pt.status = 'refunded'`.
- **Why Third:** Prevents partial refunds and default `mark_transaction_refunded = false` refunds from showing `0.00` in financial reports.

### Step 4 (MEDIUM PRIORITY): Isolate & Safely Deprecate Legacy `Refund` (`refunds` Table)
- **Prerequisite:** Live read-only check on `special_delicacies_db.refunds` row count (separately authorised) + verified backup.
- **Goal:** Remove dead `Refund` methods (`submit`, `verify`, `submitPaystack`) from `RefundGatewayService.php`, mark `App\Models\Refund` deprecated, and execute a non-destructive archive/backfill strategy for `refunds` (`Schema::rename` if 0 rows, or backfill to `refund_requests` if > 0 rows).

### Step 5 (OPTIONAL / SEPARATE VALIDATION): Hubtel & Kora Refund API Research
- **Dependency:** Separate technical verification of Hubtel and Kora merchant refund APIs and owner sandbox/live merchant policy confirmation (`NOT VERIFIED`). Keep manual-only until proven and approved.

---

*Document: `docs/PHASE-11B-DEC02-IMPLEMENTATION-DEPENDENCY-PLAN.md`*
*Phase: 11B — DEC-02 Refund and Financial Architecture Investigation*
