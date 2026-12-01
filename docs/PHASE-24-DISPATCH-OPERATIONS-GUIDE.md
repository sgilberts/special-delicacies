# Phase 24 — Dispatch Operations Guide

**Screen:** Admin → Delivery → Dispatch Centre (`/admin/delivery/dispatch`)
**Reporting:** Admin → Delivery → Delivery Operations (`/admin/delivery/operations`)
**Permissions:** `delivery.dispatch.view` or `deliveries.view` to open the board;
`delivery.dispatch.assign` to assign; `delivery.dispatch.reassign` to reassign;
`delivery.dispatch.cancel_assignment` to cancel; `delivery.dispatch.manage` to resolve
exceptions; `deliveries.confirm_cash_collection` to confirm a cash delivery fee;
`reports.delivery.view` or `deliveries.view` for the operations dashboard.

## 1. What appears on the board

A delivery appears once the kitchen has **packaged and handed it over** — production
status `packaged` or `ready_for_dispatch`. Jobs still in preparation never appear.

Each row shows the delivery reference, customer label (or organisation), zone, fulfilment
date, dispatch state, assigned driver and vehicle, assignment/delivery times, any failure
reason, and the assignment controls when the delivery can still be assigned.

Counters: Ready to assign, Assigned, Collected, In transit, Delivered, Failed, Open
exceptions.

Filters: fulfilment date, dispatch state, and a search over reference/customer.

## 2. Assigning a delivery

1. Pick an available **driver** in the row (only active, available drivers are listed,
   each showing its active-delivery count).
2. Optionally pick a **vehicle** (only vehicles that are free and not bound to another
   driver are offered).
3. **Assign.**

Server rules that can reject an assignment (422, message shown as a toast):

- the delivery is not packaged/handed over yet;
- the delivery is already delivered;
- the source order is cancelled;
- the driver is not active/available;
- the driver already holds the allowed number of active deliveries (default 1);
- the vehicle is not dispatchable, belongs to another driver, or is already out;
- the delivery is already assigned to that same driver.

On success the driver's availability becomes `assigned`, an `assigned` event is
appended to the delivery's history, and the operations and driver channels receive the
update.

## 3. Reassigning

**Reassign** requires a **reason** (prompt). Reassignment appends a `reassigned` event
with the previous and new driver, resets acceptance/arrival, and updates both drivers'
availability. A delivery that has been collected or is in transit cannot have its
assignment cancelled, but a dispatcher can still move it to another driver if the
permission allows — the reason is always recorded.

## 4. Cancelling an assignment

**Cancel** (available while the delivery is `assigned`) asks for a reason and returns the
delivery to `awaiting_dispatch`; the driver and vehicle are released and a `cancelled`
event is appended. Collection/in-transit deliveries cannot be cancelled this way.

## 5. Exceptions

The lower panel lists open delivery exceptions reported by drivers (category, delivery,
time, reporter, description). **Resolve** or **Dismiss** requires an outcome note.

Recording or resolving an exception creates **no** refund, credit, cancellation or order
change. What should happen commercially after a failed delivery is an owner decision
(**O4**).

## 6. Cash delivery fee

When an order is paid cash on delivery, the driver is told the fee to collect and the
completion does **not** mark it paid. A dispatcher with
`deliveries.confirm_cash_collection` confirms receipt
(`POST /admin/delivery/deliveries/{job}/confirm-cash`); only then does the delivery fee
become paid. Food and delivery amounts are never changed by Phase 24.

## 7. Delivery Operations dashboard

Operational figures only — no revenue or accounting totals:

- totals: deliveries, awaiting dispatch, assigned, in progress (collected + in transit),
  completed, failed;
- deliveries by driver and by zone (filterable by fulfilment date);
- fleet readiness: available drivers, on delivery, active vehicles, open exceptions.

## 8. Access notes (see also owner decision O3)

The board is reachable by any role holding `delivery.dispatch.view` **or**
`deliveries.view`. The seeded `delivery-staff` role holds the legacy
`delivery.dispatch.view`, so a driver can open the Dispatch Centre and see active
deliveries. The exceptions panel requires `deliveries.view` and therefore returns
`403` for that role, which appears as an error toast. Whether a driver should keep
dispatch-board visibility is an open owner decision.

## 9. Verification performed in acceptance

- Assigned the packaged QA delivery to `Emmanuel Rider` from the board → row showed the
  driver and state "Assigned"; counters moved to Assigned 1; success toast "Delivery
  assigned."
- Delivery Operations then reported 1 delivery, 1 assigned, the driver and the zone.
  After completion it reported 1 delivery, 1 completed.
- The driver's own board showed the delivery; the dispatch board showed the recorded
  assignment time.
