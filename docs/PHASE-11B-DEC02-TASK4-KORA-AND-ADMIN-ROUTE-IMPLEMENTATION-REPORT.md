# PHASE 11B — DEC-02 IMPLEMENTATION TASK 4 REPORT
## Kora Automated Refund Integration + Admin Customers 404 & Sidebar Link Repairs

**Special Delicacies Restaurant Management System**
**Document Type:** Implementation & Verification Report (DEC-02 Task 4)
**Author:** Antigravity Implementation Agent
**Date:** 30 November 2026
**Status:** COMPLETE — Stopped Pending Owner Review & External Provider Enablement

---

## 1. PART A — KORA AUTOMATED REFUND INTEGRATION

### 1.1 Files Created and Modified (`IMPLEMENTED AND TESTED`)
| File | Summary of Changes |
|:---|:---|
| `backend/config/stage4c.php` | Added `'korapay'` to `refunds.providers_with_refund_support` (`['paystack', 'korapay']`). `provider_submission_enabled` remains `false` by default (`STAGE4C_PROVIDER_REFUNDS_ENABLED`). |
| `backend/app/Services/GatewayPaymentService.php` | Updated `supportsRefunds()` to allow `'paystack'` and `'korapay'`; added `initiateKoraRefund()`, `findKoraRefundByReference()`, `verifyKoraRefund()` (inside `verifyRefund()`), `minorToMajorAmount()`, `koraAmountToMinor()`, and `mapKoraRefundStatus()`, while preserving `initiatePaystackRefund()` and `findPaystackRefundByReference()` intact. |
| `backend/app/Services/RefundGatewayService.php` | Added `parseKoraRefundWebhook()`, `matchingKoraGateway()`, and `resolveKoraRefundRequest()` using canonical `RefundRequest` only (never `Refund`). |
| `backend/app/Services/RefundService.php` | Updated `applyGatewayOutcome()` to accept both `'paystack'` and `'korapay'` provider-mode refunds; updated `event()` to record `'Kora Webhook'` / `'webhook:korapay'` snapshots for Kora webhook events. |
| `backend/app/Http/Controllers/Api/V1/PaymentController.php` | Updated `providerWebhook('korapay', ...)` to intercept `refund.*` payloads via `parseKoraRefundWebhook()` and route through shared `handleRefundWebhook()`, while preserving `charge.*` fallthrough to `consumeWebhook()`. |
| `backend/tests/Feature/Stage4cKoraRefundTest.php` | Added 7 comprehensive feature tests (38 assertions) using `Http::fake()`. |

### 1.2 Refund Initiation, Full & Partial Refunds, Amount Conversion, and Idempotency (`IMPLEMENTED AND TESTED`)
- **Initiation Endpoint:** `POST https://api.korapay.com/merchant/api/v1/refunds/initiate` with Bearer `secret_key`.
- **Full & Partial Refunds:** Supported via `RefundService::create()` + `submit()`, bounded by `PaymentAllocationService::availableMinorForPayment()` (preserving Task 1 safeguards).
- **Amount Conversion & Currency Validation:** Enforces `GHS`; converts integer minor units (`toMinorUnits()`) to major-unit decimal at the API boundary (`minorToMajorAmount()` using `intdiv` + modulo, zero float arithmetic internally).
- **Idempotency:** Uses `RefundService::deterministicProviderIdempotencyKey()` (35 chars `sdr` + 32 hex chars, within Kora's 50-char `reference` limit). Timeouts (`ConnectionException`), `5xx`, and `409` throw `ProviderRefundUnavailable`, holding `RefundRequest` in `STATUS_SUBMITTING` for reconciliation.
- **Provider Processing Response:** `status: "processing"` transitions `RefundRequest` to `STATUS_SUBMITTED` — never auto-confirmed on initiation.

### 1.3 Status Lookup & Webhook Processing (`IMPLEMENTED AND TESTED`)
- **Status Lookup:** `GET https://api.korapay.com/merchant/api/v1/refunds/{reference}` maps Kora `success` → `processed`, `processing` → `pending`, `failed` → `failed`, returning `null` on HTTP `404` for safe `reconcile(..., confirmAbsent: true)`.
- **Webhook Signature Verification:** `parseKoraRefundWebhook()` validates `x-korapay-signature` via constant-time `hash_equals()` over HMAC-SHA256 of `json_encode($data)` using `$gateway->secret_key`.
- **Event Processing & Audit History:** Recognizes `refund.success` and `refund.failed` only (`422` on unsupported `refund.*`, `400` on malformed amount/currency, `401` on invalid/missing signature). Duplicate deliveries return `'duplicate'` (`200`); stale/out-of-order events on terminal states return `'ignored_stale'` (`200`) or `422` (`DomainException`). Legacy `Refund` is never queried or modified.

### 1.4 External Provider Dependencies (`BLOCKED BY EXTERNAL PROVIDER ENABLEMENT` / `NOT VERIFIED`)
- **Required Merchant Enablement:** Live/sandbox Kora account must have **GHS Refunds API** enabled for Mobile Money, Card, and Bank Transfer, plus sufficient GHS merchant balance.
- **Sandbox Verification Status:** `NOT VERIFIED` against live Kora sandbox (`Http::fake()` used in automated tests; no live or sandbox financial transactions were initiated).
- **Production Activation Steps for Owner:**
  1. Confirm with Kora Support that the merchant account has GHS Refunds enabled (see `PHASE-11B-DEC02-HUBTEL-KORA-PROVIDER-QUESTIONS.md`).
  2. Test a single refund + `GET /v1/refunds/:reference` + `refund.success` webhook in Kora Sandbox (`sk_test_...`).
  3. Set `STAGE4C_PROVIDER_REFUNDS_ENABLED=true` in the target environment only after sandbox verification passes.

---

## 2. PART B — HUBTEL MANUAL-ONLY PRESERVATION (`IMPLEMENTED AND TESTED`)

- Automated Hubtel refund initiation was **not** implemented (`GatewayPaymentService::supportsRefunds('hubtel') === false`).
- Existing Hubtel payment initialization, status checks (`api-txnstatus.hubtel.com`), and charge webhook reconciliation remain untouched.
- Hubtel refunds continue to route safely through `RefundService::submit()` in `mode = 'manual'` (`STATUS_SUBMITTED` awaiting independent staff confirmation).

---

## 3. PART C & D — ADMIN CUSTOMERS 404 & SIDEBAR LINK REPAIRS

### 3.1 Root Cause of `/admin/customers` 404 (`CONFIRMED`)
- `frontend/src/App.tsx` already declared `<Route path="customers" ...>` and `backend/routes/api.php` already registered `admin/customers` API endpoints.
- However, `frontend/scripts/postbuild.js` (which generates static `<route>/index.html` fallback directories in `frontend/dist/` for served production builds) was **missing** `'admin/customers'` as well as `'admin/refunds'`, `'admin/credit-notes'`, `'admin/credit-reversals'`, and `'admin/chat/settings'`. Direct navigation or page refresh to any of those 5 URLs on the built app therefore returned HTTP 404.

### 3.2 Files Modified (`IMPLEMENTED AND TESTED`)
- `frontend/scripts/postbuild.js`: Added `'admin/refunds'`, `'admin/credit-notes'`, `'admin/credit-reversals'`, `'admin/customers'`, and `'admin/chat/settings'`.
- `frontend/src/components/admin/AdminLayout.tsx`: Added `end: true` on `/admin/chat` so `/admin/chat/settings` highlights only "Chat Availability".
- `frontend/tests/admin-routes.test.mjs`: Added automated verification of all 27 admin sidebar destinations across `AdminLayout.tsx`, `App.tsx`, `scripts/postbuild.js`, and `AdminCustomersPage.tsx`.

### 3.3 Sidebar Destination & Fallback Verification (`IMPLEMENTED AND TESTED`)
- All 27 sidebar destinations in `AdminLayout.tsx` have matching `<Route>` definitions in `App.tsx`, existing page components in `src/pages/admin/`, and generated `dist/<route>/index.html` fallback files after `npm run build` (verified `Test-Path` = `True` for all 5 repaired routes).
- No non-existent features were fabricated; no RBAC guards were weakened.

---

## 4. PROJECT INTEGRITY & VERIFICATION RESULTS

| Check | Result |
|:---|:---|
| PHP syntax checks (`php -l`) | **Passed** on all 5 modified PHP files |
| `Stage4cKoraRefundTest` | **7 passed, 0 failed (38 assertions)** |
| Financial regression suite (10 suites) | **128 passed, 0 failed (629 assertions)** |
| Full backend PHPUnit suite | **552 passed, 4 failed (3078 assertions)** — 0 new failures; the 4 failures are the pre-existing `/api/v1/customer/credit` identity-gating failures (`Stage4bCustomerIdentityGatingTest`, `Stage4bcCrossStageInvariantTest`), out of scope |
| Frontend `test:rbac` | **12 passed, 0 failed** |
| Frontend `test:customers` | **19 passed, 0 failed** |
| Frontend `tests/admin-routes.test.mjs` | **4 passed, 0 failed** |
| Frontend `oxlint` (`npm run lint`) | **0 errors** (62 pre-existing warnings) |
| Frontend production build (`npm run build`: `tsc -b` + Vite + `postbuild.js`) | **Passed** (`built in 9.09s`, fallback directories generated) |

### Safety Confirmations (`CONFIRMED`)
- Stage 4A, Stage 4B, Task 1 refund eligibility safeguards, and Task 2 Paystack webhook integration were preserved without regression.
- Protected databases (`special_delicacies_db`, `erm_db`) were **not** accessed.
- No migrations or seeders were run.
- No live or sandbox financial transactions were initiated.
- No out-of-scope stages (Stage 4D, Stage 5, refund reporting remediation, legacy cleanup) were started.
