# PHASE 11B — DEC-02 FINANCIAL INTEGRITY AND RISK REGISTER
**Special Delicacies Restaurant Management System**
**Document Type:** Financial Controls, Precision & Risk Assessment
**Author:** Antigravity Investigation Agent
**Date:** 30 November 2026
**Status:** VERIFICATION COMPLETE — READ-ONLY

---

> **SAFETY DECLARATION**
> No financial transactions, refunds, allocations, or database mutations were executed.
> All double-refund and double-credit vectors below were identified strictly by
> static code analysis.

---

## 1. FINANCIAL INTEGRITY CONTROLS VERIFICATION

| Control Area | Verification Finding | Status | Exact Source Evidence |
|:---|:---|:---:|:---|
| **GHS Monetary Precision** | Refund schemas (`refund_requests`, `refunds`) use `DECIMAL(14,2)`, matching `commercial_documents`, `payment_allocations`, `credit_notes`, and `customer_credit_ledger_entries`. (`orders` is `10,2`; `payment_transactions` is `12,2`.) | **CONFIRMED** | `2026_11_27_000001_create_refund_requests_and_events_tables.php:17`, `RefundRequest.php:38` |
| **Integer Minor-Unit Arithmetic** | `RefundService` converts strings to integer pesewas via `PaymentAllocationService::toMinorUnits()` before all comparisons and Paystack `amount` payloads. | **CONFIRMED** | `RefundService.php:93,304,349,420`, `GatewayPaymentService.php:67,72` |
| **Over-Refund Prevention** | `refundableMinor()` locks `PaymentTransaction` (`lockForUpdate()`), sums `requested`, `approved`, `submitting`, `submitted`, and `confirmed` `refund_requests`, subtracts active `payment_allocations` and net `customer_credit` designations. | **CONFIRMED** | `RefundService.php:99,108-111,408-425` |
| **Duplicate Refund Reference** | `refund_reference` has DB unique index + `assertSameOperation()` check; `submit()` derives deterministic `providerIdempotencyKey()`. | **CONFIRMED** | `2026_11_27_000001...php:13`, `RefundService.php:102-106,491-494,579-587` |
| **Crash-Safe Two-Phase Submission** | `submit()` commits `status = 'submitting'` BEFORE calling Paystack; timeout/5xx/409 holds state as `submitting` and requires `reconcile()`. | **CONFIRMED** | `RefundService.php:203-273,285-330` |
| **Separation of Duties** | Requester cannot `approve()` or `confirm()` their own refund when `separation_of_duties` is true. | **CONFIRMED** | `RefundService.php:148-150,338-340`, `config/stage4c.php:21` |
| **Customer Credit Append-Only** | `CustomerCreditLedgerEntry::booted()` blocks updates/deletes; credit designations count `designation` + `refund_credit` minus `reversal`. | **CONFIRMED** | `CustomerCreditLedgerEntry.php:46-50`, `PaymentAllocationService.php:217-232` |
| **Audit Trail Completeness** | `RefundEvent` + `AdminAuditLog` recorded for staff actions; however, webhook callback path is broken (`applyGatewayOutcome` missing) and `RefundService::event()` currently requires non-null `User`. | **CONFIRMED** | `RefundService.php:562-577`, `PaymentController.php:90` |

---

## 2. CRITICAL DOUBLE-SPEND & RECONCILIATION RISKS IDENTIFIED (`CONFIRMED`)

### RISK-FIN-01 (CRITICAL): Asymmetric Refund Reservation Allows Double-Spend via Post-Refund Allocation or Credit Designation
- **Classification:** `CONFIRMED`
- **Mechanism:**
  - `RefundService::refundableMinor()` (`RefundService.php:408-425`) correctly subtracts active `payment_allocations` and net `customer_credit` designations so allocated/credited funds cannot be refunded.
  - **HOWEVER**, `PaymentAllocationService::allocatedForPayment()` (`PaymentAllocationService.php:417-420`), `availableMinorForPayment()` (`line 202-206`), `eligiblePayments()` (`line 42`), and `CustomerCreditService::eligibleReceipts()` (`CustomerCreditService.php:30`) do **NOT** subtract reserved or confirmed `refund_requests` (`requested`, `approved`, `submitting`, `submitted`, `confirmed`)!
  - Furthermore, by default `config/stage4c.php:33` (`mark_transaction_refunded = false`), confirming a refund leaves `PaymentTransaction::status === 'succeeded'`.
- **Double-Spend Scenario:**
  1. Payment of GH₵ 100.00 succeeds (`status = 'succeeded'`).
  2. Staff creates/approves/confirms a `RefundRequest` for GH₵ 100.00 (customer receives cash/Paystack payout).
  3. Because `availableMinorForPayment()` still returns `10000` (GH₵ 100.00) and `payment.status` is still `'succeeded'`, staff can **subsequently** allocate the same GH₵ 100.00 to an invoice (`PaymentAllocationService::allocate()`, `line 281-284`) OR classify and designate it as customer credit (`CustomerCreditService::designateCredit()`, `line 112-113`), resulting in **both a cash/gateway refund AND invoice settlement / spendable store credit** from one GH₵ 100.00 receipt!
- **Impact:** Direct financial loss / double-credit exposure if allocations or credit designations occur after a refund is requested or confirmed.

### RISK-FIN-02 (HIGH): Broken Paystack Refund Webhook Handler Silently Drops Events or Crashes
- **Classification:** `CONFIRMED`
- **Mechanism:** `PaymentController::webhook()` (`line 86-96`) delegates to `RefundGatewayService::parsePaystackRefundWebhook()`, which queries legacy `Refund` (`lines 117,123`) and calls non-existent `RefundService::applyGatewayOutcome()` (`PaymentController.php:90`).
- **Impact:** Automated Paystack refund settlements (`refund.processed` / `refund.failed`) never update `RefundRequest` automatically, leaving `submitted` refunds awaiting manual `confirm`/`fail` or risking `500` failures if `Refund` rows existed.

### RISK-FIN-03 (HIGH): Financial Dashboard Reports `refunded_amount = 0.00` for Confirmed Refunds
- **Classification:** `CONFIRMED`
- **Mechanism:** `FinancialController::snapshot()` (`FinancialController.php:33,37`) aggregates refunds strictly from `payment_transactions WHERE status = 'refunded'`, whereas `stage4c.php:33` (`mark_transaction_refunded = false`) keeps `payment_transactions.status = 'succeeded'`. Even when `true`, partial refunds do not trigger `status = 'refunded'` (until `refundableMinor() === 0`), and when triggered on a partially-allocated + partially-refunded receipt, `FinancialController` would report the entire `pt.amount` rather than the sum of confirmed `refund_requests.amount`. Meanwhile `CustomerFinancialOverviewService.php:64-67` aggregates `refund_requests` directly, creating a reporting mismatch between admin financial overview and customer financial overview.

### RISK-FIN-04 (MEDIUM): Dead & Conflicting Code in `RefundGatewayService` vs `GatewayPaymentService`
- **Classification:** `CONFIRMED`
- **Mechanism:** `RefundGatewayService` imports `App\Models\Refund` (`line 7`) and retains unused `submit()`, `verify()`, `submitPaystack()` methods (`lines 50-90,142-168`), while `RefundService` actually uses `GatewayPaymentService::initiateRefund()`, `findRefundByReference()`, and `verifyRefund()`. Keeping two Paystack refund HTTP clients increases maintenance drift risk.

### RISK-FIN-05 (MEDIUM): Potential Transaction Ordering Deadlock / Race Between Refund Creation and Allocation/Designation
- **Classification:** `LIKELY`
- **Mechanism:** `RefundService::create()` (`line 99`), `PaymentAllocationService::allocate()` (`line 267`), `CustomerCreditService::classifyReceipt()` (`line 72`), and `designateCredit()` (`line 99`) all acquire `PaymentTransaction::lockForUpdate()` first, which properly serialises on MySQL InnoDB (`NOT VERIFIED` under live MySQL load) — **once** `availableMinorForPayment()` is updated to account for `refund_requests`. Until then, even serialised transactions pass validation because they read uncommitted/missing refund deductions.

---

*Document: `docs/PHASE-11B-DEC02-FINANCIAL-INTEGRITY-AND-RISK-REGISTER.md`*
*Phase: 11B — DEC-02 Refund and Financial Architecture Investigation*
