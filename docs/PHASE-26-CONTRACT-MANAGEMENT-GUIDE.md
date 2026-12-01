# Phase 26 — Contract Management Guide

For staff who create and run service contracts. Everything below describes
behaviour that exists in this repository; where a capability is not implemented
it is marked **not available**.

---

## 1. Before you start

| You need | Why |
| --- | --- |
| The `contracts.manage` permission | Create, edit, submit, renew, create plans |
| The `contracts.approve` permission (a second person) | Approve, activate, suspend, resume, expire, terminate, decide amendments |
| An **active** organisation | A contract is always attached to an existing organisation; Phase 26 does not create organisations |
| A menu item | A plan that will generate orders needs an available menu item |
| An agreed unit price and quantity | The contract price is recorded on the plan, not taken from the menu |

The migration grants the two `*.view` permissions to every role that already has
`orders.view`, and all eight Phase 26 permissions to `super-admin`. Assign the
mutation permissions deliberately — the register does not do it for you (D26-02).

---

## 2. The contract lifecycle

```
draft ──submit──► submitted ──approve──► approved ──activate──► active
  │                  │                      │                     │
  │                  └──► draft             └──► terminated       ├──suspend──► suspended ──resume──► active
  │                                                               ├──expire──► expired ──terminate──► terminated
  └──terminate──► terminated                                      └──terminate──► terminated
```

Rules that the backend enforces (the UI cannot bypass them):

1. A contract cannot be **submitted** without at least one recurring plan.
2. The person who submitted cannot **approve** (super-admin excepted).
3. **Activation** is refused if another `active`/`approved` contract of the same
   type for the same organisation covers an overlapping period.
4. **Suspension** and **termination** require a written reason.
5. Nothing expires or renews on its own.

---

## 3. Creating a contract

**Admin → Service Contracts → New contract.**

| Field | Notes |
| --- | --- |
| Contract title | Shown everywhere; keep it recognisable |
| Contract type | `Corporate`, `School`, `Catering` or `Other`. A `School` contract needs a school organisation; a `Corporate` contract cannot be a school |
| Organisation | Only active organisations appear |
| Start / end date | Start is required; leave the end blank for open-ended. End cannot precede start |
| Billing frequency | `Per service occurrence`, `Weekly`, `Monthly` — **recorded only**; nothing is invoiced automatically |
| Price basis | Per meal or per person |
| Contract value | Optional agreed value for the term; it is a recorded term, never derived from invoices |
| Payment terms (days + notes) | Recorded only; visible to representatives only if they hold organisation financial access |
| Primary contact | Name and phone are required; the generated order uses them as the customer contact |
| Service location(s) | Label + address. A location with a delivery zone becomes a delivery order; otherwise a pickup order |

The contract is created as a **draft** and gets a `CTR-…` reference.

---

## 4. Adding plans

**Open the contract → Plans → add plan.** A plan is the meal commitment: menu
item, agreed price, quantity rules and schedule.

- **Unit price** is the agreed contract price. It is frozen onto every generated
  occurrence and used for the order — never the current menu price.
- **Default quantity** is what an occurrence starts with.
- **Minimum / maximum quantity** bound what a representative may confirm; a
  confirmation outside the range is refused.
- **Frequency**: `daily`, `weekdays` (Mon–Fri), `weekly` (chosen ISO weekdays),
  `monthly` (the start date's day-of-month, clamped to month end) or
  `explicit_dates`.
- **Excluded dates** are holidays, school closures and exceptional days. There is
  no shared holiday calendar — record each closure here or cancel the occurrence.
- **Confirmation cut-off** (hours, default 48) sets each occurrence's
  `confirmation_deadline`.

A plan starts as `draft` and must be **activated** before it can generate
occurrences. Activation requires the contract to be active.

---

## 5. Submitting, approving, activating

1. **Submit** (creator, `contracts.manage`). Requires at least one plan. The
   contract becomes `submitted` and records who submitted it and when.
2. **Approve** (a different person, `contracts.approve`). Records the approver and
   the time. Self-approval is refused with *“A contract must be approved by
   someone other than the person who submitted it.”*
3. **Activate** (`contracts.approve`). Checks for an overlapping agreement, then
   makes the contract serviceable. Only an active contract can generate
   occurrences or orders.

---

## 6. Amending a contract

Amendments are the only supported way to change agreed terms after approval.

1. **Propose** (`contracts.amend`): summary, effective date, and the changes.
   Supported terms: title, end date, payment terms, contract value, service
   scope, dietary requirements, service-level commitments, billing frequency, and
   per-plan price, quantities, service days, menu name or dietary notes.
2. **Decide** (`contracts.approve`), by someone other than the proposer.
   - Approving applies the change and increments the version of every affected
     plan.
   - Rejecting records the decision reason.
3. Occurrences already generated keep their frozen price and price version, so a
   price change never rewrites history.

> The effective date is recorded and shown, but the change is applied at
> approval time; the implementation does not wait for a future effective date.
> Plan the approval date accordingly.

A closed (`expired`/`terminated`) contract cannot be amended.

---

## 7. Renewal

**Renew** (`contracts.manage`) on an `active` or `expired` contract creates a
**new draft** contract:

- new `CTR-…` reference, `renewed_from_contract_id` pointing at the old one;
- terms and locations copied; `contract_value` may be overridden;
- the previous contract and all its history stay exactly as they were.

The renewal then goes through the normal submit → approve → activate path, and
its plans must be created and activated separately. `auto_renew` and
`renewal_notice_days` are recorded intent only — nothing extends silently.

---

## 8. Suspension, expiry and termination

| Action | Who | Reason | What happens to service |
| --- | --- | --- | --- |
| Suspend | `contracts.approve` | Required | Contract becomes non-serviceable: generation and order creation are refused. Existing occurrences are **not** cancelled automatically |
| Resume | `contracts.approve` | — | Serviceable again; previously generated occurrences are unchanged |
| Expire | `contracts.approve` | — | End of term recorded; no automatic invoice or credit |
| Terminate | `contracts.approve` | Required | Contract closed; occurrences and financial records are **not** deleted or reversed |

If you need the remaining service stopped, cancel the affected occurrences
yourself (before an order exists) — see the recurring meals guide.

---

## 9. Reading the register

**Admin → Service Contracts** shows, per contract: title and reference, plan
count, organisation, type, duration, status, billing frequency, next scheduled
service and recorded contract value. Filters: search, status, contract type.

The contract detail modal adds the organisation profile, primary contact,
locations, plans with prices, the amendment history, the upcoming occurrences
with their linked orders, and the activity log (who did what, when, and why).

---

## 10. What the contract does **not** do

- It does not raise an invoice. Invoices come from the existing
  commercial-document workflow.
- It does not charge, refund or credit anything.
- It does not store signed documents or accept an electronic signature.
- It does not measure service-level performance; `service_level_commitments` is
  free text.
- It does not expire or renew automatically.

See `docs/PHASE-26-OWNER-DECISIONS.md` for the decision behind each boundary and
`docs/PHASE-26-BILLING-AND-INTEGRATION-GUIDE.md` for how orders and documents
connect.
