# PHASE 11B.3.1 — DEPOSIT ROUTE AND PERMISSION VERIFICATION
**Special Delicacies Restaurant Management System**
**Document Type:** Deposit Route, Middleware & Permission Verification
**Author:** Antigravity Verification Agent
**Date:** 30 November 2026
**Status:** VERIFICATION COMPLETE — READ-ONLY

---

> **SAFETY DECLARATION**
> This is a read-only verification report. No routes were registered, no middleware or
> permission definitions were altered, and no source code was modified.

---

## 1. PURPOSE

This report verifies the exact routes, HTTP methods, controller actions, middleware stacks, and RBAC/customer permissions required to restore customer-initiated online deposits and staff-recorded deposits, reconciling Phase 11B.3 (`DEC-01`) against the actual backend controllers, middleware, seeders, frontend API calls, and feature tests.

---

## 2. VERIFIED CONTROLLERS & SERVICE LAYER

### 2.1 Customer Deposit Controller (`CONFIRMED`)
- **File:** `backend/app/Http/Controllers/Api/V1/CustomerDepositController.php`
- **Service Dependency:** `App\Services\DepositService` (line 20)
- **Methods:**
  - `options(Request $request)` (lines 22–27) → `DepositService::customerOptions($customer)`
  - `index(Request $request)` (lines 29–34) → `DepositService::customerHistory($customer)`
  - `store(Request $request)` (lines 36–55) → `DepositService::initiateOnline($request->user(), $validated)` (returns HTTP `201`)
  - `show(Request $request, string $reference)` (lines 57–64) → `DepositService::customerDeposit($request->user(), $reference)` (returns `404` on `DomainException`)
  - `verify(Request $request, string $reference)` (lines 67–74) → `DepositService::customerDeposit($request->user(), $reference, true)` (returns `404` on `DomainException`)

### 2.2 Staff Deposit Controller (`CONFIRMED`)
- **File:** `backend/app/Http/Controllers/Api/V1/Admin/DepositController.php`
- **Service Dependency:** `App\Services\DepositService` (line 19)
- **Methods:**
  - `index(Request $request)` (lines 21–32) → `DepositService::staffDeposits($validated)`
  - `payers(Request $request)` (lines 34–38) → `DepositService::searchPayers($validated['search'])`
  - `store(Request $request)` (lines 40–60) → `DepositService::recordStaffDeposit($request->user(), $validated)` (returns HTTP `201`)
  - `show(int $deposit)` (lines 62–69) → `DepositService::staffDeposit($deposit)` (returns `404` on `DomainException`)
  - `verify(Request $request, int $deposit)` (lines 71–74) → `decide($request, $deposit, true)`
  - `reject(Request $request, int $deposit)` (lines 76–79) → `decide($request, $deposit, false)`

### 2.3 Deposit Service Scoping (`CONFIRMED`)
- **File:** `backend/app/Services/DepositService.php`
- **Customer Isolation:** `customerDepositQuery(Customer $customer)` (lines 367–381) restricts queries to `customer_id = $customer->id` OR `organisation_id` in `financialOrganisationIds($customer)` (organisations where the customer holds an active membership with financial access).
- **Online Payer Gate:** `resolveOnlinePayer()` (lines 383–397) enforces that `payer_type === 'organisation'` requires an active membership with `financials.view` or `financials.deposits.manage` / financial access via `OrganisationAuthorization`.
- **Dual-Control Staff Rule:** `decideStaffDeposit()` (lines 256–302) enforces that the verifying/rejecting staff member cannot be the same user who recorded the deposit.

---

## 3. FRONTEND API CALLS & ROUTE CONTRACT (`CONFIRMED`)

### 3.1 Customer Portal (`frontend/src/components/account/CustomerDepositPanel.tsx`)
- Line 59: `GET /customer/deposits/options`
- Line 60: `GET /customer/deposits`
- Line 76: `GET /customer/deposits/${reference}`
- Line 96: `POST /customer/deposits`
- Line 125: `GET /customer/deposits/${reference}` (polling/refresh)
- Note: `Stage4bCustomerOnlineDepositTest.php` (lines 170, 218, 264, 333) also calls `POST /api/v1/customer/deposits/{reference}/verify`.

### 3.2 Staff Admin Portal (`frontend/src/components/admin/StaffDepositPanel.tsx`)
- Line 66: `GET /admin/deposits` (with `status`, `per_page`, `search` params)
- Line 80: `GET /admin/deposits/payers` (with `search` param)
- Line 97: `POST /admin/deposits`
- Line 132: `POST /admin/deposits/${deposit.id}/verify` and `POST /admin/deposits/${deposit.id}/reject`
- Note: `Stage4bStaffRecordedDepositTest.php` (line 230) also calls `GET /api/v1/admin/deposits/{id}`.

---

## 4. AUTHENTICATION, MIDDLEWARE & PERMISSION VERIFICATION

### 4.1 Customer vs Staff Boundary (`CONFIRMED`)
- **Customer group** in `backend/routes/api.php` (line 91): `Route::middleware(['auth:sanctum', EnsureCustomerAccount::class])->prefix('customer')`
- **Staff group** in `backend/routes/api.php` (line 143): `Route::middleware(['auth:sanctum', EnsureStaffAccount::class])`
- **Customer Full-Verification Gate (`EnsureCustomerFullyVerified`):**
  - File: `backend/app/Http/Middleware/EnsureCustomerFullyVerified.php` (lines 16–45)
  - Rejects unverified email or phone with HTTP `403`, `code: 'customer_verification_required'`, `missing: [...]`.
  - Required by `Stage4bCustomerIdentityGatingTest.php` (lines 85, 97, 105, 130, 136) and `Stage4bcCrossStageInvariantTest.php` (line 309) on all `/api/v1/customer/deposits*` routes!
  - **CRITICAL CORRECTION TO PHASE 11B.3:** Customer-facing deposit routes MUST NOT use staff RBAC `permission:financials.deposits.*` (`EnsureUserHasPermission`). Customers are `App\Models\Customer` models, not `App\Models\User` staff models; `EnsureUserHasPermission` calls `$user->hasAnyPermission(...)` which is a staff RBAC method, and `EnsureCustomerAccount` + `EnsureCustomerFullyVerified` + `DepositService` handle customer scoping.

### 4.2 Staff RBAC Permissions (`CONFIRMED`)
- **Seeder:** `backend/database/seeders/RoleAndPermissionSeeder.php`:
  - Line 244: `financials.deposits.view` — *View Deposit and Advance Receipts*
  - Line 245: `financials.deposits.manage` — *Manage Deposit and Advance Receipts*
- **Middleware:** `backend/app/Http/Middleware/EnsureUserHasPermission.php` (lines 16–54) parses comma-separated permissions via `hasAnyPermission($parsedPermissions)`.
- **Permission Mapping Verified Against `Stage4bStaffRecordedDepositTest.php` & `Stage4bCustomerCreditPageTest.php`:**
  - Read endpoints (`GET /admin/deposits`, `GET /admin/deposits/{deposit}`): `permission:financials.deposits.view,financials.deposits.manage` (verified in `Stage4bStaffRecordedDepositTest.php:320` where `deposit-viewer` with `financials.deposits.view` gets `200 OK`).
  - Write/payer-search endpoints (`GET /admin/deposits/payers`, `POST /admin/deposits`, `POST /admin/deposits/{deposit}/verify`, `POST /admin/deposits/{deposit}/reject`): `permission:financials.deposits.manage` (verified in `Stage4bStaffRecordedDepositTest.php:321-322` where `deposit-viewer` gets `403 Forbidden` on `POST`).

---

## 5. EXACT REQUIRED ROUTE TABLE (`CONFIRMED`)

### 5.1 Customer-Facing Deposit Routes
Must be placed inside `Route::middleware(['auth:sanctum', EnsureCustomerAccount::class])->prefix('customer')` (`backend/routes/api.php:91`), additionally wrapped in `EnsureCustomerFullyVerified::class`:

| HTTP Method | URI (under `/api/v1/customer`) | Controller Action | Middleware | Throttle |
|:---|:---|:---|:---|:---|
| `GET` | `/deposits/options` | `CustomerDepositController@options` | `auth:sanctum`, `EnsureCustomerAccount`, `EnsureCustomerFullyVerified` | — |
| `GET` | `/deposits` | `CustomerDepositController@index` | `auth:sanctum`, `EnsureCustomerAccount`, `EnsureCustomerFullyVerified` | — |
| `POST` | `/deposits` | `CustomerDepositController@store` | `auth:sanctum`, `EnsureCustomerAccount`, `EnsureCustomerFullyVerified` | `throttle:20,1` (recommended) |
| `GET` | `/deposits/{reference}` | `CustomerDepositController@show` | `auth:sanctum`, `EnsureCustomerAccount`, `EnsureCustomerFullyVerified` | — |
| `POST` | `/deposits/{reference}/verify` | `CustomerDepositController@verify` | `auth:sanctum`, `EnsureCustomerAccount`, `EnsureCustomerFullyVerified` | `throttle:20,1` (recommended) |

*(Note: `/deposits/options` MUST be declared before `/deposits/{reference}` so `'options'` is not captured as `{reference}`.)*

### 5.2 Staff-Facing Deposit Routes
Must be placed inside `Route::middleware(['auth:sanctum', EnsureStaffAccount::class])` (`backend/routes/api.php:143`) under `Route::prefix('admin/deposits')`:

| HTTP Method | URI (under `/api/v1/admin/deposits`) | Controller Action | Middleware |
|:---|:---|:---|:---|
| `GET` | `/payers` | `Admin\DepositController@payers` | `permission:financials.deposits.manage` (or `view,manage`) |
| `GET` | `/` | `Admin\DepositController@index` | `permission:financials.deposits.view,financials.deposits.manage` |
| `POST` | `/` | `Admin\DepositController@store` | `permission:financials.deposits.manage` |
| `GET` | `/{deposit}` | `Admin\DepositController@show` | `permission:financials.deposits.view,financials.deposits.manage` (with `whereNumber('deposit')`) |
| `POST` | `/{deposit}/verify` | `Admin\DepositController@verify` | `permission:financials.deposits.manage` |
| `POST` | `/{deposit}/reject` | `Admin\DepositController@reject` | `permission:financials.deposits.manage` |

*(Note: `/payers` MUST be declared before `/{deposit}`, or `/{deposit}` constrained via `->whereNumber('deposit')`.)*

---

## 6. CONCLUSION

- **Phase 11B.3 `DEC-01` & `ISS-01` Evaluation:** `CONFIRMED` that `CustomerDepositController` and `Admin\DepositController` are absent from `backend/routes/api.php`.
- **Middleware Correction (`CONFIRMED`):** Phase 11A.1 (`ISS-01`) loosely mentioned `financials.deposits.view` and `financials.deposits.manage` alongside customer and staff groups. Verification confirms those RBAC permissions apply **exclusively to staff routes** (`Admin\DepositController`), while customer routes (`CustomerDepositController`) require `EnsureCustomerAccount` + `EnsureCustomerFullyVerified` + `DepositService` customer/organisation scoping. Customer organisation permissions (`EnsureOrganisationPermission`) and staff financial permissions (`EnsureUserHasPermission`) are **not interchangeable**.

---

*Document: `docs/PHASE-11B31-DEPOSIT-ROUTE-AND-PERMISSION-VERIFICATION.md`*
*Phase: 11B.3.1 — Roadmap Reconciliation and Stage 11B.4 Readiness Verification*
