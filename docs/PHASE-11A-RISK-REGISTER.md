# PHASE 11A — COMPREHENSIVE RISK REGISTER
**Special Delicacies Restaurant Management & Ordering Platform**
**Auditor Role:** Senior Software Architect, Security Engineer, Database Architect, Technical Auditor  
**Date:** November 29, 2026  
**Audit Context:** Pre-Phase 11 Architectural & Baseline Risk Evaluation

---

## 1. RISK EVALUATION METHODOLOGY

Every identified risk is cataloged with:
- **Verified Facts:** Directly observed source code, database structures, routes, and test execution results.
- **Inferred Risks:** Analytical deductions regarding production impact, scalability hazards, security vulnerabilities, or business liabilities.
- **Recommended Mitigations:** Non-destructive engineering solutions recommended for owner review before Phase 11 implementation.
- **Severity Ratings:**
  - **CRITICAL:** Immediate production defect, severe test breakage, or active data hazard.
  - **HIGH:** Architectural incompatibility, major security exposure, or food safety risk.
  - **MEDIUM:** Functional omission, race condition under concurrency, or integration limitation.
  - **LOW:** Code duplication, naming inconsistency, or non-blocking technical debt.

---

## 2. RISK REGISTER SUMMARY MATRIX

| Risk ID | Category | Summary Description | Severity | Impact | Likelihood |
| :--- | :--- | :--- | :---: | :---: | :---: |
| **RSK-01** | Routing / Defects | Unregistered Customer & Staff Deposit Routes Causing 45 Test Failures | **CRITICAL** | High | High |
| **RSK-02** | Schema / Architecture | Dual Conflicting Refund Implementations (`refunds` vs `refund_requests`) | **HIGH** | High | High |
| **RSK-03** | Financial Architecture | Architectural Divide Between Orders and Commercial Documents | **HIGH** | High | High |
| **RSK-04** | Data Architecture | Absence of Organisation Scoping on Orders Table | **HIGH** | High | Medium |
| **RSK-05** | Food Safety / Compliance | Unstructured Allergen Data in Free-Text `special_instructions` | **HIGH** | High | Medium |
| **RSK-06** | Concurrency / Booking | Race Conditions & Double-Booking Exposure on Future Reservations | **MEDIUM** | High | Medium |
| **RSK-07** | Data Precision | Inconsistent Decimal Precision Standards (`decimal(10,2)` vs `(12,2)` vs `(14,2)`) | **MEDIUM** | Medium | Medium |
| **RSK-08** | Recurrence / Billing | Duplicate Generation Risk on Future Scheduled Deliveries | **MEDIUM** | High | Low |
| **RSK-09** | Integration / Security | Incomplete SMS OTP Provider Integration (Exception Stub) | **MEDIUM** | Medium | High |
| **RSK-10** | Data Protection | Missing Soft Deletion on Mission-Critical Financial & Order Tables | **LOW** | High | Low |
| **RSK-11** | Security / DoS | Missing Rate Limiting on Public Contact Form API | **LOW** | Low | Medium |
| **RSK-12** | Code Quality | Duplicate Controller Logic Between `OrderController` & `AdminOrderController` | **LOW** | Low | High |

---

## 3. DETAILED RISK PROFILES

### RSK-01: Unregistered Customer & Staff Deposit Routes Causing 45 Test Failures
- **Category:** Routing / API Defects
- **Severity:** **CRITICAL**
- **Verified Evidence:**
  - `backend/app/Http/Controllers/Api/V1/CustomerDepositController.php` exists.
  - `backend/app/Http/Controllers/Api/V1/Admin/DepositController.php` exists.
  - In `backend/routes/api.php`, neither controller is imported or assigned route handlers.
  - 45 tests in `Tests\Feature\Stage4bStaffRecordedDepositTest`, `Stage4bCustomerOnlineDepositTest`, `Stage4bCustomerCreditPageTest`, `Stage4bCustomerIdentityGatingTest`, `Stage4bRemediationTest`, and `Stage4bcCrossStageInvariantTest` fail with HTTP `404 Not Found`.
- **Inferred Risk:** Customers cannot submit online deposits via the API, and finance staff cannot record or verify manual cash deposits. Any front-end integration attempting to use `/api/v1/customer/deposits` or `/api/v1/admin/deposits` will immediately fail with 404 in production.
- **Recommended Mitigation (Phase 11B):** Formally register the existing deposit controllers in `routes/api.php` under the authenticated customer group (`/api/v1/customer/deposits`) and staff admin group (`/api/v1/admin/deposits`) with their corresponding RBAC permission middlewares (`financials.deposits.view`, `financials.deposits.manage`).

---

### RSK-02: Dual Conflicting Refund Implementations
- **Category:** Database Schema & Domain Architecture
- **Severity:** **HIGH**
- **Verified Evidence:**
  - Migration `2026_11_27_000001_create_stage4c_refunds_table.php` created table `refunds` with 35 columns linked to `payment_allocations`, `orders`, and `commercial_documents`, serviced by `App\Services\RefundService.php`.
  - Migration `2026_11_27_000001_create_refund_requests_and_events_tables.php` created tables `refund_requests` and `refund_events` serviced by `App\Models\RefundRequest.php`.
  - Both were migrated on the same date with duplicate concepts and competing foreign key dependencies.
- **Inferred Risk:** Future development in Phase 11 risks writing to one table while reporting queries read from another, resulting in orphaned ledger entries, un-reconciled gateway refund states, and financial reporting inaccuracies.
- **Recommended Mitigation (Phase 11B):** Standardize on the canonical Stage 4C `refunds` architecture (which integrates with `PaymentAllocationService` and `customer_credit_ledger_entries`), and deprecate or reconcile the redundant `refund_requests` table before building new refund UIs.

---

### RSK-03: Architectural Divide Between Orders and Commercial Documents
- **Category:** Financial Architecture
- **Severity:** **HIGH**
- **Verified Evidence:**
  - `orders` table has direct payment columns (`payment_method`, `payment_status`, `payment_reference`), but no links to `commercial_documents` or `payment_allocations`.
  - In `PaymentAllocationService.php:25-26`, allocations explicitly filter `where('payment_purpose', 'invoice')->whereNull('order_id')`.
  - Invoices (`commercial_documents`) support line-item taxes, discounts, multi-payment allocations, and credit ledger settlement. Orders support none of these.
- **Inferred Risk:** High-volume catering, corporate meal contracts, and school meal plans cannot currently be settled using customer credit or corporate invoice billing through the existing order checkout workflow.
- **Recommended Mitigation (Phase 11B):** Create an optional bridge between `orders` and `commercial_documents` (e.g. `commercial_document_id` on `orders` or an invoice generator from fulfilled orders) rather than building a third competing billing engine.

---

### RSK-04: Absence of Organisation Scoping on Orders Table
- **Category:** Data Architecture / Multi-Customer Access
- **Severity:** **HIGH**
- **Verified Evidence:**
  - `orders` schema contains `customer_id` but **no `organisation_id`** column.
  - `payment_transactions`, `commercial_documents`, and `refunds` all contain nullable `customer_id` and `organisation_id` columns.
- **Inferred Risk:** An employee or staff member placing an order on behalf of a corporate organisation or school cannot associate the order with the organisation. All orders are strictly individual.
- **Recommended Mitigation (Phase 11B):** Add a nullable `organisation_id` foreign key referencing `organisations.id` on `orders`, allowing authenticated organisation members with appropriate permissions to place orders on corporate accounts.

---

### RSK-05: Unstructured Allergen Data in Free-Text `special_instructions`
- **Category:** Food Safety & Compliance
- **Severity:** **HIGH**
- **Verified Evidence:**
  - Neither `menu_items` nor `order_items` contains allergen flags (e.g. `contains_peanuts`, `is_gluten_free`).
  - Allergies are entered into `order_items.special_instructions` as unstructured free text alongside general culinary preferences.
- **Inferred Risk:** Critical food allergy warnings can be overlooked or misinterpreted by busy kitchen staff during peak hours. In corporate or school catering environments, this represents a severe legal and health liability.
- **Recommended Mitigation (Phase 11B):** Introduce structured dietary tags on `menu_items` and explicit allergen declaration fields on `order_items`, ensuring kitchen display screens render high-visibility safety warnings distinct from preparation notes.

---

### RSK-06: Concurrency & Double-Booking Exposure on Future Reservations
- **Category:** Concurrency / Transactional Boundaries
- **Severity:** **MEDIUM**
- **Verified Evidence:**
  - Zero reservation tables currently exist in `special_delicacies_db`.
  - Existing `restaurant_tables` has 3 tables, but no booking state machine or locking mechanism.
- **Inferred Risk:** When reservation functionality is introduced, simultaneous booking requests for the same table will cause double-booking race conditions unless pessimistic locking is designed upfront.
- **Recommended Mitigation (Phase 11B):** Implement reservation booking within database transactions utilizing `SELECT ... FOR UPDATE` or exclusion constraints across `(restaurant_table_id, reservation_window)`.

---

### RSK-07: Inconsistent Decimal Precision Standards
- **Category:** Data Integrity / Financial Calculations
- **Severity:** **MEDIUM**
- **Verified Evidence:**
  - `orders` & `order_items`: `DECIMAL(10,2)`
  - `payment_transactions`: `DECIMAL(12,2)`
  - `commercial_documents`, `payment_allocations`, `customer_credit_ledger_entries`: `DECIMAL(14,2)`
- **Inferred Risk:** Typecasting or mathematical operations between orders and allocations risk silent precision loss or rounding discrepancies if amounts approach large thresholds or undergo decimal transformations.
- **Recommended Mitigation (Phase 11B):** Standardize all internal calculations in integer minor units (pesewas) and align future migrations to `DECIMAL(14,2)`.

---

### RSK-08: Duplicate Generation Risk on Future Scheduled Deliveries
- **Category:** Job Scheduling / Idempotency
- **Severity:** **MEDIUM**
- **Verified Evidence:**
  - No recurring delivery schema or worker jobs currently exist in the repository.
- **Inferred Risk:** Introducing a cron or queue worker to generate recurring daily/weekly orders risks double-generating orders if a worker retries upon network timeout or if worker instances run concurrently.
- **Recommended Mitigation (Phase 11B):** Enforce strict database-level unique compound keys on `(delivery_schedule_id, delivery_date)` to make generation jobs strictly idempotent.

---

### RSK-09: Incomplete SMS OTP Provider Integration
- **Category:** Third-Party Integrations / Security
- **Severity:** **MEDIUM**
- **Verified Evidence:**
  - `backend/app/Services/UnavailableSmsOtpDelivery.php` is the active binding for `SmsOtpDelivery` interface.
  - Throws `OtpDeliveryUnavailable` exception upon invocation.
- **Inferred Risk:** Customers selecting phone OTP verification will experience failures until a live SMS gateway driver (e.g. Hubtel SMS / Twilio) is configured and injected.
- **Recommended Mitigation (Phase 11B):** Implement a production-grade SMS provider service implementing `SmsOtpDelivery` using Hubtel SMS API credentials.

---

### RSK-10: Missing Soft Deletion on Mission-Critical Tables
- **Category:** Data Protection & Auditability
- **Severity:** **LOW**
- **Verified Evidence:**
  - Across all 56 tables, only `chat_messages` implements `deleted_at`.
  - Orders, order items, payment transactions, commercial documents, and allocations do not have soft deletion columns.
- **Inferred Risk:** Foreign key restrictions (`RESTRICT`) protect against accidental cascading deletion, but intentional or manual `DELETE` queries would permanently erase audit histories.
- **Recommended Mitigation (Phase 11B):** Maintain strict database foreign key `RESTRICT` rules and forbid any `destroy()` endpoints on financial, order, and document controllers.

---

### RSK-11: Missing Rate Limiting on Public Contact Form API
- **Category:** Security / Denial of Service
- **Severity:** **LOW**
- **Verified Evidence:**
  - Route `POST /api/v1/contact` maps to `ContactController@submit` without a `throttle` middleware in `backend/routes/api.php:90`.
- **Inferred Risk:** Vulnerable to automated spam bots flooding the database or mail server with spam submissions.
- **Recommended Mitigation (Phase 11B):** Attach `middleware('throttle:5,1')` (5 requests per minute) to the public contact route.

---

### RSK-12: Duplicate Controller Logic Between Order Controllers
- **Category:** Code Maintainability
- **Severity:** **LOW**
- **Verified Evidence:**
  - `App\Http\Controllers\Api\V1\OrderController.php` and `App\Http\Controllers\Api\V1\Admin\AdminOrderController.php` both implement status transitions and order queries.
- **Inferred Risk:** Future bug fixes or business rule updates applied to one controller may be omitted from the other, leading to inconsistent validation between staff and customer workflows.
- **Recommended Mitigation (Phase 11B):** Consolidate all order status transitions inside `App\Services\OrderService.php` and delegate from both controllers.
