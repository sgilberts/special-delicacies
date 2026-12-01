# Phase 26 — API Reference

Contracts, recurring meal plans, scheduled service occurrences and the
occurrence-to-order conversion.

All statements here were read from the route file, controllers and services in
this repository. Response shapes list the fields the presenters return; Laravel
may add framework fields.

---

## 1. Conventions

| Item | Value |
| --- | --- |
| Base path | `/api/v1` |
| Authentication | `Authorization: Bearer <sanctum-token>` (`auth:sanctum`) |
| Staff audience | `EnsureStaffAccount` middleware — customer tokens are rejected |
| Content type | `application/json` (`Accept: application/json`) |
| Success envelope | `{ "success": true, "data": … }`, list endpoints add `"meta": { current_page, last_page, per_page, total }` |
| Domain-rule failure | HTTP **422** `{ "success": false, "message": "…", "context": {…} }` — produced by `ContractRuleException` |
| Validation failure | HTTP **422** Laravel validation payload |
| Missing permission | HTTP **403** |
| Not found / wrong organisation | HTTP **404** |
| Throttling | 20–30 requests/minute on mutating routes |

`ContractRuleException` messages are user-facing sentences (for example
`A contract must be approved by someone other than the person who submitted it.`).

---

## 2. Permissions

| Slug | Grants |
| --- | --- |
| `contracts.view` | Read contracts, plans, occurrences |
| `contracts.manage` | Create/edit/submit/renew contracts, create plans |
| `contracts.approve` | Approve/activate/suspend/resume/expire/terminate; decide amendments |
| `contracts.amend` | Propose amendments |
| `recurring_meals.view` | Read plans and occurrences |
| `recurring_meals.manage` | Plan lifecycle; approve a late quantity confirmation |
| `recurring_meals.confirm` | Confirm a quantity (staff side) |
| `recurring_meals.generate` | Generate occurrences and orders |

Organisation-representative routes use organisation permissions
(`contracts.view`, `contracts.confirm`) through `EnsureOrganisationPermission`,
not the staff slugs.

---

## 3. Contracts

### 3.1 List contracts

`GET /api/v1/admin/contracts` — `contracts.view`

Query: `page`, `per_page` (1–100, default 25), `search` (reference, title,
organisation), `status`, `contract_type`, `organisation_id`.

Response `data[]`: `id`, `reference`, `title`, `contract_type`, `status`,
`organisation{id,name,reference,type}`, `start_date`, `end_date`,
`billing_frequency`, `price_basis`, `currency`, `contract_value`, `plan_count`,
`next_scheduled_service`, `created_at`, `submitted_at`, `approved_at`.

`meta.definitions` explains `contract_value`, `next_scheduled_service` and
`billing` so no figure is mistaken for an invoiced amount.

### 3.2 Create contract

`POST /api/v1/admin/contracts` — `contracts.manage`

```json
{
  "title": "Weekday staff lunch",
  "contract_type": "corporate",
  "organisation_id": 12,
  "start_date": "2026-12-02",
  "end_date": null,
  "billing_frequency": "monthly",
  "price_basis": "per_meal",
  "contract_value": 48000,
  "payment_terms_days": 30,
  "payment_terms": "Invoice monthly in arrears",
  "description": "…",
  "service_scope": "Weekday lunch for head office staff.",
  "dietary_requirements": "…",
  "service_level_commitments": "…",
  "primary_contact_name": "Ama Mensah",
  "primary_contact_phone": "0244000111",
  "primary_contact_email": "ama@example.test",
  "locations": [
    { "label": "Head office", "address": "12 Independence Avenue, Accra", "is_primary": true }
  ]
}
```

Required: `title`, `contract_type`, `organisation_id`, `start_date`,
`primary_contact_name`, `primary_contact_phone`.
`contract_type` ∈ `corporate | school | catering | other`.
`billing_frequency` ∈ `per_occurrence | weekly | monthly`;
`price_basis` ∈ `per_meal | per_person`.

Response: **201** with the contract row (§3.1 shape).

Refused with 422 when the organisation is inactive, when a `school` contract is
created for a non-school organisation, when a `corporate` contract is created
for a school organisation, or when `end_date` precedes `start_date`.

### 3.3 Active organisations for the picker

`GET /api/v1/admin/contracts/organisations` — `contracts.view`

Returns every `active` organisation as `{id, reference, name, type}`.

### 3.4 Contract detail

`GET /api/v1/admin/contracts/{contract}` — `contracts.view`

Response `data`:

| Key | Contents |
| --- | --- |
| `contract` | Contract row (§3.1) |
| `organisation` | Organisation profile and owner name |
| `contacts` | `name`, `phone`, `email` of the primary contact |
| `locations[]` | `id`, `label`, `address`, `contact_name`, `contact_phone`, `delivery_zone`, `is_primary`, `is_active` |
| `plans[]` | `id`, `reference`, `name`, `meal_type`, `menu_name`, `menu_item_id`, `location`, `unit_price`, `default_quantity`, `frequency`, `service_days`, `start_date`, `end_date`, `status`, `version` |
| `amendments[]` | Version history with status, summary, effective date, proposer/decider |
| `occurrences[]` | Up to 60 upcoming/most recent occurrences with `order{id,order_number,status}` |
| `events[]` | Up to 50 lifecycle events with actor, from/to status, reason, metadata |
| `financials` | **Only when the caller also holds `financials.receivables.view`**: invoice history read from linked commercial documents and the canonical outstanding balance |

### 3.5 Update contract

`PATCH /api/v1/admin/contracts/{contract}` — `contracts.manage`

Accepts any subset of the create fields plus `auto_renew`,
`renewal_notice_days`, `currency`. Locations are replaced when `locations` is
present. `reference`, `status` and lifecycle timestamps are never writable here.

### 3.6 Lifecycle transitions

All `POST`, all `contracts.approve` except `submit` (`contracts.manage`) and
`renew` (`contracts.manage`):

| Endpoint | Body | Effect |
| --- | --- | --- |
| `/admin/contracts/{id}/submit` | — | `draft → submitted`; requires ≥1 plan |
| `/admin/contracts/{id}/approve` | — | `submitted → approved`; approver ≠ submitter (super-admin exempt) |
| `/admin/contracts/{id}/activate` | — | `approved → active`; refuses an overlapping active/approved contract of the same type for the organisation |
| `/admin/contracts/{id}/suspend` | `{ "reason": "…" }` (required) | `active → suspended` |
| `/admin/contracts/{id}/resume` | — | `suspended → active` |
| `/admin/contracts/{id}/expire` | — | `active → expired` |
| `/admin/contracts/{id}/terminate` | `{ "reason": "…" }` (required) | any live state → `terminated` |
| `/admin/contracts/{id}/renew` | `{ "start_date", "end_date"?, "contract_value"? }` | Creates a **new draft** contract linked by `renewed_from_contract_id`; the original is untouched |

Every transition writes a `service_contract_events` row with actor, previous
status, new status, timestamp and reason.

### 3.7 Amendments

`POST /api/v1/admin/contracts/{id}/amendments` — `contracts.amend`

```json
{
  "summary": "Increase lunch price from January",
  "effective_date": "2027-01-01",
  "changes": {
    "service_level_commitments": "…",
    "plans": [ { "plan_id": 4, "unit_price": 27.5 } ]
  }
}
```

Supported `changes` keys: `title`, `end_date`, `payment_terms_days`,
`payment_terms`, `contract_value`, `service_scope`, `dietary_requirements`,
`service_level_commitments`, `billing_frequency`, `plans`.
Supported plan-change keys: `unit_price`, `default_quantity`, `min_quantity`,
`max_quantity`, `service_days`, `menu_name`, `dietary_notes`.

`POST /admin/contracts/{id}/amendments/{amendment}/approve` and
`…/reject` — `contracts.approve`, body `{ "reason": "…" }` optional.

Approval applies the change, bumps each affected plan's `version` and writes a
plan event. Occurrences already generated keep their frozen `unit_price` and
`price_version`. The amendment cannot be decided by its proposer (super-admin
exempt) and a closed (`expired`/`terminated`) contract cannot be amended.

> **Recorded behaviour:** the `effective_date` is stored and displayed, but the
> change is applied when the amendment is approved — the implementation does not
> defer the plan version bump to a future effective date. See
> `PHASE-26-IMPLEMENTATION-REPORT.md` §10.

---

## 4. Recurring plans

### 4.1 List plans

`GET /api/v1/admin/recurring-plans` — `recurring_meals.view`
`GET /api/v1/admin/contracts/{contract}/plans` — `recurring_meals.view`

Query: `page`, `per_page`, `search`, `status`, `contract_id`, `organisation_id`.

Response `data[]`: `id`, `reference`, `name`, `status`,
`contract{id,reference,status}`, `organisation_id`, `location`, `meal_type`,
`menu_name`, `menu_item_id`, `dietary_notes`, `unit_price`, `currency`,
`default_quantity`, `min_quantity`, `max_quantity`, `frequency`, `service_days`,
`excluded_dates`, `start_date`, `end_date`, `confirmation_cutoff_hours`,
`billing_frequency`, `version`, `upcoming_occurrences_count`.

### 4.2 Create plan

`POST /api/v1/admin/contracts/{contract}/plans` — `recurring_meals.manage`

```json
{
  "name": "Weekday lunch service",
  "meal_type": "lunch",
  "menu_item_id": 18,
  "menu_name": "Jollof Rice",
  "dietary_notes": "One vegetarian portion daily",
  "unit_price": 25.0,
  "default_quantity": 40,
  "min_quantity": 20,
  "max_quantity": 80,
  "frequency": "weekly",
  "service_days": [1, 2, 3, 4, 5],
  "excluded_dates": ["2026-12-25"],
  "start_date": "2026-12-02",
  "end_date": null,
  "confirmation_cutoff_hours": 48,
  "billing_frequency": "monthly",
  "service_contract_location_id": 7
}
```

Required: `name`, `meal_type`, `menu_name`, `unit_price`, `default_quantity`,
`frequency`, `start_date`.
`meal_type` ∈ `breakfast | lunch | dinner | snack | other`.
`frequency` ∈ `daily | weekdays | weekly | monthly | explicit_dates`.
`service_days` = ISO weekdays 1–7 for `weekly`; ISO dates for
`explicit_dates`. `confirmation_cutoff_hours` defaults to **48** (0–720).
Plan dates must fall inside the contract period; the location must belong to the
contract; the menu item must exist.

### 4.3 Detail / update

`GET /api/v1/admin/recurring-plans/{plan}` — `recurring_meals.view`
returns `{ plan: …, events: […] }`.

`PATCH /api/v1/admin/recurring-plans/{plan}` — `recurring_meals.manage`
accepts any subset of the create fields.

### 4.4 Plan lifecycle

`POST /api/v1/admin/recurring-plans/{plan}/{action}` — `recurring_meals.manage`

| Action | Transition |
| --- | --- |
| `activate` | `draft → active` (requires an active contract) |
| `pause` | `active → paused` |
| `resume` | `paused → active` |
| `complete` | `active → completed` |
| `terminate` | any live state → `terminated`; body `{ "reason": "…" }` required |

### 4.5 Generate occurrences

`POST /api/v1/admin/recurring-plans/{plan}/generate` — `recurring_meals.generate`

```json
{ "from": "2026-12-02", "to": "2026-12-15" }
```

Both optional. Defaults: `from` = today, `to` = `from + 13 days` (14-day rolling
window). Rules:

- window may not exceed **92 days** (`to − from`);
- `from` is clamped to today, the plan start date and the contract start date;
- `to` is clamped to the plan end date and the contract end date;
- a plan that is not `active`, or a contract that is not serviceable, is refused
  with 422;
- dates that do not match the plan's schedule or that appear in
  `excluded_dates` are skipped;
- an occurrence that already exists for the same plan, date, location and meal
  is **skipped, never duplicated** (unique `occurrence_key`).

Response:

```json
{
  "success": true,
  "data": { "created": 3, "skipped": 0, "window": { "from": "2026-12-02", "to": "2026-12-15" } }
}
```

**There is no scheduled/cron caller.** Generation happens only through this
endpoint (D26-14 unapproved).

### 4.6 Occurrences of one plan

`GET /api/v1/admin/recurring-plans/{plan}/occurrences` — `recurring_meals.view`
(same filters and row shape as §5.1).

---

## 5. Occurrences

### 5.1 Register

`GET /api/v1/admin/recurring-occurrences` — `recurring_meals.view`

Query: `page`, `per_page`, `contract_id`, `plan_id`, `organisation_id`, `date`,
`from`, `to`, `confirmation_status` (`pending|confirmed`), `operational_status`
(`scheduled|confirmed|order_generated|cancelled|missed|exception`), `search`
(reference, menu name, meal type).

Response `data[]`: `id`, `reference`, `service_date`, `meal_type`, `menu_name`,
`menu_item_id`, `location`, `plan{id,reference,name,min_quantity,max_quantity}`,
`contract{id,reference,title,status}`, `organisation{id,name}`,
`planned_quantity`, `requested_quantity`, `confirmed_quantity`,
`dietary_breakdown`, `unit_price`, `price_version`, `currency`,
`confirmation_status`, `confirmation_deadline`, `operational_status`,
`confirmed_at`, `order{id,order_number,status,payment_status,total}`,
`cancellation_reason`, `exception_note`.

`meta.definitions` states that `operational_status` is a generation state only —
fulfilment progress comes from the linked order and production job.

### 5.2 Detail

`GET /api/v1/admin/recurring-occurrences/{occurrence}` — `recurring_meals.view`
returns the row plus `events[]` (last 40) with `action`, `from_status`,
`to_status`, `reason`, `metadata`, `actor`, `created_at`.

### 5.3 Confirm quantity

`POST /api/v1/admin/recurring-occurrences/{occurrence}/confirm` —
`recurring_meals.confirm`

```json
{ "confirmed_quantity": 45, "reason": "Extra visitors", "allow_late": true }
```

Rules: quantity ≥ 1; within the plan's `min_quantity`/`max_quantity` when set;
refused for a `cancelled` or `missed` occurrence; refused once an order exists;
a confirmation after `confirmation_deadline` needs `allow_late: true` **and**
`recurring_meals.manage` (the flag is ignored otherwise).

The event history records `quantity_confirmed` on the first confirmation and
`quantity_changed` (with `previous_quantity`) on every later change.

### 5.4 Cancel

`POST /api/v1/admin/recurring-occurrences/{occurrence}/cancel` —
`recurring_meals.manage`, body `{ "reason": "…" }` (required).

Refused once an order exists — cancellation then goes through the existing order
workflow. No credit, refund or invoice adjustment is produced.

### 5.5 Generate one order

`POST /api/v1/admin/recurring-occurrences/{occurrence}/generate-order` —
`recurring_meals.generate`

```json
{
  "success": true,
  "data": { "id": 91, "reference": "OCC-000012", "order": { "id": 240, "order_number": "SD-20261202-…", "status": "pending" } },
  "created": true,
  "order": { "id": 240, "order_number": "SD-20261202-…", "status": "pending", "total": "1125.00" }
}
```

Idempotent: a second call returns `created: false` and the same order. Requires a
confirmed quantity, an active plan and contract, an existing and available menu
item, and an occurrence that is neither cancelled nor missed.

### 5.6 Generate orders for a service date

`POST /api/v1/admin/recurring-occurrences/generate-orders` —
`recurring_meals.generate`

```json
{ "service_date": "2026-12-02", "contract_id": 12 }
```

`contract_id` optional. Returns
`{ "generated": n, "existing": n, "skipped": n }`.

---

## 6. Organisation representatives

All under `/api/v1/customer/organisations/{organisation}` and scoped by
`EnsureOrganisationPermission`; a contract belonging to another organisation is
answered with **404**.

| Endpoint | Permission | Purpose |
| --- | --- | --- |
| `GET /contracts` | `contracts.view` | Active, suspended and expired contracts with plans, locations and next service date |
| `GET /contracts/{contract}` | `contracts.view` | Contract detail: terms, plans, locations, upcoming occurrences |
| `GET /recurring-occurrences` | `contracts.view` | Upcoming service occurrences and their confirmation state |
| `POST /recurring-occurrences/{occurrence}/confirm` | `contracts.confirm` | Confirm the meal quantity for their own organisation |

Payment terms and `payment_terms_days` are returned only to a representative who
also holds the organisation `financials.view` permission; otherwise they are
`null` with a `definitions` note.

---

## 7. Error catalogue

| Message | Status | Cause |
| --- | --- | --- |
| `A contract must be approved by someone other than the person who submitted it.` | 422 | Self-approval |
| `A contract needs at least one recurring service plan before it can be submitted.` | 422 | Submit without a plan |
| `… already covers this organisation for an overlapping period.` | 422 | Overlap at activation |
| `A suspension reason is required.` / `A termination reason is required.` | 422 | Missing reason |
| `A school meal-service agreement requires a school organisation.` | 422 | Type/organisation mismatch |
| `An amendment must be decided by someone other than the person who proposed it.` | 422 | Self-decided amendment |
| `Only an active plan can generate service occurrences.` | 422 | Generation on a non-active plan |
| `The contract must be active to generate service occurrences.` | 422 | Suspended/expired contract |
| `A generation window cannot exceed 92 days.` | 422 | Window too wide |
| `The agreed minimum quantity for this plan is 20.` | 422 | Quantity below range |
| `The confirmation cut-off has passed. A late change requires operations approval.` | 422 | Late without `allow_late` |
| `Confirm the meal quantity before generating the order.` | 422 | Unconfirmed occurrence |
| `This occurrence already generated an order. Cancel the order through the existing order workflow.` | 422 | Cancel after order |
| `An order has already been generated for this occurrence; its quantity is fixed.` | 422 | Confirm after order |
