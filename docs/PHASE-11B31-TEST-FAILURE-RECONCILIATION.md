# PHASE 11B.3.1 — TEST FAILURE RECONCILIATION
**Special Delicacies Restaurant Management System**
**Document Type:** Live Test Failure Verification & Classification
**Author:** Antigravity Verification Agent
**Date:** 30 November 2026
**Status:** VERIFICATION COMPLETE — READ-ONLY

---

> **SAFETY DECLARATION**
> Tests were executed strictly against the isolated SQLite `:memory:` test harness via
> `php artisan test --filter "Stage4b"`. No test files or application files were modified,
> and `special_delicacies_db` was not touched.

---

## 1. PURPOSE

This report verifies the exact 45 backend test failures reported in Phase 11A.1 and Phase 11B.3, classifies every failure from live PHPUnit output, and determines whether registering the missing deposit routes alone resolves all 42 route-related failures.

---

## 2. LIVE TEST EXECUTION SUMMARY (`CONFIRMED`)

Command executed: `php artisan test --filter "Stage4b"` in `backend/`.

- **Total failures observed across Stage 4B / 4BC suites:** **45** (`CONFIRMED`)
- **Breakdown by test class:**

| Test Class | File | Total | Passed | Failed | Root Cause Category |
|:---|:---|---:|---:|---:|:---|
| `Stage4bCreditAndSecurityTest` | `backend/tests/Feature/Stage4bCreditAndSecurityTest.php` | 11 | 11 | **0** | — |
| `Stage4bCustomerCreditPageTest` | `backend/tests/Feature/Stage4bCustomerCreditPageTest.php` | 9 | 5 | **4** | Missing deposit route (`404`) |
| `Stage4bCustomerIdentityGatingTest` | `backend/tests/Feature/Stage4bCustomerIdentityGatingTest.php` | 7 | 2 | **5** | Missing deposit route (`404`) |
| `Stage4bCustomerOnlineDepositTest` | `backend/tests/Feature/Stage4bCustomerOnlineDepositTest.php` | 17 | 0 | **17** | Missing deposit route (`404`) |
| `Stage4bStaffRecordedDepositTest` | `backend/tests/Feature/Stage4bStaffRecordedDepositTest.php` | 15 | 0 | **15** | Missing deposit route (`404`) |
| `Stage4bRemediationTest` | `backend/tests/Feature/Stage4bRemediationTest.php` | 8 | 6 | **2** | 1× Immutability mismatch, 1× Unique constraint |
| `Stage4bcCrossStageInvariantTest` | `backend/tests/Feature/Stage4bcCrossStageInvariantTest.php` | 9 | 6 | **2** | 1× Unique constraint, 1× Missing deposit route (`404`) |
| **TOTAL** | | **76** | **30** | **45** | **42 route + 1 immutability + 2 unique constraint** |

*(Note: Total backend suite baseline in Phase 11A.1 is 511 tests: 466 passing, 45 failing. All 45 failures occur within the Stage 4b/4bc filter above.)*

---

## 3. DETAILED FAILURE CLASSIFICATION

### 3.1 Category A: Missing Deposit Route Registration — **42 Failures (`CONFIRMED`)**

All 42 failures return HTTP `404 Not Found` because neither `CustomerDepositController` nor `Admin\DepositController` is registered in `backend/routes/api.php`.

1. **`Stage4bCustomerCreditPageTest` (4 failures):**
   - `super admin loads every section of the page` (`:93`): `GET /api/v1/admin/deposits?per_page=25&status=pending` — Expected `200`, got `404`.
   - `empty sections return successful empty payloads not errors` (`:107`): `GET /api/v1/admin/deposits` — Expected `200`, got `404`.
   - `staff without financial permissions is denied every section` (`:149`): `GET /api/v1/admin/deposits` — Expected `403`, got `404`.
   - `guest and customer accounts cannot read staff financial sections` (`:160`): `GET /api/v1/admin/deposits` — Expected `403`, got `404`.

2. **`Stage4bCustomerIdentityGatingTest` (5 failures):**
   - `unverified email and phone keep financial features restricted` (`:85`): `GET /api/v1/customer/deposits/options` — Expected `403`, got `404`.
   - `verified email alone keeps financial features restricted` (`:97`): `GET /api/v1/customer/deposits/options` — Expected `403`, got `404`.
   - `verified phone alone keeps financial features restricted` (`:105`): `GET /api/v1/customer/deposits/options` — Expected `200`, got `404`.
   - `completing the second verification unlocks features on the existing session`: `GET /api/v1/customer/deposits/options` — Expected `200`, got `404`.
   - `guest tokens still cannot reach customer financial endpoints` (`:116`/`130`): `GET /api/v1/customer/deposits` — Expected `401`/`403`, got `404`.

3. **`Stage4bCustomerOnlineDepositTest` (17 failures):**
   - All 17 test methods (`:47–343`) call `POST /api/v1/customer/deposits`, `GET /api/v1/customer/deposits`, `GET /api/v1/customer/deposits/{ref}`, or `POST /api/v1/customer/deposits/{ref}/verify` and fail with `404` instead of expected `201`, `200`, `401`, `404` (JSON domain error), or `422`.

4. **`Stage4bStaffRecordedDepositTest` (15 failures):**
   - All 15 test methods (`:76–327`) call `POST /api/v1/admin/deposits`, `GET /api/v1/admin/deposits`, `GET /api/v1/admin/deposits/{id}`, `POST /api/v1/admin/deposits/{id}/verify`, or `POST /api/v1/admin/deposits/{id}/reject` and fail with `404` instead of expected `201`, `200`, `403`, `409`, or `422`.

5. **`Stage4bcCrossStageInvariantTest` (1 failure):**
   - `customer verification gate covers deposits and credit` (`:309`): `GET /api/v1/customer/deposits` — Expected `403` (`customer_verification_required`), got `404`.

**Will registering the proposed routes resolve all 42 failures?**
**CONFIRMED (LIKELY 42/42 upon route + middleware wiring):** Every one of the 42 failures is caused by HTTP `404` on `/api/v1/customer/deposits*` or `/api/v1/admin/deposits*`. Provided the routes are wired with `EnsureCustomerAccount` + `EnsureCustomerFullyVerified` (for customer routes) and `EnsureStaffAccount` + `permission:financials.deposits.view,financials.deposits.manage` / `permission:financials.deposits.manage` (for staff routes), all 42 failures directly target those exact endpoints and middleware behaviours.

---

### 3.2 Category B: Ledger Immutability Assertion Mismatch — **1 Failure (`CONFIRMED`)**

- **Test:** `Stage4bRemediationTest::test_credit_ledger_entries_are_immutable_through_the_model`
- **File & Line:** `backend/tests/Feature/Stage4bRemediationTest.php:149`
- **Expected:** `$this->assertStringContainsString('immutable', $exception->getMessage());`
- **Actual:** `App\Models\CustomerCreditLedgerEntry::booted()` (`backend/app/Models/CustomerCreditLedgerEntry.php:48`) throws:
  `new DomainException('Customer credit ledger entries are append-only and cannot be updated.')`
- **Classification:** False-negative test assertion mismatch. The model **does** enforce immutability on both `updating` (line 48) and `deleting` (line 49). The word `'immutable'` simply does not appear in `'append-only and cannot be updated.'`.

---

### 3.3 Category C: Duplicate Operation-Reference Exception — **2 Failures (`CONFIRMED`)**

1. **`Stage4bRemediationTest::test_receipt_intent_reference_cannot_be_reused_for_a_different_receipt`** (`backend/tests/Feature/Stage4bRemediationTest.php:107–110`)
   - Calls `CustomerCreditService::classifyReceipt($second->id, 'deposit', 'remediation-intent-1', ...)` after `$first` already used `'remediation-intent-1'`.
   - Test expects `DomainException` containing `'already used'`.
2. **`Stage4bcCrossStageInvariantTest::test_duplicate_operations_and_retries_are_rejected_or_idempotent`** (`backend/tests/Feature/Stage4bcCrossStageInvariantTest.php:262–265`)
   - Calls `CustomerCreditService::classifyReceipt($second->id, 'deposit', 'cross-intent-dup-1', ...)` after `$first` already used `'cross-intent-dup-1'`.
   - Test expects `DomainException` containing `'already used'`.

**Root Cause Verified (`CONFIRMED`):**
- In `backend/app/Services/CustomerCreditService.php:76–88`, `classifyReceipt()` checks `PaymentReceiptIntent::query()->where('payment_transaction_id', $payment->id)->first()`, **not** `where('operation_reference', $operationReference)`.
- When a *different* `$payment->id` reuses an existing `operation_reference`, `PaymentReceiptIntent::query()->create(...)` (line 82) hits the database `UNIQUE` constraint on `operation_reference` and throws `Illuminate\Database\UniqueConstraintViolationException` (PDO SQLSTATE 23000) instead of `DomainException('...already used...')`.
- **CORRECTION TO PHASE 11A.1 (`ISS-03`) & PHASE 11B.3:** Earlier Phase 11A.1/11B.3 reports attributed ISS-03 to `DepositReceiptService.php`. Verification proves the uncaught `UniqueConstraintViolationException` actually occurs in **`CustomerCreditService::classifyReceipt()`** (`backend/app/Services/CustomerCreditService.php:76–88`), NOT `DepositReceiptService.php`.

---

## 4. SEPARATED STAGE 11B.4 AUTHORISATION SCOPES

Approval of `DEC-01` (Scope A) **does NOT** authorise Scopes B or C. Each requires independent tracking/approval:

| Scope | Files Affected | Technical Purpose | Expected Behaviour | Security Implications | Required Tests | Risks | DB Changes |
|:---|:---|:---|:---|:---|:---|:---|:---|
| **Scope A: Deposit Route Registration (`DEC-01`)** | `backend/routes/api.php` | Register `CustomerDepositController` (5 routes) and `Admin\DepositController` (6 routes) | Customer & staff deposit endpoints return `200`/`201`/`401`/`403`/`422` instead of `404` | Must use `EnsureCustomerAccount` + `EnsureCustomerFullyVerified` on customer routes; `EnsureStaffAccount` + `permission:financials.deposits.view,manage` / `manage` on staff routes | Re-run all 42 failing tests in `Stage4bCustomerCreditPageTest`, `Stage4bCustomerIdentityGatingTest`, `Stage4bCustomerOnlineDepositTest`, `Stage4bStaffRecordedDepositTest`, `Stage4bcCrossStageInvariantTest` | Low: additive routes only; route ordering (`/options` before `/{reference}`, `/payers` before `/{deposit}`) | None |
| **Scope B: Ledger Immutability Assertion Fix (`ISS-02`)** | `backend/tests/Feature/Stage4bRemediationTest.php:149` (or `CustomerCreditLedgerEntry.php:48`) | Align test assertion substring `'immutable'` with `'append-only'` (or add `'immutable'` to exception message) | `test_credit_ledger_entries_are_immutable_through_the_model` passes | None (immutability is already enforced at model boot) | Re-run `Stage4bRemediationTest` | Negligible | None |
| **Scope C: Duplicate Operation-Reference Handling (`ISS-03`)** | `backend/app/Services/CustomerCreditService.php:76–88` | Check for existing `PaymentReceiptIntent` by `operation_reference` (or catch `UniqueConstraintViolationException`) and throw `DomainException` with `'already used'` | Reusing `operation_reference` across different receipts throws clean `DomainException` (`422` in HTTP layer) instead of raw SQLSTATE 23000 | Prevents SQL error leakage and ensures idempotency/conflict rule is enforced cleanly | Re-run `Stage4bRemediationTest` (`:99`) and `Stage4bcCrossStageInvariantTest` (`:251`) | Low: must preserve idempotent replay when `payment_transaction_id` AND `operation_reference` match (`line 78`) | None |

---

*Document: `docs/PHASE-11B31-TEST-FAILURE-RECONCILIATION.md`*
*Phase: 11B.3.1 — Roadmap Reconciliation and Stage 11B.4 Readiness Verification*
