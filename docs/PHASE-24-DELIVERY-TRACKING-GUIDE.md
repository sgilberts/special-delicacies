# Phase 24 — Delivery Tracking Guide

**Customer screen:** `/track-order` (public, order reference required)
**API:** `GET /api/v1/orders/track/{orderNumber}` (throttled 20 requests/minute)
**Live channel:** `tracking.{sha256(orderNumber)}`

## 1. What the customer sees

The "Order progress" timeline is one chronological list built from authoritative
records. For a delivery order that went through the full Phase 24 lane it reads:

| # | Milestone | Written by | Source field |
| --- | --- | --- | --- |
| 1 | Order received | order creation | `orders.created_at` |
| 2 | Order confirmed / Being prepared | order status history | `order_status_histories` (mirrored from production) |
| 3 | Ready for dispatch (kitchen handover) | order status history | mirrored when the job reaches `ready_for_dispatch` |
| 4 | Delivery assigned to a driver | dispatch | `delivery_assignment_events` (`assigned` / `reassigned`) |
| 5 | Driver accepted the delivery | driver workspace | `delivery_assignment_events` (`accepted`) |
| 6 | Driver arrived for collection | driver workspace | `delivery_assignment_events` (`arrived`) |
| 7 | Collected from the restaurant | dispatch transition | `production_jobs.collected_at` |
| 8 | On the way to you | dispatch transition | `production_jobs.dispatched_at` |
| 9 | Delivered | driver completion | `production_jobs.delivery_completed_at` |

Exceptions appear where they happened: `A delivery problem was reported`
(`delivery_assignment_events.exception`) and, for a failed delivery,
`The delivery could not be completed` (`delivery_failed_at`). A cancelled assignment
appears as `Delivery assignment updated`.

The current stage is the last event in the list.

## 2. Ordering rules (the Phase 24 correction)

1. **Chronological.** Events are sorted by their recorded timestamp.
2. **Lifecycle tie-break.** Timestamps are stored at second precision, so several
   milestones can share a second. Each milestone carries a fixed sequence weight, and
   the sort uses `(timestamp, sequence)`. `Assigned` therefore never appears after
   `Accepted`, and `Collected` never after `On the way to you`, even when the clock did
   not move.
3. **Prerequisites are enforced.** A milestone is only emitted when its own record
   exists:
   - `On the way to you` requires a recorded collection;
   - `Delivered` requires a recorded delivery start;
   - a delivery that was never assigned shows no assignment, collection or delivery
     milestone at all.
4. **No invented timestamps.** An event without a timestamp is dropped, never rendered
   with an estimated time.
5. **No duplicates, no premature mirror.** The order statuses `out_for_delivery` and
   `delivered` are mirrored from the delivery lane (collection and completion). When the
   delivery lane presents the same fact from its own record, the mirrored order status is
   omitted, so the customer sees "Collected from the restaurant" once and never sees
   "Out for delivery" before it.

## 3. Realtime

The tracking page joins the order's tracking channel. Two events refresh it:

- `order.tracking.updated` — any order status change (Phase 18);
- `order.delivery.milestone` — a delivery milestone (Phase 24, `DeliveryTrackingMilestone`).

Both are broadcast after the database commit, so a rolled-back action never reaches the
customer. The page also polls every 30 seconds and on tab focus as a fallback when the
socket is unavailable.

**Measured in acceptance:** with the customer page open, the driver completed the
delivery through the API; the timeline gained `Delivered` **189 ms** later, with no
navigation and no page reload (`window` state survived, URL unchanged).

## 4. Privacy

The public payload contains milestone labels, times and the current delivery status. It
never contains the driver's name, phone number, vehicle, delivery address, internal
notes, exception descriptions or any financial detail beyond what the order already
shows. This is asserted by `DeliveryTrackingAndBroadcastTest`
("customer tracking shows delivery milestones without private data").

## 5. What is not shown

- A driver is not named; the customer sees "a driver", not "Kofi".
- Assignment, acceptance and arrival are **not** sent as notifications (owner decision
  **O5**). Only order-level status changes produce notification-centre entries.
- No ETA, live map or distance is shown: none is recorded.

## 6. Verification performed in acceptance

Two deliveries were driven end to end. The completed one produced exactly:

```
Order received → Being prepared → Ready for dispatch →
Delivery assigned to a driver → Driver accepted the delivery →
Driver arrived for collection → Collected from the restaurant →
On the way to you → Delivered
```

No `Out for delivery` entry, a single `Delivered` entry, ascending timestamps, no
horizontal scrolling at 1440 / 768 / 390 / 375 px, and no console errors.
