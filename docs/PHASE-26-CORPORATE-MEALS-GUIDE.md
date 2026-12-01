# Phase 26 — Corporate Meals Guide

How a corporate organisation and the operations team use a recurring meal
contract end to end.

---

## 1. Roles and what each can do

Representative permissions come from the organisation membership role
(`OrganisationAuthorization::PERMISSIONS`), not from staff permissions.

| Organisation role | Sees contracts | Confirms quantity |
| --- | --- | --- |
| Owner | Yes | Yes |
| Administrator | Yes | Yes |
| Manager | Yes | No |
| Member | No | No |

Representatives can **never** create, price, approve, suspend or terminate a
contract, and cannot generate orders. Those are staff responsibilities.

Staff permissions used by the corporate flow:

| Action | Permission |
| --- | --- |
| Create the contract, add plans, submit | `contracts.manage` |
| Approve, activate, suspend, resume, expire, terminate | `contracts.approve` |
| Propose / decide price changes | `contracts.amend` / `contracts.approve` |
| Generate occurrences and orders | `recurring_meals.generate` |
| Confirm a quantity on the customer's behalf | `recurring_meals.confirm` |

---

## 2. Setting up a corporate contract

1. **Confirm the organisation exists and is active** (Phase 11B.5). Phase 26 does
   not create organisations; a `corporate` contract is refused for a school
   organisation and for an inactive organisation.
2. **Create the contract** with `contract_type: corporate`, the term, billing
   frequency (recorded only), price basis, payment terms, primary contact and one
   location per office or delivery point.
3. **Add one plan per meal service** — breakfast and lunch are separate plans; two
   offices with different menus are separate plans (each plan targets one contract
   location).
4. **Submit, approve (by a second person), activate.** Activating is refused if
   another active/approved corporate contract for the same organisation overlaps
   the same period.
5. **Activate each plan.**
6. **Generate occurrences** for the covered window (manual — no scheduler).
7. Representatives **confirm quantities** before each cut-off.
8. Operations **generate the order** for each confirmed occurrence.

---

## 3. What the representative sees

**Corporate dashboard → Contracts** (`/account/organisations/:id/contracts`).

- Contract reference, title, status, term, billing frequency, next scheduled
  service.
- Plans with meal type, menu name, frequency, service days and default quantity.
- Locations with label and address.
- Upcoming occurrences with their confirmation status and deadline.
- A **Confirm quantity** action on each upcoming occurrence.

Payment terms and `payment_terms_days` are shown only to a representative whose
membership carries the organisation `financials.view` permission. Otherwise the
fields are returned as `null` with a note.

---

## 4. Quantity confirmation in practice

- Each occurrence carries a deadline derived from the plan's cut-off (default
  48 hours before the service date).
- A confirmation inside the plan's minimum/maximum is accepted immediately and
  recorded with who confirmed it and when.
- A later change is recorded as a change, with the previous quantity — nothing is
  overwritten silently.
- Outside the range, or after the cut-off, the request is refused and the
  representative must contact operations. A late change is accepted only when a
  staff member with `recurring_meals.manage` submits it with the late flag, and
  the lateness is stored in the history.
- Once the order exists the quantity is fixed.

---

## 5. Multiple offices and delivery

- A contract may hold several locations (label, address, contact, optional
  delivery zone).
- A plan targets one contract location, or the organisation as a whole.
- When the targeted location has a **delivery zone and an address**, the generated
  order is a **delivery** order to that address; otherwise it is a **pickup**
  order.
- Delivery charges and dispatch follow the existing delivery module. Phase 26 adds
  no new fee, zone or route logic.

---

## 6. What the corporate flow does not do

| Not available | Decision |
| --- | --- |
| Automatic invoice or charge | D26-09 |
| Credit for a missed or reduced service | D26-08 |
| Contract-driven credit limit or deposit | D26-10 |
| Representative approval of the contract itself | D26-02 |
| Customer notification of a price change | D26-15 |
| Signed contract upload / e-signature | D26-18 |

---

## 7. Common questions

**“Our headcount changed permanently.”**
Use an amendment (plan `default_quantity`) or update the plan directly if the
contract has not been approved; a per-day change is a quantity confirmation.

**“We need the same lunch at two offices.”**
Two plans, each targeting its own contract location. Occurrences are keyed per
plan **and** location, so the two never collide.

**“Why can I see the contract but not confirm?”**
Your organisation role is Manager or Member; only Owner and Administrator hold
`contracts.confirm`.

**“Why is the quantity field locked?”**
The order for that occurrence has already been generated. Contact operations to
change the order through the normal order workflow.
