# Phase 26 — Implementation Plan

Execution plan for Contracts, Subscriptions and Recurring Meal Services. Each
step records the deliverable and its status in this iteration.

---

## Step 0 — Starting gate

| Task | Deliverable | Status |
| --- | --- | --- |
| Repository and branch inspection | Recorded in `PHASE-26-DISCOVERY-AND-DESIGN.md` §1 | DONE |
| Previous-phase dependency verification | Recorded in §2 and `PHASE-26-DEPENDENCY-REGISTER.md` | DONE |
| Protected-database guard | Existing `Tests\TestCase` protected list left intact; tests run on in-memory SQLite | DONE |

## Step 1 — Discovery and owner decisions

| Task | Deliverable | Status |
| --- | --- | --- |
| Discovery and design | `docs/PHASE-26-DISCOVERY-AND-DESIGN.md` | DONE |
| Owner decision register (D26-01…D26-19) | `docs/PHASE-26-OWNER-DECISIONS.md` | DONE |
| Dependency register | `docs/PHASE-26-DEPENDENCY-REGISTER.md` | DONE |
| Implementation plan | this document | DONE |

## Step 2 — Additive schema

| Task | Deliverable | Status |
| --- | --- | --- |
| Contract, location, event, amendment tables | `2026_12_09_000001_create_phase_26_contract_tables.php` | DONE |
| Plan, plan event, occurrence, occurrence event tables | same migration | DONE |
| Unique `occurrence_key` and short constraint names | same migration | DONE |
| Phase 26 permissions | `2026_12_09_000002_add_phase_26_contract_permissions.php` | DONE |

No existing table is altered; no historical row is rewritten.

## Step 3 — Domain models

| Model | Purpose | Status |
| --- | --- | --- |
| `ServiceContract` | Agreement, lifecycle constants, transitions | DONE |
| `ServiceContractLocation` | Campus / office / delivery point | DONE |
| `ServiceContractEvent` | Append-only lifecycle history | DONE |
| `ServiceContractAmendment` | Versioned, effective-dated changes | DONE |
| `RecurringServicePlan` | Meal, price, schedule, quantity rules | DONE |
| `RecurringServicePlanEvent` | Plan history | DONE |
| `RecurringServiceOccurrence` | Idempotent service event + snapshots | DONE |
| `RecurringServiceOccurrenceEvent` | Quantity and status history | DONE |

## Step 4 — Services

| Service | Responsibility | Status |
| --- | --- | --- |
| `ServiceContractService` | Register, create/update, transitions, renewal, amendments, detail with canonical balances | DONE |
| `RecurringPlanService` | Plan CRUD, validation, lifecycle | DONE |
| `RecurringScheduleService` | Idempotent occurrence generation, quantity confirmation, cancellation, occurrence listing | DONE |
| `OccurrenceOrderService` | Occurrence → ordinary order, idempotent, hands off to production | DONE |
| `ReferenceSequence` | Sequential references (CTR-, RSP-, OCC-) | DONE |

## Step 5 — API

| Area | Endpoints | Status |
| --- | --- | --- |
| Contracts | `GET/POST /admin/contracts`, `GET/PATCH /admin/contracts/{id}`, `GET /admin/contracts/organisations` | DONE |
| Contract lifecycle | `submit`, `approve`, `activate`, `suspend`, `resume`, `expire`, `terminate`, `renew` | DONE |
| Amendments | `POST /admin/contracts/{id}/amendments`, `…/{amendment}/approve`, `…/reject` | DONE |
| Plans | `GET/POST /admin/contracts/{id}/plans`, `GET/PATCH /admin/recurring-plans/{id}`, `activate`, `pause`, `resume`, `complete`, `terminate`, `generate`, `occurrences` | DONE |
| Occurrences | `GET /admin/recurring-occurrences`, `GET /{id}`, `confirm`, `cancel`, `generate-order`, `POST /generate-orders` | DONE |
| Organisation representatives | `GET /customer/organisations/{org}/contracts`, `/{contract}`, `/recurring-occurrences`, `POST …/{occurrence}/confirm` | DONE |

Every endpoint carries its own permission; the services enforce lifecycle,
approval and organisation-scope rules.

## Step 6 — Frontend

| Screen | Route | Status |
| --- | --- | --- |
| Contract register + creation | `/admin/contracts` | DONE |
| Contract detail, lifecycle, plans, occurrences, amendments | modal inside `/admin/contracts` | DONE |
| Recurring meal workspace | `/admin/recurring-meals` | DONE |
| Organisation representative contracts | `/account/organisations/:organisationId/contracts` | DONE |
| Navigation entries | `AdminLayout` (Contracts section) | DONE |
| Customer entry point | Corporate dashboard "Contracts" link | DONE |

All screens use the existing design system, theme tokens and permission-aware
actions.

## Step 7 — Verification

| Check | Result | Status |
| --- | --- | --- |
| PHP syntax on every new/changed file | Clean | DONE |
| Migrations applied to the sandbox MySQL 8.4 database | Clean | DONE |
| Full backend suite (`vendor/bin/phpunit`) | 1129 tests, 6882 assertions, 7 pre-existing skips | DONE |
| Phase 26 feature tests | 7 tests, 86 assertions | DONE |
| TypeScript project build (`tsc -b`) | Clean | DONE |
| Frontend lint on new files | 0 errors (4 pre-existing-style effect warnings) | DONE |
| Live API smoke check (contract → plan → generate → confirm → order) | See test/acceptance report | DONE |

## Step 8 — Remaining, owner-dependent

| Item | Blocked by |
| --- | --- |
| Automatic invoice generation for recurring services | D26-09 |
| Attendance-driven credits / refunds | D26-08 |
| Value-based approval thresholds | D26-02 |
| Holiday calendar | D26-05 |
| Document upload / e-signature | D26-18 |
| Scheduled (cron) generation | D26-14 — the idempotent endpoint is ready to be called |
| SLA and utilisation reporting | D26-13, D26-19 |
