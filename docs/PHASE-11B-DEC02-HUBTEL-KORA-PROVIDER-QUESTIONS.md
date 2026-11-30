# PHASE 11B — DEC-02 HUBTEL & KORA PROVIDER SUPPORT QUESTIONS

**Special Delicacies Restaurant Management System**
**Document Type:** Owner Review — Provider Support Questionnaires (DEC-02 Task 3)
**Author:** Antigravity Investigation Agent
**Date:** 30 November 2026
**Status:** DRAFT FOR OWNER REVIEW — **NOT SENT TO PROVIDERS**

---

> **NOTICE:** Per DEC-02 Task 3 rules, these questions have **not** been sent to Hubtel or Kora. They are prepared for the project owner to review and submit through the appropriate merchant support channels.

---

## 1. QUESTIONS FOR HUBTEL SUPPORT / RETAIL SYSTEM ENGINEER

1. **Merchant Account & IP Allowlisting:**
   - Is our Hubtel merchant collection account enabled for the automated Refund API (`https://refund-api.hubtel.com/refund/{Collection_Account_Number}/order/{orderId}`)?
   - What is the exact onboarding/approval process to whitelist our production and staging server outbound IP addresses?
2. **Transaction vs. Order Identifier:**
   - Does the `{orderId}` path parameter in `POST /refund/{Collection_Account_Number}/order/{orderId}` correspond to `transactionId` returned by `api-txnstatus.hubtel.com`, or is a separate Hubtel `orderId` required?
3. **Partial Refunds:**
   - Is there any API parameter or separate endpoint for partial refunds on Online Checkout / Mobile Money collections, or are automated API refunds strictly full-amount only (with partial refunds handled manually via Hubtel support)?
4. **Idempotency & Timeout Safety:**
   - If a `POST /refund/...` request times out after reaching Hubtel, what happens if we retry the same `POST` call for the same `{orderId}`? Does Hubtel deduplicate per `{orderId}`, or does it accept a client-supplied idempotency key header/field?
5. **Callback Payload & Signature:**
   - What is the exact JSON schema (all field names, types, and status/responseCode values) sent to `callbackUrl` for both **successful** and **failed** refunds?
   - Does Hubtel sign refund callbacks (e.g., via an HMAC header), or is IP allowlisting + calling `api-txnstatus.hubtel.com` the recommended verification mechanism?
6. **Status Check API for Refunds:**
   - When a refund is `pending` (`0001`) or `failed`, what exact `status` values does `GET https://api-txnstatus.hubtel.com/transactions/{account}/status` return? Does it distinguish `Refunded`, `RefundPending`, and `RefundFailed` (or revert to `Paid`)?
7. **Time Window & Sandbox:**
   - Is the 45-day refund window enforced strictly on all Mobile Money and Card collections, and can our merchant account test the full refund flow (including failure callbacks) on `https://developers.hubtel.com/sandbox/v1/refund-api/...`?

---

## 2. QUESTIONS FOR KORA (KORAPAY) SUPPORT

1. **Merchant Account & GHS Enablement:**
   - Is our Kora merchant account enabled for the Refunds API (`POST /merchant/api/v1/refunds/initiate`) for **GHS** transactions across all enabled channels (Mobile Money, Card, Bank Transfer)?
   - Are there any additional compliance/activation steps required on our live account before enabling automated refunds?
2. **Multiple Partial Refunds:**
   - Can multiple sequential partial refunds (each with a unique `reference`) be initiated via `POST /merchant/api/v1/refunds/initiate` against a single `payment_reference` up to the full captured GHS amount, including for GHS Mobile Money?
3. **Timeout & Idempotency Behavior:**
   - If `POST /merchant/api/v1/refunds/initiate` times out after reaching Kora, does retrying with the same `reference` return an idempotent error (`Duplicate reference`) without creating a second refund, and will `GET /merchant/api/v1/refunds/:reference` reliably return the created refund?
4. **Refund Status Lookup Schema:**
   - What is the exact JSON response schema of `GET /merchant/api/v1/refunds/:reference` for `processing`, `success`, and `failed` states (including failure reason fields and exact `amount` / `currency` types)?
5. **Webhook Signature & Formatting:**
   - For `refund.success` and `refund.failed` webhooks, is `x-korapay-signature` computed using HMAC-SHA256 over the exact raw `data` JSON object using the live/test `secret_key` (identical to `charge.*` webhooks)?
   - Are there any other refund webhook event names (e.g., `refund.processing` or `refund.reversed`)?
6. **Settlement & Balance Requirements:**
   - If our Kora GHS merchant balance is temporarily lower than the refund amount, does `POST /refunds/initiate` fail synchronously or remain `processing` / fail asynchronously?
