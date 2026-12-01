# Phase 24 — Driver Guide

**Screen:** Admin → Operations → My Deliveries (`/admin/my-deliveries`)
**Permissions:** `driver.deliveries.view_own` to open; `driver.deliveries.accept`,
`driver.deliveries.collect`, `driver.deliveries.update`,
`driver.deliveries.complete`, `driver.deliveries.report_exception` for the actions.

The screen is mobile-first (single column, large touch targets) and shows **only the
deliveries assigned to the signed-in driver**.

## 1. The board

- Header counts: assigned · collected · on the way.
- **Current delivery** card: the most urgent delivery (in transit, then collected, then
  assigned) with reference, customer label, delivery address, customer phone, items,
  and — when the order is cash-on-delivery and unpaid — the delivery fee to collect.
- Sections for assigned, collected, in transit and completed deliveries, plus open
  exceptions.

## 2. The delivery sequence

The primary button follows the delivery's own state:

1. **Accept delivery** — confirms the driver has taken the job.
2. **I have arrived at the restaurant** — records arrival for collection.
3. **Collect order** — the order leaves the kitchen (dispatch becomes
   "Collected by delivery staff"; the customer sees "Collected from the restaurant").
4. **Start delivery** — the delivery is on its way (dispatch becomes "In transit"; the
   customer sees "On the way to you").
5. **Complete delivery** — opens the evidence form: **Received by** (required, at least
   two characters), optional notes, then **Confirm delivery**.

Each action is validated on the server against the delivery's current state; an action
out of sequence is rejected. A delivery can only be completed once, and only while it is
in transit.

Two secondary actions are always available while the delivery is active:

- **Add progress note** — a short operational note, visible to dispatch, not to the
  customer.
- **Report a problem** — category (e.g. customer unavailable, access restriction),
  description, and optionally "mark the delivery as failed". Reporting a problem never
  changes the order's money, and never refunds or cancels anything.

## 3. What a driver cannot do

- See another driver's delivery. The list query is scoped to the driver, and every
  action re-checks ownership — changing the id in the URL returns `403`.
- See a customer's order history, financial details or other customers' orders.
- Record a payment. Completion records proof of delivery only; the cash delivery fee
  stays "pending" until a dispatcher confirms it.
- Change a driver's availability, reassign a delivery, or open fleet administration
  (those need dispatcher/fleet permissions).
- Complete a delivery without a recipient name (the only approved proof method).

## 4. If something goes wrong

1. **Report a problem** with a clear description.
2. If the delivery cannot be completed, tick **mark the delivery as failed** and give a
   reason; the delivery moves to "Failed delivery" and the dispatcher sees it in the
   exception queue.
3. Dispatch resolves the exception with an outcome. The order, its payment and its
   amounts stay untouched until the owner's commercial policy says otherwise.

## 5. Verification performed in acceptance

The full sequence was driven in the browser as the seeded delivery staff account:
Accept → I have arrived → Collect → Start → Complete (recipient "Ama Mensah"). The
delivery moved to "Completed today", the customer timeline gained the matching
milestones in order, and no console error was produced. The workspace rendered without
horizontal scrolling at 390 px and 768 px.
