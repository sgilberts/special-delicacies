# PHASE 11B — DEC-02 HUBTEL REFUND CAPABILITY INVESTIGATION

**Special Delicacies Restaurant Management System**
**Document Type:** Read-Only Provider Capability Investigation (DEC-02 Task 3)
**Author:** Antigravity Investigation Agent
**Date:** 30 November 2026
**Status:** COMPLETE — Read-Only Investigation

---

> **EVIDENCE & CREDENTIAL DECLARATION**
> All findings are derived exclusively from Hubtel's official developer documentation (accessed 30 November 2026) and existing Special Delicacies source files. No live/sandbox Hubtel API calls were executed, no credentials were accessed or exposed, and no source code or configuration was modified.

---

## 1. EXISTING APPLICATION INTEGRATION (`CONFIRMED`)

Inspected in:
- `backend/app/Services/GatewayPaymentService.php`
- `backend/app/Services/RefundService.php`
- `backend/app/Services/RefundGatewayService.php`
- `backend/app/Http/Controllers/Api/V1/PaymentController.php`
- `backend/config/stage4c.php`

Current Hubtel behavior in Special Delicacies:
- **Collections:** Uses `POST https://payproxyapi.hubtel.com/items/initiate` with HTTP Basic Auth (`public_key` = API ID, `secret_key` = API Key) and `configuration['collection_account_number']` (`merchantAccountNumber`).
- **Status Verification (Charges):** Uses `GET https://api-txnstatus.hubtel.com/transactions/{collection_account_number}/status?clientReference={reference}` with HTTP Basic Auth.
- **Webhooks (Charges):** `PaymentController::providerWebhook('hubtel', ...)` delegates to `GatewayPaymentService::consumeWebhook('hubtel', ...)`. Hubtel collection callbacks are reconciled by calling `verifyHubtel()` / `verifyDepositCharge()` against `api-txnstatus.hubtel.com` rather than trusting an unverified webhook payload.
- **Refunds:** `GatewayPaymentService::supportsRefunds('hubtel')` returns `false`, and `config/stage4c.php` lists only `['paystack']` in `providers_with_refund_support`. Consequently, `RefundService::submit()` records Hubtel refunds as `mode = 'manual'` (`STATUS_SUBMITTED`), requiring manual payout and independent staff confirmation.

---

## 2. REFUND INITIATION CAPABILITIES

### 2.1 Documented Hubtel Refund API (`DOCUMENTED` / `CONFIRMED` in Official Docs)
- **Endpoint (Production):** `POST https://refund-api.hubtel.com/refund/{Collection_Account_Number}/order/{orderId}`
- **Endpoint (Sandbox):** `POST https://developers.hubtel.com/sandbox/v1/refund-api/refund/{accountNumber}/order/{transactionId}`
- **Request Body:**
  ```json
  {
    "callbackUrl": "https://yourdomain.com/webhook/hubtel-refund"
  }
  ```
- **Immediate Response (`200` / Accepted):**
  ```json
  {
    "message": "Transaction pending. Expect callback request for final state.",
    "responseCode": "0001",
    "data": {
      "orderId": "b230733cd56b4a0fad820e39f66bc27c"
    }
  }
  ```

### 2.2 Full vs. Partial Refunds
- **Full Refunds (`CONFIRMED` Documented):** Hubtel's documented Refund API processes **full refunds** for completed transactions (typically within a **45-day** window).
- **Partial Refunds (`NOT SUPPORTED` via Automated API / `NOT VERIFIED`):** The documented `POST /refund/{Collection_Account_Number}/order/{orderId}` endpoint accepts **no `amount` parameter** in its request body. Hubtel documentation indicates custom requests such as partial refunds or specific disputes are handled via Hubtel support (`support@hubtel.com`) or merchant dashboard/support intervention rather than the standard automated Refund API.
- **Multiple Partial Refunds (`NOT SUPPORTED` via Automated API):** Because the automated API has no `amount` parameter and operates per `orderId`, multiple partial refunds against one original payment cannot be automated via the documented endpoint.

---

## 3. REFUND STATUS VERIFICATION & ASYNCHRONOUS LIFECYCLE

- **Synchronous vs. Asynchronous (`CONFIRMED` Documented):** Refund initiation is **asynchronous**. Immediate `responseCode: "0001"` means `"Transaction pending. Expect callback request for final state."` — it **must not** be treated as refund completion.
- **Status Lookup (`CONFIRMED` Documented for Transactions / `LIKELY` for Refunds):** Hubtel's Transaction Status Check API (`GET https://api-txnstatus.hubtel.com/transactions/{account}/status`) documents transaction states including `Paid`, `Unpaid`, and `Refunded` using `clientReference`, `hubtelTransactionId`, or `networkTransactionId`. However, whether `api-txnstatus.hubtel.com` reliably reflects intermediate refund states (pending vs. failed vs. completed) or provides a separate refund identifier is **NOT VERIFIED** in public documentation.
- **Pending Duration & Final Outcome:** Hubtel documentation states that if a callback is delayed or missing (e.g., after 5 minutes for transactions), merchants should query the Transaction Status Check API. Exact SLA/timeout for pending mobile-money refunds and whether failed refunds revert status to `Paid` or emit a specific refund-failure callback is **NOT VERIFIED**.

---

## 4. WEBHOOKS & CALLBACKS

- **Callback Mechanism (`CONFIRMED` Documented):** Hubtel sends an asynchronous HTTP `POST` notification to the `callbackUrl` supplied in the `POST /refund/...` request body.
- **Exact Refund Event Names & Payload Fields (`NOT VERIFIED`):** Unlike Paystack (`refund.processed`, `refund.failed`, `refund.pending`) or Kora (`refund.success`, `refund.failed`), Hubtel's public documentation retrieved during this investigation did **not** publish a complete JSON schema of all refund callback fields (e.g., distinct `refundId`, failure reason field, or refund amount field).
- **Webhook Signature Verification (`NOT VERIFIED` / `LIKELY ABSENT`):** Hubtel's existing collection integration in `GatewayPaymentService.php` does **not** use a webhook HMAC signature header; instead, it treats incoming callbacks as untrusted triggers and reconciles via authenticated `GET https://api-txnstatus.hubtel.com/...`. No HMAC signature header was found in Hubtel's refund API documentation.
- **Retry / Ordering Guarantees (`NOT VERIFIED`):** Public documentation did not specify exact retry backoff schedules or event ordering guarantees for refund callbacks.

---

## 5. AUTHENTICATION, ENVIRONMENT & ACCESS REQUIREMENTS

- **Authentication (`CONFIRMED` Documented):** HTTP Basic Authentication (`Authorization: Basic <Base64(API_ID:API_KEY)>`), matching Special Delicacies' existing `public_key` / `secret_key` storage pattern in `PaymentGateway`.
- **Merchant Identifier (`CONFIRMED` Documented):** `Collection_Account_Number` (already stored as `configuration['collection_account_number']`).
- **IP Allowlisting (`CONFIRMED` Documented — Critical Prerequisite):** Hubtel's Refund API documentation explicitly notes that `refund-api.hubtel.com` requests are restricted to **whitelisted server outbound IP addresses** shared with a Hubtel Retail System Engineer.
- **Transaction Identifier (`CONFIRMED` Documented):** Path parameter `{orderId}` (Hubtel's order/transaction ID). Note: Special Delicacies stores `clientReference` (`transaction_reference`) and `provider_reference` (`transactionId` from status check). Whether `transactionId` from `api-txnstatus.hubtel.com` is always identical to `{orderId}` required by `refund-api.hubtel.com` must be confirmed with Hubtel.
- **Sandbox (`CONFIRMED` Documented):** Sandbox endpoint exists at `https://developers.hubtel.com/sandbox/v1/refund-api/refund/{accountNumber}/order/{transactionId}`.
- **Merchant Enablement (`DOCUMENTED BUT MERCHANT ENABLEMENT REQUIRED`):** Requires explicit IP allowlisting and Hubtel Retail System Engineer / merchant account enablement.

---

## 6. IDEMPOTENCY & CORRELATION WITH `RefundRequest` / `RefundEvent`

- **Merchant-Supplied Idempotency Keys (`NOT VERIFIED` / `LIKELY NOT SUPPORTED`):** The documented `POST https://refund-api.hubtel.com/refund/{Collection_Account_Number}/order/{orderId}` request body accepts only `{"callbackUrl": "..."}` — there is no documented `reference` or `idempotencyKey` field in the request body.
- **Timeout / Duplicate Risk:** Because no merchant-supplied refund reference is documented in the initiation body, if a `POST /refund/...` call times out at the network layer, the application cannot safely distinguish a duplicate submission from an original submission without querying status first or risking double-refunding if Hubtel does not deduplicate per `orderId`.
- **Mapping to `RefundRequest` / `RefundEvent`:**
  - `RefundRequest::STATUS_SUBMITTING` → would hold in-flight state before calling `refund-api.hubtel.com`.
  - `RefundRequest::STATUS_SUBMITTED` → on `responseCode: "0001"` (`Transaction pending`).
  - `RefundRequest::STATUS_CONFIRMED` / `STATUS_FAILED` → only after authenticated status reconciliation (`api-txnstatus.hubtel.com`) or verified callback confirms final state.
  - Because partial refunds are not supported by the automated API, any Hubtel partial refund must remain **manual** (or use customer credit).

---

## 7. FINANCIAL & OPERATIONAL SAFETY ASSESSMENT (`HUBTEL`)

1. **Can Hubtel confirm funds were returned?** Partially: `responseCode: "0001"` only means *pending*, never *completed*. Final confirmation requires callback + authenticated status check (`Refunded` on `api-txnstatus.hubtel.com`).
2. **Gaps preventing immediate safe automation:**
   - No documented `amount` parameter (no automated partial refunds).
   - No documented merchant idempotency key in the `POST` body.
   - Exact refund callback JSON schema and failure status representation on `api-txnstatus.hubtel.com` are not verified.
   - Server IP allowlisting + merchant enablement with Hubtel Retail System Engineer not yet completed/verified for Special Delicacies.
3. **Recommendation:** **Manual-only for now** (or **Conditionally ready** for *full refunds only* once Hubtel confirms IP allowlisting, `{orderId}` vs `transactionId` mapping, `api-txnstatus` refund failure behavior, and callback payload schema).
