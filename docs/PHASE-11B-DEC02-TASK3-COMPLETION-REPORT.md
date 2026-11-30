# PHASE 11B — DEC-02 IMPLEMENTATION TASK 3 COMPLETION REPORT
## Hubtel and Kora Refund Capability Investigation

**Special Delicacies Restaurant Management System**
**Document Type:** Task 3 Completion Report (Read-Only Investigation)
**Author:** Antigravity Investigation Agent
**Date:** 30 November 2026
**Status:** COMPLETE — Stopped Pending Owner Review & Authorisation

---

> **STRICT READ-ONLY COMPLIANCE DECLARATION**
> - No backend source files were modified.
> - No frontend source files were modified.
> - No tests, configuration files, or `.env` files were modified.
> - No database schemas, seeders, or records were accessed or modified (`special_delicacies_db` and `erm_db` were not accessed).
> - No live or sandbox financial transactions or refunds were initiated.
> - No Hubtel or Kora refund implementation was started.
> - No API keys, secrets, or credentials were retrieved or exposed.

---

## 1. APPLICATION SOURCE FILES INSPECTED (`CONFIRMED`)

- `backend/app/Services/GatewayPaymentService.php` (`PROVIDERS`, `supportsRefunds`, `refundGatewayFor`, `consumeWebhook`, `initializeHubtelCharge`, `initializeKoraCharge`, `fetchHubtelCharge`, `fetchKoraCharge`, `hasCredentials`)
- `backend/app/Services/RefundService.php` (`submit`, `reconcile`, `applyGatewayOutcome`, `deterministicProviderIdempotencyKey`)
- `backend/app/Services/RefundGatewayService.php` (`parsePaystackRefundWebhook`, `supportsAutomatedRefunds`)
- `backend/app/Http/Controllers/Api/V1/PaymentController.php` (`webhook`, `providerWebhook`)
- `backend/config/stage4c.php` (`refunds.provider_submission_enabled`, `refunds.providers_with_refund_support`)

## 2. OFFICIAL HUBTEL DOCUMENTATION CONSULTED (`CONFIRMED`, accessed 30 November 2026)

- Hubtel Developer Portal — Online Checkout Refund API (`https://refund-api.hubtel.com/refund/{Collection_Account_Number}/order/{orderId}` and sandbox `https://developers.hubtel.com/sandbox/v1/refund-api/refund/{accountNumber}/order/{transactionId}` via `hubtel.com` developer docs)
- Hubtel Transaction Status Check API (`https://api-txnstatus.hubtel.com/transactions/{account}/status` via `hubtel.com` developer docs)
- Hubtel Support / Callback & IP Whitelisting documentation (`hubtel.com`)

## 3. OFFICIAL KORA DOCUMENTATION CONSULTED (`CONFIRMED`, accessed 30 November 2026)

- Kora (Korapay) Refunds API — Initiate Refund (`POST https://api.korapay.com/merchant/api/v1/refunds/initiate` via `korapay.com` / `korahq.com` docs)
- Kora Refunds API — Retrieve Single Refund & List Refunds (`GET https://api.korapay.com/merchant/api/v1/refunds/:reference`, `GET https://api.korapay.com/merchant/api/v1/refunds`)
- Kora Webhooks Documentation (`refund.success`, `refund.failed`, `x-korapay-signature`, retry & manual resend policy)
- Kora Charges & Fees / Multi-Currency Refund Policy (`GHS` support, balance deduction, original fees non-refundable)

## 4. FULL-REFUND CAPABILITY FINDINGS

- **Hubtel (`CONFIRMED` documented, `DOCUMENTED BUT MERCHANT ENABLEMENT REQUIRED`):** Supports full refunds via `POST /refund/{Collection_Account_Number}/order/{orderId}` within a 45-day window, subject to IP allowlisting and merchant enablement.
- **Kora (`CONFIRMED` documented, `DOCUMENTED BUT MERCHANT ENABLEMENT REQUIRED`):** Supports full refunds via `POST /merchant/api/v1/refunds/initiate` (omitting `amount` or passing full amount) and via Dashboard, including GHS.

## 5. PARTIAL-REFUND CAPABILITY FINDINGS

- **Hubtel (`CONFIRMED NOT SUPPORTED` via automated API):** The documented `POST /refund/{Collection_Account_Number}/order/{orderId}` endpoint has **no `amount` parameter** (body accepts only `callbackUrl`). Partial refunds require manual/support intervention.
- **Kora (`CONFIRMED` documented):** Supports partial refunds via optional `amount` parameter in `POST /merchant/api/v1/refunds/initiate` and via Dashboard. Multiple sequential partial refunds against one GHS Mobile Money transaction are `LIKELY` supported via unique `reference`s, but edge-case limits remain `NOT VERIFIED`.

## 6. REFUND API INITIATION FINDINGS

- **Hubtel (`CONFIRMED` documented):** `POST https://refund-api.hubtel.com/refund/{Collection_Account_Number}/order/{orderId}` with `{"callbackUrl": "..."}`. Returns `responseCode: "0001"` (`Transaction pending`).
- **Kora (`CONFIRMED` documented):** `POST https://api.korapay.com/merchant/api/v1/refunds/initiate` with `payment_reference`, `reference` (max 50 chars), optional `amount` (major units), optional `reason`, optional `webhook_url`. Returns `status: "processing"`.

## 7. REFUND STATUS VERIFICATION FINDINGS

- **Hubtel (`NOT VERIFIED` for refund failures/pending):** `api-txnstatus.hubtel.com` documents `Paid`, `Unpaid`, `Refunded`, but exact refund-pending/refund-failed representation is `NOT VERIFIED`.
- **Kora (`CONFIRMED` documented):** `GET https://api.korapay.com/merchant/api/v1/refunds/:reference` and `GET /v1/refunds` return `processing`, `success`, or `failed`.

## 8. WEBHOOK & CALLBACK FINDINGS

- **Hubtel (`NOT VERIFIED` schema):** Sends HTTP `POST` to `callbackUrl`, but complete JSON payload schema, failure fields, and retry policy were not published in accessible public docs.
- **Kora (`CONFIRMED` documented):** Sends `refund.success` and `refund.failed` events with `data.amount`, `data.fee`, `data.currency`, `data.status`, `data.reference`, `data.payment_reference`, `data.refund_date`. Retries on non-2xx; expects `200 OK`.

## 9. AUTHENTICATION & SIGNATURE FINDINGS

- **Hubtel (`CONFIRMED` documented for Auth / `NOT VERIFIED` for Callback Signature):** HTTP Basic Auth (`API_ID:API_KEY`) + mandatory server outbound **IP allowlisting**; no HMAC webhook signature documented.
- **Kora (`CONFIRMED` documented):** Bearer token (`sk_...`) for API; `x-korapay-signature` HMAC-SHA256 of JSON `data` object using `secret_key` for webhooks (already implemented for charges in `GatewayPaymentService`).

## 10. IDEMPOTENCY FINDINGS

- **Hubtel (`NOT VERIFIED` / `LIKELY` absent):** No merchant idempotency key or `reference` field in documented `POST` body.
- **Kora (`CONFIRMED` documented):** Requires unique `reference` (max 50 chars); duplicates are rejected, and `RefundService::deterministicProviderIdempotencyKey()` (35 chars) fits directly.

## 11. SANDBOX AVAILABILITY FINDINGS

- **Hubtel (`CONFIRMED` documented):** `https://developers.hubtel.com/sandbox/v1/refund-api/refund/{accountNumber}/order/{transactionId}`.
- **Kora (`CONFIRMED` documented):** Same `/merchant/api/v1/refunds/*` endpoints using `sk_test_...` keys.

## 12. MERCHANT-SPECIFIC ENABLEMENT REQUIREMENTS

- **Hubtel (`NOT VERIFIED` on merchant account):** Requires IP allowlisting with Hubtel Retail System Engineer and account enablement.
- **Kora (`NOT VERIFIED` on merchant account):** Requires activated merchant account, GHS refund enablement (MoMo/Card), and sufficient GHS merchant balance.

## 13. FINANCIAL-INTEGRITY RISKS

- **Hubtel:** Treating `responseCode: "0001"` as confirmed, attempting automated partial refunds (unsupported), network timeout retries without an idempotency key, and trusting unsigned callbacks without authenticated status verification.
- **Kora:** Treating `status: "processing"` as confirmed, major-unit float conversion errors (must use integer minor units internally), and `json_encode($data)` key-order/float serialization mismatches in `x-korapay-signature` verification.

## 14. INTEGRATION READINESS RECOMMENDATION — HUBTEL

**Recommendation:** **Manual-only for now.**
Automated API lacks partial refunds (`amount`), lacks a merchant idempotency key, requires IP allowlisting/engineer enablement, and lacks verified refund callback/failure-status schemas. Keep Hubtel on `RefundService` manual mode.

## 15. INTEGRATION READINESS RECOMMENDATION — KORA

**Recommendation:** **Conditionally ready.**
Kora documents full/partial refunds, unique `reference` idempotency, `GET /v1/refunds/:reference` reconciliation, and HMAC-SHA256 signed `refund.success`/`refund.failed` webhooks. Minimum future work (not started): confirm GHS account enablement, test `GET /v1/refunds/:reference` and `x-korapay-signature` in sandbox, add Kora adapter to `GatewayPaymentService` / `RefundGatewayService` with minor-to-major unit conversion, and wire `refund.success`/`refund.failed` in `PaymentController::providerWebhook('korapay', ...)`.

## 16. PROVIDER QUESTIONS REQUIRING OWNER ACTION

See [`PHASE-11B-DEC02-HUBTEL-KORA-PROVIDER-QUESTIONS.md`](file:///C:/ServBay/www/projects/special-delicacies/docs/PHASE-11B-DEC02-HUBTEL-KORA-PROVIDER-QUESTIONS.md) (drafted for owner review; **not sent**).

## 17. EVIDENCE THAT COULD NOT BE OBTAINED

- Live/sandbox merchant-account enablement status for Special Delicacies on Hubtel and Kora (read-only/no-credential/no-live-call rules).
- Hubtel refund callback full JSON schema and `api-txnstatus.hubtel.com` refund-failure status values.
- Kora GHS Mobile Money multi-partial refund processor limits and live `GET /v1/refunds/:reference` response payload.

## 18–22. COMPLIANCE CONFIRMATIONS (`CONFIRMED`)

- **18. No source code modified:** Confirmed.
- **19. No configuration or credentials modified:** Confirmed.
- **20. No database accessed (`special_delicacies_db`, `erm_db`):** Confirmed.
- **21. No live or sandbox financial transactions initiated:** Confirmed.
- **22. No refund implementation started:** Confirmed.
