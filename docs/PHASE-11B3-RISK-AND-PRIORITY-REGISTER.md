# PHASE 11B.3 — RISK AND PRIORITY REGISTER
**Special Delicacies Restaurant Management System**
**Document Type:** Risk and Priority Register (Planning Only)
**Author:** Antigravity Planning Agent
**Date:** 30 November 2026
**Status:** PLANNING PHASE — Risks assessed; no mitigations implemented

---

> **SAFETY DECLARATION**
> This document is a planning artefact only. No code, database structures, or configuration
> files were created or modified in producing this register.

---

## 1. RISK REGISTER — OPEN ISSUES AND DEFECTS

The following items are open defects and issues identified during Phase 11A and Phase 11A.1 audits that carry risk into Phase 11B implementation.

| Ref | Severity | Module | Description | Business Impact | Readiness |
|:---:|:---:|:---|:---|:---|:---:|
| **ISS-01** | 🔴 CRITICAL | Customer & Staff Deposits | Missing deposit route registrations in `api.php` — 42 test failures; endpoints return 404 | Deposit self-service inaccessible | READY FOR OWNER AUTHORISATION (DEC-01) |
| **ISS-02** | 🟡 MEDIUM | Test Harness | Ledger immutability exception string mismatch — 1 test false negative | Zero business impact; misleading test output | DEVELOPER FIX (no approval needed) |
| **ISS-03** | 🟡 MEDIUM | Test Harness | Unhandled DB unique constraint in intent tests — 2 test failures | Application correctly enforces uniqueness; test surface area incomplete | DEVELOPER FIX (no approval needed) |
| **ISS-04** | 🔴 HIGH | Refund Processing | Orphaned legacy `refunds` table (Batch 28) — Paystack webhook writes to wrong table | Gateway and admin dashboard out of sync on refund reconciliation | BLOCKED BY DEC-02 |
| **ISS-05** | 🔴 HIGH | Orders & Invoicing | `orders` table has no `organisation_id` column | Corporate catering and school programmes cannot be billed to organisations | BLOCKED BY DEC-03 |
| **ISS-06** | 🔴 HIGH | Food Safety | Allergen data unstructured in `special_instructions` | Severe food safety liability; kitchen staff cannot parse programmatically | BLOCKED BY DEC-05 |
| **ISS-07** | 🔴 HIGH | Reservations | Complete absence of reservation booking engine — zero schema, code, APIs | Cannot accept table reservations or venue holds | BLOCKED BY DEC-06 |
| **ISS-08** | 🟡 MEDIUM | Scheduled Delivery | Complete absence of recurrence engine | Cannot schedule recurring meal deliveries | BLOCKED BY DEC-07 |
| **ISS-09** | 🟡 MEDIUM | Security / Anti-Spam | No rate limiting on `POST /api/v1/contact` and `POST /api/v1/orders` | Vulnerable to DoS / bot-driven spam order creation | READY FOR DEVELOPER FIX (security hardening — Stage 11B.14) |
| **ISS-10** | 🟡 MEDIUM | SMS Integration | `UnavailableSmsOtpDelivery` placeholder — phone OTP throws runtime exception | Customers cannot verify accounts via SMS | BLOCKED BY DEC-08 |
| **ISS-11** | 🟢 LOW | Code Maintainability | Duplicate controllers for staff vs customer orders (`OrderController` vs `AdminOrderController`) | Risk of diverging state machine updates in future | DEVELOPER REFACTOR — deferred to later stage |
| **ISS-12** | 🟢 LOW | Monetary Precision | Mixed `DECIMAL(10,2)`, `DECIMAL(12,2)`, `DECIMAL(14,2)` across tables | Minor precision loss risk during large-value calculations | NEW TABLES STANDARDISED ON `DECIMAL(14,2)` IN STAGE 11B.6 |

---

## 2. IMPLEMENTATION RISK REGISTER

The following risks apply to Phase 11B implementation work. Mitigation actions are recommendations only; they require owner authorisation where noted.

---

### RISK-01 — Order Enum Coupling

**Severity:** 🔴 HIGH
**Affected Component:** `orders.order_type` enum (`dine_in`, `delivery`)
**Risk:** Adding new order categories (catering, corporate, school meal) requires extending the enum. MySQL enum alterations can lock tables in older configurations; they also affect `Order::VALID_TRANSITIONS`, financial report grouping, and all existing tests that assert on `order_type`.
**Mitigation:** Design a migration strategy (additive enum values, or replace with a polymorphic relationship) before any new order type is introduced. All existing tests must pass unchanged after the enum change.
**When it applies:** Stage 11B.7 (catering) and all subsequent stages.
**Owner approval required:** Yes — enum extension strategy must be reviewed before migration is written.

---

### RISK-02 — Cross-Organisation Data Isolation

**Severity:** 🔴 HIGH
**Affected Component:** All new organisation-scoped endpoints
**Risk:** Insufficient scoping on queries or middleware could allow an authenticated customer of Org A to read or write Org B resources. This is a security boundary failure, not a business logic error.
**Mitigation:** Every organisation-scoped query must be filtered by authenticated user's membership. Automated cross-organisation denial tests must be written for every new endpoint and must be a hard gate at G2 and G8.
**When it applies:** Stage 11B.5 onwards.
**Owner approval required:** No — standard engineering discipline.

---

### RISK-03 — Reservation Double-Booking Race Condition

**Severity:** 🔴 HIGH
**Affected Component:** Reservation booking engine (Stage 11B.11)
**Risk:** Without `SELECT ... FOR UPDATE` row-level locking, two concurrent reservation requests for the same table can both succeed, resulting in a double-booking.
**Mitigation:** Use pessimistic row locking within a database transaction for all reservation hold and confirmation operations. Concurrency tests must run against MySQL (not SQLite `:memory:`).
**When it applies:** Stage 11B.11.
**Owner approval required:** DEC-06 (reservation engine scope).

---

### RISK-04 — Recurring Order Duplicate Generation

**Severity:** 🔴 HIGH
**Affected Component:** Recurring meal schedule engine (Stages 11B.8, 11B.10)
**Risk:** Queue job retries or infrastructure restarts could generate duplicate orders for the same `(schedule_id, delivery_date)`, resulting in double production runs and duplicate billing.
**Mitigation:** Use a composite unique index on `(meal_plan_id, delivery_date)` in `meal_plan_occurrences`. Job must check for existence before creation. Use `firstOrCreate` with idempotency key.
**When it applies:** Stage 11B.8 onwards.
**Owner approval required:** DEC-07.

---

### RISK-05 — Payment Callback Assumption of Full-Order Amount

**Severity:** 🔴 HIGH
**Affected Component:** `GatewayPaymentService`, webhook handlers
**Risk:** Existing payment callbacks assume that a webhook confirms the full order total. Partial payments, deposit + balance arrangements, and corporate credit allocation require the allocation layer (`PaymentAllocationService`) to track outstanding balance — but gateway webhooks currently update `orders.payment_status` directly.
**Mitigation:** Stage 11B.6 must introduce the allocation-aware payment path for commercial documents before catering deposit or corporate invoicing begins. The existing full-order webhook path must be preserved unchanged for retail orders.
**When it applies:** Stage 11B.6 (critical), all subsequent financial stages.
**Owner approval required:** DEC-04.

---

### RISK-06 — Food Safety Allergen Data Incompleteness

**Severity:** 🔴 HIGH (food safety / legal)
**Affected Component:** `menu_items`, kitchen production workflow
**Risk:** If the structured allergen model (Stage 11B.9) is introduced without complete data population, menu items may show incorrect "contains no allergens" status. This could mislead kitchen staff and customers.
**Mitigation:** When the allergen model is introduced, default all existing menu items to "allergen data unverified" status until an authorised admin explicitly confirms each item. Never show "allergen-free" unless positively verified.
**When it applies:** Stage 11B.9.
**Owner approval required:** DEC-05 + explicit data review before the feature is surfaced to customers.

---

### RISK-07 — Queue Worker Dependency

**Severity:** 🟡 MEDIUM
**Affected Component:** Recurring meal schedule generation, email notifications, payment retries
**Risk:** Recurring orders, email retries, and other background work depend on queue workers running continuously. In the current local ServBay environment, queue workers may not auto-restart after system reboot.
**Mitigation:** Production deployment documentation must specify queue supervisor configuration (Laravel Horizon or Supervisor daemon). Failure of a queue worker must not cause duplicate order generation upon restart (covered by RISK-04 idempotency).
**When it applies:** Stage 11B.8 onwards.
**Owner approval required:** Deployment configuration approval (separate from Phase 11B development).

---

### RISK-08 — Stale Documentation

**Severity:** 🟡 MEDIUM
**Affected Component:** `docs/ARCHITECTURE.md`, `docs/DATABASE-SCHEMA.md`, root `README.md`
**Risk:** Existing documentation does not accurately reflect the current application state (verified in Phase 11A). Developers working from stale docs may make incorrect architectural assumptions.
**Mitigation:** Source code, migrations, and Phase 11A.1 verified documents should be treated as the authoritative reference. Documentation updates should be treated as a separate authorised task per Phase 11A Section 3 findings.
**When it applies:** Immediately.
**Owner approval required:** Authorisation to update stale documentation.

---

### RISK-09 — Disk Space on C: Drive

**Severity:** 🟡 MEDIUM
**Affected Component:** `C:\ServBay\www\projects\special-delicacies`, backups
**Risk:** Available disk space on C: drive is 18.08 GB. Database dumps, media uploads, and compiled assets could reduce available space during development.
**Mitigation:** Monitor disk space before each database backup. Use incremental backups where possible. Clean up obsolete compiled assets.
**When it applies:** Immediately.
**Owner approval required:** No — developer hygiene.

---

### RISK-10 — Email Driver in Production

**Severity:** 🟡 MEDIUM
**Affected Component:** Laravel mail driver (currently `log` in local environment)
**Risk:** Customer quotations, invoices, catering confirmations, reservation confirmations, and OTP emails will not be delivered if the mail driver is not configured for SMTP/SES/Mailgun in the production environment.
**Mitigation:** Production deployment must configure a real mail driver. This is a deployment configuration task, not a code change.
**When it applies:** Before any customer-facing communication features go live.
**Owner approval required:** Mail provider selection and credentials provisioning.

---

### RISK-11 — Backup Documentation Gap

**Severity:** 🟡 MEDIUM
**Affected Component:** `docs/PHASE-11B1-*.md` (absent)
**Risk:** If a system failure occurs before Phase 11B.1 is formally documented, recovery procedures are undocumented. The backup artefacts exist but no runbook explains how to use them.
**Mitigation:** Write Phase 11B.1 documentation as an early Phase 11B task (DEC-09).
**When it applies:** Immediately.
**Owner approval required:** DEC-09.

---

### RISK-12 — PsySH Artifact Files in Backend Root

**Severity:** 🟢 LOW
**Affected Component:** `backend/all())`, `backend/listTableNames())`, `backend/pluck(slug))`, `backend/toArray())`
**Risk:** Four files containing PsySH parse-error output exist in the backend root directory. They are not executed as application logic, but their presence is unusual and their origin cannot be determined without version history.
**Mitigation:** Review and remove (or document) these files in a future clean-up task. Do not delete without reviewing whether they are referenced in any build script.
**When it applies:** Routine maintenance.
**Owner approval required:** No.

---

## 3. PRIORITY MATRIX

| Priority | Item | Type | Severity | Decision/Stage |
|:---:|:---|:---:|:---:|:---:|
| **P1** | Wire deposit routes — 42 test failures | Defect | 🔴 CRITICAL | DEC-01 / 11B.4 |
| **P2** | Refund model consolidation | Architectural | 🔴 HIGH | DEC-02 / 11B.6 |
| **P3** | `organisation_id` on orders | Schema | 🔴 HIGH | DEC-03 / 11B.5 |
| **P4** | Order-to-invoice bridge | Schema | 🔴 HIGH | DEC-04 / 11B.6 |
| **P5** | Structured allergen model | Food Safety | 🔴 HIGH | DEC-05 / 11B.9 |
| **P6** | Order enum extension strategy | Architecture | 🔴 HIGH | RISK-01 / 11B.7 |
| **P7** | Cross-org isolation enforcement | Security | 🔴 HIGH | RISK-02 / 11B.5 |
| **P8** | Reservation double-booking concurrency | Safety | 🔴 HIGH | DEC-06 / RISK-03 / 11B.11 |
| **P9** | Recurring order duplicate guard | Safety | 🔴 HIGH | DEC-07 / RISK-04 / 11B.8 |
| **P10** | SMS provider selection | Integration | 🟡 MEDIUM | DEC-08 / 11B.5 |
| **P11** | Rate limiting (ISS-09) | Security | 🟡 MEDIUM | 11B.14 |
| **P12** | Queue worker documentation | Operations | 🟡 MEDIUM | RISK-07 |
| **P13** | Email driver production configuration | Operations | 🟡 MEDIUM | RISK-10 |
| **P14** | Phase 11B.1 documentation (DEC-09) | Documentation | 🟡 MEDIUM | DEC-09 |
| **P15** | Stale documentation update (ISS — existing) | Documentation | 🟡 MEDIUM | Separate task |
| **P16** | Allergen data default "unverified" state | Food Safety | 🟡 MEDIUM | RISK-06 |
| **P17** | Duplicate order controllers (ISS-11) | Maintainability | 🟢 LOW | 11B.12 |
| **P18** | Decimal precision standardisation (ISS-12) | Data Quality | 🟢 LOW | 11B.6 (new tables only) |
| **P19** | PsySH artifact file cleanup (RISK-12) | Maintenance | 🟢 LOW | Separate task |

---

## 4. READINESS CLASSIFICATION

| Classification | Count | Items |
|:---|:---:|:---|
| **READY FOR OWNER AUTHORISATION** | 1 | DEC-01 (deposit routes) |
| **BLOCKED BY OWNER DECISION** | 7 | DEC-02, DEC-03, DEC-04, DEC-05, DEC-06, DEC-07, DEC-08 |
| **BLOCKED BY TECHNICAL DEPENDENCY** | 4 | ISS-07, ISS-08 (after DEC-06, DEC-07); RISK-01 (enum strategy); RISK-03 (MySQL concurrency tests) |
| **DEVELOPER FIX (NO APPROVAL NEEDED)** | 3 | ISS-02, ISS-03, ISS-09 |
| **DOCUMENTATION GAPS** | 3 | DEC-09, DEC-10, stale docs |
| **DEFERRED TO LATER STAGE** | 2 | ISS-11, RISK-12 |

---

*Document: `docs/PHASE-11B3-RISK-AND-PRIORITY-REGISTER.md`*
*Phase: 11B.3 — Planning and Owner Authorisation*
*Next: See `PHASE-11B3-COMPLETION-REPORT.md`*
