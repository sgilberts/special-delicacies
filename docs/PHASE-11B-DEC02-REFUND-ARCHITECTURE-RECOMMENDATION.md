# PHASE 11B — DEC-02 REFUND ARCHITECTURE RECOMMENDATION
**Special Delicacies Restaurant Management System**
**Document Type:** Architecture Evaluation & Legacy Deprecation Strategy (Design Only)
**Author:** Antigravity Investigation Agent
**Date:** 30 November 2026
**Status:** RECOMMENDATION ONLY — Awaiting Owner Authorisation

---

> **SAFETY DECLARATION**
> This document evaluates architecture options only. No code, models, migrations,
> or database tables were modified or deprecated.

---

## 1. EVALUATION OF STANDARDISING ON `RefundRequest` & `RefundEvent`

### Assessment: **CONFIRMED — SAFEST & ONLY VIABLE DIRECTION**

Standardising exclusively on `App\Models\RefundRequest` (`refund_requests`) and `App\Models\RefundEvent` (`refund_events`) is the lowest-risk, architecturally consistent path:

1. **Already in Active Production Use Across Every Layer (`CONFIRMED`):**
   - HTTP API (`RefundController.php:11-140`, `routes/api.php:364-384`)
   - Domain Service (`RefundService.php:15-595`) with two-phase `submitting` crash safety (`lines 189-273`), deterministic `providerIdempotencyKey()` (`lines 491-494`), and separation of duties (`lines 148, 338`)
   - Customer Financial Summary (`CustomerFinancialOverviewService.php:64-73`)
   - Admin Frontend (`AdminRefundsPage.tsx:7-251`)
   - Comprehensive Test Coverage (`Stage4cRefundTest.php`, `Stage4bcCrossStageInvariantTest.php`)
2. **Legacy `Refund` Model (`refunds`) Has Zero Active Workflow Support (`CONFIRMED`):**
   - No controller, UI page, reporting query, or test touches `App\Models\Refund`.
   - `Refund` lacks an event log (`refund_events`) and lacks the crash-safe `submitting` intermediate state (`Refund.php:21-30`).

---

## 2. RECOMMENDED DELEGATION PATTERN: `RefundGatewayService` → `RefundService`

### Finding (`CONFIRMED`)
Currently, two gateway abstractions exist side-by-side:
- `GatewayPaymentService` (`lines 36-162`) performs Paystack refund HTTP calls (`initiateRefund`, `findRefundByReference`, `verifyRefund`), called by `RefundService` (`lines 249, 297, 348`).
- `RefundGatewayService` (`lines 18-180`) duplicates `submitPaystack`/`verify` using legacy `Refund` (dead code), and provides `parsePaystackRefundWebhook()` (`lines 100-139`), called by `PaymentController::webhook()` (`lines 86-96`).

### Recommended Design Pattern (Not Yet Implemented)
1. **Webhook Parsing vs State Transition Boundary:**
   - `PaymentController::webhook()` should remain a thin HTTP controller that verifies signature / delegates parsing to `RefundGatewayService::parsePaystackRefundWebhook()` (or unified Paystack webhook parser).
   - `RefundGatewayService::parsePaystackRefundWebhook()` must look up **`RefundRequest`** (not `Refund`) using:
     1. Primary lookup: `provider_refund_reference` matching `(string) ($data['id'] ?? $data['refund_reference'])`
     2. Fallback lookup: `metadata->provider_idempotency_key` matching `data.reference` (note: Paystack refund objects carry the merchant `reference` sent during `initiateRefund`, i.e., `$refundService->providerIdempotencyKey($refund->refund_reference)`)
     3. Secondary fallback: `refund_reference` parsed from `merchant_note` (note: `GatewayPaymentService::initiateRefund()` line 74 sets `'merchant_note' => 'Refund '.$refundReference`, where `$refundReference` is client-supplied `8..100` chars like `refund-ref-0001` — **NOT** the rigid `/REF-\d{4}-\d{8}/` regex currently in `RefundGatewayService.php:122`!).
   - `RefundGatewayService` must **never** mutate `RefundRequest` directly (preserving its own docstring contract at `RefundGatewayService.php:12-14`: *"RefundService owns the lifecycle and only accepts verified provider evidence"*).
2. **Public Domain Method on `RefundService`:**
   - Implement `RefundService::applyGatewayOutcome(RefundRequest $refundRequest, string $status, ?string $gatewayReference, ?string $message, ?int $amountMinor, ?string $currency): void` (matching the existing signature expected by `PaymentController.php:90-93` or passing explicit validated payload).
   - **Actor Handling (`CONFIRMED`):** Since webhooks have no authenticated `User`, `RefundEvent` migration (`2026_11_27_000001_create_refund_requests_and_events_tables.php:56-59`) already makes `actor_user_id`, `actor_user_id_snapshot`, `actor_name_snapshot`, and `actor_reference_snapshot` **nullable**. `RefundService::event()` (`line 562`) should accept `?User $actor` and record `'actor_name_snapshot' => 'Paystack Webhook'`, `'actor_reference_snapshot' => 'webhook:paystack'` when `$actor === null` (and check `AuditService::log()` nullability before logging).
   - **Transition Rules Inside `DB::transaction` with `lockForUpdate()`:**
     - `submitting` + `pending` / `processed` / `failed`: first resolve `submitting` cleanly using amount/currency verification (if `processed`/`pending` matches `amount_minor` & `currency`, transition to `submitted` or directly `confirmed` per Stage 4C policy D12; if amount/currency differs, keep `submitting` and log `reconciliation_mismatch`!).
     - `submitted` + `processed`: verify exact `amount_minor` & `currency`, transition to `confirmed` (idempotent if already `confirmed`).
     - `submitted` + `failed`: transition to `failed` (idempotent if already `failed`).
     - Terminal states (`confirmed`, `rejected`, `failed`): no-op idempotent return (never overwrite terminal state unless logging a conflict event).
3. **Dead Code Removal (Only After Owner Authorisation):**
   - Remove unused legacy `Refund` imports and dead `submit()`, `verify()`, `submitPaystack()` methods from `RefundGatewayService` (`lines 7, 50-90, 142-168`), or consolidate `GatewayPaymentService` refund HTTP calls cleanly into `RefundGatewayService`.

---

## 3. SAFE DEPRECATION STRATEGY FOR LEGACY `Refund` & `refunds` TABLE

**Rule:** Never delete historical financial records or drop tables without a verified data-preservation check and migration strategy.

### Step 1 — Pre-Deprecation Production Audit (Requires Separate Owner-Approved DB Read)
- Phase 11A.1 reported `0` rows in `refunds` (`PHASE-11A1-VERIFIED-ISSUE-REGISTER.md:83`), **classification: `LIKELY` / needs live re-verification immediately before migration** (`NOT VERIFIED` directly in DEC-02 since DB access was prohibited).
- Before any deprecation migration runs, execute a read-only `SELECT COUNT(*)` against `special_delicacies_db.refunds` and verify `0` rows (or archive any non-zero rows).

### Step 2 — Code-Level Isolation (Phase A)
- Remove all code references to `App\Models\Refund` (strictly `RefundGatewayService.php`).
- Mark `App\Models\Refund` with `@deprecated` docblock and guard or leave unused without dropping the table yet.

### Step 3 — Archive / Data Preservation Guarantee (Phase B — If Rows Ever Exist)
- If `refunds` contains **0 rows** at migration time (and backup verified): a reversible archive/rename (`Schema::rename('refunds', 'legacy_refunds_archive')` or retaining an export snapshot before eventual drop) provides zero-risk rollback.
- If `refunds` contains **`> 0` rows**: **do not drop**. Either write an idempotent backfill migration mapping each `refunds` row into `refund_requests` + synthetic `refund_events` (preserving `refund_reference`, `amount`, `currency`, `payment_transaction_id`, timestamps, and actor snapshots) and rename `refunds` → `legacy_refunds_archive` before any later cleanup.

---

*Document: `docs/PHASE-11B-DEC02-REFUND-ARCHITECTURE-RECOMMENDATION.md`*
*Phase: 11B — DEC-02 Refund and Financial Architecture Investigation*
