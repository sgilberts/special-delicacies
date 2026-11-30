# PHASE 11B — DEC-02 REFUND LIFECYCLE INVESTIGATION
**Special Delicacies Restaurant Management System**
**Document Type:** Read-Only Source Verification & Lifecycle Trace
**Author:** Antigravity Investigation Agent
**Date:** 30 November 2026
**Status:** VERIFICATION COMPLETE — NO IMPLEMENTATION AUTHORISED

---

> **SAFETY DECLARATION**
> This document is the result of a strictly read-only source investigation. No files,
> models, services, routes, tests, migrations, or gateway settings were modified.
> Neither `special_delicacies_db` nor `erm_db` was accessed, and no live or sandbox
> refund transactions were executed.

---

## 1. EXECUTIVE SUMMARY OF BACKGROUND LEADS

| Investigation Lead | Classification | Verified Evidence |
|:---|:---:|:---|
| Active refund workflow uses `RefundRequest` & `RefundEvent` | **CONFIRMED** | `RefundController.php`, `RefundService.php:9,58,564`, `AdminRefundsPage.tsx`, `CustomerFinancialOverviewService.php:8,64` |
| Older `Refund` model & `refunds` table exist | **CONFIRMED** | `Refund.php:19`, `2026_11_27_000001_create_stage4c_refunds_table.php:12` |
| Two refund models are independent implementations | **CONFIRMED** | Zero foreign keys, traits, or sync hooks connect `refunds` and `refund_requests` |
| `RefundGatewayService` retains references to legacy `Refund` model | **CONFIRMED** | `RefundGatewayService.php:7,50,67,98,117,123,142` |
| `PaymentController::webhook()` calls `parsePaystackRefundWebhook()` then `RefundService::applyGatewayOutcome()` | **CONFIRMED** | `PaymentController.php:86-94` |
| `RefundService::applyGatewayOutcome()` is missing | **CONFIRMED** | Exhaustive search across `backend/app/` found only the caller at `PaymentController.php:90`; zero definitions exist |
| Hubtel and Kora refunds are manual-only in application code | **CONFIRMED** | `GatewayPaymentService.php:36-39` (`$provider === 'paystack'`), `RefundGatewayService.php:39-42`, `config/stage4c.php:30`, `RefundService.php:214` |

---

## 2. MODELS, TABLES & MIGRATION COMPARISON (`CONFIRMED`)

| Attribute | Legacy Model (`Refund`) | Active Model (`RefundRequest` + `RefundEvent`) |
|:---|:---|:---|
| **Model File(s)** | `backend/app/Models/Refund.php` (lines 1–74) | `backend/app/Models/RefundRequest.php` (lines 1–57), `RefundEvent.php` (lines 1–24) |
| **Migration File** | `2026_11_27_000001_create_stage4c_refunds_table.php` (lines 12–69) | `2026_11_27_000001_create_refund_requests_and_events_tables.php` (lines 11–66) |
| **Status Values** | `draft`, `submitted`, `pending_review`, `approved`, `processing`, `completed`, `failed`, `rejected`, `cancelled`, `reversed` | `requested`, `approved`, `rejected`, `submitting`, `submitted`, `confirmed`, `failed` |
| **Event Sourcing / History** | Flat columns on `refunds` only; no event log table | Append-style `refund_events` child table + `AdminAuditLog` |
| **Payer Scope** | `payment_transaction_id`, `payment_allocation_id`, `order_id`, `commercial_document_id`, `customer_id`, `organisation_id`, `credit_ledger_entry_id` | `payment_transaction_id`, `customer_id`, `organisation_id` |
| **Amount Precision** | `DECIMAL(14, 2)` (`line 23`) | `DECIMAL(14, 2)` (`line 17`) |
| **Active Consumers** | Only `RefundGatewayService.php` (`lines 7,50,67,117,123,142`) | `RefundController`, `RefundService`, `CustomerFinancialOverviewService`, `AdminRefundsPage.tsx`, `Stage4cRefundTest`, `Stage4bcCrossStageInvariantTest` |

---

## 3. ANSWERS TO THE 18 REQUIRED INVESTIGATION QUESTIONS

1. **Which refund model is used by the active administrative workflow?**
   `CONFIRMED`: `RefundRequest` (`refund_requests`) and `RefundEvent` (`refund_events`). Verified in `backend/app/Http/Controllers/Api/V1/Admin/RefundController.php:15-126` and `frontend/src/pages/admin/AdminRefundsPage.tsx:7-249`.
2. **Which model is used by the active refund service?**
   `CONFIRMED`: `RefundService` (`backend/app/Services/RefundService.php:8-9,58-595`) operates exclusively on `RefundRequest` and `RefundEvent`.
3. **Which refund model is queried by gateway webhook processing?**
   `CONFIRMED`: `PaymentController::webhook()` (`backend/app/Http/Controllers/Api/V1/PaymentController.php:86`) delegates to `RefundGatewayService::parsePaystackRefundWebhook()`, which queries **`Refund::query()`** (`backend/app/Services/RefundGatewayService.php:117,123`) on the legacy `refunds` table — **not** `RefundRequest`.
4. **Are the two refund models connected, or are they independent implementations?**
   `CONFIRMED`: Completely independent. Neither table references the other, and no service synchronises rows between them.
5. **Does the old `Refund` table have any active production-code consumers?**
   `CONFIRMED`: Only `RefundGatewayService.php` (`lines 7, 50, 67, 117, 123, 142`). Zero controllers, UI screens, reports, or test files reference `App\Models\Refund` or `refunds` (verified by project-wide search).
6. **Does any fallback query still depend on the old model?**
   `CONFIRMED`: Yes — `RefundGatewayService::parsePaystackRefundWebhook()` (`lines 117` by `gateway_reference` and `123` fallback regex `/REF-\d{4}-\d{8}/` against `merchant_note` on `refund_reference`) queries `Refund::query()`. Additionally, `RefundGatewayService::submit()` and `verify()` (`lines 50, 67, 142`) are unreferenced dead methods typed against `Refund`, because `RefundService::submit()`, `reconcile()`, and `confirm()` call `GatewayPaymentService` (`lines 62, 111, 143`) directly instead of `RefundGatewayService`.
7. **Does `RefundService` actually expose `applyGatewayOutcome()`?**
   `CONFIRMED`: **No.** `PaymentController.php:90` invokes `$this->refunds->applyGatewayOutcome(...)` on `RefundService`, which does not define `applyGatewayOutcome()` or `__call()`. If `$refundEvent['refund']` were ever non-null, PHP would raise a fatal `Error: Call to undefined method App\Services\RefundService::applyGatewayOutcome()`.
8. **What happens when a Paystack refund webhook is received?**
   `CONFIRMED`:
   - Request hits `POST /api/v1/payments/paystack/webhook` (`backend/routes/api.php:88`) → `PaymentController::webhook()` (`PaymentController.php:78-96`).
   - `parsePaystackRefundWebhook()` checks `body['event']` for `refund.processed`, `refund.failed`, or `refund.pending` (`RefundGatewayService.php:105`).
   - Looks up default Paystack gateway with non-null `secret_key` (`lines 107-108`) and validates signature via `GatewayPaymentService::validPaystackWebhookSignature()` (`line 110`).
   - Queries legacy `Refund::query()` (`lines 117, 123`) — **miss:** for every active `RefundRequest` created in Stage 4C, `$refundEvent['refund']` evaluates to `null`, so `PaymentController::webhook()` (`lines 89-95`) silently returns HTTP `200 {"success": true}` while recording **nothing** on `RefundRequest` or `RefundEvent`.
   - If a legacy `Refund` row *did* match, line 90 crashes with undefined method `applyGatewayOutcome()`.
9. **How are webhook signatures verified?**
   `CONFIRMED`: `GatewayPaymentService::validPaystackWebhookSignature()` (`GatewayPaymentService.php:671-696`) supports (a) newer `paystack-signature` header with `t=` timestamp tolerance (`<= 300s`), HMAC-SHA512 over `$timestamp.'.'.$payload` with `webhook_secret`, and constant-time `hash_equals()`, or (b) legacy `x-paystack-signature` HMAC-SHA512 over raw `$payload` with `secret_key` + `hash_equals()`.
10. **How are duplicate webhook deliveries handled?**
    `CONFIRMED`: Currently **not handled at all for refunds** because `parsePaystackRefundWebhook()` returns `null` for `RefundRequest` rows and `applyGatewayOutcome()` does not exist. In contrast, `RefundService`'s staff-driven transitions (`create`, `approve`, `reject`, `submit`, `confirm`, `fail`) are idempotent (`RefundService.php:102-106,146,169,207,336,388`), and `submit()` generates deterministic `providerIdempotencyKey($refundReference)` (`line 491-494`) passed as Paystack `reference` (`GatewayPaymentService.php:73`).
11. **How are refund amounts represented and validated?**
    `CONFIRMED`: Stored as `DECIMAL(14,2)` (`2026_11_27_000001_create_refund_requests_and_events_tables.php:17`), validated at HTTP boundary via `regex:/^\d{1,12}(\.\d{1,2})?$/` (`RefundController.php:46`), converted to integer minor units (pesewas) via `PaymentAllocationService::toMinorUnits($amount)` (`RefundService.php:93`), and required to be `> 0` and `<= refundableMinor($payment)` (`lines 94, 108-111`).
12. **How are partial and full refunds distinguished?**
    `CONFIRMED`: Dynamically via `$minor < $refundable` (`RefundService.php:112`), governed by `Stage4cPolicy::partialRefundsAllowed()` (`config/stage4c.php:25`, default `true`). There is no separate `is_partial` column.
13. **How are payment allocations affected by refunds?**
    `CONFIRMED`: Allocations are **never** automatically reversed by refunds. Instead:
    - `RefundService::refundableMinor()` (`lines 408-425`) subtracts live/confirmed `refund_requests`, active `payment_allocations`, and net `customer_credit` designations from `payment.amount`. Allocated or credited funds must be explicitly reversed before being refunded (`RefundService.php:108-111`, tested in `Stage4cRefundTest.php:105-130`).
    - **Critical Asymmetric Gap (`CONFIRMED`):** `PaymentAllocationService::allocatedForPayment()` (`PaymentAllocationService.php:417-420`) and `availableMinorForPayment()` (`line 202-206`) do **NOT** subtract live/confirmed `refund_requests` (see Integrity Report for double-spend risk).
14. **How are customer credit balances and ledger entries protected from duplicate financial effects?**
    `CONFIRMED`:
    - `CustomerCreditLedgerEntry` is append-only (`CustomerCreditLedgerEntry.php:46-50`).
    - `CustomerCreditService` locks payer rows (`lockForUpdate()`) and enforces unique `operation_reference`.
    - `RefundService::create()` does **not** credit customer balances (`RefundRequest` payouts leave cash/provider, separate from `CreditNote` / `CreditReversal`). However, because `PaymentAllocationService::availableMinorForPayment()` ignores `refund_requests`, a refunded payment transaction can still appear available for credit designation (`ISS` identified in Integrity Report).
15. **How are refund approvals and audit events recorded?**
    `CONFIRMED`: Every state transition (`requested`, `approved`, `rejected`, `submitting`, `submitted`, `reconciled`, `reconciled_absent`, `reconciliation_mismatch`, `provider_error`, `confirmed`, `failed`) runs inside `DB::transaction()` (except out-of-tx provider error best-effort logging), writes an immutable-style `RefundEvent` row with actor ID/name/reference snapshots (`RefundService.php:562-577`), and logs to `AdminAuditLog` via `AuditService::log()`. Separation of duties (`Stage4cPolicy::separationOfDutiesRequired()`) blocks the requester from approving (`line 148`) or confirming (`line 338`).
16. **What are the current Hubtel and Kora refund capabilities in the application's actual implementation?**
    `CONFIRMED`: **Automated refunds are not implemented for Hubtel or Kora.**
    - `GatewayPaymentService::supportsRefunds(?string $provider)` (`line 36-39`) returns `$provider === 'paystack'`.
    - `config/stage4c.php:14-18,30` explicitly notes that no provider refund capability is verified/enabled by default (`provider_submission_enabled = false`), and `providers_with_refund_support = ['paystack']`.
    - `PaymentController::providerWebhook()` (`PaymentController.php:102-108`) only calls `GatewayPaymentService::consumeWebhook()` (collections/charges); neither Hubtel nor Kora has refund webhook parsing or refund initiation endpoints in application code. Both take the `manual` mode branch (`RefundService.php:214-224`).
17. **Are there any inconsistencies between the refund state, payment transaction state, and financial allocation state?**
    `CONFIRMED`: **Three verified inconsistencies:**
    1. `FinancialController.php:33,37` sums `payment_transactions.amount` where `pt.status = 'refunded'`, while `config/stage4c.php:33` sets `mark_transaction_refunded = false` (leaving `payment_transactions.status = 'succeeded'` on refund confirmation) — so `AdminFinancialsPage` reports `refunded_amount = 0.00` even after confirmed refunds, whereas `CustomerFinancialOverviewService.php:64-67` sums confirmed `refund_requests.amount`. Moreover, if `mark_transaction_refunded` were `true`, `FinancialController` would count the full `pt.amount` (not partial refund amounts).
    2. `PaymentAllocationService::allocatedForPayment()` / `eligiblePayments()` / `CustomerCreditService::eligibleReceipts()` ignore `refund_requests`.
    3. `RefundGatewayService::parsePaystackRefundWebhook()` queries legacy `refunds` (`Refund`), completely disconnected from `refund_requests` (`RefundRequest`).
18. **What automated tests currently cover the complete refund lifecycle?**
    `CONFIRMED`:
    - `backend/tests/Feature/Stage4cRefundTest.php` (lines 1–449): 15+ test methods covering manual full/partial lifecycle, duplicate `refund_reference`, over-refunds, allocated/credited exclusion, separation of duties, two-phase `submitting` state on timeout, `confirm_absent` reconciliation, mismatch handling, Paystack `initiateRefund`/`verifyRefund` HTTP fakes, and RBAC permission boundaries (`financials.refunds.view`, `.initiate`, `.approve`).
    - `backend/tests/Feature/Stage4bcCrossStageInvariantTest.php` (lines 214–297): `test_refund_reservation_interacts_with_allocations_and_credit` and `test_duplicate_operations_and_retries_are_rejected_or_idempotent`.
    - **Missing test coverage (`CONFIRMED`):** Zero tests currently call `POST /api/v1/payments/paystack/webhook` with `refund.processed` / `refund.failed` / `refund.pending` payloads, and zero tests reference `App\Models\Refund` or `RefundGatewayService`.

---

## 4. FRONTEND REFUND WORKFLOW (`CONFIRMED`)

- **Route & Navigation:** `/admin/refunds` (`frontend/src/App.tsx:59,152`), sidebar entry gated on `financials.refunds.view`, `.initiate`, `.approve` (`AdminLayout.tsx:136-137`).
- **Screen:** `frontend/src/pages/admin/AdminRefundsPage.tsx` (lines 1–251) consumes `/admin/financials/refunds/*` endpoints backed by `RefundController` (`RefundRequest` + `RefundEvent`), displaying `reconciliation_required` alerts for `submitting` status and full `events` timeline.
- **Customer-Facing Refund Screens:** **None (`CONFIRMED`).** Customers see only aggregate `refunds_total`, `refunds_confirmed_count`, and `refunds_pending_count` in the admin `CustomerDetailModal.tsx:290-295` (fed by `CustomerFinancialOverviewService`).

---

*Document: `docs/PHASE-11B-DEC02-REFUND-LIFECYCLE-INVESTIGATION.md`*
*Phase: 11B — DEC-02 Refund and Financial Architecture Investigation*
