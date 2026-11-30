# PHASE 11B — DEC-02 KORA (KORAPAY) REFUND CAPABILITY INVESTIGATION

**Special Delicacies Restaurant Management System**
**Document Type:** Read-Only Provider Capability Investigation (DEC-02 Task 3)
**Author:** Antigravity Investigation Agent
**Date:** 30 November 2026
**Status:** COMPLETE — Read-Only Investigation

---

> **EVIDENCE & CREDENTIAL DECLARATION**
> All findings are derived exclusively from Kora's (Korapay) official developer documentation (accessed 30 November 2026) and existing Special Delicacies source files. No live/sandbox Kora API calls were executed, no credentials were accessed or exposed, and no source code or configuration was modified.

---

## 1. EXISTING APPLICATION INTEGRATION (`CONFIRMED`)

Inspected in:
- `backend/app/Services/GatewayPaymentService.php`
- `backend/app/Services/RefundService.php`
- `backend/app/Http/Controllers/Api/V1/PaymentController.php`
- `backend/config/stage4c.php`

Current Kora (`korapay`) behavior in Special Delicacies:
- **Collections:** Uses `POST https://api.korapay.com/merchant/api/v1/charges/initialize` with `Authorization: Bearer <secret_key>` (`secret_key` only required in `hasCredentials()`).
- **Status Verification (Charges):** Uses `GET https://api.korapay.com/merchant/api/v1/charges/{reference}` with Bearer auth.
- **Webhooks (Charges):** `PaymentController::providerWebhook('korapay', ...)` passes `x-korapay-signature` header to `GatewayPaymentService::consumeWebhook('korapay', ...)`. Kora signs `json_encode($body['data'])` using HMAC-SHA256 with `$gateway->secret_key`.
- **Refunds:** `GatewayPaymentService::supportsRefunds('korapay')` returns `false`, and `config/stage4c.php` excludes `korapay` from `providers_with_refund_support`. Currently, Kora refunds use the `mode = 'manual'` workflow in `RefundService::submit()`.

---

## 2. REFUND INITIATION CAPABILITIES

### 2.1 Documented Kora Refunds API (`CONFIRMED` Documented)
- **Endpoint (Live & Sandbox):** `POST https://api.korapay.com/merchant/api/v1/refunds/initiate`
- **Authentication:** `Authorization: Bearer <YOUR_SECRET_KEY>` (`sk_live_...` or `sk_test_...`).
- **Request Body Parameters:**
  - `payment_reference` *(String, Required)*: Original payment transaction reference.
  - `reference` *(String, Required, max 50 chars)*: Unique merchant-generated refund reference.
  - `amount` *(Number, Optional)*: Amount to refund in major currency units (e.g. `120`). If omitted, Kora refunds the **full** original transaction amount.
  - `reason` *(String, Optional, max 200 chars)*: Reason for the refund.
  - `webhook_url` *(String, Optional, max 200 chars)*: Per-request webhook URL for async refund notifications.
- **Example Immediate Response:**
  ```json
  {
    "status": true,
    "message": "Refund successfully initiated",
    "data": {
      "refund_reference": "TXN-123456",
      "refund_date": "2025-04-03T08:27:22.646Z",
      "status": "processing",
      "payment_reference": "TXN-234",
      "reason": "Customer requested refund",
      "amount_returned": 120,
      "currency": "NGN"
    }
  }
  ```

### 2.2 Full, Partial, and Multiple Partial Refunds
- **Full Refunds (`CONFIRMED` Documented):** Supported via API (omitting `amount` or passing full amount) and via Kora Dashboard.
- **Partial Refunds (`CONFIRMED` Documented):** Supported via API by passing a custom `amount` less than the original payment amount, and via Kora Dashboard.
- **Multiple Partial Refunds (`LIKELY SUPPORTED` / `NOT VERIFIED` for GHS edge cases):** Kora documentation allows partial amounts per unique `reference` against a `payment_reference`; however, explicit confirmation of whether multiple sequential partial refunds against a single **GHS Mobile Money** transaction are permitted without processor limits should be confirmed with Kora support.
- **Destination & Currencies (`CONFIRMED` Documented):** Refunds return to the original payment source/account and support **GHS** (alongside NGN, KES, ZAR, EGP, XAF, XOF). Deducted from active Kora merchant balance; Kora charges no extra refund fee, while original collection fees are non-refundable.

---

## 3. REFUND STATUS VERIFICATION

- **Synchronous Response (`CONFIRMED` Documented):** Initiation returns `status: "processing"` (or `success` / `failed`), meaning the refund is accepted for processing — **not** necessarily settled immediately.
- **Single Refund Lookup (`CONFIRMED` Documented):**
  - `GET https://api.korapay.com/merchant/api/v1/refunds/:reference` (Bearer auth) — retrieves details and status (`processing`, `success`, `failed`) by refund reference.
- **List/Filter Refunds (`CONFIRMED` Documented):**
  - `GET https://api.korapay.com/merchant/api/v1/refunds` (filterable by `status`, `currency`, pagination).
- **Documented Statuses (`CONFIRMED` Documented):** `processing`, `success`, `failed`.

---

## 4. WEBHOOKS & CALLBACKS

- **Refund Webhook Events (`CONFIRMED` Documented):**
  - `refund.success`
  - `refund.failed`
- **Payload Structure (`CONFIRMED` Documented):**
  ```json
  {
    "event": "refund.success",
    "data": {
      "amount": 120,
      "fee": 0,
      "currency": "NGN",
      "status": "success",
      "reference": "TXN-123456",
      "payment_reference": "TXN-234",
      "refund_date": "2025-04-03T08:27:22.646Z"
    }
  }
  ```
- **Signature Verification (`CONFIRMED` Documented & Already Implemented for Charges):**
  - Header: `x-korapay-signature`
  - Algorithm: HMAC-SHA256 of `JSON.stringify(data)` (not the full outer envelope, only the `data` object) using merchant `secret_key`.
  - Note: `GatewayPaymentService::consumeWebhook('korapay', ...)` already implements this exact verification for `charge.*` events (`hash_hmac('sha256', json_encode($data), $gateway->secret_key)`). *(Note: JSON key ordering/float formatting differences between raw `data` substring vs re-encoded `json_encode($data)` should be tested carefully against live/sandbox Kora refund payloads.)*
- **Retry & Acknowledgement (`CONFIRMED` Documented):**
  - Server must return `200 OK` promptly.
  - Non-2xx or timeout triggers retries; Kora Dashboard also supports manual **Resend Webhook**.
  - Duplicate deliveries are possible during retries — merchant must deduplicate by `reference`.

---

## 5. AUTHENTICATION, SANDBOX & MERCHANT ENABLEMENT

- **Authentication (`CONFIRMED` Documented):** Bearer token using `secret_key` (`Authorization: Bearer sk_...`). Matches Special Delicacies' existing `PaymentGateway` schema (`secret_key` encrypted).
- **Sandbox (`CONFIRMED` Documented):** Same `/merchant/api/v1/refunds/*` endpoints work in sandbox using test secret keys (`sk_test_...`).
- **Merchant Enablement (`DOCUMENTED BUT MERCHANT ENABLEMENT REQUIRED`):** Live operations require an activated Kora merchant account, and sufficient Kora merchant balance in GHS to cover refund deductions. Whether Special Delicacies' specific Kora merchant account has GHS Refunds API enabled (especially for GHS Mobile Money vs. Card) is **NOT VERIFIED**.

---

## 6. IDEMPOTENCY & CORRELATION WITH `RefundRequest` / `RefundEvent`

- **Merchant-Supplied Unique Reference (`CONFIRMED` Documented):** `reference` (required, max 50 chars). Special Delicacies' `RefundService::deterministicProviderIdempotencyKey()` produces a 35-char string (`sdr` + 32 hex chars), which fits within Kora's 50-char limit!
- **Duplicate Protection (`CONFIRMED` Documented):** Reusing a `reference` triggers a duplicate reference error rather than silently creating a second transaction, and `GET /merchant/api/v1/refunds/:reference` allows deterministic reconciliation if `POST /refunds/initiate` times out.
- **Mapping to `RefundRequest` / `RefundEvent`:**
  - `RefundRequest::STATUS_SUBMITTING` → commit intent + `provider_idempotency_key` (35 chars) before calling `POST /merchant/api/v1/refunds/initiate`.
  - `RefundRequest::STATUS_SUBMITTED` → when Kora returns `status: "processing"`.
  - `RefundService::reconcile()` → `GET /merchant/api/v1/refunds/{idempotencyKey}` can verify whether a timed-out request exists on Kora.
  - `PaymentController::providerWebhook('korapay', ...)` → verify `x-korapay-signature`, route `refund.success` / `refund.failed` to `RefundService::applyGatewayOutcome()` (or a Kora-equivalent outcome handler).
  - **Important Unit Conversion Note:** Kora's `amount` in `POST /refunds/initiate` and webhook `data.amount` is in **major currency units** (e.g., `120` or `40.50`), whereas Paystack uses minor units (pesewas). Any future Kora implementation must convert cleanly to/from integer minor units (`PaymentAllocationService::toMinorUnits()`) without float drift.

---

## 7. FINANCIAL & OPERATIONAL SAFETY ASSESSMENT (`KORA`)

1. **Can Kora confirm funds were returned?** **Yes** — via `refund.success` / `refund.failed` signed webhooks and `GET /merchant/api/v1/refunds/:reference` status lookup.
2. **Immediate acceptance vs. completion:** `POST /refunds/initiate` returning `processing` means *submitted*, not *confirmed*. Only `status: "success"` (via webhook or `GET /refunds/:reference`) may transition `RefundRequest` to `STATUS_CONFIRMED`.
3. **Remaining gaps before enabling:**
   - Merchant-level verification that Special Delicacies' Kora account has GHS refunds enabled (including Mobile Money).
   - Verification of `GET /v1/refunds/:reference` exact response schema and `refund.success` / `refund.failed` raw `data` signature serialization in Kora sandbox.
4. **Recommendation:** **Conditionally ready** — Kora has a complete, well-documented automated refund lifecycle (full & partial refunds, unique `reference`, `GET` status lookup, and HMAC-SHA256 signed `refund.success`/`refund.failed` webhooks) that maps cleanly to `RefundRequest`/`RefundEvent`, pending merchant account enablement verification and sandbox payload/signature testing.
