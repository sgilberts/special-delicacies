# Phase 26 — Implementation Report

Contracts, Subscriptions and Recurring Meal Services.

This report describes **what the repository actually contains** after the Phase 26
implementation, and states the evidence level for every claim. It does not
declare the phase accepted; that is the owner's decision.

---

## 1. Starting point

| Item | Value |
| --- | --- |
| Session branch | `verify-phase-26` |
| HEAD at the start of this verification | `2df9c6a9c2f1c5a5e24d14f131dbe589da5eea9e` |
| HEAD subject | `Merge pull request #43 from sgilberts/recurring-meal-services` |
| Phase 26 implementation commit | `817dd71` — *Implement recurring meal contract services and management system* |
| Merged Phase 25 baseline | `ea51f07` — *Merge pull request #42 from sgilberts/financial-management-enhancements* |
| Working tree | Clean (no modified, staged or untracked files) |
| Relationship to `main` | 83 commits ahead of the repository's `main` ref; no history was reset, rebased, amended or force-pushed |
| Merge / deployment | None performed |

**Branch note.** The Phase 26 feature work was delivered on
`recurring-meal-services` and merged into this line through PR #43. The session
that produced this report runs on `verify-phase-26`, which sits directly on that
merge commit, so the complete Phase 26 implementation and the merged Phase 25
baseline are both present and unchanged. No second copy of the work was created
and no branch history was rewritten.

### Evidence legend used throughout the Phase 26 documents

| Tag | Meaning |
| --- | --- |
| **IMPLEMENTED** | Present in the repository source, read during this verification |
| **TEST-VERIFIED** | Exercised by an automated PHPUnit test (in-memory SQLite by default) |
| **MYSQL-VERIFIED** | Exercised against an isolated MySQL 8.4.13 database during this verification |
| **BROWSER-VERIFIED** | Driven in the running application through the preview browser |
| **BLOCKED** | Not implemented; requires an owner decision |

A capability can carry several tags. A capability with only **IMPLEMENTED** is
not claimed as operational.

---

## 2. What Phase 26 delivers

A formal agreement register for recurring meal service, the schedules that
commit meals on specific dates, the per-occurrence quantity confirmation, and
the conversion of a confirmed service into an ordinary order that the existing
kitchen, delivery and commercial-document machinery already understands.

**Nothing in Phase 26 replaces or duplicates the order engine, the production
pipeline, the invoice/document model or the payment ledger.** The only new
tables are the eight contract/plan/occurrence tables listed in §3.

---

## 3. Data model

One additive migration: `backend/database/migrations/2026_12_09_000001_create_phase_26_contract_tables.php`.

| Table | Purpose | Rows created by |
| --- | --- | --- |
| `service_contracts` | The agreement with an existing organisation | Staff (`contracts.manage`) |
| `service_contract_locations` | Campus / office / delivery point on a contract | Staff |
| `service_contract_events` | Append-only lifecycle history | Services |
| `service_contract_amendments` | Versioned, effective-dated change proposals | Staff (`contracts.amend`) |
| `recurring_service_plans` | Meal, menu item, agreed price, quantity rules, schedule | Staff (`recurring_meals.manage`) |
| `recurring_service_plan_events` | Plan history | Services |
| `recurring_service_occurrences` | One planned service event; the idempotency boundary | Generation service |
| `recurring_service_occurrence_events` | Generation, quantity and status history | Services |

### 3.1 Constraints that carry business meaning

Verified against the migrated MySQL schema during this verification
(`information_schema`):

- `recurring_service_occurrences.occurrence_key` — **unique**. The key is
  `P{plan_id}|{YYYY-MM-DD}|L{location_id or 0}|{meal_type}`. This is what makes
  a repeated or concurrent generation run unable to create a second occurrence
  for the same plan, date, location and meal.
- `service_contracts.reference`, `recurring_service_plans.reference`,
  `recurring_service_occurrences.reference` — unique, generated from
  `ReferenceSequence` (`CTR-`, `RSP-`, `OCC-`).
- `service_contract_amendments (service_contract_id, version)` — unique.
- `service_contract_locations (service_contract_id, label)` — unique.
- 37 foreign keys. Organisation, contract, plan and occurrence parents use
  `RESTRICT` where deleting the parent would destroy committed service history;
  event/log children cascade; actor references (`users`, `customers`) and
  optional links (menu item, order, production job, commercial document,
  delivery zone) null on delete.
- Two constraints carry explicit short names (`occ_location_fk`,
  `occ_event_occurrence_fk`) because MySQL's 64-character identifier limit would
  otherwise be exceeded.

### 3.2 Price and quantity snapshots

An occurrence copies `unit_price`, `price_version`, `currency`,
`planned_quantity`, `meal_type`, `menu_name` and `menu_item_id` at generation
time. Amending the plan later bumps the plan version and affects only future
occurrences. Generated orders read the **occurrence**, never the current menu
price.

---

## 4. Permissions

`backend/database/migrations/2026_12_09_000002_add_phase_26_contract_permissions.php`
adds eight permissions:

| Slug | Capability |
| --- | --- |
| `contracts.view` | Read contracts, plans and occurrences |
| `contracts.manage` | Create/edit contracts, submit, renew |
| `contracts.approve` | Approve, activate, suspend, resume, expire, terminate; decide amendments |
| `contracts.amend` | Propose amendments |
| `recurring_meals.view` | Read plans and occurrences |
| `recurring_meals.manage` | Create/activate/pause/terminate plans; approve a late confirmation |
| `recurring_meals.confirm` | Confirm or change a service quantity |
| `recurring_meals.generate` | Generate occurrences and generate orders |

The two `*.view` permissions are attached to every role that already holds
`orders.view`; all eight are attached to `super-admin`. No other role is granted
a mutation permission by the migration — assignment is a deliberate owner
action (D26-02). Verified on MySQL: 8 permission rows present after `up`, 0 after
`down`.

---

## 5. Services and enforced rules

| Service | Responsibility |
| --- | --- |
| `App\Services\Contracts\ServiceContractService` | Register listing/filters, create/update, lifecycle transitions, renewal, amendments, detail with canonical balances |
| `App\Services\Contracts\RecurringPlanService` | Plan creation/update with schedule and quantity validation, lifecycle |
| `App\Services\Contracts\RecurringScheduleService` | Idempotent occurrence generation, quantity confirmation, cancellation, occurrence register |
| `App\Services\Contracts\OccurrenceOrderService` | Occurrence → one ordinary order, idempotent, hands off to production |
| `App\Services\Contracts\ReferenceSequence` | Sequential human-readable references |

Rules enforced in code (not only in the UI):

1. **Independent approval** — the approver must differ from the submitter;
   `super-admin` is exempt (D26-02).
2. **At least one plan before submission** — a contract with no plan cannot be
   submitted, so an active contract always has committed service (D26-02).
3. **Organisation/type match** — a `school` contract requires a school
   organisation, a `corporate` contract requires a non-school organisation, and
   the organisation must be active (D26-01).
4. **No overlapping agreement** — activating a contract is refused when another
   `active` or `approved` contract of the same type for the same organisation
   covers an overlapping period (D26-03).
5. **Reasons** — suspension and termination require a reason; it is recorded
   with the actor and timestamp (D26-12).
6. **Explicit renewal** — renewal creates a new `draft` contract linked by
   `renewed_from_contract_id` and copies terms and locations; the previous
   contract and its history are untouched (D26-11).
7. **Amendments decided by another person** — a proposal cannot be approved by
   its proposer; approval applies the change from its effective date and bumps
   the affected plan version (D26-15).
8. **Generation is on demand only** — no scheduled job calls it (D26-14, see §8).
9. **Quantity range** — a confirmation outside the plan's `min_quantity` /
   `max_quantity` is refused with HTTP 422 (D26-06).
10. **Cut-off** — a confirmation after the derived `confirmation_deadline`
    requires `recurring_meals.manage` and an explicit `allow_late` flag, and the
    late flag is written to the event (D26-07).
11. **Confirmed history is append-only** — every quantity change writes an
    occurrence event with the previous and new value.
12. **Order only from a confirmed occurrence** — an unconfirmed or cancelled
    occurrence cannot generate an order, and a second request returns the
    existing order (D26-09/§7).
13. **Organisation scope** — representative routes are bound to
    `organisations/{organisation}` and refuse a contract of another organisation
    with 404.

---

## 6. API surface

Sixteen staff endpoints and four representative endpoints; the full contract is
in `docs/PHASE-26-API.md`.

| Group | Endpoints |
| --- | --- |
| Contracts | `GET/POST /admin/contracts`, `GET/PATCH /admin/contracts/{id}`, `GET /admin/contracts/organisations` |
| Lifecycle | `POST /admin/contracts/{id}/{submit,approve,activate,suspend,resume,expire,terminate,renew}` |
| Amendments | `POST /admin/contracts/{id}/amendments`, `…/{amendment}/approve`, `…/{amendment}/reject` |
| Plans | `GET/POST /admin/contracts/{id}/plans`, `GET/PATCH /admin/recurring-plans/{id}`, `{activate,pause,resume,complete,terminate,generate,occurrences}` |
| Occurrences | `GET /admin/recurring-occurrences`, `GET /{id}`, `POST /{id}/{confirm,cancel,generate-order}`, `POST /admin/recurring-occurrences/generate-orders` |
| Representatives | `GET /customer/organisations/{org}/contracts`, `/{contract}`, `/recurring-occurrences`, `POST /recurring-occurrences/{occurrence}/confirm` |

Every route carries its own `permission:` middleware; mutating routes are
throttled (20–30 requests/minute).

---

## 7. Frontend

| Screen | Route | Notes |
| --- | --- | --- |
| Service contracts register + creation dialog | `/admin/contracts` | Filters, pager, create draft, detail modal |
| Contract detail | modal in `/admin/contracts` | Lifecycle actions, plans, occurrences, amendments, activity log |
| Recurring meal workspace | `/admin/recurring-meals` | Occurrence register, generation, confirmation, order generation; plans tab |
| Organisation representative contracts | `/account/organisations/:organisationId/contracts` | Read-only contract/plan view, quantity confirmation |

Navigation entries were added to `AdminLayout`; the corporate dashboard links to
the representative screen. All screens use the existing design system, theme
tokens and permission-aware actions.

---

## 8. D26-14 — recurring generation and scheduling

The owner-decision register states, verbatim:

> **Safe default implemented.** On demand through
> `POST /admin/recurring-plans/{plan}/generate` (staff with
> `recurring_meals.generate`), with an optional window and a **14-day rolling
> default**, capped at 92 days, clamped to today, the plan dates and the contract
> end date. Generation never creates a past date and never duplicates an
> occurrence. Orders are generated only from **confirmed** occurrences.
>
> **Approval status.** Awaiting confirmation of the 14-day default window and
> whether a scheduler should call the same idempotent endpoint later.

The decision is **not approved**. Consequently:

- **No scheduler exists.** `backend/routes/console.php` schedules exactly two
  commands, `reservations:expire-holds` and `kitchen:scan-delays`; nothing in
  `app/Console` or `routes/console.php` references contracts or recurring plans
  (grep verified during this verification).
- Automatic occurrence generation and automatic order generation are **off**.
- Only the already-authorised manual/API path is exposed and verified.
- No cut-off time, time zone, generation horizon or frequency was invented
  beyond the safe default the register already records.

See `docs/PHASE-26-TEST-AND-ACCEPTANCE-REPORT.md` §6 for the scheduler
verification and the idempotency evidence that a future scheduler would rely on.

---

## 9. Evidence matrix

| Capability | IMPLEMENTED | TEST-VERIFIED | MYSQL-VERIFIED | BROWSER-VERIFIED |
| --- | --- | --- | --- | --- |
| Contract register, create, detail | Yes | Yes | Yes | Yes (create draft through the dialog) |
| Lifecycle + independent approval | Yes | Yes | Yes | Not driven in the browser |
| Amendment propose/approve/reject | Yes | No dedicated test | No dedicated test | No |
| Renewal | Yes | No dedicated test | No dedicated test | No |
| Plan create/activate/pause | Yes | Yes | Yes | Not driven in the browser |
| Occurrence generation (idempotent) | Yes | Yes | Yes (incl. 6-way concurrency) | Not driven in the browser |
| Quantity confirmation + history | Yes | Yes | Yes | No |
| Occurrence → order (idempotent, price snapshot) | Yes | Yes | Yes (incl. 6-way concurrency) | No |
| Representative access + organisation isolation | Yes | Yes | Yes | Not driven in the browser |
| Recurring meal workspace renders | Yes | n/a | n/a | Yes (desktop + mobile) |
| Automatic scheduled generation | **BLOCKED (D26-14)** | n/a | n/a | n/a |
| Automatic invoicing / credits / refunds | **BLOCKED (D26-08, D26-09)** | n/a | n/a | n/a |
| Signed documents / e-signature | **BLOCKED (D26-18)** | n/a | n/a | n/a |

No capability is described as live, operational or accepted.

---

## 10. Known limitations

1. **No automated coverage for amendments and renewal.** Both are implemented and
   were read during this verification, but no PHPUnit test exercises them. They
   are reported as implemented-but-not-automatically-verified.
2. **Scheduling is disabled** pending D26-14.
3. **No invoice is raised automatically**, no credit or refund is produced for a
   cancelled or missed occurrence, and no credit limit is granted by Phase 26
   (D26-08, D26-09, D26-10).
4. **Contract financial history depends on linked documents.** The contract
   detail reads invoice history and outstanding balances only from
   `recurring_service_occurrences.commercial_document_id` →
   `orders.commercial_document`. Phase 26 itself never sets that link; it is set
   by the existing commercial-document workflow.
5. **`auto_renew` / `renewal_notice_days` are recorded intent only** — nothing
   extends a contract silently.
6. **Holiday calendars do not exist.** Closures must be recorded as plan
   `excluded_dates` or by cancelling an occurrence.
7. **Lint advisories.** `npm run lint` reports 0 errors and 156 warnings across
   the application (existing React-compiler/style advisories), four of which are
   in Phase 26 files. No error-level issue exists.

---

## 11. Where the evidence lives

- `docs/PHASE-26-TEST-AND-ACCEPTANCE-REPORT.md` — commands, results, MySQL
  version, migration up/down/reapply, concurrency and browser evidence.
- `docs/PHASE-26-API.md` — endpoint contract.
- `docs/PHASE-26-CONTRACT-MANAGEMENT-GUIDE.md`,
  `docs/PHASE-26-RECURRING-MEALS-GUIDE.md`,
  `docs/PHASE-26-CORPORATE-MEALS-GUIDE.md`,
  `docs/PHASE-26-SCHOOL-MEALS-GUIDE.md`,
  `docs/PHASE-26-BILLING-AND-INTEGRATION-GUIDE.md` — operational guides.
- `docs/PHASE-26-DISCOVERY-AND-DESIGN.md`,
  `docs/PHASE-26-OWNER-DECISIONS.md`, `docs/PHASE-26-IMPLEMENTATION-PLAN.md`,
  `docs/PHASE-26-DEPENDENCY-REGISTER.md` — retained unchanged from the
  implementation.
