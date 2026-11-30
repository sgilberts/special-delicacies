# PHASE 11B.3 — TESTING AND ACCEPTANCE STRATEGY
**Special Delicacies Restaurant Management System**
**Document Type:** Testing Strategy and Acceptance Criteria (Planning Only)
**Author:** Antigravity Planning Agent
**Date:** 30 November 2026
**Status:** PLANNING PHASE — Not yet implemented

---

> **SAFETY DECLARATION**
> This is a planning document only. No tests were written, executed, or modified in
> producing this strategy. No code or database changes were made.

---

## 1. PURPOSE

This document defines the testing strategy, test categories, and acceptance criteria for all Phase 11B implementation stages. It establishes the testing baseline from which new feature tests will be measured and specifies the minimum passing conditions for each acceptance gate.

---

## 2. CURRENT TEST SUITE BASELINE

### 2.1 Verified Test Counts (as of 30 November 2026)

| Suite | Framework | Environment | Total | Passing | Failing |
|:---|:---|:---|:---:|:---:|:---:|
| Backend | PHPUnit | SQLite `:memory:` | 511 | 466 | 45 |
| Frontend | Vitest | Node.js (jsdom) | 31 | 31 | 0 |
| TypeScript | `tsc --noEmit` | Node.js | — | ✅ Clean | 0 errors |

### 2.2 Known Failing Tests (Root Causes Verified)

| Count | Root Cause | Issue Ref | Decision Required |
|:---:|:---|:---:|:---:|
| 42 | Missing deposit route registrations in `api.php` — returns HTTP 404 | ISS-01 | DEC-01 |
| 2 | Unhandled DB unique constraint violation in `DepositReceiptService` / intent tests | ISS-03 | — |
| 1 | Exception message substring mismatch in ledger immutability test | ISS-02 | — |

**Target baseline after Stage 11B.4:** 511 / 511 passing.

### 2.3 Test Environment Rules

- Backend tests use **SQLite `:memory:`** exclusively. `special_delicacies_db` (MySQL) is never touched by tests.
- Frontend tests use **Vitest + jsdom** with mock API responses.
- Tests must never read from or write to production data.
- `erm_db` must never be referenced in any test.
- Production `.env` credentials must not appear in test configuration.

---

## 3. TESTING PRINCIPLES

1. **New tests do not replace existing tests** — every existing test must continue to pass.
2. **Each acceptance gate is a hard stop** — no stage advances until its gate criteria are satisfied.
3. **Financial tests must assert exact amounts** — use integer minor-unit arithmetic (pesewas) rather than floating-point where possible. Assert outstanding balances never go below zero.
4. **Concurrency tests require MySQL** — SQLite `:memory:` does not support `SELECT ... FOR UPDATE`. Reservation concurrency tests must run against a dedicated test MySQL database.
5. **Security tests must include negative cases** — every permission test must include an authenticated user without the required permission and verify they receive HTTP 403.
6. **Idempotency tests must include retry simulation** — duplicate webhook dispatch and duplicate job execution must produce no additional rows.

---

## 4. TEST CATEGORIES BY STAGE

---

### Stage 11B.4 — Critical Defect Resolution

| Test Type | Coverage Required |
|:---|:---|
| Route registration smoke tests | `GET /api/v1/customer/deposits` returns 200 (authenticated), 401 (unauthenticated) |
| Staff deposit route tests | `POST /api/v1/admin/deposits` returns 200 (authorised), 403 (unauthorised) |
| Exception string alignment | `Stage4bRemediationTest` ledger immutability assertion passes |
| Unique constraint handling | `Stage4bRemediationTest` and `Stage4bcCrossStageInvariantTest` duplicate intent assertions pass |
| Full regression | All 511 tests pass. No existing order, payment, or financial tests regress. |

**Acceptance Gate G1 Criteria:**
- [ ] All 511 backend tests pass
- [ ] All 31 frontend tests pass
- [ ] TypeScript compiles with 0 errors
- [ ] No regression in any Stage 4B, 4BC, 4C, 4D financial tests

---

### Stage 11B.5 — Customer Identity & Organisation Foundation

| Test Type | Coverage Required |
|:---|:---|
| Customer registration | Valid email/phone registration creates account; duplicate email returns 422 |
| Customer login / logout | Token issuance; token revocation; subsequent requests with revoked token return 401 |
| Customer profile CRUD | Authenticated customer can update own profile; cannot update another customer's profile |
| Customer address book | Create, read, update, delete; `customer_id` scoping enforced |
| Organisation creation | Authenticated customer creates organisation; non-owner cannot modify |
| Organisation membership | Invite → accept → revoke cycle; expired invitation cannot be accepted; reused token rejected |
| Cross-organisation isolation | Member of Org A cannot read, write, or enumerate Org B resources |
| Staff RBAC regression | All existing staff route tests pass unchanged |
| Phone OTP (if DEC-08 approved) | Mock SMS driver dispatches in test environment; production driver is not called in tests |
| Password reset | Email-based reset link creation and consumption; expired link rejected |

**Acceptance Gate G2 Criteria:**
- [ ] Customer registration and login functional
- [ ] Cross-organisation isolation: all direct-object access tests deny cross-org reads and writes
- [ ] Organisation invitation tokens are single-use and time-limited
- [ ] No regression in existing staff RBAC tests
- [ ] All previous tests still pass

---

### Stage 11B.6 — Commercial Documents & Financial Architecture

| Test Type | Coverage Required |
|:---|:---|
| Quote lifecycle | Draft → issued → accepted → declined → cancelled; version history integrity |
| Invoice generation | Accepted quote promotes to invoice; line item totals match; tax calculation correct |
| Partial payment allocation | First payment: remaining balance = total − payment; second payment: balance reduces again |
| Zero-floor guard | Overpayment allocation attempt returns domain error; balance never goes negative |
| Idempotent webhook | Duplicate payment webhook: second call produces no additional allocation record |
| Credit note application | Credit note applied to invoice reduces outstanding balance |
| Refund alignment (DEC-02) | `RefundGatewayService` queries `refund_requests` exclusively; no reference to `refunds` table |
| Order-to-invoice bridge (DEC-04) | Order with `commercial_document_id` set references correct document; nullable (NULL) order unaffected |
| Legacy order regression | All existing order/payment/financial tests from Stage 4B, 4C, 4D pass unchanged |

**Acceptance Gate G3 Criteria:**
- [ ] Outstanding invoice balance never goes below zero in any test scenario
- [ ] Partial receipts leave due balance open and correctly calculated
- [ ] Duplicate webhook/retry produces no duplicate allocation row
- [ ] All Stage 4B, 4C, 4D financial tests pass unchanged

---

### Stage 11B.7 — Event Catering Workflow

| Test Type | Coverage Required |
|:---|:---|
| Public intake (unauthenticated) | Guest submits catering enquiry without account; confirmation reference returned |
| Staff quote preparation | Authorised staff creates quote from catering request; quote line items match request |
| Quote revision | Quote can be revised before acceptance; each revision creates history record |
| Customer approval | Authenticated customer accepts quote; status transitions correctly |
| Deposit collection | Deposit payment initiated via gateway; gateway mock used in tests; deposit recorded in `DepositService` |
| Kitchen order generation | Approved quote with paid deposit generates kitchen order via `OrderService`; order contains correct items |
| Balance payment | Customer pays balance after event; allocation records updated |
| Tracking link | Tokenized tracking link accessible without authentication; does not expose PII beyond tracking reference |
| Rate limiting | Public intake endpoint rejects requests beyond threshold (mock rate limiter in tests) |
| Permission boundary | Staff without `catering.manage` permission cannot modify catering requests |

**Acceptance Gate G4 Criteria:**
- [ ] Guest can submit enquiry and receive a tracking reference
- [ ] Restaurant can revise and issue quote under appropriate permissions
- [ ] Customer acceptance is auditable (timestamp, actor)
- [ ] Deposit amount is locked at quote-acceptance time; cannot be changed post-acceptance
- [ ] Kitchen receives correct snapshot of approved items and quantities

---

### Stage 11B.8 — Corporate Meal Management

| Test Type | Coverage Required |
|:---|:---|
| Meal plan creation | Organisation representative creates meal plan; restaurant approval required before activation |
| Approval workflow | Restaurant staff approves/declines meal plan; status transitions recorded |
| Idempotent occurrence generation | Queue job generates one order per `(meal_plan_id, delivery_date)`; job retry produces no duplicate |
| Organisation billing | Month-end invoice aggregates all occurrence orders for organisation |
| Schedule amendment | Amendment to future occurrences does not alter released/completed past occurrences |
| Suspension and cancellation | Suspended plan stops generating occurrences; cancelled plan cannot be reactivated |
| `organisation_id` on orders | Orders generated from meal plan occurrences have `organisation_id` set correctly |

**Acceptance Gate G5 Criteria:**
- [ ] Restaurant approval is mandatory before occurrence generation begins
- [ ] Each occurrence has exactly one generated order; job retry is a no-op
- [ ] Monthly invoice aggregates correctly; individual occurrence orders are traceable
- [ ] Schedule amendments do not rewrite history

---

### Stage 11B.9 — Dietary & Allergen Model

| Test Type | Coverage Required |
|:---|:---|
| Allergen flag assignment | Menu item can be assigned allergen flags; flags are retrievable via API |
| Dietary category assignment | Menu item can be tagged with dietary categories |
| Menu filtering | Public menu endpoint filters items by dietary category or excluded allergen |
| Allergen declaration at checkout | Customer declares allergens at checkout; `order_item_allergen_declarations` created |
| Immutability | Allergen declarations on placed orders cannot be updated or deleted |
| Kitchen badge rendering | Order containing flagged allergen items returns badge metadata in kitchen API response |
| Special instructions preserved | `special_instructions` field continues to function alongside new structured fields |

**Acceptance Gate G6 (prerequisite portion) Criteria:**
- [ ] All 14 major EU allergens representable as structured flags
- [ ] Allergen declarations on placed orders are immutable
- [ ] Kitchen API response includes allergen badge data for flagged items

---

### Stage 11B.10 — School Meal Management

| Test Type | Coverage Required |
|:---|:---|
| Student roster management | School admin adds, edits, removes students from organisation roster |
| Per-student dietary profile | Individual allergen and dietary requirements recorded per student |
| Schedule creation and approval | School meal schedule requires restaurant approval before activation |
| Allergen blocking | Schedule with unresolved allergen/ingredient data cannot be confirmed |
| Kitchen label compilation | Per-student kitchen label contains name, dietary requirements, allergen warnings |
| Occurrence generation | Term occurrences generated idempotently; each has independent production record |
| Substitution tracking | Substitution, separate prep, and packaging instructions visible to kitchen staff |

**Acceptance Gate G6 (full) Criteria:**
- [ ] General requirements and individual student requirements separately represented
- [ ] Allergy distinct from preference in data model
- [ ] Unresolved allergen data blocks schedule confirmation
- [ ] No unsupported "allergen-free" claim displayed without verified ingredient data

---

### Stage 11B.11 — Reservation Booking Engine

| Test Type | Coverage Required |
|:---|:---|
| Availability query | Public availability returns open time slots; does not expose booked customer details |
| Concurrent reservation (critical) | Simultaneous requests for same table at same time: exactly one succeeds, one receives conflict error — **must run against MySQL, not SQLite** |
| Exclusive venue conflict | Exclusive venue reservation conflicts with all table allocations in that venue for the same period |
| Hold expiry | Unconfirmed holds with expired `hold_expires_at` do not block new reservations; no background job required |
| Buffer enforcement | Back-to-back reservations with insufficient buffer time between them are rejected |
| Deposit collection | Deposit payment webhook confirmation atomically converts hold to confirmed reservation |
| Late payment rejection | Hold expires before deposit confirmed; new reservation can take the slot |
| Multi-table booking | Single reservation referencing multiple tables blocks all selected tables |
| Staff management | Authorised staff can create, cancel, and modify reservations |

**Acceptance Gate G7 Criteria:**
- [ ] Concurrent concurrency test: exactly one of two simultaneous same-slot reservations succeeds
- [ ] Exclusive venue conflict enforced across all tables
- [ ] Expired holds release without cleanup job reliance
- [ ] Deposit webhook confirmation is atomic with hold conversion

---

### Stage 11B.12 — Production & Fulfilment Integration

| Test Type | Coverage Required |
|:---|:---|
| Cross-workstream production queue | Kitchen API returns orders from all order types (retail, catering, corporate, school) in unified queue |
| Allergen badge persistence | Allergen badges visible on all order types; cannot be dismissed without acknowledgement |
| School meal label output | Label API returns correct per-student data for each school meal occurrence |
| Status transition regression | Order status state machine transitions function correctly across all order types |
| Delivery dispatch | Delivery dispatch assigns correctly for catering and corporate deliveries |

---

### Stage 11B.13 — Reporting, Administration & Responsive Portals

| Test Type | Coverage Required |
|:---|:---|
| Organisation revenue report | Report totals match sum of individual occurrence orders for organisation and period |
| Catering revenue report | Report totals match sum of catering order values for period |
| School programme report | Per-term fulfilment rate calculated correctly |
| Reservation occupancy | Occupancy % calculated correctly across date range |
| Cross-organisation denial | Admin API does not return another organisation's report data |
| Responsive layout | Desktop, tablet (768px), mobile (375px) render correctly for all new portal pages |
| Design system modes | Light, Dark, System mode switches apply correctly across all new pages |

---

### Stage 11B.14 — Security Hardening, Notifications & Release Gate

| Test Type | Coverage Required |
|:---|:---|
| Rate limiting | `POST /api/v1/contact`: 6th request within 1 minute returns 429. `POST /api/v1/orders`: 11th request within 1 minute returns 429 |
| Cross-organisation direct-object access | Every API endpoint that accepts an ID enforces ownership scope; cross-org IDs return 403 or 404 |
| Tracking token security | Tracking tokens are non-sequential; expired tokens return 410; non-existent tokens return 404 |
| Notification retry | Failed email dispatch is retried; audit log records delivery status |
| Financial reconciliation | All `payment_allocation` rows sum to match gateway settlement amounts |
| Full regression | 100% of all backend and frontend tests pass on isolated SQLite database |
| MySQL concurrency | Reservation concurrency tests pass on dedicated MySQL test database |
| Keyboard navigation | All new portal forms completable via keyboard without mouse |

**Acceptance Gate G8 (Full Release) Criteria:**
- [ ] Cross-organisation direct API tests deny access — zero false positives
- [ ] All routes and API endpoints independently enforce permissions
- [ ] Customer PII minimized in all API responses
- [ ] Email failures retry and audit
- [ ] Financial reports reconcile to allocation rows
- [ ] Desktop / tablet / mobile and keyboard workflows pass agreed UX checks
- [ ] All existing and new tests pass on isolated databases
- [ ] MySQL concurrency tests pass on dedicated test database

---

## 5. ACCEPTANCE GATE SUMMARY

| Gate | Stage | Hard Stop? | Key Criterion |
|:---:|:---:|:---:|:---|
| **G1** | 11B.4 | ✅ Yes | All 511 backend tests pass; no regression |
| **G2** | 11B.5 | ✅ Yes | Customer auth works; cross-org isolation enforced |
| **G3** | 11B.6 | ✅ Yes | Invoice balance never negative; idempotent webhooks |
| **G4** | 11B.7 | ✅ Yes | Catering deposit locked at acceptance; kitchen snapshot correct |
| **G5** | 11B.8 | ✅ Yes | Idempotent occurrences; restaurant approval mandatory |
| **G6** | 11B.9 + 11B.10 | ✅ Yes | Allergen immutability; unresolved allergens block confirmation |
| **G7** | 11B.11 | ✅ Yes | Concurrent booking: only one succeeds; expired holds release |
| **G8** | 11B.14 | ✅ Yes | All tests pass; cross-org denial; PII minimized; finance reconciled |

---

## 6. TESTING TOOLS AND CONFIGURATION

| Tool | Purpose | Configuration File |
|:---|:---|:---|
| PHPUnit | Backend feature and unit tests | `backend/phpunit.xml` |
| Vitest | Frontend component and route tests | `frontend/vitest.config.*` |
| TypeScript compiler | Static type checking | `frontend/tsconfig.json` |
| Dedicated MySQL test DB | Concurrency / row-locking tests | Separate test instance; not `special_delicacies_db` |
| Pest (optional) | Expressive Laravel test syntax | May be introduced without altering PHPUnit compatibility |

---

*Document: `docs/PHASE-11B3-TESTING-AND-ACCEPTANCE-STRATEGY.md`*
*Phase: 11B.3 — Planning and Owner Authorisation*
*Next: See `PHASE-11B3-RISK-AND-PRIORITY-REGISTER.md`*
