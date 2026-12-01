# Phase 26 — Owner Decisions Register

The owner authorised Phase 26 but not the invention of contract, pricing,
billing or operational policy. Every decision below states the question, the
options, the financial and operational consequences, the safe default that was
implemented, what is blocked while the decision is open, and which independent
features proceeded.

Legend:

- **PROCEED** — implemented with the safe default recorded here; no further
  approval needed for the implemented behaviour.
- **PARTIAL** — a record/visibility part is implemented; the behavioural part is
  blocked.
- **BLOCKED** — requires owner approval; not implemented.
- **APPROVAL STATUS** — all defaults below are **awaiting owner confirmation**.

| ID | Area | Status | Blocks |
| --- | --- | --- | --- |
| D26-01 | Contract types | PROCEED | — |
| D26-02 | Contract approval | PROCEED (independent approval) | Thresholds |
| D26-03 | Effective dates | PROCEED | — |
| D26-04 | Menu and meal pricing | PROCEED (contract price snapshot) | Menu-price overrides |
| D26-05 | Service schedules | PROCEED | Holiday calendars |
| D26-06 | Quantity commitments | PROCEED | Approval of quantity changes |
| D26-07 | Quantity confirmation & cut-off | PARTIAL | Late-change policy |
| D26-08 | Attendance & adjustments | BLOCKED | Automatic credits/refunds |
| D26-09 | Billing frequency | PARTIAL | Automatic invoicing |
| D26-10 | Payment & credit terms | PARTIAL | Credit enforcement |
| D26-11 | Renewal | PROCEED (explicit renewal) | Automatic renewal |
| D26-12 | Suspension & termination | PROCEED | Financial reversal |
| D26-13 | Service-level agreements | PROCEED (free-text record) | Guaranteed targets |
| D26-14 | Recurring generation | PROCEED (rolling 14-day window) | — |
| D26-15 | Contract price changes | PROCEED (amendment + version) | Retroactive repricing |
| D26-16 | Cancellation & missed service | PARTIAL | Refund/credit on cancellation |
| D26-17 | Multiple locations | PROCEED | — |
| D26-18 | Contract documentation | BLOCKED | Signed documents / e-signature |
| D26-19 | Service reporting | PARTIAL | Performance targets |

---

## D26-01 — Supported contract types

**Question.** Which service agreements may the application record?

**Options.** Corporate only; corporate + school; corporate + school + catering;
any organisation type.

**Consequences.** Restricting types keeps reporting and billing unambiguous.
Allowing "other" avoids blocking legitimate recurring food-service agreements
without inventing a new workflow.

**Safe default implemented.** `corporate`, `school`, `catering`, `other`. A
`school` contract requires a school organisation and a `corporate` contract
requires a corporate organisation; the backend rejects a mismatch.

**Blocked.** No unrelated contract type (employment, lease, supply) is accepted.

**Approval status.** Awaiting confirmation of the four-type list.

---

## D26-02 — Contract approval

**Question.** Who creates, reviews and approves a contract, and is independent
approval required?

**Options.** Single-person create-and-activate; creator + independent approver;
approval thresholds by value.

**Consequences.** Self-approval removes the only internal control over a
long-term financial commitment. Thresholds require owner-defined bands.

**Safe default implemented.** `contracts.manage` creates and submits;
`contracts.approve` approves, activates, suspends, resumes, expires and
terminates. The approver must differ from the submitter (super-admin excepted).
Activation requires at least one plan. Every transition is recorded with actor,
previous state, new state, timestamp and reason.

**Blocked.** Value-based approval thresholds and a full approval matrix.

**Independent features that proceeded.** Contract register, plans, occurrences,
quantity confirmation, order generation, organisation representative access.

**Approval status.** Awaiting confirmation of the permission mapping and whether
the independent-approval rule should apply to super-admin too.

---

## D26-03 — Contract effective dates

**Question.** Are start/end dates mandatory, may contracts be open-ended or
future-dated, may contracts overlap, and do they expire automatically?

**Options.** Fixed-term only; open-ended allowed; automatic expiry; manual
closure.

**Safe default implemented.** Start date mandatory, end date optional
(open-ended), future-dated contracts allowed, end date cannot precede start
date. One **active or approved** contract of the same type for the same
organisation may not overlap another; overlap is checked at activation. Expiry is
an explicit action (`contracts.approve`); nothing expires silently.

**Approval status.** Awaiting confirmation of the overlap rule and manual expiry.

---

## D26-04 — Menu and meal pricing

**Question.** How are contract menus and prices established?

**Options.** Live menu price; fixed agreed price; per-meal price; per-person
price; menu-specific price.

**Consequences.** Using the live menu price would silently change what an
organisation pays whenever the menu changes. A contract price that differs from
the menu price must be an explicit contractual record.

**Safe default implemented.** Each plan carries an explicit agreed `unit_price`
and `price_version`; the occurrence freezes both, and the generated order uses
the frozen contract price — never the current menu price. `price_basis` records
`per_meal` or `per_person`. A price change is an approved amendment that bumps
the plan version and applies from its effective date only.

**Blocked.** Nothing for the implemented path. Menu-category pricing matrices are
not implemented.

**Approval status.** Awaiting confirmation that contract pricing may differ from
the published menu price.

---

## D26-05 — Service schedules

**Question.** Which frequencies are supported and how are weekends, holidays and
closures handled?

**Options.** Daily; selected weekdays; weekly; monthly; explicit dates; custom
recurrence.

**Safe default implemented.** `daily`, `weekdays`, `weekly` (selected ISO
weekdays), `monthly` (start-date day-of-month, clamped to month end), and
`explicit_dates`. Each plan may hold `excluded_dates` for holidays, school
closures and exceptional days. Weekends are never included unless selected.

**Blocked.** A shared public-holiday or school-holiday calendar. No holiday is
assumed; closures must be recorded as excluded dates (or cancelled occurrences).

**Approval status.** Awaiting confirmation of the frequency set and the
month-end clamping rule.

---

## D26-06 — Quantity commitments

**Question.** Are quantities fixed, minimum, maximum, estimated or confirmed
daily, and do changes need approval?

**Safe default implemented.** Every plan records a `default_quantity` and
optional `min_quantity`/`max_quantity`. The occurrence starts at the default and
is confirmed per service date. Confirmation outside the agreed range is rejected
(HTTP 422). Every change is written to the occurrence event history with the
previous and new quantity.

**Blocked.** An approval workflow for quantity changes beyond the agreed range;
for now such a change is refused rather than approved.

**Approval status.** Awaiting confirmation of the min/max enforcement rule.

---

## D26-07 — Quantity confirmation and cut-off times

**Question.** Who confirms quantities, how far ahead, and what happens after the
cut-off?

**Safe default implemented.** Organisation representatives with
`contracts.confirm`, and staff with `recurring_meals.confirm`, confirm the
quantity. Each plan records `confirmation_cutoff_hours` (default **48**), from
which the occurrence's `confirmation_deadline` is derived. A confirmation after
the deadline requires `recurring_meals.manage` and an explicit `allow_late`
flag; the late flag is recorded. A confirmed quantity can never be overwritten
silently — every change is an event.

**Blocked.** Any penalty, credit or billing consequence of a late change.

**Approval status.** Awaiting confirmation of the 48-hour default and the
late-change approval rule.

---

## D26-08 — Attendance and meal adjustments

**Question.** How do absences, closures, extra meals, reductions and missed
meals affect billing and commitments?

**Safe default implemented.** None financially. An occurrence can be cancelled
before an order is generated (with a reason). Quantities can be amended before
the order is generated. No credit, refund or discount is produced automatically.

**Blocked.** Any automatic billing adjustment, credit note or refund for
attendance. Those must go through the existing Phase 16/25 workflows with an
explicit owner rule.

**Approval status.** Requires an owner decision before any attendance-driven
financial adjustment is implemented.

---

## D26-09 — Billing frequency

**Question.** Are recurring services invoiced daily, weekly, monthly, per
occurrence, in advance or in arrears?

**Safe default implemented.** The contract records a billing frequency
(`per_occurrence`, `weekly`, `monthly`) and payment terms. **No invoice is raised
automatically.** Invoice history and outstanding balances on a contract are read
from documents already linked through the existing commercial-document workflow,
using the canonical payment-allocation engine.

**Blocked.** Automatic invoice generation, pro-rating, advance/arrears
scheduling.

**Approval status.** Awaiting confirmation of billing frequency options and the
invoice-issuance policy.

---

## D26-10 — Payment and credit terms

**Question.** May organisations be invoiced on terms, are deposits required, is
partial payment allowed, and does an overdue invoice affect service eligibility?

**Safe default implemented.** Payment terms (days and free text) are recorded on
the contract. Credit limits and payment allocation remain in Phase 25; no credit
limit is granted by Phase 26 and credit-limit enforcement stays behind its
existing switch. Overdue invoices do not block service.

**Blocked.** Contract-driven credit granting, deposit requirements, service
suspension for non-payment.

**Approval status.** Awaiting confirmation of invoice-terms eligibility for
corporate organisations and schools.

---

## D26-11 — Contract renewal

**Question.** Automatic or manual renewal, notice period, revised terms,
customer acceptance?

**Safe default implemented.** Renewal is explicit. `POST /contracts/{id}/renew`
creates a **new draft contract** linked by `renewed_from_contract_id`, copying
the terms and locations. The previous contract and all its history stay
unchanged. `auto_renew` and `renewal_notice_days` are recorded as intent only;
nothing is extended silently.

**Blocked.** Automatic renewal execution and customer renewal acceptance.

**Approval status.** Awaiting confirmation of the explicit-renewal rule.

---

## D26-12 — Suspension and termination

**Question.** Who may suspend or terminate, is a reason mandatory, what happens
to pending occurrences, delivered meals and outstanding invoices?

**Safe default implemented.** `contracts.approve` suspends, resumes and
terminates. A reason is mandatory for suspension and termination. Pending
occurrences are **not** deleted or cancelled automatically, and no completed
financial transaction is reversed; the audit history records the decision.

**Blocked.** Automatic cancellation of future occurrences and any invoice
write-off on termination.

**Approval status.** Awaiting confirmation of the termination consequences.

---

## D26-13 — Service-level agreements

**Question.** Which operational commitments are tracked?

**Safe default implemented.** A free-text `service_level_commitments` field on
the contract, visible to staff and to organisation representatives. No delivery
window, preparation window or availability target is invented.

**Blocked.** Measured SLA targets and breach reporting.

**Approval status.** Awaiting owner-supplied commitments.

---

## D26-14 — Recurring service generation

**Question.** How far ahead are occurrences generated, and are they automatic,
on demand, rolling or post-confirmation?

**Safe default implemented.** On demand through
`POST /admin/recurring-plans/{plan}/generate` (staff with
`recurring_meals.generate`), with an optional window and a **14-day rolling
default**, capped at 92 days, clamped to today, the plan dates and the contract
end date. Generation never creates a past date and never duplicates an
occurrence. Orders are generated only from **confirmed** occurrences.

**Approval status.** Awaiting confirmation of the 14-day default window and
whether a scheduler should call the same idempotent endpoint later.

---

## D26-15 — Contract price changes

**Question.** How are price changes applied, approved, notified and preserved?

**Safe default implemented.** A price change is a contract amendment with a
summary, an effective date and structured changes. It must be decided by someone
other than the proposer. Approval bumps the plan version; occurrences already
generated keep their frozen `unit_price` and `price_version`, and invoices are
untouched. No customer notification is sent automatically.

**Blocked.** Customer notification of price changes.

**Approval status.** Awaiting confirmation of the amendment workflow and whether
notification is required.

---

## D26-16 — Cancellation and missed service

**Question.** How do cancellations and missed occurrences affect commitments,
orders, invoices, credit, refunds and reporting?

**Safe default implemented.** An occurrence without a generated order can be
cancelled with a reason; its history is preserved and its status becomes
`cancelled`. Once an order exists, cancellation must go through the existing
order workflow. No credit, refund or invoice adjustment is produced.

**Blocked.** Financial treatment of a cancelled or missed occurrence.

**Approval status.** Requires an owner decision.

---

## D26-17 — Multiple locations and service destinations

**Question.** May one contract cover several campuses, offices or delivery
points with different menus or quantities?

**Safe default implemented.** A contract holds multiple service locations
(label, address, contact, optional delivery zone, optional link to an existing
school delivery location). Each plan targets one contract location (or the whole
organisation). No duplicate organisation record is created.

**Approval status.** Awaiting confirmation that a single contract may span
multiple organisations' sites (currently it may not).

---

## D26-18 — Contract documentation

**Question.** Are signed documents, digital acceptance, attachments or version
history required?

**Safe default implemented.** Version history (amendments) and the activity log
are implemented. Attachments and signatures are **not**: the detail view states
that signed-document storage and electronic signatures are outside the approved
scope. No claim of legal electronic signature is made.

**Blocked.** Uploaded contracts, customer digital acceptance, renewal documents.

**Approval status.** Requires an owner decision and a storage policy.

---

## D26-19 — Service reporting

**Question.** Which operational and management reports are required?

**Safe default implemented.** The contract register shows contracted plans,
next scheduled service and contract value; the occurrence register shows
planned, confirmed and generated quantities, confirmation status, generation
status and the linked order. No performance target or utilisation percentage is
invented.

**Blocked.** Contract utilisation, attendance-adjusted and SLA-breach reporting
(these need D26-08 and D26-13).
