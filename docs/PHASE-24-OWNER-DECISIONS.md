# Phase 24 — Owner Decisions

This register separates what Phase 24 decided by default (so the phase could ship) from
what still needs the owner's decision. Requirements that depend on an open decision are
marked **BLOCKED**; the implementation deliberately stops at a safe default instead of
inventing policy.

Legend: **Decided** = implemented and documented; **Open** = needs the owner;
**BLOCKED** = scope that cannot be completed until the owner decides.

## 1. Decisions taken by default (implemented)

| # | Decision | Implemented behaviour | Why it is safe |
| --- | --- | --- | --- |
| D1 | Drivers are staff accounts, not a separate login | `driver_profiles.user_id` is unique and attaches to an existing staff account; no credential, role or permission is created by the fleet screen | The existing authentication and permission model stays the only one |
| D2 | Fleet records are archived, never deleted | `status = archived` plus `archived_at`; archiving is refused while the driver has an active delivery | Delivery and audit history survive |
| D3 | One delivery lifecycle | Phase 24 rides on `production_jobs.dispatch_status`; no second status machine or `deliveries` table | No conflicting sources of truth |
| D4 | A driver holds one active delivery at a time | `delivery.driver_active_delivery_limit` defaults to `1` | Prevents silent over-commitment (see O1) |
| D5 | Proof of delivery is recipient confirmation only | `delivery.approved_proof_methods = ['recipient_confirmation']`; completion requires a recipient name of at least two characters | The only evidence the owner has approved (see O2) |
| D6 | Drivers never handle money | Completion records no payment; a cash delivery fee stays pending until a dispatcher confirms receipt (`deliveries.confirm_cash_collection`) | Protects payment integrity and reporting |
| D7 | Exceptions are operational, not financial | Reporting or resolving an exception creates no refund, credit, cancellation or order change | Financial corrections stay in the Phase 16 finance modules (see O4) |
| D8 | Customer tracking stays privacy-filtered | The timeline exposes milestone labels and times only — never driver identity, phone, address or internal notes | Matches the Phase 18 tracking contract |
| D9 | Delivery milestones come from authoritative records | Each milestone uses the timestamp written by the service that performed the action; nothing is synthesised | "Do not invent timestamps" |
| D10 | Assignment and driver actions broadcast after commit on private channels | `DeliveryAssignmentUpdated` (operations + the driver's own channel) and `DeliveryTrackingMilestone` (the order's tracking channel) implement `ShouldDispatchAfterCommit` | No client is told about a rolled-back change |

## 2. Open decisions

### O1 — Driver concurrent delivery capacity — **BLOCKED (policy)**

Phase 24 ships a conservative limit of **one active delivery per driver**
(`DELIVERY_DRIVER_ACTIVE_DELIVERY_LIMIT`, default `1`). A multi-drop capacity policy
(how many, per zone, per vehicle, at peak) has not been approved.

- Impact while open: dispatch cannot deliberately load a driver with a second delivery.
- To close: the owner approves a capacity rule; set the environment value or replace the
  rule in `DeliveryDispatchService::assertDriverCapacity`.

### O2 — Approved proof-of-delivery methods — **BLOCKED (policy)**

Only recipient confirmation is enabled. Photograph, signature and one-time-code proof
are modelled (`delivery_proofs.method`, `confirmation_code_hash`) but disabled.

- Impact while open: completion always requires a named recipient; no image or code
  evidence is accepted.
- To close: the owner approves which methods are acceptable and how they are retained.

### O3 — Who may see the Dispatch Centre — **BLOCKED (role policy)**

The Dispatch Centre route and navigation accept `delivery.dispatch.view` **or**
`deliveries.view`. The seeded `delivery-staff` role holds the legacy
`delivery.dispatch.view`, so a driver can open the Dispatch Centre board (it shows
active deliveries and customer labels, and the assignment controls). The exceptions
panel calls an endpoint that requires `deliveries.view` and therefore returns
`403 Forbidden` for that role, which surfaces as an error toast on the page.

- Impact while open: a driver can see the dispatch board and assign deliveries; the
  exceptions panel is unusable for them.
- Recommendation: decide whether `delivery-staff` keeps dispatch-board visibility now
  that Phase 24 provides a driver workspace. If not, remove `delivery.dispatch.view`
  from that role or tighten the Phase 24 route to `deliveries.view`.
- See the acceptance report, defect **P24-D1**.

### O4 — Delivery exception consequences — **BLOCKED (commercial policy)**

A failed delivery leaves the order and payment untouched. Whether a failed delivery
triggers a re-delivery fee, a refund, a credit note or a cancellation, and who approves
it, is a commercial decision.

- Impact while open: dispatch resolves exceptions with a recorded outcome only.
- To close: define the consequence matrix per exception category.

### O5 — Customer communication for delivery milestones — **BLOCKED (comms policy)**

The customer sees delivery milestones on `/track-order` and receives them live over the
tracking channel. Order-level status notifications (`out_for_delivery`, `delivered`)
continue through the Phase 18 notification centre; **assignment, acceptance, arrival and
exception events do not send a notification.**

- Impact while open: customers are not proactively told "a driver has been assigned".
- To close: approve which milestones are notified, on which channels, and with what
  wording.

### O6 — Late-delivery and SLA policy — **BLOCKED (operations policy)**

No promised-delivery-time, lateness threshold, escalation or re-dispatch rule is
implemented. `required_ready_at` and `fulfilment_date` are shown, and the existing
production overdue flag is unchanged.

- To close: define the delivery SLA, the escalation path and whether lateness is
  measured from dispatch or from the promised time.

### O7 — Vehicle compliance records — **BLOCKED (compliance policy)**

Vehicles carry type, registration, description and an operational status. There is no
inspection date, insurance expiry, roadworthy or licence field, and no blocking rule
based on them.

- To close: approve the compliance fields and the rule for dispatching a vehicle whose
  compliance has lapsed.

### O8 — Driver availability automation — **Decided, confirm**

Availability moves to `assigned` / `on_delivery` automatically from the deliveries in
progress. A dispatcher may only set `on_break` or `unavailable` manually; `assigned` and
`on_delivery` cannot be set by hand.

- To close: confirm this is the intended manual/automatic split.

## 3. Requirements explicitly out of scope

Multi-drop route planning, live GPS/map tracking, customer-facing driver contact,
driver ratings, vehicle telematics and delivery-fee collection by the driver were not
requested and are not implemented.
