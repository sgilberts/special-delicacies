# PHASE 11B.3.1 — REFUND AND FINANCIAL ARCHITECTURE VERIFICATION
**Special Delicacies Restaurant Management System**
**Document Type:** Refund Lifecycle & Financial Architecture Verification
**Author:** Antigravity Verification Agent
**Date:** 30 November 2026
**Status:** VERIFICATION COMPLETE — READ-ONLY

---

> **SAFETY DECLARATION**
> This is a read-only verification report. No refund models, services, migrations,
> payment provider settings, or financial data were modified.

---

## 1. PURPOSE

This report traces the actual refund lifecycle across all models, services, controllers, and gateway webhooks, resolves discrepancies between Phase 11A.1 and Phase 11B.3 regarding refunds, and verifies the capabilities and decimal-precision inconsistencies of the existing financial architecture.

---

## 2. REFUND ARCHITECTURE VERIFICATION (`CONFIRMED`)

### 2.1 Competing Models & Tables
1. **Batch 28 Legacy Model:** `App\Models\Refund` (`backend/app/Models/Refund.php:19`) backed by `refunds` (`2026_11_27_000001_create_stage4c_refunds_table.php`).
2. **Batch 29 Event-Sourced Model (Active):** `App\Models\RefundRequest` (`backend/app/Models/RefundRequest.php:17`) + `App\Models\RefundEvent` backed by `refund_requests` and `refund_events` (`2026_11_27_000001_create_refund_requests_and_events_tables.php`).

### 2.2 End-to-End Refund Lifecycle Trace (`CONFIRMED`)

| Step | Entry Point / Caller | Service & Method | Model / Table Read & Written |
|:---|:---|:---|:---|
| 1. Admin list / show / eligible payments | `Admin\RefundController@index,show,eligiblePayments` (`RefundController.php:15-40`) | `RefundService::list,show,eligiblePayments` (`RefundService.php:24-89`) | Reads `RefundRequest` (`refund_requests`), `RefundEvent` (`refund_events`), `PaymentTransaction` |
| 2. Create refund request | `Admin\RefundController@store` (`RefundController.php:42-58`) | `RefundService::create` (`RefundService.php:91-140`) | Writes `RefundRequest` (`status = 'requested'`) + `RefundEvent` (`event = 'requested'`) |
| 3. Approve / Reject | `Admin\RefundController@approve,reject` (`RefundController.php:60-79`) | `RefundService::approve,reject` (`RefundService.php:142-185`) | Updates `RefundRequest` (`approved`/`rejected`) + writes `RefundEvent` |
| 4. Submit refund (Manual vs Automated) | `Admin\RefundController@submit` | `RefundService::submit` (`RefundService.php:203-273`) | If manual or non-Paystack: sets `status = 'submitted'`, `metadata['mode'] = 'manual'`. If Paystack enabled: sets `status = 'submitting'`, calls **`GatewayPaymentService::initiateRefund()`** (`GatewayPaymentService.php:62`, NOT `RefundGatewayService`), then records `submitted` or keeps `submitting`. |
| 5. Reconcile unresolved `submitting` | `Admin\RefundController@reconcile` | `RefundService::reconcile` (`RefundService.php:285+`) | Calls `GatewayPaymentService::findRefundByReference()` (`GatewayPaymentService.php:111`) |
| 6. **Paystack Webhook Callback (BROKEN)** | `PaymentController@webhook` (`PaymentController.php:78-96`) | **`RefundGatewayService::parsePaystackRefundWebhook()`** (`RefundGatewayService.php:100-139`) → **`RefundService::applyGatewayOutcome()`** (`PaymentController.php:90`) | **DEFECT FOUND:** `RefundGatewayService.php:117,123` queries **`Refund::query()`** (Batch 28 `refunds` table), NOT `RefundRequest`! Furthermore, `PaymentController.php:90` calls `$this->refunds->applyGatewayOutcome(...)` on `RefundService`, **which does not exist on `RefundService.php`** (confirmed across all of `backend/app/`). |
| 7. Hubtel & Kora Refunds | `RefundService::submit` (`RefundService.php:214`) + `RefundGatewayService::supportsAutomatedRefunds` (`RefundGatewayService.php:39-42`) | `Stage4cPolicy` / `GatewayPaymentService::supportsRefunds` (`GatewayPaymentService.php:36`) | Automated refunds are **not implemented** for Hubtel or Kora. Both are recorded as **manual** refund outcomes (`mode = 'manual'`), and `providerWebhook()` (`PaymentController.php:102-108`) has no refund-event parser for Hubtel/Kora. |

### 2.3 Discrepancy Resolution (Phase 11A.1 vs Phase 11B.3) (`CONFIRMED`)
- **Phase 11A.1 (`ISS-04` / `DEC-02`)** stated `RefundGatewayService.php:117` queries `Refund::query()` during Paystack webhook processing while `RefundController` queries `RefundRequest`. That is **CONFIRMED** (`RefundGatewayService.php:7,50,67,117,123,142` all type-hint/query `App\Models\Refund`).
- **Additional Finding (`CONFIRMED`):** `RefundGatewayService::submit()` and `verify()` are **dead code** not called by `RefundService` (which uses `GatewayPaymentService::initiateRefund()` and `findRefundByReference()`). Only `RefundGatewayService::parsePaystackRefundWebhook()` is called by `PaymentController::webhook()`, and its return value (`$refundEvent['refund']`) would crash with `Call to undefined method App\Services\RefundService::applyGatewayOutcome()` if a `Refund` record were ever matched!
- **Phase 11B.3 (`DEC-02`)** correctly recommended standardising on `RefundRequest` + `RefundEvent` (Batch 29), **but** Stage 11B.6 remediation must also fix `PaymentController@webhook` + `RefundGatewayService::parsePaystackRefundWebhook()` (to query `RefundRequest` and invoke a real `RefundService` webhook-outcome handler) rather than only updating `RefundGatewayService`.

---

## 3. FINANCIAL ARCHITECTURE DEPENDENCIES (`CONFIRMED`)

### 3.1 Existing Capabilities vs Missing Capabilities

| Component | Source File | Existing Capabilities (`CONFIRMED`) | Genuinely Missing Capabilities (`CONFIRMED`) |
|:---|:---|:---|:---|
| **Order Engine** | `backend/app/Services/OrderService.php` | `createOrder()`, `updateStatus()`, `confirmPayment()`, `confirmDeliveryFeeCash()`, `broadcastStatusEvent()`. Supports `dine_in` and `delivery`. | No `organisation_id` on `orders` (`DEC-03`); no `commercial_document_id` on `orders` (`DEC-04`); `order_type` enum limited to `dine_in`/`delivery`; no catering/corporate/school order linkage. |
| **Commercial Documents** | `backend/app/Services/CommercialDocumentService.php` | `create()`, `updateDraft()`, `issue()`, `customerTransition()` (`accept`/`decline`), `staffTransition()`, `expireIfNeeded()`, integer-cent line/tax/discount math (`scaledInteger`, `roundDivide`, `money`). | No quote-to-invoice promotion method linking an accepted quotation to a generated invoice; no `payment_schedule` / deposit-terms table; no link to `orders`. |
| **Payment Allocations** | `backend/app/Services/PaymentAllocationService.php` | `eligiblePayments()`, `eligibleInvoices()`, `balance()`, `preview()`, `allocate()`, `reverse()`, `availableMinorForPayment()`, `invoiceOutstandingMinor()`, integer minor-unit helpers (`toMinorUnits`, `formatMinorUnits`). | Allocates `PaymentTransaction` (`payment_purpose = 'invoice'`) to `CommercialDocument` (`invoice`), **not** to `orders`. Partial/deposit payments for `orders` without a `CommercialDocument` are not supported. |
| **Customer Credit** | `backend/app/Services/CustomerCreditService.php` | `classifyReceipt()`, `designateCredit()`, `applyCredit()`, append-only `CustomerCreditLedgerEntry` with before/after snapshots for credit, payment unallocated, and invoice outstanding. | `classifyReceipt()` (`lines 76-88`) does not catch/check `operation_reference` uniqueness across different `payment_transaction_id`s (`ISS-03`). |
| **Deposits** | `backend/app/Services/DepositService.php`, `DepositReceiptService.php` | `initiateOnline()`, `recordStaffDeposit()`, `decideStaffDeposit()` (dual control), `customerHistory()`, `staffDeposits()`, `DepositReceiptService::complete()`. | Routes missing from `backend/routes/api.php` (`ISS-01` / `DEC-01`). |
| **Payment Gateways** | `backend/app/Services/GatewayPaymentService.php`, `PaymentTransactionService.php` | Paystack, Hubtel, Kora checkout & webhook consumption; `PaymentTransaction` model (`order_id` or standalone `payment_purpose = 'invoice'`). | `PaymentTransactionService` order-payment webhooks assume full-order payment for retail orders. |

---

## 4. DECIMAL PRECISION INCONSISTENCY (`CONFIRMED`)

Inspection of `backend/database/migrations/*.php` confirms three distinct `decimal` scales across financial tables:

| Scale | Tables & Columns (`CONFIRMED`) | Migration File |
|:---|:---|:---|
| `DECIMAL(10, 2)` | `menu_items.price`; `delivery_zones.delivery_fee`; `orders.subtotal`, `delivery_fee`, `total`, `grand_total`; `order_items.unit_price`, `line_total` | `2026_11_22_230002`, `2026_11_22_230004`, `2026_11_22_230005`, `2026_11_26_000005` |
| `DECIMAL(12, 2)` | `payment_transactions.amount` | `2026_11_24_000003_create_payment_transactions_table.php:18` |
| `DECIMAL(14, 2)` | `commercial_documents.*` (`subtotal`, `discount_amount`, `tax_amount`, `total`); `commercial_document_lines.*` (`unit_price`, `discount_amount`, `line_subtotal`, `tax_amount`, `line_total`); `payment_allocation_operations.*`; `payment_allocations.*`; `payment_allocation_reversals.*`; `customer_credit_ledger_entries.*`; `refund_requests.amount`; `refunds.amount`; `credit_reversal_requests.amount`; `credit_notes.*` | `2026_11_25_000008`, `2026_11_25_000010`, `2026_11_26_000003`, `2026_11_27_000001`, `2026_11_27_000003` |
| `DECIMAL(12, 3)` / `(7, 4)` | `commercial_document_lines.quantity` `(12,3)`, `tax_rate` `(7,4)`; `credit_note_lines.quantity` `(12,3)` | `2026_11_25_000008`, `2026_11_27_000003` |

**Impact Assessment (`CONFIRMED`):**
- All Stage 4A/4B/4C commercial, allocation, credit, and refund tables already use `DECIMAL(14,2)` and integer minor-unit arithmetic (`PaymentAllocationService::toMinorUnits()`).
- Retail `orders` (`10,2`) and `payment_transactions` (`12,2`) have smaller maximums (up to GH₵ 99,999,999.99 on `orders`), which is safe for retail orders, **but** if high-value corporate/catering orders ever exceed `99,999,999.99` or aggregate into `commercial_documents`, `orders` (`10,2`) would overflow before `commercial_documents` (`14,2`). Standardising new tables on `DECIMAL(14,2)` is appropriate; altering `orders` / `payment_transactions` is not urgent unless single orders exceed GH₵ 99.9M.

---

*Document: `docs/PHASE-11B31-REFUND-AND-FINANCIAL-ARCHITECTURE-VERIFICATION.md`*
*Phase: 11B.3.1 — Roadmap Reconciliation and Stage 11B.4 Readiness Verification*
