# Phase 26 — School Meals Guide

Recurring meal service for a school organisation: campus delivery points, term
dates, dietary requirements and quantity confirmation.

---

## 1. How school contracts differ from corporate contracts

| Aspect | School contract | Corporate contract |
| --- | --- | --- |
| Required organisation type | A **school** organisation (`Organisation::isSchool()`) | A non-school (corporate) organisation |
| A corporate contract on a school organisation | Refused: *“A corporate agreement requires a corporate organisation.”* | — |
| Representative roles | `owner`, `school_administrator`, `meal_coordinator`, `school_representative` | `owner`, `administrator`, `manager`, `member` |
| Delivery points | Contract locations may reference an existing Phase 14 `school_delivery_locations` row | Contract locations use a delivery zone |

Everything else — lifecycle, approval, generation, confirmation, order creation —
is identical to the corporate flow described in
`docs/PHASE-26-CORPORATE-MEALS-GUIDE.md`.

---

## 2. Representative permissions

| School role | Sees contracts | Confirms quantity |
| --- | --- | --- |
| Owner | Yes | Yes |
| School administrator | Yes | Yes |
| Meal coordinator | Yes | Yes |
| School representative | Yes | No |

The meal coordinator is the role intended for the person who actually knows the
daily headcount.

---

## 3. Setting up a school contract

1. **School organisation active** (Phase 14 account). A `school` contract on a
   non-school organisation is refused.
2. **Create the contract** with `contract_type: school`, the term, billing
   frequency, primary contact, and one location per campus or delivery point.
3. **Link a campus to an existing school delivery location** where one exists —
   the contract location stores `school_delivery_location_id`, so the school's
   existing address record is reused instead of duplicated.
4. **Add plans**: one per meal service per campus. Record the dietary
   arrangements in the contract `dietary_requirements` and the plan
   `dietary_notes`.
5. **Submit → approve (second person) → activate**, then activate each plan.
6. **Generate occurrences** for the covered window (manual — no scheduler).
7. The meal coordinator **confirms the quantity** before each cut-off.
8. Operations **generate the order**.

---

## 4. Terms, holidays and closures

- The contract term is `start_date` … `end_date` (open-ended allowed).
- Each plan has its own `start_date` / `end_date` inside the contract term.
- **There is no holiday calendar.** Record every closure — public holiday,
  mid-term break, examination week, speech day — as an `excluded_dates` entry on
  the plan, or cancel the individual occurrence (before an order exists).
- Generation never produces a date outside the plan or contract term, so ending
  a plan at the end of term is the clean way to stop future service.

---

## 5. Dietary requirements

- Contract level: `dietary_requirements` (free text, shown to staff and
  representatives).
- Plan level: `dietary_notes` (free text) — carried into the generated order
  item's special instructions together with the contract reference.
- The occurrence table reserves a `dietary_breakdown` JSON column, but **no
  Phase 26 code writes it**: there is no per-student or per-dietary-category
  split in this phase. Per-student dietary management remains the Phase 14 school
  module.

---

## 6. Delivery of a school occurrence order

The generated order decides delivery from the **contract location**:

- delivery order when the location has a `delivery_zone_id` **and** an address;
- pickup order otherwise.

> **Limitation:** the `school_delivery_location_id` link on a contract location is
> recorded and displayed, but the order generator does not read it. Set a
> delivery zone and address on the contract location if the meals must be
> delivered.

---

## 7. Quantity confirmation in a school

- Confirmed quantity is the number of meals to prepare for that service date —
  it is not a per-student attendance record.
- The plan's `min_quantity` / `max_quantity` bound what a coordinator may
  confirm; a change outside that range is refused and must go through operations.
- Every change is recorded with the previous quantity, the new quantity, the
  person and the time.
- After the cut-off, only a staff member with `recurring_meals.manage` can record
  a late change, and the lateness is stored.

---

## 8. What is not available for schools

| Not available | Decision |
| --- | --- |
| Per-student attendance → automatic billing adjustment | D26-08 (blocked) |
| Automatic invoice per term or per month | D26-09 |
| Automatic credit for an unscheduled closure | D26-16 (owner decision) |
| Shared school-holiday calendar | D26-05 |
| Signed agreement upload / e-signature | D26-18 |
| Per-dietary-category quantity split | not in this phase |

The existing Phase 14 school weekly-menu and per-student ordering flow is
unchanged and remains available alongside a school contract.
