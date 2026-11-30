# PHASE 11B.3.1 — REVISED IMPLEMENTATION DEPENDENCIES
**Special Delicacies Restaurant Management System**
**Document Type:** Reconciled Dependency & Sequencing Analysis
**Author:** Antigravity Verification Agent
**Date:** 30 November 2026
**Status:** VERIFICATION COMPLETE — READ-ONLY

---

> **SAFETY DECLARATION**
> This is a read-only planning reconciliation document. No code, migrations, or
> database structures were modified.

---

## 1. PURPOSE

This report reviews the Phase 11B.3 dependency map (`PHASE-11B3-DEPENDENCY-MAP.md`) and staged roadmap (`PHASE-11B3-STAGED-IMPLEMENTATION-ROADMAP.md`) against the verified codebase, identifying missing dependencies, contradictory sequencing, duplicated responsibilities, and acceptance criteria gaps.

---

## 2. CRITICAL CORRECTIONS TO PHASE 11B.3 SEQUENCING & DEPENDENCIES

### 2.1 Stage 11B.5 Misclassified Existing Capabilities as Missing (`CONFIRMED`)
- **Phase 11B.3 Roadmap (Section 3.2)** listed *Customer registration and login, customer profile, customer order history, organisation creation, organisation membership, invitations, and organisation-scoped RBAC* as capabilities to be built in Stage 11B.5.
- **Verified Reality (`backend/routes/api.php:64-74, 91-124`):**
  - Customer registration, login, logout, password recovery, profile, order history, email/phone verification, quotation acceptance/decline, invoice viewing, credit viewing, organisation CRUD, organisation invitations, and `EnsureOrganisationPermission` middleware **ALREADY EXIST AND ARE WIRED IN `api.php`**.
  - **What is actually missing in Workstreams A & B:**
    1. `customer_addresses` (address book table/UI — if desired).
    2. `organisations.type` (`corporate` vs `school` distinction).
    3. `orders.organisation_id` (`DEC-03` — not yet on `orders`).
    4. Production SMS driver (`DEC-08` — `UnavailableSmsOtpDelivery` stub).
    5. Public/customer-facing frontend portal polish where needed.

### 2.2 Stage 11B.4 Scope Separation (`CONFIRMED`)
- Phase 11B.3 bundled `DEC-01` (deposit route wiring), `ISS-02` (ledger immutability test assertion), and `ISS-03` (duplicate `operation_reference` handling) into a single Stage 11B.4 block under `DEC-01`.
- **Correction:** `DEC-01` authorises **Scope A (Deposit Route Registration)** only. Scope B (`ISS-02`) and Scope C (`ISS-03` in `CustomerCreditService::classifyReceipt()`, NOT `DepositReceiptService`) must be tracked as separate authorisation scopes.

### 2.3 Stage 11B.6 Missing Refund Webhook Defect (`CONFIRMED`)
- Phase 11B.3 Stage 11B.6 only noted aligning `RefundGatewayService` to `RefundRequest`.
- **Correction:** Stage 11B.6 must also implement `RefundService::applyGatewayOutcome()` (or equivalent) and update `PaymentController::webhook()` (`line 90`) + `RefundGatewayService::parsePaystackRefundWebhook()` (`lines 117, 123`), because `PaymentController` currently invokes a non-existent method on `RefundService`.

### 2.4 Stage 11B.6 Missing Quote-to-Invoice Promotion & Order Enum Strategy (`CONFIRMED`)
- `CommercialDocumentService` (`backend/app/Services/CommercialDocumentService.php`) currently creates `quotation` or `invoice` documents independently; it has no `promoteQuoteToInvoice()` method.
- `orders.order_type` enum (`dine_in`, `delivery`) and `Order::VALID_TRANSITIONS` (`Order.php`) are tightly coupled to retail orders. Extending `orders` (`DEC-03` `organisation_id`, `DEC-04` `commercial_document_id`, and `order_type` strategy) must be designed in **Stage 11B.6** *before* Stage 11B.7 (Catering) or Stage 11B.8 (Corporate Meals) can safely spawn orders.

### 2.5 Contradictory Sequencing: Stage 11B.9 (Dietary) vs Stage 11B.7/11B.8 (`LIKELY`)
- Phase 11B.3 placed **Stage 11B.9 (Dietary & Allergen Model)** *after* Stage 11B.7 (Catering) and Stage 11B.8 (Corporate Meals).
- **Risk:** If Event Catering (11B.7) and Corporate Meals (11B.8) are built before the structured allergen model (11B.9), both catering quotes and corporate meal plans will initially ship using unstructured `special_instructions`, creating rework when 11B.9 and 11B.12 arrive.
- **Recommendation:** Move Stage 11B.9 (Dietary & Allergen Model) earlier — either in parallel with 11B.6 or immediately before 11B.7/11B.8 — or explicitly document that Catering/Corporate allergen support is deferred to 11B.12.

### 2.6 Missing Dependency: MySQL Concurrency Test Environment (`CONFIRMED`)
- PHPUnit currently runs on SQLite `:memory:`, which does not support `SELECT ... FOR UPDATE` row-level locking semantics identically to InnoDB.
- **Stage 11B.11 (Reservations)** hard-depends on a dedicated isolated MySQL test schema (NOT `special_delicacies_db` and NEVER `erm_db`) to verify Gate G7 concurrency criteria.

### 2.7 Missing Dependency: Rate Limiting (`ISS-09`) Timing (`CONFIRMED`)
- Phase 11B.3 deferred `ISS-09` (rate limiting on `POST /api/v1/contact` and `POST /api/v1/orders`) to **Stage 11B.14** (the very end).
- **Correction:** Since `POST /api/v1/contact` and `POST /api/v1/orders` are already live public endpoints (`backend/routes/api.php:82,84`), rate limiting is a low-risk hardening task that should not be held hostage to Stage 11B.14; it can be authorised independently at any time.

---

## 3. PRESERVATION OF CORE ARCHITECTURE (`CONFIRMED`)

All revised dependencies preserve:
1. **Central Order Engine:** `App\Services\OrderService` (`orders`, `order_items`, `order_status_histories`). No competing order engines.
2. **Central Financial Engine:** `PaymentTransaction`, `CommercialDocumentService`, `PaymentAllocationService`, `CustomerCreditService`, `DepositService`, `RefundService`.
3. **Production & Fulfilment Framework:** Existing kitchen/waiter/delivery dashboards and Reverb broadcast events (`OrderPlaced`, `OrderConfirmed`, `OrderPreparing`, `OrderReady`, `OrderDelivered`, `OrderCancelled`).
4. **Universal Design System:** Single React/Tailwind 4 theme system (Light / Dark / System modes).

---

*Document: `docs/PHASE-11B31-REVISED-IMPLEMENTATION-DEPENDENCIES.md`*
*Phase: 11B.3.1 — Roadmap Reconciliation and Stage 11B.4 Readiness Verification*
