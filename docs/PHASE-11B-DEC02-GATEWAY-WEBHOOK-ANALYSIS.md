# PHASE 11B — DEC-02 GATEWAY WEBHOOK ANALYSIS
**Special Delicacies Restaurant Management System**
**Document Type:** Payment Provider & Webhook Verification Report
**Author:** Antigravity Investigation Agent
**Date:** 30 November 2026
**Status:** VERIFICATION COMPLETE — READ-ONLY

---

> **SAFETY DECLARATION**
> This analysis was performed by source inspection only. Zero live or sandbox
> gateway HTTP requests were made, and no webhook secrets or credentials were modified
> or exposed.

---

## 1. PROVIDER CAPABILITY MATRIX (ACTUAL CODE VS NOT VERIFIED)

| Provider | Charge Collection | Automated Refund Initiation | Refund Lookup / Verification | Refund Webhook Handling |
|:---|:---:|:---:|:---:|:---:|
| **Paystack** | **CONFIRMED** (`GatewayPaymentService::initializePaystackCharge`, `consumeWebhook`) | **CONFIRMED (Implemented, Disabled by Default)** (`GatewayPaymentService::initiateRefund` `lines 62-103`, gated by `stage4c.refunds.provider_submission_enabled = false`) | **CONFIRMED** (`GatewayPaymentService::findRefundByReference` `lines 111-138`, `verifyRefund` `lines 143-162`) | **CONFIRMED BROKEN** (`PaymentController::webhook` `lines 86-96` → `RefundGatewayService` queries legacy `Refund` → calls missing `RefundService::applyGatewayOutcome()`) |
| **Hubtel** | **CONFIRMED** (`initializeHubtelCharge`, `consumeWebhook`) | **CONFIRMED NOT IMPLEMENTED** (`supportsRefunds` returns `false`, `GatewayPaymentService.php:36-39`; manual payout only) | **CONFIRMED NOT IMPLEMENTED** | **CONFIRMED NOT IMPLEMENTED** (`providerWebhook()` `PaymentController.php:102-108` handles charge events only) |
| **Kora (`korapay`)** | **CONFIRMED** (`initializeKoraCharge`, `consumeWebhook`) | **CONFIRMED NOT IMPLEMENTED** (`supportsRefunds` returns `false`, `GatewayPaymentService.php:36-39`; manual payout only) | **CONFIRMED NOT IMPLEMENTED** | **CONFIRMED NOT IMPLEMENTED** (`providerWebhook()` handles charge events only) |
| **Cash / Bank / Manual** | **CONFIRMED** | Manual recording & independent confirmation (`RefundService.php:214-224,356-359`) | Manual reference + evidence | N/A |

**Live Merchant Account Refund Capability (`NOT VERIFIED`):** As noted in `backend/config/stage4c.php:14-16`, whether the restaurant's live Paystack, Hubtel, or Kora merchant accounts have refund APIs enabled is `NOT VERIFIED` (and intentionally disabled behind `STAGE4C_PROVIDER_REFUNDS_ENABLED=false`).

---

## 2. PAYSTACK REFUND WEBHOOK TRACE (`CONFIRMED`)

1. **Endpoint:** `POST /api/v1/payments/paystack/webhook` (`backend/routes/api.php:88`, `throttle:120,1`, public/unauthenticated route secured by HMAC signature).
2. **Controller (`PaymentController::webhook`, `lines 78-96`):**
   - Extracts raw `$payload`, header `x-paystack-signature`, and header `paystack-signature` (`lines 80-82`).
   - Calls `$this->refundGateway->parsePaystackRefundWebhook($payload, $signature, $paystackSignature)` (`line 86`).
   - If `$refundEvent !== null`:
     - If `! $refundEvent['valid']`, returns `401` (`line 88`).
     - If `$refundEvent['refund']` is truthy, calls `$this->refunds->applyGatewayOutcome(...)` (`lines 89-94`).
     - Returns `200 {"success": true}` (`line 95`).
3. **Parser (`RefundGatewayService::parsePaystackRefundWebhook`, `lines 100-139`):**
   - Accepts events `refund.processed`, `refund.failed`, `refund.pending` (`line 105`). Non-refund events return `null` and fall through to `GatewayPaymentService::consumeWebhook()` (`PaymentController.php:98`).
   - **Account Lookup Issue (`CONFIRMED`, `lines 107-108`):** Looks up `PaymentGateway::where('provider', 'paystack')->whereNotNull('secret_key')->orderByDesc('is_default')->first()`. *(Note: if multiple Paystack gateway accounts exist, a non-default account's `webhook_secret` / `secret_key` would fail verification if only default is checked — same single-default assumption exists here.)*
   - **Signature Verification (`line 110` → `GatewayPaymentService::validPaystackWebhookSignature`, `lines 671-696`):**
     - Supports `paystack-signature` (`t=<unix>,v1=sha512:<hex>`) with 300-second replay window using `webhook_secret`.
     - Falls back to legacy `x-paystack-signature` (`hash_hmac('sha512', $payload, $gateway->secret_key)`) when `paystack-signature` is absent.
   - **Critical Lookup Failure (`CONFIRMED`, `lines 115-125`):**
     - Checks `$providerReference = data_get($data, 'id') ?? data_get($data, 'refund_reference')` against **`Refund::query()->where('gateway_reference', ...)`** (`line 117`).
     - Fallback checks `merchant_note` regex `/REF-\d{4}-\d{8}/` against **`Refund::query()->where('refund_reference', ...)`** (`lines 121-124`).
     - **Double Mismatch:**
       1. Queries the empty/legacy `refunds` table instead of `refund_requests` (`provider_refund_reference` / `refund_reference`).
       2. `GatewayPaymentService::initiateRefund()` (`line 74`) sends `'merchant_note' => 'Refund '.$refundReference` (e.g. `'Refund refund-ref-0001'`), which does **not** match `/REF-\d{4}-\d{8}/`, and sends `'reference' => $idempotencyKey` (`line 73`, `'sdr'.substr(sha256(...), 0, 32)`), which the webhook parser does **not** inspect at all (`data.reference` is ignored)!
   - **Missing Outcome Handler (`CONFIRMED`, `PaymentController.php:90`):**
     - Even if `RefundGatewayService` matched a record, `RefundService` has **no** `applyGatewayOutcome()` method, causing a fatal `Error` and HTTP `500` on webhook delivery.

---

## 3. WEBHOOK REPLAY & IDEMPOTENCY ANALYSIS (`CONFIRMED`)

- **Signature Replay Window:** `paystack-signature` enforces `abs(time() - $timestamp) <= 300` (`GatewayPaymentService.php:686`); legacy `x-paystack-signature` has no timestamp check (`lines 694-695`).
- **State Machine Idempotency (Currently Absent for Refund Webhooks):**
  - When `applyGatewayOutcome()` is eventually designed/implemented under owner approval, it must enforce row locking (`RefundRequest::query()->lockForUpdate()`), verify `amount_minor` and `currency` match `$refundRequest` before advancing status, treat duplicate `processed` deliveries on an already-`confirmed` refund as a safe no-op returning `200`, and prevent a late `pending` or `failed` webhook from downgrading a `confirmed` refund.

---

## 4. HUBTEL & KORA TECHNICAL ASSESSMENT

- **Implemented Behaviour (`CONFIRMED`):**
  - `GatewayPaymentService.php:31-39` documents: *"Hubtel and Korapay collections have no refund endpoint implemented, so they must use the manual path."*
  - `PaymentController::providerWebhook('hubtel'|'korapay')` (`lines 102-108`) validates `x-korapay-signature` (for Kora; empty header check for Hubtel collection callback) and invokes `GatewayPaymentService::consumeWebhook()` (`lines 374-455`) which handles payment charge verification only.
- **Unverified Provider API Contracts (`NOT VERIFIED`):**
  - Whether Hubtel or Kora merchant APIs support server-to-server automated refunds for Ghana MoMo/card collections, what their authentication/signing rules are, and whether payouts require separate merchant wallets/approvals are **NOT VERIFIED** and must undergo separate technical validation before any automated Hubtel/Kora refund work is scoped.

---

*Document: `docs/PHASE-11B-DEC02-GATEWAY-WEBHOOK-ANALYSIS.md`*
*Phase: 11B — DEC-02 Refund and Financial Architecture Investigation*
