# Phase 26 — Discovery and Design

Contracts, Subscriptions and Recurring Meal Services.

This document records the **actual** repository and application state inspected
before any Phase 26 source was written, the capabilities that already exist, and
the design that extends them without creating a second contract, order,
accounting or meal-production system.

---

## 1. Mandatory starting gate — repository inspection

All values were read from the repository, not assumed.

| Item | Finding |
| --- | --- |
| Current branch | `recurring-meal-services` |
| HEAD at start | `ea51f07` — *Merge pull request #42 from sgilberts/financial-management-enhancements* |
| Working tree | Clean before Phase 26 work began |
| Latest Phase 25 implementation commit | `d9550c5` — *Implement advanced financial management module Phase 25* |
| Latest Phase 25 documentation commit | `eb642c9` — *Complete Phase 25 documentation and testing* |
| Post-Phase-25 remediation | Delivered on the merged `main` line through PR #42; `main` is at the same merge commit |
| `main` / remote | `origin/main` = `ea51f07`; the working branch was created from it for Phase 26 |
| Existing feature branches | `main`, `recurring-meal-services` (this phase). No `phase-26-contracts-recurring-meals` branch existed. |
| Merged pull requests | #40 (Phase 24), #41 (milestone ordering), #42 (Phase 25 + remediation) |

**Feature-branch note.** The dedicated Phase 26 branch in this workspace is
`recurring-meal-services`, created for this phase from the Phase 25 merge. The
platform manages this branch and pushes every turn to it; a second branch would
split the same work and is not created here. No history was reset, rebased,
force-pushed or rewritten, and no untracked work was discarded.

---

## 2. Previous-phase dependencies — verified in source

| Phase | Capability relied on | Evidence in the repository | Used by Phase 26 for |
| --- | --- | --- | --- |
| 11B.5 / 13 | Customer identity, organisations, memberships | `organisations`, `organisation_memberships`, `OrganisationAuthorization` | Contract owner, organisation scoping, representative access |
| 13 | Corporate weekly meal orders | `CorporateMealOrderService`, `corporate_meal_orders*` | Precedent for occurrence → ordinary order creation |
| 14 | School accounts, delivery locations, dietary | `school_delivery_locations`, `SchoolDietaryResolver` | School contracts, campus locations, dietary preservation |
| 16 | Commercial documents, quotations, invoices | `CommercialDocument`, `PaymentAllocationService` | Invoice history on a contract, canonical outstanding balance |
| 17 | Production and fulfilment | `ProductionJobService::attemptSyncFromOrder()` | Generated orders enter the existing kitchen pipeline |
| 18 | Notifications, tracking, Reverb | `NotificationService`, `TrackingTimeline` | Contract/occurrence events recorded; no new channel invented |
| 19 | Management reporting | `ReportingController`, `ReportPeriod` | Contract reporting fields exposed through existing registers |
| 20 | CRM, loyalty, vouchers | `crm`, `loyalty_*` tables | Not extended |
| 21 | Inventory and procurement | `stock_*`, `supplier_*` | Not extended; occurrence orders inherit existing production requirements |
| 22 | Recipes and ingredient requirements | `IngredientRequirementRun` | Occurrence orders flow through the existing requirement engine |
| 23 | Kitchen Display System | `ProductionBatch`, `ProductionJob`, `KitchenController` | Generated orders appear in KDS through production jobs |
| 24 | Fleet, dispatch, delivery | `DeliveryVehicle`, `DeliveryAssignmentEvent` | Occurrence delivery orders use existing dispatch |
| 25 | Financial management | `FinancialCategory`, `CostCentre`, `CustomerCreditLimit`, `ReceivablesService`, `PaymentAllocationService` | Contract financial visibility and canonical balances |

No Phase 26 capability duplicates any of the above. The only new tables are
contracts, contract locations, contract events, contract amendments, recurring
plans, plan events, occurrences and occurrence events.

---

## 3. Existing conventions preserved

- **Backend** — Laravel 13, PHP 8.4, `#[Fillable]` model attributes, service
  classes under `app/Services`, controllers under
  `app/Http/Controllers/Api/V1`, permission middleware `permission:<slug>`,
  `{ success, data, meta }` response shape, `AuditService::log()` for every
  mutation, domain-rule exceptions rendered as HTTP 422.
- **Frontend** — React 19 + TypeScript + Vite + Tailwind, the shared
  `InventoryUi`/`FinanceUi` component kit, CSS-variable theme tokens (light,
  dark, system), permission-aware navigation and `ProtectedRoute`.
- **Database** — MySQL 8.4; additive migrations only; short explicit constraint
  names where MySQL's 64-character identifier limit applies.
- **Testing** — PHPUnit with `RefreshDatabase`, in-memory SQLite by default, the
  protected-database guard in `Tests\TestCase` untouched.

---

## 4. Design

### 4.1 Records

```
organisations (existing)
   └── service_contracts
         ├── service_contract_locations      (campus / office / delivery point)
         ├── service_contract_events         (append-only lifecycle history)
         ├── service_contract_amendments     (versioned, effective-dated)
         └── recurring_service_plans
               ├── recurring_service_plan_events
               └── recurring_service_occurrences
                     ├── recurring_service_occurrence_events (incl. quantity history)
                     ├── orders (existing)   ← one ordinary order per occurrence
                     └── production_jobs (existing, via ProductionJobService)
```

### 4.2 Contract

A contract is the agreement with an **existing** organisation. It records the
type (corporate, school, catering, other), duration, billing frequency, price
basis, payment terms, service scope, dietary requirements, service-level
commitments, primary contact and one or more service locations. Contract-level
pricing is agreed on the plan, never by overwriting a menu price.

### 4.3 Recurring plan

A plan belongs to exactly one contract and defines the meal, the menu item, the
agreed unit price, the default/minimum/maximum quantity, the schedule
(frequency, service days or explicit dates, excluded dates), the confirmation
cut-off and its own billing frequency. A contract may hold several plans
(breakfast and lunch, multiple campuses, different dietary arrangements).

### 4.4 Occurrence — the idempotency boundary

Each planned service event is a `recurring_service_occurrences` row with:

- a deterministic `occurrence_key` = `P{plan}|{date}|L{location}|{meal}`,
- a **unique index** on that key,
- a frozen price snapshot (`unit_price`, `price_version`, `currency`),
- a frozen quantity plan (`planned_quantity`) and its own confirmation fields,
- links to the generated order and production job.

Generation runs inside a transaction with `lockForUpdate` on the key and catches
the unique-constraint race, so a repeated or concurrent scheduler run can never
duplicate an occurrence. Order generation uses both the occurrence's `order_id`
and an `orders.idempotency_key` of `occ-<sha1(occurrence_key)>`, so repeated
requests return the existing order.

### 4.5 Order generation

A confirmed occurrence becomes **one ordinary `orders` row** (plus items and
status history) exactly like the Phase 13 corporate intake: organisation
ownership, contract price snapshot, dietary notes, pickup or delivery based on
the contract location. The order is then handed to
`ProductionJobService::attemptSyncFromOrder()`, so the existing kitchen,
packaging and dispatch workflow picks it up. Phase 26 does not introduce a
second order, production or delivery status system.

### 4.6 Lifecycles

Contract: `draft → submitted → approved → active → suspended → active`,
`active → expired`, and `→ terminated` from any live state. Amendments are
proposed and decided by a different person, carry an effective date, bump the
plan version and never rewrite an existing occurrence or invoice.

Plan: `draft → active → paused → active`, `→ completed`, `→ terminated`.

Occurrence `operational_status` is a **generation** state only
(`scheduled`, `confirmed`, `order_generated`, `cancelled`, `missed`,
`exception`). Fulfilment progress is read from the linked order and production
job.

---

## 5. Out of scope for this iteration

- Automatic invoice raising and automatic customer charging (existing
  commercial-document workflow remains authoritative).
- Signed-document storage and electronic signatures.
- Statutory performance targets or guaranteed delivery windows.
- Holiday calendars (excluded dates are recorded per plan).
- Any second ledger, payment table or refund path.
