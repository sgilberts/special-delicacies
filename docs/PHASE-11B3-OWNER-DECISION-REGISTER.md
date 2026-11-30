# PHASE 11B.3 — OWNER DECISION REGISTER
**Special Delicacies Restaurant Management System**
**Document Type:** Owner Decision Register
**Author:** Antigravity Planning Agent
**Date:** 30 November 2026
**Status:** ALL DECISIONS AWAITING OWNER AUTHORISATION

---

> **PURPOSE OF THIS REGISTER**
> This register collects every decision that requires explicit project-owner review and formal
> approval before any Phase 11B implementation stage begins.
>
> Agents, architects, and developers may make recommendations. They may not make these decisions.
>
> **Implementation is blocked on all major workstreams until the relevant decisions below are actioned.**

---

## 1. DECISION SUMMARY TABLE

| Ref | Category | Summary | Recommended Option | Blocking Stages | Status |
|:---:|:---|:---|:---|:---:|:---:|
| **DEC-01** | Routing / Defect | Wire deposit routes in `api.php` | Option A: Register routes immediately | 11B.4 (all subsequent) | ⏳ AWAITING |
| **DEC-02** | Refund Architecture | Select authoritative refund model | Option A: Standardise on `RefundRequest` | 11B.6 | ⏳ AWAITING |
| **DEC-03** | Corporate Ordering | Add `organisation_id` to `orders` schema | Option A: Add nullable FK | 11B.5, 11B.8 | ⏳ AWAITING |
| **DEC-04** | Commercial Invoicing | Bridge orders to commercial documents | Option A: Optional quote/invoice link on orders | 11B.6, 11B.7 | ⏳ AWAITING |
| **DEC-05** | Food Safety | Structured allergen & dietary model | Option A: Structured tags and kitchen badges | 11B.9, 11B.10, 11B.12 | ⏳ AWAITING |
| **DEC-06** | Reservations | Phase 11B reservation engine scope and deposit policy | Option A: Full half-open interval engine | 11B.11 | ⏳ AWAITING |
| **DEC-07** | Recurring Delivery | Scheduled delivery architecture and idempotency | Option A: Deterministic occurrence engine | 11B.8, 11B.10 | ⏳ AWAITING |
| **DEC-08** | SMS Provider | Production SMS driver for account OTP | Option A: Hubtel SMS API | 11B.5 (OTP feature) | ⏳ AWAITING |
| **DEC-09** | Phase 11B.1 Docs | Formal documentation of backup and recovery phase | Option A: Write Phase 11B.1 docs now | None (documentation only) | ⏳ AWAITING |
| **DEC-10** | Phase 11B.2 Docs | Formal architecture and data foundation document | Option A: Treat Phase 11A.1 as substitute baseline | None (documentation only) | ⏳ AWAITING |

---

## 2. DETAILED DECISION PROFILES

---

### DEC-01 — Authorisation to Wire Customer and Staff Deposit Routes

**Carried Forward From:** Phase 11A.1 Owner Decisions
**Severity:** CRITICAL
**Blocking Stage:** 11B.4 (pre-requisite for all subsequent stages)

**Context:**
`CustomerDepositController.php`, `DepositController.php` (staff), and `DepositService.php` are fully implemented, tested, and ready. They were inadvertently omitted from `backend/routes/api.php`, causing 42 of the 45 known test failures. Customers cannot deposit funds via self-service. Staff cannot record cash deposits.

**What must the owner decide:**
Does the owner authorise adding the missing route definitions in `routes/api.php` under the authenticated customer and staff route groups, with appropriate RBAC middleware, as the first action of Phase 11B?

**Available Options:**

| Option | Description | Consequence |
|:---|:---|:---|
| **A (Recommended)** | Register the routes immediately in Phase 11B.4 | 42 failing tests turn green; deposit capability restored; no business logic changes |
| **B** | Redesign the deposit workflow before exposing endpoints | Deposit capability remains inaccessible; 42 test failures persist; delays all subsequent stages |

**Affected Modules:** `backend/routes/api.php`, customer deposit UI (already built), staff deposit recording UI (already built)
**Data Impact:** None. Schema is complete. Only route registration is missing.
**Security Consideration:** Routes must be guarded with existing `EnsureUserHasPermission` middleware (`financials.deposits.view`, `financials.deposits.manage`).

**Owner Action:**
- [ ] **Approve Option A** — Register routes in Phase 11B.4
- [ ] **Choose Option B** — Defer and redesign
- [ ] **Other guidance:** ___________

---

### DEC-02 — Selection of Authoritative Refund Architecture

**Carried Forward From:** Phase 11A.1 Owner Decisions
**Severity:** HIGH
**Blocking Stage:** 11B.6

**Context:**
Two conflicting refund models exist in the database, both with zero production records:
- `refunds` table (Batch 28) — orphaned, used only by one fallback query in `RefundGatewayService.php`
- `refund_requests` + `refund_events` tables (Batch 29) — used by `RefundController`, `RefundService`, and the entire admin UI

This divergence means Paystack webhook callbacks write to `refunds` while the admin dashboard reads `refund_requests`, making refund reconciliation unreliable.

**Available Options:**

| Option | Description | Consequence |
|:---|:---|:---|
| **A (Recommended)** | Standardise on `RefundRequest` + `RefundEvent` (Batch 29). Align `RefundGatewayService` to reference `RefundRequest`. Mark `refunds` table deprecated; remove in a future clean-up migration. | Single source of truth; gateway and admin UI aligned; no production data lost (both tables empty) |
| **B** | Revert `RefundController` to the Batch 28 `refunds` table; abandon event-sourced model | Loses event sourcing capability; regresses admin UI; not recommended |

**Affected Modules:** `RefundGatewayService.php`, `RefundController.php`, `RefundService.php`, `Refund` model (deprecated), `RefundRequest` model (retained)
**Data Impact:** Zero production records in either table. No data migration required.

**Owner Action:**
- [ ] **Approve Option A** — Standardise on `RefundRequest` model
- [ ] **Choose Option B** — Revert to `Refund` model
- [ ] **Other guidance:** ___________

---

### DEC-03 — Corporate Organisation Scoping on Orders

**Carried Forward From:** Phase 11A.1 Owner Decisions
**Severity:** HIGH
**Blocking Stages:** 11B.5 (organisation portal), 11B.8 (corporate meals)

**Context:**
The `orders` table records `customer_id` but has no `organisation_id` column. This means food orders cannot be attributed to a corporate organisation for billing, grouping, or monthly invoicing. The `commercial_documents`, `payment_transactions`, and `customer_credit_ledger_entries` tables all support `organisation_id`, but orders do not.

**Available Options:**

| Option | Description | Consequence |
|:---|:---|:---|
| **A (Recommended)** | Add nullable `organisation_id` FK referencing `organisations.id` on the `orders` table. When an authenticated customer holds organisation permissions, they may select their organisation at checkout. | Unlocks corporate catering, school meals, and corporate invoicing; additive migration |
| **B** | Keep `orders` strictly for retail individuals. Require all corporate business to be handled exclusively via `commercial_documents` without kitchen order integration. | Blocks Workstreams F, G, H; corporate meals cannot be fulfilment-tracked through the kitchen system |

**Affected Modules:** `Order` model, `OrderService`, `orders` migration (additive), corporate billing reports
**Data Impact:** Additive nullable column. Existing orders retain `organisation_id = NULL`. No historical data altered.

**Owner Action:**
- [ ] **Approve Option A** — Add nullable `organisation_id` to `orders`
- [ ] **Choose Option B** — Keep orders individual-only
- [ ] **Other guidance:** ___________

---

### DEC-04 — Bridging Food Orders to Commercial Invoices

**Carried Forward From:** Phase 11A.1 Owner Decisions
**Severity:** HIGH
**Blocking Stages:** 11B.6, 11B.7

**Context:**
High-value catering events and corporate meal contracts require formal quotations, invoices, and payment terms. However, food preparation still requires the kitchen/delivery state machine of the Order engine. Currently these are two entirely separate systems with no link between them.

**Available Options:**

| Option | Description | Consequence |
|:---|:---|:---|
| **A (Recommended)** | Add an optional nullable `commercial_document_id` FK on `orders`. An accepted quotation/invoice can automatically spawn kitchen orders. Fulfilled orders can be aggregated onto a monthly corporate invoice. | Single workflow; catering quotes drive kitchen production; no duplicate data entry |
| **B** | Maintain two completely separate systems with duplicate item lines and manual re-entry | Manual re-entry required for all catering; risk of discrepancy between invoice and production |

**Affected Modules:** `Order` model, `CommercialDocumentService`, `OrderService`, `orders` migration (additive)
**Data Impact:** Additive nullable column. Existing orders retain `commercial_document_id = NULL`.

**Owner Action:**
- [ ] **Approve Option A** — Add nullable `commercial_document_id` on `orders`
- [ ] **Choose Option B** — Maintain separate systems
- [ ] **Other guidance:** ___________

---

### DEC-05 — Food Safety and Structured Allergen Data

**Carried Forward From:** Phase 11A.1 Owner Decisions
**Severity:** HIGH (food safety liability)
**Blocking Stages:** 11B.9, 11B.10, 11B.12

**Context:**
Food allergies are currently entered as free text in `order_items.special_instructions`. This cannot be parsed programmatically, cannot trigger automatic kitchen alerts, and creates food safety and legal liability risk. Neither `menu_items` nor `order_items` contains structured dietary or allergen fields.

**Available Options:**

| Option | Description | Consequence |
|:---|:---|:---|
| **A (Recommended)** | Introduce structured dietary categories (Vegetarian, Vegan, Halal, Gluten-Free, etc.) and allergen flags (14 EU major allergens minimum) on `menu_items`. Require explicit allergen declarations on `order_items` at checkout, rendered as high-visibility kitchen badges. | Eliminates free-text food safety risk; enables school meal allergy management; enables dietary menu filtering |
| **B** | Maintain current free-text `special_instructions` field only | Persistent food safety liability; school meal programme impossible; no kitchen allergen alerts |

**Affected Modules:** `menu_items` and `order_items` tables (additive), menu editor UI, kitchen dashboard UI, checkout flow
**Data Impact:** Additive new tables and columns. `special_instructions` retained alongside new structured fields.
**Regulatory Note:** Structured allergen data is a legal requirement in many jurisdictions for food service businesses serving known allergic customers.

**Owner Action:**
- [ ] **Approve Option A** — Introduce structured allergen and dietary model
- [ ] **Choose Option B** — Retain free-text only
- [ ] **Other guidance:** ___________

---

### DEC-06 — Phase 11B Reservation Engine Scope and Deposit Policy

**Carried Forward From:** Phase 11A.1 Owner Decisions
**Severity:** HIGH
**Blocking Stage:** 11B.11

**Context:**
The application maintains `restaurant_tables` physical table records but has zero reservation booking infrastructure — no models, no controllers, no routes, no frontend pages. The planned hospitality ecosystem expansion requires reservation capability for advance table bookings, private dining, and event venue holds.

**Available Options:**

| Option | Description | Consequence |
|:---|:---|:---|
| **A (Recommended)** | Build a comprehensive reservation engine with half-open time slots (`start <= t < end`), setup/cleanup buffer times, pessimistic row locking (`SELECT ... FOR UPDATE`), hold expiry timestamps (no background job required), and integration with `DepositService` for deposit collection | Full reservation capability; concurrency-safe; deposit-linked |
| **B** | Implement a simple enquiry/request queue without real-time table availability or concurrency locking | Cannot prevent double-bookings; suitable only for very low volume |
| **C** | Defer reservations entirely until after corporate orders and recurring deliveries are stabilised | Reservation capability pushed beyond Phase 11B |

**Affected Modules:** New reservation models, tables, and routes. Existing `restaurant_tables`, `DepositService`, `CommercialDocumentService`.
**Data Impact:** New tables only. No existing tables modified.

**Owner Action:**
- [ ] **Approve Option A** — Full reservation engine in Phase 11B
- [ ] **Choose Option B** — Simple enquiry queue only
- [ ] **Choose Option C** — Defer reservations
- [ ] **Other guidance:** ___________

**Additional deposit policy decision required (if Option A):**
What is the default reservation deposit percentage?
- [ ] No deposit required for standard reservations
- [ ] Fixed percentage: _____%
- [ ] Variable by reservation type (private dining, full venue, standard table)
- [ ] Owner to configure per reservation category in admin settings

---

### DEC-07 — Scheduled and Recurring Delivery Architecture

**Carried Forward From:** Phase 11A.1 Owner Decisions
**Severity:** MEDIUM
**Blocking Stages:** 11B.8, 11B.10

**Context:**
Corporate lunch programmes and school meal services require automated recurring order generation without risk of duplicate billing. Currently zero recurrence tables, console commands, or queue jobs exist. Manual re-ordering by staff or customers is currently the only option.

**Available Options:**

| Option | Description | Consequence |
|:---|:---|:---|
| **A (Recommended)** | Build a recurring schedule engine using deterministic idempotency keys `(delivery_schedule_id, delivery_date)` to prevent duplicate order generation upon queue job retries. Restaurant approval required before occurrence generation begins. | Unlocks corporate and school meal programmes; safe against retry storms |
| **B** | Defer recurring orders; rely on manual repeat ordering by customers or staff | Corporate and school meal programmes blocked; significant manual overhead for high-volume programmes |

**Affected Modules:** New `meal_plans`, `meal_plan_days`, `meal_plan_occurrences` tables; Laravel console commands / queue jobs; `OrderService`
**Data Impact:** New tables only.
**Queue Dependency:** Recurring order generation requires at least one queue worker process running in production.

**Owner Action:**
- [ ] **Approve Option A** — Implement deterministic recurrence engine
- [ ] **Choose Option B** — Defer recurring orders
- [ ] **Other guidance:** ___________

---

### DEC-08 — Third-Party SMS Provider Selection

**Carried Forward From:** Phase 11A.1 Owner Decisions
**Severity:** MEDIUM
**Blocking Stage:** 11B.5 (phone OTP feature)

**Context:**
Customer phone verification and phone-based password resets currently throw a runtime exception because `UnavailableSmsOtpDelivery` is a placeholder stub. Phone OTP is non-functional in production. All customer accounts requiring phone verification cannot complete registration.

**Available Options:**

| Option | Description | Consequence |
|:---|:---|:---|
| **A (Recommended)** | Hubtel SMS API — widely used in Ghana; GHS-denominated pricing; local delivery rates | Full phone OTP support; Ghanaian number compatibility |
| **B** | Twilio | International pricing; full-featured; higher cost per message in Ghana |
| **C** | Arkesel SMS | Ghanaian-focused provider; competitive local pricing |
| **D** | Disable phone OTP; rely exclusively on email verification | Phone verification blocked permanently; customers without email access cannot register |

**Affected Modules:** `UnavailableSmsOtpDelivery.php` → replaced by production implementation; `SmsOtpDelivery` interface; `.env` configuration (credentials — not to be stored in source or documentation)
**Data Impact:** None.
**Cost Note:** Actual per-message cost and account setup must be agreed before implementation. Credentials must be provided by the owner and stored in `.env` only — never in source or documentation.

**Owner Action:**
- [ ] **Approve Option A** — Hubtel SMS API
- [ ] **Choose Option B** — Twilio
- [ ] **Choose Option C** — Arkesel
- [ ] **Choose Option D** — Disable phone OTP / email only
- [ ] **Other guidance:** ___________

---

### DEC-09 — Phase 11B.1 Formal Documentation

**New in Phase 11B.3**
**Severity:** LOW (documentation gap, no implementation impact)

**Context:**
Backup artefacts from Phase 11B.1 (25 November 2026) exist at `C:\ServBay\backups\special-delicacies\` but no formal `PHASE-11B1-*.md` documentation exists in `docs/`. The backup was performed but not documented.

**Available Options:**

| Option | Description |
|:---|:---|
| **A (Recommended)** | Write formal Phase 11B.1 documentation retrospectively, covering the existing backup artefacts, their integrity status, and the recovery runbook. File as `docs/PHASE-11B1-*.md`. |
| **B** | Accept the undocumented state and proceed with Phase 11B.4 without Phase 11B.1 documentation. |

**Owner Action:**
- [ ] **Approve Option A** — Write Phase 11B.1 documentation
- [ ] **Choose Option B** — Accept undocumented state
- [ ] **Other guidance:** ___________

---

### DEC-10 — Phase 11B.2 Architecture Foundation Document

**New in Phase 11B.3**
**Severity:** LOW (documentation gap, no implementation impact)

**Context:**
Phase 11B.3 planning references "the approved Phase 11B.2 Architecture and Data Foundation," but no Phase 11B.2 documents exist anywhere in the repository. Phase 11B.3 planning has therefore used Phase 11A.1 documents as the authoritative architecture baseline.

**Available Options:**

| Option | Description |
|:---|:---|
| **A (Recommended)** | Formally designate Phase 11A.1 documents (`PHASE-11A1-VERIFIED-ARCHITECTURE.md`, `PHASE-11A1-VERIFIED-DATABASE.md`) as the approved architecture baseline, superseding the absent Phase 11B.2 documents. Record this decision in the completion report. |
| **B** | Commission a separate Phase 11B.2 architecture and data foundation document before Phase 11B.4 begins. |

**Owner Action:**
- [ ] **Approve Option A** — Treat Phase 11A.1 as the authoritative baseline
- [ ] **Choose Option B** — Commission a separate Phase 11B.2 document first
- [ ] **Other guidance:** ___________

---

## 3. DECISION PRIORITISATION

Owner attention is recommended in the following priority order:

| Priority | Decision | Reason |
|:---:|:---:|:---|
| 1 | **DEC-01** | Resolves 42 test failures immediately; enables all subsequent stages |
| 2 | **DEC-03** | Determines whether organisation-to-order link is built in Stage 11B.5 or later |
| 3 | **DEC-02** | Required before Stage 11B.6 (financial architecture); no production data at risk |
| 4 | **DEC-04** | Required before Stage 11B.6 and 11B.7 (catering workflow) |
| 5 | **DEC-08** | Required to enable customer phone verification; can proceed email-only temporarily |
| 6 | **DEC-05** | Required before dietary model, school meals, and kitchen integration |
| 7 | **DEC-06** | Required to scope and begin reservation engine |
| 8 | **DEC-07** | Required before recurring delivery and school meal scheduling |
| 9 | **DEC-09** | Documentation gap; low urgency |
| 10 | **DEC-10** | Documentation gap; low urgency |

---

*Document: `docs/PHASE-11B3-OWNER-DECISION-REGISTER.md`*
*Phase: 11B.3 — Planning and Owner Authorisation*
*Next: See `PHASE-11B3-TESTING-AND-ACCEPTANCE-STRATEGY.md`*
