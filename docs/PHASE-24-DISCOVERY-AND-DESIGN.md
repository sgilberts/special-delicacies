# Phase 24 — Discovery and Design: Delivery Fleet Management, Dispatch and Driver Operations

Status: implemented. This document records the discovery that shaped Phase 24 and the
design that was actually built. Where the implementation differs from the original
intention, the implementation is described.

## 1. Scope

Phase 24 adds the operational layer between a packaged delivery and a delivered order:

- delivery fleet records (drivers and vehicles);
- a dispatch command centre that assigns and reassigns deliveries;
- an authenticated driver workspace for the driver's own deliveries;
- customer-safe delivery milestones on the existing order-tracking timeline;
- delivery operations reporting (volumes, workload, exceptions).

It does not add a second delivery lifecycle. The Phase 17 dispatch lane on
`production_jobs` (`dispatch_status`) remains the single authoritative delivery state
machine, and the Phase 18 tracking timeline remains the single customer-facing
presentation layer.

## 2. Discovery findings

| Finding | Consequence for the design |
| --- | --- |
| Phase 17 already models a delivery as a `production_jobs` row with `dispatch_status` (`awaiting_dispatch → assigned → collected_by_driver → in_transit → delivered`, plus `failed`) and timestamps (`dispatch_assigned_at`, `collected_at`, `dispatched_at`, `delivery_completed_at`, `delivery_failed_at`). | Phase 24 adds assignment detail and evidence around that row. It does not introduce a `deliveries` table or a parallel status column. |
| The kitchen handover already sets `ready_at` when a delivery job reaches `ready_for_dispatch`, and `packaged_at` at packaging. | "Preparation and kitchen handover" milestones are derived from those existing columns; no new timestamp was invented. |
| Orders mirror production and dispatch progress (`mirrorToSource`, `mirrorDispatchToSource`): a delivery order moves to `out_for_delivery` when the driver collects and to `delivered` when the delivery completes. | The order status history therefore duplicates two delivery facts. The tracking layer now hides those two mirrored statuses when the delivery lane presents the same fact, so the customer reads one coherent lifecycle. |
| Phase 18 owns `TrackingTimeline`, the public tracking endpoint (`/orders/track/{orderNumber}`) and the `OrderTrackingUpdated` broadcast on a capability-addressed channel. | Phase 24 contributes delivery milestones to that timeline instead of building a second tracking surface. |
| Staff authentication, roles and permissions already exist, with a `delivery-staff` role used by the legacy delivery order screens. | Driver profiles attach to existing staff accounts. No credentials, roles or permissions are duplicated. Phase 24 adds separate permission slugs so a driver can work their own deliveries without gaining dispatch or fleet administration. |
| The application runs on MySQL in the delivered environment, with Reverb for realtime. | Concurrency (row locks, capacity checks) and broadcast-after-commit were designed for MySQL, not SQLite. |

## 3. Domain model

New tables (additive migrations only):

- `driver_profiles` — one row per staff account that drives. `reference` (`DRV-0001`),
  `display_name`, `contact_phone`, `status` (`active|inactive|suspended|archived`),
  `availability` (`available|assigned|on_delivery|on_break|unavailable`), `notes`,
  `archived_at`. Archiving is used instead of deletion so delivery history survives.
- `delivery_vehicles` — `reference` (`VEH-0001`), `vehicle_type`, unique
  `registration_number`, `is_active`, `operational_status`
  (`available|in_use|maintenance|retired`), optional `assigned_driver_id`.
- `delivery_assignment_events` — append-only history: `assigned`, `reassigned`,
  `cancelled`, `accepted`, `arrived`, `progress`, `exception`, `status`. Carries the
  dispatch status before/after, driver, vehicle, actor, reason and meta.
- `delivery_proofs` — one row per delivery: `method` (only `recipient_confirmation` is
  approved), `recipient_name`, optional notes, `recorded_by`, `recorded_at`.
- `delivery_exceptions` — `category`, `description`, `reported_by`, `reported_at`,
  `delivery_state`, `resolution_status` (`open|resolved|dismissed`), resolver, notes.

`production_jobs` additions: `driver_profile_id`, `delivery_vehicle_id`,
`driver_accepted_at`, `driver_arrived_at`. No financial column is added or changed.

## 4. Lifecycle design

### 4.1 Dispatch state machine (unchanged, Phase 17)

```
awaiting_dispatch → assigned → collected_by_driver → in_transit → delivered
        ↓              ↓              ↓                  ↓
      failed        failed         failed             failed
failed → awaiting_dispatch (re-queue after a recorded reason)
assigned → awaiting_dispatch (assignment cancelled)
```

Guards enforced in `ProductionWorkflowService::updateDispatch`:

- the job must be a delivery whose production is `packaged`, `ready_for_dispatch` or
  `completed`;
- `collected_by_driver` and `in_transit` require an assigned driver;
- `failed` requires a reason of at least three characters;
- timestamps are written only by the transition that owns them.

### 4.2 Assignment rules (`DeliveryDispatchService`)

- a delivery is assignable once the kitchen has packaged and handed it over
  (`packaged`, `ready_for_dispatch`);
- a delivered delivery cannot be reassigned;
- a cancelled order cannot be dispatched;
- the driver must be `active` and `available`;
- reassignment requires a recorded reason;
- a driver may hold at most `delivery.driver_active_delivery_limit` active deliveries
  (default **1**, an explicit conservative default — see the owner decisions);
- a vehicle is optional; if chosen it must be dispatchable, must not belong to another
  driver and must not already be out on another active delivery;
- assignment clears `driver_accepted_at` / `driver_arrived_at` and appends an
  `assigned` or `reassigned` event.

### 4.3 Driver actions (`DriverDeliveryService`)

Every action runs inside a transaction that locks the job row, then proves the signed-in
user owns the delivery (assigned user id or the driver profile linked to their account).

| Action | Allowed from | Effect |
| --- | --- | --- |
| accept | `assigned`, not yet accepted | `driver_accepted_at`, `accepted` event |
| arrive | `assigned` or `collected_by_driver`, not yet arrived | `driver_arrived_at`, `arrived` event |
| collect | `assigned` | dispatch → `collected_by_driver`, `collected_at` |
| start | `collected_by_driver` | dispatch → `in_transit`, `dispatched_at` |
| progress | active assignment | `progress` event with a note |
| complete | `in_transit` | proof row + `delivered`, `delivery_completed_at`, `completed_at` |
| exception | active assignment | exception row + `exception` event; optional immediate failure with a reason |

Completion never records a payment: the delivery fee and food amount keep their own
status, and a cash delivery fee stays pending until a dispatcher confirms it.

### 4.4 Customer tracking design

The customer timeline is derived, read-only and privacy-filtered. For a delivery order it
presents, in this order:

1. `Order received` (order `created_at`)
2. order status history: `Being prepared`, `Ready for dispatch` (kitchen handover)
3. `Delivery assigned to a driver` (assignment event)
4. `Driver accepted the delivery` (event)
5. `Driver arrived for collection` (event)
6. `Collected from the restaurant` (`collected_at`)
7. `On the way to you` (`dispatched_at`, only once collection is recorded)
8. `Delivered` (`delivery_completed_at`, only once the delivery started)

Exceptions (`A delivery problem was reported`) and failures (`The delivery could not be
completed`) appear at their own recorded time. Nothing without a recorded timestamp is
shown, no timestamp is synthesised, and no driver identity, contact number, address or
note is exposed.

Two order statuses that the delivery lane already presents — `out_for_delivery` and
`delivered` — are omitted from the order history portion so the customer never sees a
later delivery fact before the event that must precede it, and never sees the same fact
twice.

## 5. Non-goals

- No route optimisation, multi-drop planning or live map tracking.
- No customer-facing driver identity, phone number or live location.
- No delivery-fee or order-payment authority for drivers.
- No vehicle inspection, insurance or licensing workflow.
- No second status machine or duplicated delivery record.

## 6. Screens

| Route | Screen | Access |
| --- | --- | --- |
| `/admin/delivery/fleet` | Delivery Fleet (overview, drivers, vehicles) | `fleet.view` (manage with `fleet.manage_drivers` / `fleet.manage_vehicles` / `fleet.manage_availability`) |
| `/admin/delivery/dispatch` | Dispatch Centre | `delivery.dispatch.view` or `deliveries.view` |
| `/admin/delivery/operations` | Delivery Operations | `reports.delivery.view` or `deliveries.view` |
| `/admin/my-deliveries` | Driver Workspace | `driver.deliveries.view_own` |
| `/track-order` | Public customer tracking | public (order reference) |
