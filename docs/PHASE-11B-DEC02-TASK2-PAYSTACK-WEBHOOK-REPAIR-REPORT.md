# PHASE 11B — DEC-02 IMPLEMENTATION TASK 2 REPORT
## Repair Paystack Refund Webhook Integration with the Canonical Refund Lifecycle

**Special Delicacies Restaurant Management System**
**Document Type:** Implementation & Verification Report (DEC-02 Task 2)
**Author:** Antigravity Implementation Agent
**Date:** 30 November 2026
**Status:** COMPLETE — Stopped Pending Owner Review & Authorisation

---

> **SAFETY & SCOPE DECLARATION**
> Execution was strictly limited to DEC-02 Implementation Task 2: repairing Paystack refund
> webhook parsing, signature verification, canonical `RefundRequest`/`RefundEvent` resolution,
> and `RefundService::applyGatewayOutcome()` lifecycle updates via `PaymentController::webhook()`.
> Legacy `Refund` (`refunds` table) and historical records were preserved untouched and are never
> queried or updated by the repaired webhook path.
> Hubtel and Kora integrations, `FinancialController` reporting, live gateway calls, database
> schemas, migrations, seeders, and Stage 11B.5 were **not** modified or started.
> Neither `special_delicacies_db` nor `erm_db` was accessed.

---

## 1. SOURCE FILES INSPECTED & MODIFIED (`CONFIRMED`)

| File | Role / Exact Changes |
|:---|:---|
| `backend/app/Services/RefundGatewayService.php` | Rewrote `parsePaystackRefundWebhook()` to return `null` on non-refund events, verify signatures across all configured Paystack gateways (`matchingPaystackGateway()`), reject unsupported `refund.*` events and malformed payloads, extract minor amount/currency/references (`extractTransactionReference()`, `scalarString()`), and resolve canonical `RefundRequest` records via `resolveRefundRequest()` without ever querying legacy `Refund`. |
| `backend/app/Services/RefundService.php` | Implemented `applyGatewayOutcome()` inside `DB::transaction(..., 3)` with `lockForUpdate()`; added `public static function deterministicProviderIdempotencyKey()` (reused by `providerIdempotencyKey()` and `RefundGatewayService`); updated `event()` signature to accept `?User $actor` so webhook-triggered `RefundEvent` rows record `actor_name_snapshot = 'Paystack Webhook'` and `actor_reference_snapshot = 'webhook:paystack'`. |
| `backend/app/Http/Controllers/Api/V1/PaymentController.php` | Imported `DomainException`; updated `webhook()` to handle structured responses from `parsePaystackRefundWebhook()` (`401` invalid signature, `400` malformed payload, `422` unsupported event / unresolved refund / `DomainException`, `500` unexpected `\Throwable` without leaking internals, `200` with `['success' => true, 'outcome' => $outcome]`). |
| `backend/tests/Feature/Stage4cPaystackRefundWebhookTest.php` | New dedicated feature test suite (30 tests, 88 assertions) covering signature validation, non-refund passthrough, unsupported events, malformed payloads, resolution, lifecycle transitions, idempotency, balance invariants, actor snapshots, and legacy `Refund` non-interference. |

*(Plus this report: `docs/PHASE-11B-DEC02-TASK2-PAYSTACK-WEBHOOK-REPAIR-REPORT.md`.)*

---

## 2. SUPPORTED PAYSTACK REFUND EVENTS & PAYLOAD MAPPING (`CONFIRMED`)

### 2.1 Supported Event Names
- `refund.processed` → internal outcome `processed` (confirms `submitted` or `submitting` refund)
- `refund.failed` → internal outcome `failed` (fails `submitted` or `submitting` refund)
- `refund.pending` → internal outcome `pending` (reconciles `submitting` → `submitted`, or records `provider_pending` event on `submitted`)
- Any other `refund.*` event (e.g. `refund.reversed`) → returns `['valid' => true, 'supported' => false, ...]` → HTTP `422`.
- Non-refund events (e.g. `charge.success`) → `parsePaystackRefundWebhook()` returns `null` immediately so `PaymentController::webhook()` falls through to `GatewayPaymentService::consumeWebhook()` unchanged.

### 2.2 Paystack Webhook Payload Field Mapping
- `data.id` (fallback `data.refund_reference`) → `gateway_reference` (Paystack internal refund ID, stored as `RefundRequest::provider_refund_reference`)
- `data.reference` → `merchant_reference` (matched against `metadata['provider_idempotency_key']` and `RefundService::deterministicProviderIdempotencyKey($refund->refund_reference)`)
- `data.amount` → `amount_minor` (integer minor units / pesewas; non-integer or `<= 0` rejected as malformed `400`)
- `data.currency` → `currency` (3-letter uppercase code; missing/blank rejected as malformed `400`)
- `data.status` → `message` (provider status string)
- `data.transaction_reference` or `data.transaction.reference` / `data.transaction.id` / scalar `data.transaction` → `transaction_reference` (verified against `payment->provider_reference` or `payment->transaction_reference`)

---

## 3. SIGNATURE VERIFICATION & MULTI-GATEWAY SUPPORT (`CONFIRMED`)

- `matchingPaystackGateway()` iterates all `PaymentGateway` records where `provider = 'paystack'` and `secret_key IS NOT NULL`, ordered by `is_default DESC`.
- Each candidate gateway is verified using `GatewayPaymentService::validPaystackWebhookSignature($gateway, $payload, $legacySignature, $signatureHeader)`:
  - Modern `paystack-signature` header (`t=<timestamp>,v1=<key_id>:<hmac_sha512>`): validates timestamp freshness (`abs(time() - $timestamp) <= 300`) and HMAC-SHA512 over `$timestamp . '.' . $payload` using `$gateway->webhook_secret`.
  - Legacy `x-paystack-signature` header: validates 128-hex HMAC-SHA512 over raw `$payload` using `$gateway->secret_key`.
- Invalid, missing, or stale signatures on `refund.*` events return HTTP `401`.

---

## 4. CANONICAL RESOLUTION & LIFECYCLE TRANSITIONS (`CONFIRMED`)

### 4.1 Resolution Rules (`resolveRefundRequest()`)
1. Lookup by `provider_refund_reference = data.id`: if `> 1` matches → `ambiguous_refund_match` (`422`).
2. Lookup by `data.reference` against Paystack `RefundRequest` candidates' `metadata['provider_idempotency_key']` or `RefundService::deterministicProviderIdempotencyKey($candidate->refund_reference)` using `hash_equals()`: if `> 1` matches → `ambiguous_refund_match` (`422`).
3. If both match different `RefundRequest` IDs → `ambiguous_refund_match` (`422`).
4. If neither matches → `refund_not_found` (`422`).
5. **Legacy `Refund` model is never queried or modified.**

### 4.2 `RefundService::applyGatewayOutcome()` Integrity Guards & Transitions
Executed inside `DB::transaction(..., 3)` with `RefundRequest::query()->lockForUpdate()->with('payment')->findOrFail($refundRequest->id)`:
- Rejects refunds without a valid linked `PaymentTransaction`.
- Rejects non-Paystack payments or non-provider mode refunds (`($refund->metadata['mode'] ?? null) !== 'provider'`) with `DomainException` (`422`).
- Verifies `provider_refund_reference`, `merchantReference`, `providerTransactionReference`, exact `amountMinor` (integer minor units), and `currency`.
- Verifies total committed minor units (`allocated + credit_designated + refund_committed`) do not exceed payment total.
- **State transitions:**
  - `submitting` → reconciled to `submitted` (`RefundEvent` action `'reconciled'`), then processed for `processed`/`failed`, or returns `'processed'` for `pending`.
  - `submitted` + `processed` → `confirmed` (`RefundEvent` action `'confirmed'`, `AuditService` log `stage4c.refund.confirmed`, optional payment status update if policy enabled and `refundableMinor($payment) === 0`).
  - `submitted` + `failed` → `failed` (`RefundEvent` action `'failed'`, `AuditService` log `stage4c.refund.failed`).
  - `submitted` + `pending` → records `provider_pending` `RefundEvent` and stores `provider_refund_reference` if previously null; otherwise returns `'duplicate'`.
  - Non-`submitting`/`submitted` states (e.g. `requested`, `rejected`) → `DomainException` (`422`).
- **Idempotency:**
  - `confirmed` + `processed` → returns `'duplicate'` (`200`), no extra `RefundEvent`.
  - `confirmed` + `failed`/`pending` → returns `'ignored_stale'` (`200`).
  - `failed` + `failed` → returns `'duplicate'` (`200`).
  - `failed` + `pending` → returns `'ignored_stale'` (`200`).
  - `failed` + `processed` → throws `DomainException` (`422`).

---

## 5. HTTP RESPONSE CONTRACT (`CONFIRMED`)

| Condition | HTTP Status | JSON Body |
|:---|:---|:---|
| Valid refund webhook processed / duplicate / stale | `200` | `{"success": true, "outcome": "processed" \| "duplicate" \| "ignored_stale"}` |
| Invalid, missing, or stale signature on `refund.*` | `401` | `{"success": false, "message": "Invalid webhook signature."}` |
| Malformed JSON (authenticated) / invalid `data` / `amount <= 0` / missing `currency` | `400` | `{"success": false, "message": "Malformed refund webhook payload."}` |
| Unsupported `refund.*` event | `422` | `{"success": false, "message": "Unsupported refund webhook event."}` |
| Unresolved / ambiguous refund request | `422` | `{"success": false, "message": "Unable to resolve refund request."}` |
| Business/integrity `DomainException` from `applyGatewayOutcome()` | `422` | `{"success": false, "message": "<domain exception message>"}` |
| Unexpected internal `\Throwable` | `500` | `{"success": false, "message": "Unable to process refund webhook."}` |

---

## 6. PRESERVATION & LIMITATION CHECKS (`CONFIRMED` / `NOT VERIFIED`)

- **Legacy `Refund` architecture preservation (`CONFIRMED`):** Legacy `Refund` model and `refunds` table were not altered or queried by the repaired webhook path. Old dead methods (`submit`, `verify`, `submitPaystack`) in `RefundGatewayService` were left untouched.
- **Task 1 safeguards preserved (`CONFIRMED`):** Confirmed full refunds via webhook leave `refundableMinor($payment) === 0`; partial refunds leave the exact remaining balance; failed refunds release reserved funds.
- **Schema changes (`CONFIRMED`):** None required or made. `refund_requests` and `refund_events` already support nullable `actor_user_id` and snapshot fields.
- **Concurrency limitation (`NOT VERIFIED`):** All automated tests executed against SQLite `:memory:`. Multi-connection MySQL row-locking (`SELECT ... FOR UPDATE`) under concurrent webhook deliveries was **not verified** in a live MySQL process.

---

## 7. VERIFICATION & TEST RESULTS (`CONFIRMED`)

### 7.1 PHP Syntax Checks
- `php -l app/Services/RefundGatewayService.php` — No syntax errors detected.
- `php -l app/Services/RefundService.php` — No syntax errors detected.
- `php -l app/Http/Controllers/Api/V1/PaymentController.php` — No syntax errors detected.
- `php -l tests/Feature/Stage4cPaystackRefundWebhookTest.php` — No syntax errors detected.

### 7.2 Focused Webhook Test Suite (`Stage4cPaystackRefundWebhookTest`)
Command: `php artisan test tests/Feature/Stage4cPaystackRefundWebhookTest.php --no-coverage`
Result: **30 passed, 0 failed (88 assertions)** in 6.13s.

### 7.3 Financial Regression Suite
Command: `php artisan test tests/Feature/Stage4cRefundTest.php tests/Feature/Stage4cRefundEligibilitySafeguardsTest.php tests/Feature/PaymentAllocationTest.php tests/Feature/Stage4bCreditAndSecurityTest.php tests/Feature/Stage4bRemediationTest.php tests/Feature/Stage4cCreditReversalTest.php tests/Feature/Stage4cCreditNoteTest.php tests/Feature/PaymentGatewayManagementTest.php --no-coverage`
Result: **91 passed, 0 failed (503 assertions)** in 17.31s.

### 7.4 Full Backend Test Suite
Command: `php artisan test --no-coverage`
Result: **545 passed, 4 failed (3040 assertions)** in 108.42s.
- All 30 new webhook tests passed and all 515 previously passing tests continued to pass.
- The 4 failures are the **pre-existing** `/api/v1/customer/credit` identity-gating failures (`Stage4bCustomerIdentityGatingTest` — 3 tests, `Stage4bcCrossStageInvariantTest` — 1 test), out of scope for DEC-02 Task 2.

---

## 8. STOP POINT

DEC-02 Implementation Task 2 is complete and verified. Execution stopped here per instructions; Hubtel/Kora investigation, refund reporting remediation, legacy cleanup, and Stage 11B.5 have **not** been started.
