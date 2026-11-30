# PHASE 11B.4A — DEPOSIT ROUTE REGISTRATION REPORT
**Special Delicacies Restaurant Management System**
**Document Type:** Stage 11B.4A Implementation & Verification Report
**Author:** Antigravity Implementation Agent
**Date:** 30 November 2026
**Status:** COMPLETE — Stopped Pending Owner Instruction

---

> **SAFETY & SCOPE DECLARATION**
> Implementation was strictly limited to Stage 11B.4A (`DEC-01`): registering the 5 customer
> and 6 staff deposit routes in `backend/routes/api.php`.
> No database migrations, seeders, models, controllers, services, frontend files,
> permissions, or payment provider settings were modified.
> Neither `special_delicacies_db` nor `erm_db` was accessed.
> Stage 11B.4B (`ISS-02`), Stage 11B.4C (`ISS-03`), `DEC-02`, `DEC-10`, and Stage 11B.5
> were **not** started.

---

## 1. EXACT FILES MODIFIED

| File | Change Summary |
|:---|:---|
| `backend/routes/api.php` | Added imports for `CustomerDepositController`, `Admin\DepositController`, and `EnsureCustomerFullyVerified`; registered 5 customer deposit routes under `/api/v1/customer/deposits` and 6 staff deposit routes under `/api/v1/admin/deposits`. |

*(Plus this completion report: `docs/PHASE-11B4A-DEPOSIT-ROUTE-REGISTRATION-REPORT.md`.)*

No other source, test, config, migration, or frontend files were modified.

---

## 2. ELEVEN ROUTES REGISTERED

### 2.1 Customer-Facing Deposit Routes (`backend/routes/api.php:108-114`)
Registered inside `Route::middleware(['auth:sanctum', EnsureCustomerAccount::class])->prefix('customer')`:

| Method | URI | Controller & Method | Middleware |
|:---|:---|:---|:---|
| `GET\|HEAD` | `/api/v1/customer/deposits/options` | `CustomerDepositController@options` | `api`, `auth:sanctum`, `EnsureCustomerAccount`, `EnsureCustomerFullyVerified` |
| `GET\|HEAD` | `/api/v1/customer/deposits` | `CustomerDepositController@index` | `api`, `auth:sanctum`, `EnsureCustomerAccount`, `EnsureCustomerFullyVerified` |
| `POST` | `/api/v1/customer/deposits` | `CustomerDepositController@store` | `api`, `auth:sanctum`, `EnsureCustomerAccount`, `EnsureCustomerFullyVerified` |
| `GET\|HEAD` | `/api/v1/customer/deposits/{reference}` | `CustomerDepositController@show` | `api`, `auth:sanctum`, `EnsureCustomerAccount`, `EnsureCustomerFullyVerified` |
| `POST` | `/api/v1/customer/deposits/{reference}/verify` | `CustomerDepositController@verify` | `api`, `auth:sanctum`, `EnsureCustomerAccount`, `EnsureCustomerFullyVerified` |

- `/deposits/options` is registered before `/deposits/{reference}` so `'options'` is never captured as `{reference}`.

### 2.2 Staff-Facing Deposit Routes (`backend/routes/api.php:363-380`)
Registered inside `Route::middleware(['auth:sanctum', EnsureStaffAccount::class])`:

| Method | URI | Controller & Method | Middleware & Constraints |
|:---|:---|:---|:---|
| `GET\|HEAD` | `/api/v1/admin/deposits/payers` | `Admin\DepositController@payers` | `api`, `auth:sanctum`, `EnsureStaffAccount`, `EnsureUserHasPermission:financials.deposits.manage` |
| `GET\|HEAD` | `/api/v1/admin/deposits` | `Admin\DepositController@index` | `api`, `auth:sanctum`, `EnsureStaffAccount`, `EnsureUserHasPermission:financials.deposits.view,financials.deposits.manage` |
| `POST` | `/api/v1/admin/deposits` | `Admin\DepositController@store` | `api`, `auth:sanctum`, `EnsureStaffAccount`, `EnsureUserHasPermission:financials.deposits.manage` |
| `GET\|HEAD` | `/api/v1/admin/deposits/{deposit}` | `Admin\DepositController@show` | `whereNumber('deposit')`; `api`, `auth:sanctum`, `EnsureStaffAccount`, `EnsureUserHasPermission:financials.deposits.view,financials.deposits.manage` |
| `POST` | `/api/v1/admin/deposits/{deposit}/verify` | `Admin\DepositController@verify` | `whereNumber('deposit')`; `api`, `auth:sanctum`, `EnsureStaffAccount`, `EnsureUserHasPermission:financials.deposits.manage` |
| `POST` | `/api/v1/admin/deposits/{deposit}/reject` | `Admin\DepositController@reject` | `whereNumber('deposit')`; `api`, `auth:sanctum`, `EnsureStaffAccount`, `EnsureUserHasPermission:financials.deposits.manage` |

- `/payers` is registered before `/{deposit}`, and `{deposit}` is constrained with `->whereNumber('deposit')`.

### 2.3 Rate Limiting Observation
- Existing financial routes in `backend/routes/api.php` are inconsistent (`admin/customer-credit` `POST` routes use `throttle:20,1`, whereas `admin/commercial-documents` `POST` routes and customer `GET` routes have no throttle).
- Per Section 8 of the Stage 11B.4A mandate, no new throttling policy was introduced on the 11 deposit routes.

---

## 3. AUTHORISATION BOUNDARIES & SAFEGUARDS CONFIRMED

- **Customer vs Staff Separation:** Customer routes enforce `auth:sanctum` + `EnsureCustomerAccount` + `EnsureCustomerFullyVerified` (no staff RBAC `EnsureUserHasPermission` applied). Staff routes enforce `auth:sanctum` + `EnsureStaffAccount` + `EnsureUserHasPermission`.
- **Unchanged Business Logic:** `CustomerDepositController`, `Admin\DepositController`, `DepositService`, `DepositReceiptService`, models, and policies were **not** modified. Customer ownership, organisation financial-access checks, and staff dual-control rules remain intact.

---

## 4. ROUTE INSPECTION RESULTS

Executed `php artisan route:list --path=deposits -v` in `backend/`:
- **Result:** `Showing [11] routes` — all 11 routes resolved to their exact controller classes, methods, and middleware stacks as tabulated in Section 2.

---

## 5. TEST EXECUTION & RECONCILIATION

### 5.1 Isolated Test Environment Verification
Inspected `backend/phpunit.xml` before execution:
- `DB_CONNECTION=sqlite` (`force="true"`)
- `DB_DATABASE=:memory:` (`force="true"`)
- `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=array`, `BROADCAST_CONNECTION=null`
- Confirmed `special_delicacies_db` and `erm_db` are never touched by PHPUnit.

### 5.2 Targeted Test Suites Results (`php artisan test ...`)

| Test Suite | Total | Passed | Failed | Skipped | Incomplete |
|:---|---:|---:|---:|---:|---:|
| `Stage4bCustomerCreditPageTest` | 9 | **9** | 0 | 0 | 0 |
| `Stage4bCustomerOnlineDepositTest` | 17 | **17** | 0 | 0 | 0 |
| `Stage4bStaffRecordedDepositTest` | 15 | **15** | 0 | 0 | 0 |
| `Stage4bCustomerIdentityGatingTest` | 7 | **4** | **3** | 0 | 0 |
| `Stage4bcCrossStageInvariantTest` | 9 | **7** | **2** | 0 | 0 |
| **Targeted 5-Suite Subtotal** | **57** | **52** | **5** | **0** | **0** |

### 5.3 Full PHPUnit Suite Results (`php artisan test`)
- **Total:** `511` tests (`2862` assertions, `94.49s`)
- **Passed:** `504`
- **Failed:** `7`
- **Skipped:** `0`
- **Incomplete:** `0`

### 5.4 Exact Causes of the 7 Remaining Failures
All 11 deposit routes and their assertions passed **100%**. The 7 remaining failures are:

1. **4 Failures — Pre-existing Non-Deposit Routes Lack `EnsureCustomerFullyVerified` (`Stage4bCustomerIdentityGatingTest`: 3, `Stage4bcCrossStageInvariantTest`: 1):**
   - In `Stage4bCustomerIdentityGatingTest.php:130-131` (`unverified email and phone...`, `verified email alone...`, `verified phone alone...`), `/api/v1/customer/deposits` and `/api/v1/customer/deposits/options` **passed** (`403` `customer_verification_required`), and the loop then failed on `/api/v1/customer/credit` (expected `403`, got `200`).
   - In `Stage4bcCrossStageInvariantTest.php:310` (`customer verification gate covers deposits and credit`), line 309 `GET /api/v1/customer/deposits` **passed** (`403`), and line 310 `GET /api/v1/customer/credit` **failed** (expected `403`, got `200`).
   - **Cause:** Pre-existing routes `/customer/credit`, `/customer/invoices*`, and `/customer/quotations*` in `backend/routes/api.php:98-106` do not have `EnsureCustomerFullyVerified::class` middleware. Modifying those unrelated routes is outside Stage 11B.4A scope.
2. **2 Failures — Stage 11B.4C / `ISS-03` (Out of Scope):**
   - `Stage4bRemediationTest::test_receipt_intent_reference_cannot_be_reused_for_a_different_receipt` and `Stage4bcCrossStageInvariantTest::test_duplicate_operations_and_retries_are_rejected_or_idempotent` throw `UniqueConstraintViolationException` in `CustomerCreditService::classifyReceipt()`.
3. **1 Failure — Stage 11B.4B / `ISS-02` (Out of Scope):**
   - `Stage4bRemediationTest::test_credit_ledger_entries_are_immutable_through_the_model` expects `'immutable'`, while `CustomerCreditLedgerEntry::booted()` throws `'append-only'`.

### 5.5 Reconciliation of Earlier Phase 11B.3.1 Test-Count Discrepancy
- The earlier Phase 11B.3.1 report (`PHASE-11B31-TEST-FAILURE-RECONCILIATION.md`) listed 76 tests (`11 + 9 + 7 + 17 + 8 + 15 + 9 = 76`), with `30` passing and `45` failing (`30 + 45 = 75`).
- The 1-test discrepancy came from `Stage4bcCrossStageInvariantTest` having **7** passing + 2 failing = 9 tests (not 6 passing + 2 failing). The true pre-fix counts across those 7 classes were **31 passing, 45 failing, 0 skipped, 0 incomplete (total 76)**.

---

## 6. DATABASE & ENVIRONMENT SAFETY CONFIRMATION

- ✅ No migrations were created or executed.
- ✅ No seeders or database writes were performed on any application database.
- ✅ `special_delicacies_db` was not accessed or modified.
- ✅ `erm_db` was not accessed or modified.
- ✅ All tests ran exclusively against SQLite `:memory:`.

---

## 7. STAGE 11B.4A STATUS

**Stage 11B.4A is COMPLETE.**

All 11 customer and staff deposit routes are registered and verified. Execution has **stopped** in accordance with Section 12; Stage 11B.4B, Stage 11B.4C, `DEC-02`, `DEC-10`, and Stage 11B.5 have not been started.

---

*Document: `docs/PHASE-11B4A-DEPOSIT-ROUTE-REGISTRATION-REPORT.md`*
*Phase: 11B.4A — Customer and Staff Deposit Route Registration (DEC-01)*
