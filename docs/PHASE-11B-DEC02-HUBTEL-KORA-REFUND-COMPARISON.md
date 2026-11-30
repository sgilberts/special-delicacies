# PHASE 11B — DEC-02 HUBTEL VS KORA REFUND CAPABILITY COMPARISON

**Special Delicacies Restaurant Management System**
**Document Type:** Provider Comparison Matrix (DEC-02 Task 3)
**Author:** Antigravity Investigation Agent
**Date:** 30 November 2026
**Status:** COMPLETE — Read-Only Investigation

---

## 1. SIDE-BY-SIDE CAPABILITY MATRIX

| Capability | Hubtel | Kora (Korapay) |
|---|---|---|
| Full refund | DOCUMENTED BUT MERCHANT ENABLEMENT REQUIRED | DOCUMENTED BUT MERCHANT ENABLEMENT REQUIRED |
| Partial refund | CONFIRMED NOT SUPPORTED *(automated API has no `amount` field; manual/support only)* | DOCUMENTED BUT MERCHANT ENABLEMENT REQUIRED |
| Multiple partial refunds | CONFIRMED NOT SUPPORTED *(automated API has no `amount` field)* | NOT VERIFIED *(API accepts partial `amount` + unique `reference`, GHS multi-partial limits unverified)* |
| Refund initiation API | DOCUMENTED BUT MERCHANT ENABLEMENT REQUIRED (`POST https://refund-api.hubtel.com/refund/{account}/order/{orderId}`) | DOCUMENTED BUT MERCHANT ENABLEMENT REQUIRED (`POST https://api.korapay.com/merchant/api/v1/refunds/initiate`) |
| Refund status lookup | NOT VERIFIED *(transaction status API `api-txnstatus.hubtel.com` shows `Refunded`, but dedicated refund failure/pending lookup unverified)* | CONFIRMED SUPPORTED (`GET https://api.korapay.com/merchant/api/v1/refunds/:reference` & `GET /v1/refunds`) |
| Refund webhook | DOCUMENTED BUT MERCHANT ENABLEMENT REQUIRED (`callbackUrl` POST; exact payload schema not verified) | CONFIRMED SUPPORTED (`refund.success`, `refund.failed` via dashboard or `webhook_url`) |
| Refund success event | NOT VERIFIED *(callback payload fields not fully published in public docs)* | CONFIRMED SUPPORTED (`refund.success`, `data.status = "success"`) |
| Refund failure event | NOT VERIFIED *(callback failure payload/status not verified)* | CONFIRMED SUPPORTED (`refund.failed`, `data.status = "failed"`) |
| Refund pending status | CONFIRMED SUPPORTED (`responseCode: "0001"` on initiation) | CONFIRMED SUPPORTED (`status: "processing"` on initiation) |
| Signature verification | NOT VERIFIED *(no HMAC signature documented; relies on IP allowlisting + status API reconciliation)* | CONFIRMED SUPPORTED (`x-korapay-signature` HMAC-SHA256 of `data` JSON using `secret_key`) |
| Idempotency support | NOT VERIFIED *(no merchant `reference`/idempotency key field in documented `POST` body)* | CONFIRMED SUPPORTED (`reference` required, max 50 chars; duplicate `reference` rejected) |
| Original transaction correlation | CONFIRMED SUPPORTED (`{orderId}` path parameter) | CONFIRMED SUPPORTED (`payment_reference` in request & webhook `data`) |
| Refund identifier | NOT VERIFIED *(response returns `orderId`; separate provider refund ID not verified)* | CONFIRMED SUPPORTED (`refund_reference` / `reference`) |
| Sandbox support | CONFIRMED SUPPORTED (`https://developers.hubtel.com/sandbox/v1/refund-api/refund/{account}/order/{transactionId}`) | CONFIRMED SUPPORTED (`https://api.korapay.com/merchant/api/v1/refunds/initiate` with `sk_test_...`) |
| Merchant enablement required | DOCUMENTED BUT MERCHANT ENABLEMENT REQUIRED (IP allowlisting + Retail System Engineer approval) | DOCUMENTED BUT MERCHANT ENABLEMENT REQUIRED (activated account + GHS refund enablement) |
| Automated integration readiness | **Manual-only for now** | **Conditionally ready** |

---

## 2. SUMMARY OF ARCHITECTURAL FIT WITH `RefundRequest` & `RefundEvent`

- **Kora (`Conditionally ready`):**
  - Maps cleanly to `RefundService::submit()` / `reconcile()` / webhook confirmation:
    - `STATUS_SUBMITTING` → `POST /merchant/api/v1/refunds/initiate` with `reference = deterministicProviderIdempotencyKey($refund_reference)` (35 chars ≤ 50-char limit).
    - `STATUS_SUBMITTED` → on `status: "processing"`.
    - `reconcile()` → `GET /merchant/api/v1/refunds/:reference`.
    - `PaymentController::providerWebhook('korapay', ...)` → verify `x-korapay-signature`, handle `refund.success` / `refund.failed`.
  - **Key implementation caution:** Kora amounts are in **major units** (e.g. `40.50` GHS), whereas Paystack uses minor units (pesewas). Exact decimal/minor conversion and raw `data` signature verification must be tested in Kora sandbox before enabling.
- **Hubtel (`Manual-only for now`):**
  - Cannot support automated partial refunds (`amount` not supported on documented Refund API).
  - Lacks documented merchant idempotency key in the `POST` body, creating timeout/retry ambiguity.
  - Requires server outbound IP allowlisting and Hubtel Retail System Engineer enablement, plus confirmation of `{orderId}` vs `transactionId` and callback/status schemas.
  - Keep Hubtel on the existing safe `mode = 'manual'` workflow in `RefundService::submit()` until these gaps are resolved.
