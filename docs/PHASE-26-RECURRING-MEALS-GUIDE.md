# Phase 26 — Recurring Meals Guide

Operating guide for scheduled meal service: generating occurrences, confirming
quantities and turning a confirmed service into an order.

---

## 1. The three records

| Record | What it means |
| --- | --- |
| **Plan** | The standing commitment inside a contract: menu item, agreed price, quantity rules, schedule, cut-off |
| **Occurrence** | One planned service event on one date (the meal you will actually cook) |
| **Order** | The ordinary order generated from a confirmed occurrence; it enters the normal kitchen, delivery and payment flow |

An occurrence is **not** a second order system. It carries a frozen price and
quantity snapshot and a link to the order it produced.

---

## 2. Generation is manual (D26-14)

> The owner has **not** approved a scheduler. Automatic occurrence generation is
> therefore disabled.

There is no cron job, queue worker or scheduled command that generates
occurrences or orders. `backend/routes/console.php` schedules only
`reservations:expire-holds` and `kitchen:scan-delays`.

Generation happens only when a staff member with `recurring_meals.generate`
calls:

- **one plan** — `POST /admin/recurring-plans/{plan}/generate`, or
- the **Generate** action in the recurring meal workspace.

### The generation window

| Rule | Value |
| --- | --- |
| Default window | today → today + 13 days (14-day rolling) |
| Explicit window | `from` / `to`, both optional |
| Maximum window | 92 days |
| Earliest date | never in the past — clamped to today |
| Latest date | clamped to the plan end date and the contract end date |
| Schedule match | only dates matching the plan frequency and not in `excluded_dates` |
| Duplicates | an existing occurrence for the same plan, date, location and meal is **skipped** |

Each generation returns `created`, `skipped` and the effective `window`, so a
repeat run is visibly a no-op.

**Practical rhythm without a scheduler:** run generation for the plans that need
cover (typically weekly, for the next 14 days). Because the call is idempotent,
running it more often than necessary is safe — it will skip everything that
already exists.

---

## 3. The occurrence register

**Admin → Recurring Meals → Service occurrences.**

Columns include the service date, meal, plan, contract, organisation, location,
planned quantity, confirmed quantity, confirmation status and deadline,
operational status, and the linked order. Filters: date, from/to, contract, plan,
organisation, confirmation status, operational status, search.

### Operational status is a generation state

| Status | Meaning |
| --- | --- |
| `scheduled` | Occurrence generated, quantity not confirmed |
| `confirmed` | Quantity confirmed, no order yet |
| `order_generated` | An order exists; fulfilment is tracked on that order |
| `cancelled` | Cancelled before an order existed |
| `missed` | Recorded as not served (no financial effect) |
| `exception` | Recorded exception note (no financial effect) |

Fulfilment progress (preparing, ready, dispatched, delivered) is read from the
**order** and its production job — Phase 26 does not duplicate it.

---

## 4. Confirming quantities

Who: staff with `recurring_meals.confirm`, or an organisation representative with
the organisation `contracts.confirm` permission (their own organisation only).

| Rule | Behaviour |
| --- | --- |
| Minimum | Quantity below the plan's `min_quantity` is refused (422) |
| Maximum | Quantity above the plan's `max_quantity` is refused (422) |
| Cut-off | Each occurrence has `confirmation_deadline` = service date − plan `confirmation_cutoff_hours` (default 48 h) |
| Late change | After the deadline the change needs `recurring_meals.manage` **and** `allow_late: true`; the late flag is stored |
| History | The first confirmation writes `quantity_confirmed`; every later change writes `quantity_changed` with the previous and new quantity |
| Locked | Once an order exists the quantity is fixed |

The occurrence detail shows the full event history, so “who changed 40 to 45 and
when” is always answerable.

---

## 5. Generating orders

### One occurrence

**Generate order** on a confirmed occurrence
(`POST /admin/recurring-occurrences/{id}/generate-order`), `recurring_meals.generate`.

Preconditions — all enforced:

1. the occurrence is confirmed with a quantity ≥ 1;
2. the plan is active and the contract is serviceable;
3. the occurrence is not cancelled or missed;
4. the menu item exists and is available.

The order is created with:

- the **frozen contract unit price** × confirmed quantity;
- organisation ownership and the contract's primary contact;
- pickup, or delivery when the location has a delivery zone and an address;
- a note identifying contract, plan, date and occurrence;
- an `idempotency_key` of `occ-<sha1(occurrence_key)>`.

It is then handed to the existing production pipeline
(`ProductionJobService::attemptSyncFromOrder`), so it appears in the kitchen and
follows the normal fulfilment, delivery and payment statuses.

**Idempotent:** calling again returns `created: false` and the same order. A
retry, a double click or two operators acting at once cannot create a second
order.

### A whole service date

`POST /admin/recurring-occurrences/generate-orders` with
`{ "service_date": "YYYY-MM-DD", "contract_id": optional }` generates an order
for every confirmed, un-generated occurrence on that date and returns
`{ generated, existing, skipped }`.

---

## 6. Cancelling a service

**Cancel occurrence** (`recurring_meals.manage`, reason required).

- Allowed only **before** an order exists; afterwards cancel through the normal
  order workflow.
- The occurrence keeps its history and becomes `cancelled`.
- No credit, refund or invoice adjustment is produced (D26-16 — owner decision
  outstanding).

To stop a whole period, pause the plan (no new occurrences generate) and cancel
the occurrences you do not want to serve.

---

## 7. Duplicate and concurrent runs

Generation and order creation are safe to retry and safe to run twice at the same
time:

- `recurring_service_occurrences.occurrence_key` is **unique**, and generation
  catches the unique-constraint race and counts it as `skipped`;
- order generation locks the occurrence row and checks both `order_id` and the
  order `idempotency_key`.

Verified on MySQL 8.4.13 with six parallel generation runs and six parallel order
runs: exactly one occurrence and exactly one order were produced. See
`docs/PHASE-26-TEST-AND-ACCEPTANCE-REPORT.md` §7.

---

## 8. Troubleshooting

| Symptom | Cause |
| --- | --- |
| “Only an active plan can generate service occurrences.” | The plan is still `draft`, `paused`, `completed` or `terminated` |
| “The contract must be active to generate service occurrences.” | Contract is `draft`/`submitted`/`approved`/`suspended`/`expired`/`terminated` |
| Generation returns `created: 0` | Window already generated, or dates do not match the plan schedule / are excluded |
| “The agreed minimum quantity for this plan is N.” | Confirmation outside the agreed range |
| “The confirmation cut-off has passed…” | Late change without `allow_late` and `recurring_meals.manage` |
| “Confirm the meal quantity before generating the order.” | Occurrence still `scheduled` |
| “Menu item '…' is currently unavailable.” | The linked menu item is unavailable |
| “This plan has no menu item, so no order can be generated.” | Plan created without a menu item |

---

## 9. What is deliberately absent

- **No scheduler** — see §2 (D26-14 unapproved).
- **No automatic invoicing** — orders do not create invoices (D26-09).
- **No attendance-based credit or refund** (D26-08).
- **No holiday calendar** — use `excluded_dates` (D26-05).
- **No second fulfilment status** — the order and production job remain
  authoritative.
