# Phase 14 — School Accounts, Menus and Dietary Management

**Status:** P14.1 design approved. P14.2 (school account foundation) and P14.3 (meal groups, students and dietary records) implemented.
**Classification:** **APPROVED — P14.3 delivered on the safe defaults for D13 and D14.** Remaining owner decisions D1–D12 still gate the later sub-phases (see §16).
**Scope guard:** Phase 14 extends the existing platform. No parallel ordering, kitchen, financial or authentication system is introduced. Phase 12 catering and Phase 13 corporate meals are preserved unchanged.

---

## 1. Purpose and scope

Schools need to coordinate recurring meal programmes: several hundred covers a day, fixed service dates, mixed dietary requirements, and food-safety obligations that ordinary consumer orders never carry. Phase 14 adds that capability on top of what already exists:

- **Accounts** — a school is an `Organisation` of type `school`, with school-specific profile data, delivery locations and representatives.
- **Requirements** — school-wide dietary rules plus, where the school needs it, individual student dietary and allergy records.
- **Menus** — restaurant-published school weekly menus, reusing the Phase 13 weekly-menu architecture.
- **Orders** — school meal quantities per service date and delivery location, with optional internal approval.
- **Fulfilment** — one delivery occurrence per actual delivery, priced through the existing delivery-zone fees.
- **Kitchen** — production visibility that carries allergy warnings and separate preparation/packaging instructions through to preparation.
- **Commercial** — quotations, invoices, payment schedules, allocations and credit through the existing Stage 4A/4B/4C and commercial-document services.

Out of scope: Phase 15 reservations, public website redesign, any new payment gateway, any new business rule not approved by the owner.

---

## 2. Existing architecture findings

### 2.1 Organisation and membership (Phase 11B.5 / 11B.6)

| Concern | Existing implementation | Reuse for Phase 14 |
| --- | --- | --- |
| Organisation record | `App\Models\Organisation` — `reference`, `owner_customer_id`, `name`, `type`, `description`, `business_email`, `business_phone`, `address`, `status`, `requires_order_approval`, `approval_policy_updated_by/at` | Reuse as the school account. `TYPE_SCHOOL` already exists and is already accepted by `OrganisationController` validation. |
| Classification | `Organisation::TYPES = [corporate, school]` (Phase 11B.5) | No new classification needed. School-specific data lives in a 1:1 profile table, not in new organisation columns, so corporate behaviour is untouched. |
| Membership | `OrganisationMembership` — `role` (`owner`, `administrator`, `manager`, `member`), `status` (`pending`, `active`, `suspended`, `removed`), `invited_by`, `joined_at`, `approved_at` | Reuse. School roles are added as additional role constants, valid only on school organisations. |
| Fine-grained grant | `OrganisationMembershipPermission` (`financials.view`) | Reuse unchanged for school financial visibility. |
| Authorisation | `App\Services\OrganisationAuthorization` — role→permission map, suspended-organisation rules; `EnsureOrganisationPermission` middleware resolves `{organisation}` and returns 404 for non-members | Reuse. Extended with a school permission map selected by organisation type. |
| Invitations | `OrganisationInvitationController` (invite, inbox, accept, cancel) | Reuse for representatives, with school-role validation added. |
| Audit | `CustomerAuditLog` (organisation-scoped, actor = customer) and `AdminAuditLog` via `AuditService` (staff) | Reuse for account, representative, location, dietary and order events. |

**Finding:** the organisation model already accommodates schools. No duplicate organisation system is introduced.

### 2.2 Customer identity (Phase 11B.5, Stage 4B)

`Customer` holds `name`, `email`, `phone`, `password`, `is_active`, verification timestamps and `archived_at`. Representatives are ordinary customers with a membership. Student records are **not** customers — no login, no identity, no password, no email.

### 2.3 Menu and weekly-menu (Phase 13)

- `MenuItem` / `MenuCategory` — restaurant menu catalogue.
- `WeeklyMenu` — publication wrapper: `week_start`, `week_end`, `status` (draft/published/archived), `visibility` (`all_corporate` / specific organisations), `order_cutoff_at`, `published_at`.
- `weekly_menu_organisations` — explicit per-organisation targeting.
- `WeeklyMenuItem` — snapshots name, description, image, `unit_price`, `available_days`, `is_enabled`, `position`.
- `WeeklyMenuService` + `WeeklyMenuPresenter` — create/update/publish/archive and read models.

**Finding:** the weekly menu is programme-agnostic apart from its `visibility` vocabulary and the fact that only corporate organisations are currently offered it. Phase 14 reuses the same tables with an additive programme/visibility extension rather than a second menu system.

### 2.4 Ordering, approval and fulfilment (Phase 13)

- `CorporateMealOrder` — organisation-scoped intake: status, approval requirement, fulfilment method, delivery zone/address, totals, `idempotency_key` (duplicate-submission protection), order/quotation/invoice links.
- `CorporateMealOrderDay` — **the delivery occurrence record**: service date, fulfilment method, delivery zone, delivery address, delivery fee, `occurrence_key` unique per order. Phase 13's remediation established "one row per actual delivery occurrence", which is exactly what §8 of this phase requires.
- `CorporateMealOrderItem` — meal line with quantity, unit price, optional recipient name/phone, notes.
- `CorporateMealOrderEvent` — status/action history.
- `CorporateMealOrderService` (763 lines) — submit, approve, reject, cancel, invoice; converts an approved intake record into an ordinary `Order`.

**Finding:** the corporate order intake is the right template, but it is corporate-shaped (recipients, no dietary model, no class/group allocation). Phase 14 introduces school-specific intake tables that follow the same conventions and reuse the same downstream order/commercial services. It does not alter the corporate tables.

### 2.5 Delivery (Phase 8, Phase 13)

`DeliveryZone` (`delivery_fee`, `is_active`), `Order.delivery_zone_id` + pickup/delivery fee tracking, delivery dashboards. No distance or pricing formula exists — the fee is the zone's stored fee.

### 2.6 Kitchen and production (Phase 7, Phase 12)

Kitchen staff work from `orders`/`order_items` status flow and the catering production page (`AdminCateringProductionPage`, `CateringFulfilmentService`). There is no separate kitchen application to replace.

### 2.7 Commercial and financial (Stage 4A/4B/4C, Phase 12/13)

- `CommercialDocument` (+ lines, payment schedules, history, `corporate_meal_order_id`, `corporate_revision`, `catering_request_id`).
- `CommercialDocumentService`, `CommercialDocumentScheduleService`, `CorporateQuotationService`, `CateringQuotationService`.
- `PaymentTransaction`, `PaymentAllocationService`, `CustomerCreditService`, `CustomerCreditLedgerEntry`, `DepositService`, refunds, credit notes and reversals.
- Invoice payer may be the organisation when an organisation credit allocation applies (Phase 13 remediation).

**Finding:** no school-specific invoicing is required. Schools use the same documents, schedules, allocations and credit, linked through a new `school_meal_order_id` column.

### 2.8 Dietary capability (current state)

Nothing exists. `OrderItem.notes` and `CorporateMealOrderItem.notes` are free text. There is no allergy model, no dietary change history, no kitchen allergy warning. Phase 14 builds this from scratch, but stores it as its own additive domain.

---

## 3. School account model

A school **is** an `Organisation` with `type = 'school'`. School-specific data is 1:1 in `school_profiles`:

| Field | Purpose |
| --- | --- |
| `organisation_id` (unique, FK, cascade) | Owner of the profile |
| `registration_reference` | School identification/registration number where available (optional) |
| `student_population` | Approximate headcount, used for planning only |
| `meal_coordinator_name/email/phone` | Operational contact (may differ from the account owner) |
| `meal_service_notes` | Service arrangements, serving window, supervision notes |
| `packaging_instructions` | School-wide packaging/labelling requirements |
| `operational_preferences` (JSON) | Additive key/value preferences without schema churn |
| timestamps | — |

Delivery locations are a separate table (§9) because a school routinely has more than one (junior block, senior block, annex).

### 3.1 School roles

Added to `OrganisationMembership` as constants, valid **only** on school organisations:

| Role | Intent | Key permissions |
| --- | --- | --- |
| `owner` (existing) | School account owner | Full school set |
| `school_administrator` | Runs the account | Profile, locations, representatives, students, dietary, orders, menus, documents |
| `meal_coordinator` | Day-to-day meal operations | Profile, locations, students, dietary, orders (place/view), menus, documents — **not** representative management |
| `school_representative` | Read-only oversight | Menus, orders (view), students (view), dietary (view), documents |

`OrganisationAuthorization` selects the school map when `organisation.type === 'school'`, falling back to the existing corporate map when a role is not a school role (so an organisation reclassified from corporate to school keeps working). Corporate organisations cannot hold school roles: representative creation and role changes validate the pair.

`financials.view` keeps its Phase 11B.6 semantics: explicit grant only, never implied by role.

---

## 4. Student and meal-group data model (P14.3)

Data minimisation is the governing rule. Three tiers:

1. **School-wide** (`school_dietary_requirements`) — no student record at all. Vegetarian share, general restrictions, preparation and packaging rules, per school.
2. **Meal group** (`school_meal_groups`) — a class, grade or other grouping with a headcount and optional group-level dietary requirement. No named children.
3. **Individual student** (`school_students`) — **only where the school needs individual dietary tracking**. Fields: `school_reference` (school's own ID), `display_label` (initials or first name + class — never a full legal name by default), `meal_group_id`, `grade_level`, `is_active`.

Individual dietary records (`school_student_dietary_requirements`) carry: `restriction_type` (`allergy` | `intolerance` | `preference` | `religious` | `medical`), `allergen` (controlled vocabulary where possible), `ingredients_to_avoid`, `preparation_instructions`, `packaging_instructions`, `cross_contact_instructions`, `severity` (`safety_critical` | `advisory`), `notes`.

**Allergy is structurally distinct from preference** — a dedicated `restriction_type` plus `severity`, never a boolean or a note field.

Deliberately not collected: date of birth, gender, address, guardian contact, medical records, photographs, national ID. Any future need is an owner decision (§16).

---

## 5. Dietary and food-safety management (P14.3, P14.6)

### 5.1 School-wide requirements

`school_dietary_requirements`: `requirement_type` (`vegetarian` | `restriction` | `preference` | `preparation` | `packaging` | `labelling`), `description`, `instructions`, `is_active`, `effective_from`.

### 5.2 Individual requirements

As §4. `severity = safety_critical` renders as an allergy warning; `advisory` renders as a preference. The kitchen UI must never merge them into one list (§5.3).

### 5.3 Kitchen safety instructions

`school_order_item_dietary_instructions` snapshots the applicable instructions **onto the order line at submission** — the same principle Phase 13 used for weekly-menu prices. A later edit to a student's record cannot rewrite an already-submitted order, and an order line always carries the instructions that were true when the school submitted it.

Kitchen production reads these snapshots. Order lines that carry `safety_critical` instructions are surfaced as a distinct warning block with: allergen, separate preparation, separate packaging, cross-contact prevention, and an individual meal identifier (student `display_label` or group label).

**The application never asserts that a meal is allergy-safe.** Every warning surface carries the standing statement that the kitchen must verify ingredients and preparation. The system communicates instructions; it does not certify food safety.

### 5.4 Dietary change history

`school_dietary_change_log`: `organisation_id`, `subject_type` (`student` | `group` | `school`), `subject_id`, `actor_customer_id` (school) or `actor_user_id` (staff), `action` (`created` | `updated` | `deactivated` | `reactivated`), `changed_fields` (JSON old/new), `affects_submitted_orders` (boolean), `created_at`.

`affects_submitted_orders` is computed at write time: true when the subject already has instructions snapshotted onto an order that has not completed fulfilment. The UI surfaces "this change does not alter orders already submitted" so the school knows to contact the restaurant for an in-flight change.

---

## 6. School weekly menus (P14.4)

Reuse `weekly_menus` / `weekly_menu_items` verbatim. Additive changes only:

- `weekly_menus.programme` (`corporate` | `school`) defaulting to `corporate`, so every existing row keeps its current meaning.
- `weekly_menus.visibility` gains `all_schools` and `selected_schools` alongside `all_corporate` / `selected_organisations`.
- Menu-level fields required by §6: `service_dates` (JSON list of dates, derived from `week_start`/`week_end` but explicit), `publication_notes`.
- `weekly_menu_items` gains `ingredients` (text), `capacity` (nullable integer), `dietary_tags` (JSON: vegetarian, contains-nuts, …) so a school can filter and the kitchen can pre-plan.

Rules: a school user only ever sees `status = published` menus whose programme is `school` and whose targeting includes their organisation. Unpublished menus are never returned by any school-facing endpoint (enforced in the query, not the UI). Publication deadlines remain an owner decision (§16) — the `order_cutoff_at` field exists and is honoured when set, but no default deadline is invented.

---

## 7. School meal order workflow (P14.5)

`school_meal_orders` mirrors the accepted corporate intake shape:

- identity: `reference`, `organisation_id`, `weekly_menu_id`, `submitted_by_customer_id`, `status`
- approval: `approval_required`, `approved_by_customer_id`, `approved_at`, `rejected_by_customer_id`, `rejection_reason`
- commercial: `subtotal`, `delivery_fee`, `total`, `currency`, `order_id`, `quotation_id`, `invoice_id`
- control: `idempotency_key` (unique), `assigned_staff_id`, `notes`, `internal_notes`

`school_meal_order_days` = **delivery occurrence** rows: `service_date`, `fulfilment_method` (`delivery` | `collection`), `school_delivery_location_id`, `delivery_zone_id`, `delivery_address`, `delivery_fee`, `delivery_instructions`, `occurrence_key` (unique per order, same construction as Phase 13), `status`.

`school_meal_order_items`: `weekly_menu_item_id`, `menu_item_id`, `item_name`, `unit_price`, `quantity`, `line_total`, `meal_group_id`, `dietary_profile` (`standard` | `vegetarian` | `allergy_specific` | `custom`), `notes`, `position`.

`school_meal_order_item_dietary_instructions`: the frozen snapshot described in §5.3.

Validation on submit: every ordered item must be enabled on the order's weekly menu and available on that service date (`available_days`), quantities ≥ 1 and within `capacity` when set, service dates inside the menu week, the delivery location must belong to the school, and the delivery zone must be active. Submission is one transaction with `lockForUpdate` on the menu and a unique `idempotency_key`, so a double click or retried request cannot create a second order.

Approval reuses `organisations.requires_order_approval` and the Phase 13 rule that the approver is a different person from the submitter. Schools are never assumed to share one policy.

---

## 8. Approval requirements

- `requires_order_approval = false` → the order is accepted immediately (`status = submitted`).
- `requires_order_approval = true` → `status = pending_approval`; a holder of `orders.approve` other than the submitter approves or rejects.
- Staff (`school_orders.approve`) may record a restaurant-side decision, as in Phase 13.

---

## 9. Delivery and collection integration (P14.6)

`school_delivery_locations` (P14.2): `organisation_id`, `label`, `contact_name`, `contact_phone`, `address_line`, `area`, `city`, `region`, `delivery_zone_id`, `delivery_instructions`, `is_default`, `is_active`.

- One school may hold many locations; the order selects a location per service date.
- The delivery fee comes from the selected `DeliveryZone.delivery_fee` — **no fee, distance formula or zone is invented**. If a school's area has no zone, staff assign one; the API rejects a delivery occurrence without an active zone rather than guessing a fee.
- One charge per **actual delivery occurrence** (Phase 13 principle preserved): a school receiving two drops on the same date gets two day-rows, each with its own zone fee, and the totals sum them.
- Collection occurrences carry a zero fee and the school's collection arrangement in `delivery_instructions`.

---

## 10. Kitchen production integration (P14.6)

No new application. A `school` programme tab is added to the existing production surface, reading school orders by service date:

- school, service date, delivery location, fulfilment status
- required quantities per meal, with class/group allocation breakdown
- **dietary warning block**, safety-critical first, each with student/group identifier, allergen, separate preparation, separate packaging and cross-contact instruction
- packaging and labelling requirements from the school profile
- delivery/collection details and dispatch status

Consolidation rule: aggregate quantities are computed **for display only**. They are always rendered beside their dietary breakdown, and a line carrying a safety-critical instruction is never merged into a plain quantity total. Kitchen users receive `school_orders.production.view` only — no financial or student-record permission.

---

## 11. Commercial and payment integration (P14.7)

- Quotation: `CommercialDocument` type `quotation`, linked by `school_meal_order_id`, revisions numbered like corporate (`school_revision`). Issued revisions are never overwritten.
- Invoice: type `invoice`, lines per meal plus per-occurrence delivery lines (Phase 13 breakdown behaviour), payment schedule via `CommercialDocumentScheduleService`.
- Deposits, partial payments, allocations, credit, outstanding balance: existing `PaymentAllocationService`, `CustomerCreditService`, `DepositService`, `CustomerFinancialOverviewService`. Organisation credit is applied against the organisation as payer.
- Nothing is priced by Phase 14. Prices come from the published weekly menu's `unit_price` and the zone fee; payment terms, deposit percentages and credit limits remain owner decisions (§16).

---

## 12. Permission design

### 12.1 Staff (RBAC)

| Slug | Purpose | Granted to |
| --- | --- | --- |
| `school_accounts.view` | List and inspect school accounts | admin, super-admin |
| `school_accounts.manage` | Create, edit, suspend school accounts and their locations | admin, super-admin |
| `school_representatives.manage` | Add, re-role and suspend school representatives | admin, super-admin |
| `school_orders.view` (P14.5) | View school meal orders | admin, super-admin, kitchen (view only) |
| `school_orders.manage` (P14.5) | Plan, invoice, adjust school orders | admin, super-admin |
| `school_orders.approve` (P14.5) | Record restaurant-side decisions | admin, super-admin |
| `school_orders.production.view` (P14.6) | Kitchen production surface, dietary warnings | kitchen-staff |

Kitchen staff receive **only** `school_orders.production.view` (and the existing `weekly_menus.view`). No financial or student-record permission is granted to kitchen roles.

### 12.2 School-side organisation permissions

`view`, `profile.update`, `locations.manage`, `members.view`, `members.manage`, `members.roles.manage`, `students.view`, `students.manage`, `dietary.view`, `dietary.manage`, `orders.view`, `orders.place`, `orders.approve`, `weekly_menus.view`, `documents.view`, `documents.accept`, `financials.view` (explicit grant).

Isolation: every school endpoint resolves `{organisation}` through `EnsureOrganisationPermission`, which returns 404 for non-members. No school endpoint accepts an organisation id in the body. Student and dietary data is never exposed on a public or order-tracking route.

---

## 13. Data protection and audit controls

- Student records hold the minimum identifying data (§4); no contact details, no credentials.
- All school-scoped reads are organisation-filtered server-side; the frontend never gates access.
- Dietary changes write `school_dietary_change_log` with actor, subject, before/after and the `affects_submitted_orders` flag.
- Account, representative and location changes write `CustomerAuditLog` (school actor) or `AdminAuditLog` (staff actor).
- Order submission freezes dietary instructions onto the order line, so preparation history is immutable.
- Retention period for student records is an owner decision (§16); until then records are deactivated, never hard-deleted by the school.

---

## 14. Proposed additive migrations

| # | Migration | Sub-phase |
| --- | --- | --- |
| 1 | `create_school_profile_tables` — `school_profiles`, `school_delivery_locations` | P14.2 |
| 2 | `add_school_account_permissions` — staff slugs above | P14.2 |
| 3 | `create_school_student_and_dietary_tables` — `school_meal_groups`, `school_students`, `school_dietary_requirements`, `school_student_dietary_requirements`, `school_dietary_change_log` | P14.3 |
| 4 | `add_school_programme_to_weekly_menus` — `programme`, `service_dates`, `publication_notes`, item `ingredients`, `capacity`, `dietary_tags` | P14.4 |
| 5 | `create_school_meal_order_tables` — orders, days (occurrences), items, item dietary snapshots, events | P14.5 |
| 6 | `add_school_order_permissions` — `school_orders.*` | P14.5 |
| 7 | `add_school_links_to_commercial_documents` — `school_meal_order_id`, `school_revision` | P14.7 |

All are additive: no existing column is dropped, retyped or repurposed; every new column is nullable or carries a default that preserves current behaviour. MySQL 8.4 compatible (explicit index names, composite indexes instead of partial indexes, `restrictOnDelete` on financial references).

---

## 15. Test strategy

| Layer | Coverage |
| --- | --- |
| Backend feature (SQLite, isolated) | School account creation/update, representative roles, type/role compatibility, delivery locations, isolation between schools, permission denials, audit entries |
| MySQL parity | Migrations run forward and roll back on a disposable MySQL 8.4 database (`MigrationRollbackVerificationTest` pattern); unique/index behaviour verified |
| Authorisation | Every school endpoint: member of school A cannot read or write school B (404), role without permission (403) |
| Dietary safety (P14.3/P14.6) | Allergy vs preference separation, snapshot immutability after a later edit, change log `affects_submitted_orders`, kitchen payload never merges safety-critical lines |
| Orders (P14.5) | Availability validation, capacity, date window, duplicate submission (`idempotency_key`), concurrency (parallel submits), approval by a different person |
| Commercial (P14.7) | Quotation revision, invoice per-occurrence delivery lines, allocation and credit application |
| Frontend | Component/route rendering, role-gated navigation, responsive sweep at 675px / 768px / 1280px, light/dark/system theme |
| Browser acceptance | School portal, admin school management, kitchen production surface driven end to end |

Tests use only disposable databases. The protected `special_delicacies_db` is never touched.

---

## 16. Missing business rules (owner decisions)

| # | Rule | Why it matters | Safe default until approved |
| --- | --- | --- | --- |
| D1 | School meal prices | Financial | Use the published weekly menu `unit_price`; no school-specific price list |
| D2 | Minimum order quantity | Operational | None enforced (accept any quantity ≥ 1) |
| D3 | Minimum order lead time | Operational | Honour `order_cutoff_at` when set; no implicit lead time |
| D4 | Menu publication deadline | Operational | Staff publish manually; no deadline enforced |
| D5 | Order modification cutoff | Operational | Submitted orders are immutable; changes require cancel + resubmit |
| D6 | School payment terms | Financial | Existing commercial-document terms; no school-specific terms |
| D7 | Deposit percentage | Financial | Deposits only where staff configure a payment schedule |
| D8 | Credit limit | Financial | Existing customer/organisation credit controls only |
| D9 | Delivery schedule / windows | Operational | School states the service date and location; no window promised |
| D10 | Delivery rates | Financial | Existing `DeliveryZone.delivery_fee` only |
| D11 | Cancellation policy | Financial/operational | Existing order cancellation behaviour |
| D12 | Allergy certification | Food safety | None. The system never certifies allergy safety; it communicates instructions |
| D13 | Student-data retention | Privacy | Deactivate, never delete; no automatic purge |
| D14 | Who may edit student dietary records | Privacy/authorisation | `students.manage` / `dietary.manage` holders only |

Implementation stops before any behaviour that depends on D1–D11 and D13.

---

## 17. Dependencies on Phase 12 and Phase 13

| Dependency | Use |
| --- | --- |
| Phase 12 `CommercialDocument` + `CateringQuotationService` patterns | Quotation lifecycle for bespoke school orders |
| Phase 12 production page and fulfilment service patterns | Kitchen production surface |
| Phase 13 `WeeklyMenu` + `WeeklyMenuService` | School weekly menus (programme extension, not a copy) |
| Phase 13 `CorporateMealOrder` shape and `occurrence_key` | School order intake and delivery occurrences |
| Phase 13 organisation approval policy | School approval requirement |
| Phase 13 quotation/invoice linking (`corporate_meal_order_id`, revisions) | School equivalents |
| Phase 13 delivery-fee breakdown in invoice lines | School per-occurrence delivery lines |

Phase 13 is merged on `main` (PR #22 merged at `eeddb4b`). Phase 14 builds on it without modifying its tables or services.

---

## 18. Implementation sequence and risks

| Sub-phase | Content | Risk |
| --- | --- | --- |
| P14.2 | School profile, delivery locations, representatives, permissions, staff + school interfaces | Low. Additive tables, existing organisation reused |
| P14.3 | Meal groups, students, dietary/allergy records, change log | Medium. Data protection wording and data-minimisation decisions |
| P14.4 | Weekly-menu programme extension and school menu access | Low–medium. Must not alter corporate menu visibility |
| P14.5 | School order intake, quantities, allocations, approvals | High. Concurrency, idempotency, availability validation |
| P14.6 | Delivery occurrences and kitchen dietary surface | High. Food-safety presentation; no safety claims |
| P14.7 | Quotation/invoice/payment linking | Medium. Must reuse services without a parallel financial path |
| P14.8 | Full test and regression sweep | — |

**Primary risks:** (1) dietary instructions drifting from what the kitchen prepared — mitigated by snapshotting at submission; (2) school data leakage across accounts — mitigated by the existing organisation middleware plus per-endpoint tests; (3) scope creep into a parallel financial or kitchen system — mitigated by reusing Phase 12/13 services; (4) inventing business rules — mitigated by the §16 register and stopping before D1–D11/D13 behaviour.

---

## 19. Required initial report

1. **Existing school-related functionality** — `Organisation::TYPE_SCHOOL` exists (Phase 11B.5) and can be created/updated through the customer API, but carries no school-specific data, roles, menus or orders.
2. **Reusable organisation and membership architecture** — `Organisation`, `OrganisationMembership`, `OrganisationMembershipPermission`, `OrganisationAuthorization`, `EnsureOrganisationPermission`, invitations, `CustomerAuditLog`.
3. **Reusable menu and weekly-order architecture** — `WeeklyMenu`, `WeeklyMenuItem`, `WeeklyMenuService`, `weekly_menu_organisations`; `CorporateMealOrder`/`Day`/`Item`/`Event` as the intake template.
4. **Student and meal-group design** — three tiers (school-wide, group, individual) with data minimisation; individual records optional.
5. **Dietary and allergy safety design** — typed restrictions with `severity`, structural separation of allergy from preference, immutable per-order snapshots, change log with `affects_submitted_orders`, no safety certification.
6. **Kitchen production integration** — existing production surface extended with a school programme view; safety-critical lines never consolidated away; kitchen permission limited to production view.
7. **Delivery and collection integration** — `school_delivery_locations` plus one row per actual delivery occurrence, priced by the existing `DeliveryZone` fee.
8. **Commercial and payment integration** — existing commercial documents, schedules, allocations, credit and deposits, linked by `school_meal_order_id`.
9. **Required permissions** — staff `school_accounts.*`, `school_representatives.manage`, `school_orders.*`; school roles `school_administrator`, `meal_coordinator`, `school_representative` on top of the existing owner.
10. **Proposed migrations** — seven additive migrations (§14).
11. **Test strategy** — §15.
12. **Missing business decisions** — §16, D1–D14.
13. **Phase 12 / Phase 13 dependencies** — §17.
14. **Implementation sequence and risks** — §18.

**Classification: CONDITIONALLY READY — OWNER DECISIONS REQUIRED.**

P14.2 is implemented below because the account foundation depends on no unapproved business rule. P14.3 onward waits for owner approval of this design and of D1–D11 and D13.
