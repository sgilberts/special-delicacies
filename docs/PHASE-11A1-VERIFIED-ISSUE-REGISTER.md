# PHASE 11A.1 — VERIFIED ISSUE REGISTER
**Special Delicacies Restaurant Management System**  
**Audit Verification Agent:** Codex / Antigravity  
**Audit Date:** November 30, 2026  
**Status:** Baseline Issues & Reconciliation Matrix

---

## 1. ISSUE SUMMARY MATRIX

| Issue Ref | Severity | Module | Description | Technical Impact | Business Impact |
| :--- | :---: | :--- | :--- | :--- | :--- |
| **ISS-01** | **CRITICAL** | Customer & Staff Deposits | Missing Deposit Route Registrations in `api.php` | 42 test failures; endpoints return 404 | Customers cannot deposit funds; staff cannot record cash |
| **ISS-02** | **MEDIUM** | Test Harness | Ledger Immutability Exception Substring Mismatch | 1 test failure in `Stage4bRemediationTest` | False negative test failure; code is actually working |
| **ISS-03** | **MEDIUM** | Test Harness | Unhandled DB Unique Constraint in Intent Tests | 2 test failures in Stage 4B / 4BC tests | Uncaught PDO exception during duplicate operation tests |
| **ISS-04** | **HIGH** | Refund Processing | Orphaned Legacy `refunds` Table (Batch 28) | Schema duplication; Paystack fallback mismatch | Data inconsistency between reporting and gateway state |
| **ISS-05** | **HIGH** | Orders & Invoicing | Orders Lack Relationship to Organisations | `orders` table cannot record `organisation_id` | Corporate accounts cannot order meals on corporate credit |
| **ISS-06** | **HIGH** | Food Safety | Allergen Data Unstructured in `special_instructions` | No structured dietary flags on menu or order items | Risk of kitchen staff missing customer food allergies |
| **ISS-07** | **HIGH** | Reservations | Complete Absence of Reservation Booking Engine | 0% schema, code, or APIs for bookings | Cannot accept table reservations or venue holds |
| **ISS-08** | **MEDIUM** | Scheduled Delivery | Complete Absence of Recurrence Engine | Zero cron jobs, recurrence tables, or workers | Cannot schedule recurring meal deliveries |
| **ISS-09** | **MEDIUM** | Security / Anti-Spam | Missing Rate Limiting on Public Contact & Orders | Endpoints vulnerable to automated request flooding | Server resource exhaustion and database spam |
| **ISS-10** | **MEDIUM** | SMS Integration | Incomplete SMS Provider Binding (`UnavailableSmsOtp`)| Throws runtime exception upon phone OTP dispatch | Customers cannot verify accounts via phone SMS |
| **ISS-11** | **LOW** | Code Maintainability | Duplicate Controllers for Staff vs Customer Orders | `OrderController` vs `AdminOrderController` | Risk of diverging state machine updates |
| **ISS-12** | **LOW** | Monetary Precision | Precision Inconsistencies (`decimal(10,2)` to `(14,2)`)| Mixed numeric scales across tables | Potential precision loss during large calculations |

---

## 2. DETAILED ISSUE PROFILES

### ISS-01: Missing Deposit Route Registrations in `api.php`
- **Unique Reference:** `ISS-01`
- **Severity:** **CRITICAL**
- **Affected Module:** Customer & Staff Deposits (`DepositService`, `CustomerDepositController`, `Admin\DepositController`)
- **Verified Evidence:**
  - `CustomerDepositController.php` and `Admin\DepositController.php` exist in `backend/app/Http/Controllers/Api/V1/`.
  - In `backend/routes/api.php`, neither controller is imported or assigned route paths.
  - Calling `GET|POST /api/v1/customer/deposits` or `GET|POST /api/v1/admin/deposits` returns HTTP `404 Not Found`.
- **Technical Impact:** 42 test failures in `Stage4bStaffRecordedDepositTest`, `Stage4bCustomerOnlineDepositTest`, `Stage4bCustomerCreditPageTest`, `Stage4bCustomerIdentityGatingTest`, and `Stage4bcCrossStageInvariantTest`.
- **Business Impact:** Customer deposit self-service and staff cash deposit recording are completely inaccessible in production.
- **Recommended Action:** Register the routes in `routes/api.php` under authenticated customer and staff route groups with appropriate RBAC middlewares (`financials.deposits.view`, `financials.deposits.manage`).
- **Dependencies:** None. Code and models already exist.
- **Approval Requirement:** Owner approval to wire routes in Phase 11B.

---

### ISS-02: Ledger Immutability Exception Substring Mismatch
- **Unique Reference:** `ISS-02`
- **Severity:** **MEDIUM**
- **Affected Module:** Customer Credit Ledger (`CustomerCreditLedgerEntry`)
- **Verified Evidence:**
  - In `Stage4bRemediationTest.php:149`: Test expects exception message to contain substring `'immutable'`.
  - In `CustomerCreditLedgerEntry.php`: Boot hook throws `DomainException("Customer credit ledger entries are append-only and cannot be updated.")`.
- **Technical Impact:** 1 test failure in `Stage4bRemediationTest`.
- **Business Impact:** Zero business impact. The ledger entry IS immutable and correctly blocks updates. The test failure is a false negative due to string expectation wording.
- **Recommended Action:** Align the test assertion string or the model exception message to match in Phase 11B.
- **Dependencies:** None.
- **Approval Requirement:** Standard code quality approval.

---

### ISS-03: Unhandled DB Unique Constraint in Intent Tests
- **Unique Reference:** `ISS-03`
- **Severity:** **MEDIUM**
- **Affected Module:** Receipt Intent Classification (`PaymentReceiptIntent`)
- **Verified Evidence:**
  - `Stage4bRemediationTest.php:115` and `Stage4bcCrossStageInvariantTest.php:260` attempt to insert duplicate `operation_reference` values.
  - The test framework catches an unhandled `UniqueConstraintViolationException` (SQLSTATE 23000) thrown by SQLite PDO.
- **Technical Impact:** 2 test failures.
- **Business Impact:** The database correctly enforces uniqueness, but application-level validation should intercept duplicates before throwing raw SQL errors.
- **Recommended Action:** Wrap intent creation in a try/catch or form request unique rule in `DepositReceiptService.php`.
- **Dependencies:** `DepositReceiptService`.
- **Approval Requirement:** Standard developer review.

---

### ISS-04: Orphaned Legacy `refunds` Table (Batch 28)
- **Unique Reference:** `ISS-04`
- **Severity:** **HIGH**
- **Affected Module:** Refund Processing (`Refund` vs `RefundRequest`)
- **Verified Evidence:**
  - Batch 28 created `refunds` (serviced by `Refund` model).
  - Batch 29 created `refund_requests` and `refund_events` (serviced by `RefundService.php` and `RefundController.php`).
  - Both tables have 0 rows in production.
  - `RefundGatewayService.php:117` queries `Refund::query()` during Paystack webhook processing, while all other code queries `RefundRequest`.
- **Technical Impact:** Dual conflicting data models; potential divergence between gateway webhooks and administrative refund reporting.
- **Business Impact:** Inability to track refunds accurately if external webhooks write to a different table than staff dashboards.
- **Recommended Action:** Consolidate `RefundGatewayService.php` to query `RefundRequest` and safely deprecate the unused `refunds` table.
- **Dependencies:** Paystack webhook handler.
- **Approval Requirement:** Owner architectural approval.

---

### ISS-05: Orders Lack Relationship to Organisations
- **Unique Reference:** `ISS-05`
- **Severity:** **HIGH**
- **Affected Module:** Food Ordering Engine (`Order`, `OrderService`)
- **Verified Evidence:**
  - `orders` schema contains `customer_id` but no `organisation_id` column.
  - `commercial_documents`, `payment_transactions`, and `customer_credit_ledger_entries` all contain `organisation_id`.
- **Technical Impact:** Inability to filter, group, or invoice food orders by corporate organisation.
- **Business Impact:** High-value corporate catering, school meal programmes, and office lunch orders cannot be billed to corporate accounts.
- **Recommended Action:** Add nullable `organisation_id` foreign key referencing `organisations.id` on `orders` in Phase 11B.
- **Dependencies:** `OrderService`, `Order` model, database migration.
- **Approval Requirement:** Owner approval for schema extension.

---

### ISS-06: Allergen Data Unstructured in `special_instructions`
- **Unique Reference:** `ISS-06`
- **Severity:** **HIGH**
- **Affected Module:** Menu & Order Items (`menu_items`, `order_items`)
- **Verified Evidence:**
  - Neither `menu_items` nor `order_items` contains structured dietary columns (e.g. `is_vegetarian`, `contains_peanuts`, `allergens`).
  - Allergy notes are typed as free text in `order_items.special_instructions`.
- **Technical Impact:** Cannot programmatically filter menus or flag critical safety alerts in the kitchen display.
- **Business Impact:** Severe food safety and legal liability if kitchen staff miss allergen warnings during rush hours.
- **Recommended Action:** Introduce structured dietary flags on `menu_items` and dedicated allergen declarations on `order_items` in Phase 11B.
- **Dependencies:** Kitchen dashboard UI, menu editor UI.
- **Approval Requirement:** Owner approval for food safety workflow.

---

### ISS-07: Complete Absence of Reservation Booking Engine
- **Unique Reference:** `ISS-07`
- **Severity:** **HIGH**
- **Affected Module:** Reservations & Table Bookings
- **Verified Evidence:**
  - Zero reservation tables, zero models, zero controllers, zero routes exist.
- **Technical Impact:** The hospitality ecosystem cannot support dining reservations.
- **Business Impact:** Lost revenue from advance table bookings, private dining, and venue event holds.
- **Recommended Action:** Architect and implement a reservation engine with half-open time intervals, buffer times, and pessimistic row locking (`SELECT ... FOR UPDATE`).
- **Dependencies:** `restaurant_tables`, `commercial_documents` (for deposits).
- **Approval Requirement:** Owner approval for Phase 11B reservation scope.

---

### ISS-08: Complete Absence of Recurring Delivery Engine
- **Unique Reference:** `ISS-08`
- **Severity:** **MEDIUM**
- **Affected Module:** Scheduled & Recurring Delivery
- **Verified Evidence:**
  - Zero recurrence tables, console commands, or queue jobs exist in `routes/console.php`.
- **Technical Impact:** Cannot automatically generate recurring weekly meal orders.
- **Business Impact:** Cannot service recurring school meal programmes or corporate meal subscriptions.
- **Recommended Action:** Introduce a recurrence engine with strict idempotency compound keys `(schedule_id, delivery_date)`.
- **Dependencies:** Central order engine.
- **Approval Requirement:** Owner approval for Phase 11B recurring scope.

---

### ISS-09: Missing Rate Limiting on Public Contact & Orders
- **Unique Reference:** `ISS-09`
- **Severity:** **MEDIUM**
- **Affected Module:** Public REST APIs (`ContactController`, `OrderController`)
- **Verified Evidence:**
  - `POST /api/v1/contact` and `POST /api/v1/orders` have no `throttle` middleware in `backend/routes/api.php`.
- **Technical Impact:** Susceptible to denial-of-service (DoS) or bot-driven spam order creation.
- **Business Impact:** Risk of server downtime or kitchen disruption from bogus orders.
- **Recommended Action:** Attach `throttle:5,1` to contact submissions and `throttle:10,1` to order creation.
- **Dependencies:** None.
- **Approval Requirement:** Developer security review.

---

### ISS-10: Incomplete SMS Provider Binding (`UnavailableSmsOtp`)
- **Unique Reference:** `ISS-10`
- **Severity:** **MEDIUM**
- **Affected Module:** Customer Account Verification & Security
- **Verified Evidence:**
  - `backend/app/Services/UnavailableSmsOtpDelivery.php` is the active provider and throws `OtpDeliveryUnavailable`.
- **Technical Impact:** Phone OTP challenges fail to dispatch real SMS messages.
- **Business Impact:** Customers choosing phone verification cannot complete registration or password resets via SMS.
- **Recommended Action:** Bind a production SMS driver (e.g. Hubtel SMS API) implementing `SmsOtpDelivery`.
- **Dependencies:** Third-party SMS gateway credentials.
- **Approval Requirement:** Owner provider selection and budget approval.

---

### ISS-11: Duplicate Controllers for Staff vs Customer Orders
- **Unique Reference:** `ISS-11`
- **Severity:** **LOW**
- **Affected Module:** Order Management (`OrderController` vs `AdminOrderController`)
- **Verified Evidence:**
  - Both controllers duplicate order query logic and status transition validation.
- **Technical Impact:** Code maintenance overhead; risk of divergent behavior.
- **Business Impact:** None currently, but risks bugs in future updates.
- **Recommended Action:** Refactor shared transition rules into `OrderService.php`.
- **Dependencies:** `OrderService`.
- **Approval Requirement:** Developer refactoring review.

---

### ISS-12: Monetary Precision Inconsistencies
- **Unique Reference:** `ISS-12`
- **Severity:** **LOW**
- **Affected Module:** Database Schema & Financial Arithmetic
- **Verified Evidence:**
  - Tables use a mix of `DECIMAL(10,2)`, `DECIMAL(12,2)`, and `DECIMAL(14,2)`.
- **Technical Impact:** Minor unit conversion required when transferring amounts between orders and financial allocations.
- **Business Impact:** Low if minor units (pesewas) are used consistently.
- **Recommended Action:** Standardize all new financial schemas on `DECIMAL(14,2)` and enforce minor-unit integer arithmetic.
- **Dependencies:** Future migrations.
- **Approval Requirement:** Database architect approval.
