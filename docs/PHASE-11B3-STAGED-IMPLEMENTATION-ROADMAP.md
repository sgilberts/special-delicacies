# PHASE 11B.3 — STAGED IMPLEMENTATION ROADMAP
**Special Delicacies Restaurant Management System**
**Document Type:** Implementation Roadmap (Planning Only)
**Author:** Antigravity Planning Agent
**Date:** 30 November 2026
**Status:** AWAITING OWNER AUTHORISATION — Do not implement any stage without explicit approval

---

> **SAFETY DECLARATION**
> This is a planning document only. No code, migrations, database structures, or configuration
> files were created or modified in producing this roadmap. All stages described below are
> recommendations subject to explicit project-owner authorisation before work begins.

---

## 1. OVERVIEW

This roadmap defines the recommended implementation sequence for Phase 11B of the Special Delicacies hospitality ecosystem expansion. It covers all ten planning workstreams (A–J) across eleven staged delivery units.

Stages are sequenced to respect hard technical dependencies: later stages depend on earlier foundations. No stage may begin until its stated pre-conditions are satisfied and owner authorisation is explicitly granted.

The roadmap respects the Phase 11A Section 24 recommended dependency order:
> (1) Baseline reconciliation → (2) Customer/organisation identity → (3) Shared order/quote/payment model → (4) Quote/approval/financial primitives → (5) Catering → (6) Corporate/school schedules → (7) Dietary model → (8) Reservations → (9) Notifications/reporting/UI → (10) Full regression

---

## 2. STAGE SUMMARY TABLE

| Stage | Name | Workstreams | Acceptance Gate | Owner Approval Required |
|:---:|:---|:---:|:---:|:---:|
| **11B.4** | Critical Defect Resolution | — | G1 | DEC-01 |
| **11B.5** | Customer Identity & Organisation Foundation | A, B | G2 | DEC-03, DEC-08 |
| **11B.6** | Commercial Documents & Financial Architecture | C, D | G3 | DEC-02, DEC-04 |
| **11B.7** | Event Catering Workflow | F | G4 | DEC-04 |
| **11B.8** | Corporate Meal Management | G | G5 | DEC-03, DEC-07 |
| **11B.9** | Dietary & Allergen Model | — (foundation) | G6 (partial) | DEC-05 |
| **11B.10** | School Meal Management | H | G6 | DEC-05, DEC-07 |
| **11B.11** | Reservation Booking Engine | E | G7 | DEC-06 |
| **11B.12** | Production & Fulfilment Integration | I | G5, G6 | DEC-05 |
| **11B.13** | Reporting, Administration & Responsive Portals | J | G8 (partial) | — |
| **11B.14** | Security Hardening, Notifications & Release Gate | — | G8 | — |

---

## 3. DETAILED STAGE SPECIFICATIONS

---

### STAGE 11B.4 — Critical Defect Resolution

**Stage ID:** 11B.4
**Workstreams Addressed:** None (baseline remediation)
**Acceptance Gate:** G1 — Recovery / Source Baseline

#### 3.1.1 Objective
Resolve the three verified test failures that result from defects introduced in prior phases before any new feature work begins. Establish a clean, passing test baseline.

#### 3.1.2 Business Capabilities Delivered
- Deposit self-service endpoint accessibility restored (customers can initiate deposits)
- Staff cash deposit recording endpoint accessibility restored
- Test suite baseline clean (target: 511 / 511 passing)
- Ledger immutability enforcement verified with accurate test assertion

#### 3.1.3 Existing Modules Affected
- `backend/routes/api.php` — route registrations added only (no business logic changes)
- `backend/tests/Feature/Stage4bRemediationTest.php` — exception string alignment
- `backend/app/Services/DepositReceiptService.php` — application-level unique constraint handling

#### 3.1.4 Backend Work
1. Register `CustomerDepositController` routes under the authenticated customer route group in `api.php` with `financials.deposits.view` and `financials.deposits.manage` middleware guards.
2. Register `Admin\DepositController` routes under the staff/admin route group in `api.php` with appropriate staff RBAC middleware.
3. Align exception message in `CustomerCreditLedgerEntry.php` or test assertion in `Stage4bRemediationTest.php:149` so substring `'immutable'` matches.
4. Wrap duplicate `operation_reference` insert in `DepositReceiptService.php` with application-level validation (form request unique rule or try/catch with domain exception) to prevent raw PDO `UniqueConstraintViolationException` from propagating to tests.

#### 3.1.5 Frontend Work
- None in this stage. Deposit UI pages exist but were unreachable due to missing API routes. Once routes are wired, existing UI will function.

#### 3.1.6 Database Changes
- **None.** No schema changes. `CustomerDepositController`, `DepositController`, and `DepositService` are fully implemented with existing migrations.

#### 3.1.7 API and Integration Changes
- Two route groups added to `api.php`. No changes to gateway, webhook, or external provider configuration.

#### 3.1.8 Security and Permission Requirements
- Deposit routes must be guarded with existing RBAC middleware (`EnsureUserHasPermission`).
- Customer-facing deposit routes must enforce `auth:sanctum` and customer identity scope.
- Staff deposit routes must enforce staff session and `financials.deposits.manage` permission.

#### 3.1.9 Data Migration and Compatibility
- Not applicable. No schema changes.

#### 3.1.10 Dependencies
- DEC-01: Owner authorisation to wire deposit routes.
- Phase 11B.1 backup artefacts confirmed before modifying any application file.

#### 3.1.11 Risks
- **LOW:** Route registration is additive. No existing routes are modified.
- **LOW:** Exception string alignment is a test assertion correction; production behaviour is unchanged.
- **MEDIUM (ISS-03):** Unique constraint handling requires careful consideration of whether validation belongs in the service or the controller form request.

#### 3.1.12 Tests
- Run full PHPUnit suite after route registration. Target: all 511 tests pass.
- Verify deposit endpoints return correct HTTP status codes via feature tests.
- Confirm ledger immutability exception test passes with aligned string.
- Confirm no regression in existing Stage 4B, 4C, 4D financial tests.

#### 3.1.13 Acceptance Criteria
- All 511 backend tests pass.
- All 31 frontend tests pass.
- `GET /api/v1/customer/deposits` returns 200 (authenticated) and 401 (unauthenticated).
- `POST /api/v1/admin/deposits` returns 200 (authorised staff) and 403 (unauthorised).
- No existing financial or order tests regress.

#### 3.1.14 Explicit Owner Approval Required
- **DEC-01:** Owner must authorise route registration in `api.php` before this stage begins.

---

### STAGE 11B.5 — Customer Identity & Organisation Foundation

**Stage ID:** 11B.5
**Workstreams Addressed:** A (Customer Identity), B (Organisation Management)
**Acceptance Gate:** G2 — Domain / Data Design

#### 3.2.1 Objective
Establish the authenticated customer identity layer and the organisation membership model as the shared foundation for all subsequent hospitality workstreams.

#### 3.2.2 Business Capabilities Delivered
- Customer self-registration and login (email/phone)
- Customer profile management (name, address, preferences)
- Customer address book (multiple delivery addresses)
- Customer order history
- Organisation creation and management
- Organisation membership (invite, accept, role assignment)
- Organisation-scoped customer permissions
- Customer SMS OTP for phone verification (requires DEC-08)

#### 3.2.3 Existing Modules Affected
- `customers` table (extend as needed — fields currently verified)
- `organisations` and `organisation_memberships` tables (already migrated; extend as needed)
- `backend/routes/api.php` — customer auth and organisation route groups
- `frontend/src/pages/` — customer portal pages
- `frontend/src/App.tsx` — customer-facing route declarations

#### 3.2.4 Backend Work
1. Customer authentication routes (register, login, logout, password reset via email, phone OTP if DEC-08 approved).
2. Customer profile endpoints (view, update profile, photo, addresses).
3. Organisation CRUD endpoints with owner-only administrative access.
4. Organisation membership invitation, acceptance, and revocation endpoints.
5. Organisation-scoped RBAC: extend permission middleware to enforce membership and object-level scope on every API that touches organisation resources.
6. Bind production SMS driver (if DEC-08 approved; otherwise email-only OTP for this stage).

#### 3.2.5 Frontend Work
1. Customer registration and login pages.
2. Customer portal: profile, addresses, order history views.
3. Organisation portal: create/view organisation, manage members.
4. Theme support: Light / Dark / System modes (inherits universal design system).

#### 3.2.6 Database Changes (Conceptual — requires reviewed migration design)
- Extend `customers` if profile fields are missing.
- Add `customer_addresses` table for address book.
- Extend `organisations` with `type` column (`corporate` / `school`).
- Add `organisation_invitations` table (token, email, expiry, status).
- **Migration files:** Additive only. No destructive changes to existing tables.

#### 3.2.7 API and Integration Changes
- New customer Sanctum guard token issuance and revocation.
- If DEC-08 approved: Hubtel (or selected) SMS API binding to `SmsOtpDelivery` interface.
- No changes to existing staff API routes.

#### 3.2.8 Security and Permission Requirements
- Cross-organisation data isolation: every query involving organisation data must be scoped to the authenticated user's membership.
- Customer accounts must not be able to access staff routes and vice versa.
- Invitation tokens must be time-limited (recommended: 72 hours) and single-use.
- PII minimization: customer phone numbers must not appear in API responses beyond the owning customer.

#### 3.2.9 Data Migration and Compatibility
- Existing orders placed by anonymous guests (storing `customer_name`, `customer_email`) must remain valid. No backfill of historical orders to customer accounts is required unless the owner decides otherwise.

#### 3.2.10 Dependencies
- Stage 11B.4 must be complete (clean test baseline).
- DEC-03 must be decided before organisation-to-order linking is implemented (the `organisation_id` column on `orders` belongs to this or the next stage based on DEC-03 approval).
- DEC-08 must be decided for SMS OTP to be enabled.

#### 3.2.11 Risks
- **HIGH:** Cross-organisation data isolation is a security boundary. Incorrect scoping creates data leakage between corporate accounts.
- **MEDIUM:** Customer portal authentication must not interfere with existing staff Sanctum sessions.
- **LOW:** Invitation token expiry must be enforced server-side, not just client-side.

#### 3.2.12 Tests
- Customer registration, login, logout, and token revocation feature tests.
- Cross-organisation isolation tests (member of Org A cannot read Org B resources).
- Organisation invitation: accept, decline, expire, and duplicate-use attempt.
- Phone OTP dispatch (if DEC-08 approved): mock driver used in test environment.
- Full regression of existing staff RBAC and order tests.

#### 3.2.13 Acceptance Criteria
- Authenticated customer can register, log in, manage profile, and view their order history.
- Organisation member with correct role can manage organisation resources.
- Member of a different organisation cannot access another organisation's data.
- Invitation tokens cannot be reused after acceptance or expiry.
- All existing tests continue to pass.

#### 3.2.14 Explicit Owner Approval Required
- **DEC-03:** Organisation-to-order relationship scope (determines whether `organisation_id` is added to `orders` in this stage).
- **DEC-08:** SMS provider selection (determines whether phone OTP is enabled).

---

### STAGE 11B.6 — Commercial Documents & Financial Architecture

**Stage ID:** 11B.6
**Workstreams Addressed:** C (Commercial Documents), D (Financial Architecture)
**Acceptance Gate:** G3 — Shared Quote / Invoice / Payment Foundation

#### 3.3.1 Objective
Unify the two disconnected financial pipelines (order-centric and commercial-document-centric) into a coherent, extensible financial architecture capable of supporting catering, corporate, and school billing.

#### 3.3.2 Business Capabilities Delivered
- Quotations created for customers and organisations with line items, tax, and discount calculations
- Quotation approval workflow (draft → issued → accepted / declined)
- Invoice generation from accepted quotations
- Invoice payment allocation (partial payments, credit note application, balance tracking)
- Order-to-invoice bridge: orders may reference an originating commercial document (DEC-04)
- Authoritative refund model consolidated (DEC-02)
- Decimal precision standardised on new tables (`DECIMAL(14,2)`)

#### 3.3.3 Existing Modules Affected
- `CommercialDocumentService` (extended)
- `PaymentAllocationService` (extended)
- `CustomerCreditService` (unchanged — already correct)
- `RefundGatewayService` (aligned to `RefundRequest` — DEC-02)
- `backend/routes/api.php` — commercial document and invoice endpoints

#### 3.3.4 Backend Work
1. Align `RefundGatewayService.php` to query `RefundRequest` exclusively. Remove the orphaned `Refund` model reference (DEC-02).
2. Add optional `commercial_document_id` FK to `orders` (DEC-04) with nullable constraint.
3. Extend `CommercialDocumentService` with quote-to-invoice promotion and version history.
4. Extend `PaymentAllocationService` to support partial allocation and remaining-balance queries.
5. Add payment schedule / deposit-terms support to commercial documents.

#### 3.3.5 Frontend Work
1. Admin: quotation management (create, revise, issue, approve, decline).
2. Customer / organisation portal: view received quotations and accept/decline.
3. Admin: invoice tracking, payment allocation, credit note application.

#### 3.3.6 Database Changes (Conceptual)
- Nullable `commercial_document_id` FK on `orders` (additive — DEC-04).
- Optional `payment_schedule` table for structured deposit terms on commercial documents.
- Standardise new financial tables on `DECIMAL(14,2)`.
- Deprecation marker on `refunds` table (no drop in this stage — DEC-02).

#### 3.3.7 Security and Permission Requirements
- Commercial documents may contain confidential pricing. Enforce organisation-scoped access.
- Quote revision history must be append-only (no silent edits).
- Invoice PDF export must require explicit financial permissions.

#### 3.3.8 Dependencies
- Stage 11B.5 complete (customer and organisation identity in place).
- DEC-02 approved (refund model consolidation).
- DEC-04 approved (order-to-invoice bridge).

#### 3.3.9 Acceptance Criteria
- Exact outstanding invoice balance never goes below zero.
- Partial receipts leave due balance open and auditable.
- Duplicate webhook/retry/cash confirmation is idempotent.
- Refund requests reference `refund_requests` exclusively.
- All existing order and financial tests pass unchanged.

#### 3.3.14 Explicit Owner Approval Required
- **DEC-02:** Authoritative refund model selection.
- **DEC-04:** Order-to-commercial-document bridge authorisation.

---

### STAGE 11B.7 — Event Catering Workflow

**Stage ID:** 11B.7
**Workstreams Addressed:** F (Event Catering)
**Acceptance Gate:** G4 — Catering Workflow

#### 3.4.1 Objective
Implement the full event catering lifecycle: guest intake → quote preparation → customer approval → deposit collection → kitchen fulfilment.

#### 3.4.2 Business Capabilities Delivered
- Public event catering enquiry form (no account required)
- Catering request management by staff (event type, guest count, date, location, menu items)
- Quotation generation from catering request (reuses Commercial Document engine)
- Customer approval and electronic acceptance of quotation
- Deposit collection via existing payment gateways (Paystack, Hubtel, Kora)
- Balance payment on delivery
- Kitchen order generation from approved catering quote
- Catering event tracking for the customer

#### 3.4.3 Existing Modules Affected
- `OrderService` (spawns kitchen orders from approved catering quotes)
- `CommercialDocumentService` (generates catering-specific quotations)
- `DepositService` (collects catering deposits)
- `PaymentAllocationService` (tracks deposit and balance payment)

#### 3.4.4 Backend Work
1. `CateringRequest` model and table (`catering_requests`): event metadata, guest count, location, requested date.
2. `CateringRequestController`: public intake, staff management, status transitions.
3. Quote generation from catering request (delegates to `CommercialDocumentService`).
4. Deposit payment initiation linked to catering quote (delegates to `DepositService` and `GatewayPaymentService`).
5. Kitchen order creation from approved catering quote (delegates to `OrderService`).
6. Customer tracking endpoint with tokenized secure link.

#### 3.4.5 Frontend Work
1. Public catering enquiry form (accessible without account).
2. Admin: catering request dashboard, quote preparation, event management.
3. Customer-facing: quote review, approval, deposit payment, tracking page.

#### 3.4.6 Database Changes (Conceptual)
- `catering_requests` table (event metadata, status, customer/organisation link).
- `catering_request_histories` (status audit trail).
- Link `catering_requests` → `commercial_documents` (quote reference).
- Link `catering_requests` → `orders` (kitchen fulfilment reference).

#### 3.4.7 Security and Permission Requirements
- Public intake must be rate-limited.
- Quote details must not be accessible to unauthenticated parties beyond the tokenized tracking link.
- Deposit amounts must be server-calculated and locked at quote-acceptance time.

#### 3.4.8 Dependencies
- Stage 11B.5 (customer identity) and Stage 11B.6 (commercial documents and financial architecture) complete.

#### 3.4.9 Acceptance Criteria
- Guest submits enquiry without account.
- Restaurant prepares and issues quotation under appropriate permissions.
- Customer approves quotation and deposit is collected via gateway.
- Kitchen receives approved snapshot with correct quantities and event details.
- Customer can track catering order status.

#### 3.4.14 Explicit Owner Approval Required
- **DEC-04:** Order-to-invoice bridge (must be approved before kitchen order generation from quotes).

---

### STAGE 11B.8 — Corporate Meal Management

**Stage ID:** 11B.8
**Workstreams Addressed:** G (Corporate Meal Management)
**Acceptance Gate:** G5 — Meal Schedules & Occurrence Engine

#### 3.5.1 Objective
Implement corporate meal plan scheduling, approval, and recurring fulfilment for registered organisations.

#### 3.5.2 Business Capabilities Delivered
- Organisation meal plan creation (menu selection, quantities, delivery location, schedule)
- Restaurant approval of meal plans before activation
- Idempotent recurring order generation (one order per `(schedule_id, delivery_date)`)
- Order attribution to organisation (`organisation_id` on `orders`)
- Monthly corporate invoice aggregation
- Schedule suspension, amendment, and cancellation

#### 3.5.3 Database Changes (Conceptual)
- `meal_plans` (organisation, name, status, approval actor/time)
- `meal_plan_days` (day-of-week, menu items, quantities, delivery time/location)
- `meal_plan_occurrences` (occurrence date, status, generated `order_id`, idempotency key)
- Nullable `organisation_id` FK on `orders` (DEC-03 — may already be added in Stage 11B.5)
- `meal_plan_histories` (status audit)

#### 3.5.4 Dependencies
- Stage 11B.5 (organisation identity).
- Stage 11B.6 (financial architecture — invoicing).
- DEC-03 approved (`organisation_id` on orders).
- DEC-07 approved (recurrence engine).

#### 3.5.5 Acceptance Criteria
- Restaurant approval is mandatory before occurrence generation begins.
- Each occurrence generates exactly one order. Duplicate job retries produce no additional orders.
- Monthly invoice accurately aggregates all occurrence orders for the billing period.
- Schedule amendments do not alter released/completed occurrences.

#### 3.5.14 Explicit Owner Approval Required
- **DEC-03:** `organisation_id` on `orders`.
- **DEC-07:** Recurrence engine architecture.

---

### STAGE 11B.9 — Dietary & Allergen Model

**Stage ID:** 11B.9
**Workstreams Addressed:** Foundation for Workstreams H and I
**Acceptance Gate:** G6 (prerequisite only)

#### 3.6.1 Objective
Introduce structured allergen and dietary data to `menu_items` and `order_items` before any school meal or kitchen integration workflows are implemented. This is a mandatory safety foundation.

#### 3.6.2 Business Capabilities Delivered
- Structured dietary categories on menu items (Vegetarian, Vegan, Halal, Gluten-Free, etc.)
- Structured allergen flags on menu items (Peanuts, Dairy, Gluten, Shellfish, Eggs, etc.)
- Customer allergen declaration at checkout (structured, not free text)
- High-visibility allergen warnings on kitchen dashboard for flagged items
- Existing `special_instructions` field preserved but supplemented, not replaced

#### 3.6.3 Database Changes (Conceptual)
- `dietary_categories` lookup table (name, slug, icon)
- `allergens` lookup table (name, slug, severity)
- `menu_item_dietary_categories` pivot
- `menu_item_allergens` pivot (ingredient-declared allergens)
- `order_item_allergen_declarations` (customer-declared restrictions at order time — immutable after order placed)

#### 3.6.4 Security and Permission Requirements
- Allergen declarations on `order_items` must be immutable after order placement (food safety).
- Kitchen dashboard must display allergen badges prominently regardless of display density settings.

#### 3.6.5 Dependencies
- Stage 11B.4 (clean baseline).
- DEC-05 approved.

#### 3.6.6 Acceptance Criteria
- All 14 EU-mandated major allergens representable as structured flags.
- Kitchen display shows allergen badges on affected order items.
- Customer-declared allergens are captured at order time and cannot be changed after submission.
- Menu filter allows customers to exclude items containing declared allergens.
- `special_instructions` field is not removed — it remains for additional free-text notes.

#### 3.6.14 Explicit Owner Approval Required
- **DEC-05:** Structured allergen / dietary model.

---

### STAGE 11B.10 — School Meal Management

**Stage ID:** 11B.10
**Workstreams Addressed:** H (School Meal Management)
**Acceptance Gate:** G6 — Dietary Safety + School Portal

#### 3.7.1 Objective
Implement school meal programme management: organisation-linked student rosters, per-student dietary requirements, term-based schedules, and compliant meal production.

#### 3.7.2 Business Capabilities Delivered
- School organisation type and term management
- Student roster management (linked to organisation)
- Per-student dietary and allergen profiles
- Term-based meal schedule with approved menus
- Individual meal labels with allergen and dietary information for each student
- Production grouping by dietary requirement for kitchen efficiency
- Parent/guardian portal for student profile and meal history

#### 3.7.3 Database Changes (Conceptual)
- `students` (name, school organisation, dietary profile reference)
- `student_dietary_profiles` (per-student allergen requirements, substitution notes)
- `school_terms` (start/end dates, organisation)
- `school_meal_schedules` (term, menu, approval status)
- `school_meal_occurrences` (date, occurrence-specific order/production link)
- `student_meal_assignments` (student → occurrence → kitchen label)

#### 3.7.4 Dependencies
- Stage 11B.5, 11B.8 (organisation foundation and recurring engine).
- Stage 11B.9 (dietary model — mandatory prerequisite).
- DEC-05 and DEC-07 approved.

#### 3.7.5 Acceptance Criteria
- Unresolved allergen/ingredient data blocks confirmation of a school meal schedule.
- Individual student allergen requirements compile into production-ready kitchen labels.
- Substitution, separate preparation, packaging, and labelling are visible to authorised kitchen staff.
- No unsupported "allergen-free" claim is displayed without verified ingredient data.

#### 3.7.14 Explicit Owner Approval Required
- **DEC-05:** Dietary model (prerequisite — from Stage 11B.9).
- **DEC-07:** Recurrence engine (prerequisite — from Stage 11B.8).

---

### STAGE 11B.11 — Reservation Booking Engine

**Stage ID:** 11B.11
**Workstreams Addressed:** E (Reservations)
**Acceptance Gate:** G7 — Reservation Inventory / Booking / Deposit

#### 3.8.1 Objective
Implement a concurrency-safe reservation and table booking engine with deposit collection and buffer time management.

#### 3.8.2 Business Capabilities Delivered
- Table and venue availability calendar (public and authenticated)
- Reservation creation with half-open time intervals (`start <= t < end`)
- Setup and cleanup buffer enforcement
- Pessimistic row locking (`SELECT ... FOR UPDATE`) to prevent double-booking
- Hold expiry: unconfirmed holds automatically release after a configurable timeout without relying on a cleanup job
- Deposit collection for reservations (via existing `DepositService` and payment gateways)
- Staff reservation management dashboard
- Customer reservation history and management

#### 3.8.3 Database Changes (Conceptual)
- `reservations` (customer/organisation, table allocation, start, end, buffer_start, buffer_end, status, hold_expires_at)
- `reservation_table_allocations` (reservation → restaurant_table, supports multi-table bookings)
- `reservation_deposit_policies` (default % per category, snapshot at booking time)
- `reservation_deposit_snapshots` (locked deposit amount at time of booking)
- `reservation_histories` (status audit, actor, timestamp)

#### 3.8.4 Security and Permission Requirements
- Availability queries must not reveal personally identifiable reservation details to public callers.
- Hold expiry must be enforced by the application layer (timestamp check on confirmation) rather than relying solely on a background scheduler.
- Concurrent confirmation attempts on the same table must use row-level locking.

#### 3.8.5 Dependencies
- Stage 11B.5 (customer identity).
- Stage 11B.6 (deposit financial foundation).
- DEC-06 approved (reservation engine scope).

#### 3.8.6 Acceptance Criteria
- Two concurrent reservation requests for the same table at the same time: exactly one succeeds.
- Exclusive venue reservation conflicts with every table allocation in the venue.
- Expired holds do not block new reservations.
- Webhook deposit confirmation and hold conversion are atomic.
- Buffer times prevent back-to-back bookings from overlapping.

#### 3.8.14 Explicit Owner Approval Required
- **DEC-06:** Reservation engine scope and deposit policy.

---

### STAGE 11B.12 — Production & Fulfilment Integration

**Stage ID:** 11B.12
**Workstreams Addressed:** I (Production & Fulfilment)
**Acceptance Gate:** G5 and G6 combined

#### 3.9.1 Objective
Extend the kitchen production system to integrate allergen warnings, catering event quantities, school meal labels, and corporate occurrence fulfilment into the existing kitchen dashboard and delivery dispatch workflow.

#### 3.9.2 Business Capabilities Delivered
- Kitchen dashboard allergen badge display (from Stage 11B.9)
- Catering order production management (event date, special quantities)
- Corporate meal occurrence production queue (by delivery date)
- School meal label printing / display per student
- Cross-workstream production timeline view for kitchen staff
- Delivery dispatch integration for catering and corporate deliveries

#### 3.9.3 Existing Modules Affected
- Kitchen dashboard frontend (extended)
- `OrderService` (extended order type handling)
- `AdminOrderController` (or consolidated `OrderService`)

#### 3.9.4 Dependencies
- Stages 11B.7, 11B.8, 11B.9, 11B.10 complete.
- DEC-05 approved (allergen model).

#### 3.9.5 Acceptance Criteria
- Kitchen staff can view all order types (retail, catering, corporate, school) in a unified production queue.
- Allergen badges visible and cannot be accidentally dismissed.
- School meal labels contain student name, dietary requirements, and allergen warnings.
- Production completion triggers correct status transitions across all order types.

#### 3.9.14 Explicit Owner Approval Required
- None specific to this stage beyond prerequisite decisions already approved.

---

### STAGE 11B.13 — Reporting, Administration & Responsive Portals

**Stage ID:** 11B.13
**Workstreams Addressed:** J (Reporting & Administration)
**Acceptance Gate:** G8 (partial)

#### 3.10.1 Objective
Extend financial reporting, administration dashboards, and responsive portal interfaces to cover all new workstreams and verify cross-device usability.

#### 3.10.2 Business Capabilities Delivered
- Organisation revenue reporting (by organisation, period, workstream)
- Catering event reporting and revenue breakdown
- Corporate meal plan reporting (by organisation, period, fulfilment rate)
- School meal programme reporting (by term, student, occurrence)
- Reservation occupancy and revenue reporting
- Responsive audit: all portal interfaces verified across desktop, tablet, and mobile
- Universal design system (Light / Dark / System) confirmed across all new pages

#### 3.10.3 Dependencies
- Stages 11B.7 through 11B.12 complete or in parallel.

#### 3.10.14 Explicit Owner Approval Required
- None specific — reporting is follow-on to implemented workstreams.

---

### STAGE 11B.14 — Security Hardening, Notifications & Release Gate

**Stage ID:** 11B.14
**Workstreams Addressed:** Cross-cutting (all)
**Acceptance Gate:** G8 — Security, Notifications, Reporting, Responsive and Release Gate

#### 3.11.1 Objective
Complete the security, notification, and observability foundations and certify the platform for release.

#### 3.11.2 Deliverables
1. Rate limiting applied to all public endpoints: `throttle:5,1` on contact, `throttle:10,1` on orders (ISS-09).
2. Transactional notification outbox: email retries with audit trail.
3. Customer tracking tokens: randomised, time-limited, non-enumerable.
4. Financial reconciliation verified: all allocation rows reconcile to gateway settlement reports.
5. Cross-organisation API denial tests: all direct-object access endpoints deny cross-org requests.
6. Full PHPUnit + Vitest + TypeScript regression pass on clean isolated database.
7. Responsive UX sign-off: desktop, tablet, and mobile for all portal interfaces.
8. Production deployment checklist: mail driver, queue workers, Reverb, gateway webhooks.

#### 3.11.14 Explicit Owner Approval Required
- Production deployment: separate owner authorisation required before any deployment action.

---

## 4. IMPLEMENTATION RULES

The following rules apply to every stage without exception:

1. **No stage begins without explicit owner authorisation.**
2. **No migration is executed against `special_delicacies_db` without a reviewed migration design.**
3. **All new migrations are additive.** No existing columns, tables, or foreign keys are dropped.
4. **Test suite baseline (466 passing) must not regress between stages.**
5. **`erm_db` must not be accessed or modified at any stage.**
6. **No multi-tenant SaaS architecture is introduced.**
7. **No external credentials are exposed in source, documentation, or logs.**
8. **Sensitive data (PII, payment references, keys) must not appear in documentation.**

---

## 5. PHASE 11B.3 STOP CONDITION

This roadmap is a planning document only. **Phase 11B.3 ends here.**

No implementation stage (11B.4 through 11B.14) begins until:
1. The project owner has reviewed this roadmap.
2. The project owner has reviewed and actioned the Owner Decision Register (`PHASE-11B3-OWNER-DECISION-REGISTER.md`).
3. Explicit written authorisation for the first implementation stage is provided.

---

*Document: `docs/PHASE-11B3-STAGED-IMPLEMENTATION-ROADMAP.md`*
*Phase: 11B.3 — Planning and Owner Authorisation*
*Next: See `PHASE-11B3-DEPENDENCY-MAP.md`*
