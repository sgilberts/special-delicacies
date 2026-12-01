# Phase 24 — API Reference

All endpoints are under `/api/v1`, require a Sanctum bearer token
(`Authorization: Bearer <staff token>`) unless stated otherwise, and return the standard
envelope:

```json
{ "success": true, "data": { } }
```

| Status | Body | Meaning |
| --- | --- | --- |
| 422 | `{"success":false,"message":"…"}` or `{"success":false,"message":"The given data was invalid.","errors":{…}}` | Validation failure or a rejected domain transition (wrong state, capacity reached, missing reason) |
| 403 | `{"success":false,"message":"Forbidden. You do not have permission to perform this action."}` | Missing permission, or a driver acting on a delivery that is not theirs |
| 401 | `{"success":false,"message":"Unauthenticated."}` | No or expired token |

Permission middleware accepts a comma-separated list with **any-of** semantics.

## 1. Fleet administration

| Method | Path | Permission | Body / query |
| --- | --- | --- | --- |
| GET | `/admin/fleet/dashboard` | `fleet.view` | — |
| GET | `/admin/fleet/drivers` | `fleet.view` | `status`, `availability` |
| GET | `/admin/fleet/driver-candidates` | `fleet.manage_drivers` | — |
| POST | `/admin/fleet/drivers` | `fleet.manage_drivers` | `user_id` (required), `display_name`, `contact_phone`, `status`, `availability`, `notes` |
| PUT | `/admin/fleet/drivers/{driver}` | `fleet.manage_drivers` | `display_name`, `contact_phone`, `notes` |
| PATCH | `/admin/fleet/drivers/{driver}/status` | `fleet.manage_drivers` | `status` = `active\|inactive\|suspended\|archived` |
| PATCH | `/admin/fleet/drivers/{driver}/availability` | `fleet.manage_availability` | `availability` = `available\|on_break\|unavailable` (`assigned` and `on_delivery` are automatic and rejected) |
| GET | `/admin/fleet/vehicles` | `fleet.view` | `status` |
| POST | `/admin/fleet/vehicles` | `fleet.manage_vehicles` | `vehicle_type`, `registration_number` (required), `description`, `notes` |
| PUT | `/admin/fleet/vehicles/{vehicle}` | `fleet.manage_vehicles` | `vehicle_type`, `registration_number`, `description`, `operational_status`, `notes` |

`GET /admin/fleet/dashboard` returns:

```json
{
  "drivers": { "total": 0, "active": 0, "available": 0, "assigned": 0, "on_delivery": 0, "unavailable": 0, "suspended": 0, "archived": 0 },
  "vehicles": { "total": 0, "active": 0, "available": 0, "in_use": 0, "maintenance": 0 },
  "workload": { "active_deliveries": 0, "awaiting_dispatch": 0 }
}
```

A driver row carries `id`, `reference` (`DRV-0001`), `display_name`, `contact_phone`,
`status`, `status_label`, `availability`, `availability_label`, `active_deliveries`,
`staff` (`id`, `name`, `email`) and `vehicles`.

## 2. Dispatch command centre

| Method | Path | Permission | Body / query |
| --- | --- | --- | --- |
| GET | `/admin/delivery/board` | `delivery.dispatch.view` **or** `deliveries.view` | `date`, `dispatch_status`, `search` |
| POST | `/admin/delivery/deliveries/{job}/assign` | `delivery.dispatch.assign` **or** `delivery.dispatch.reassign` | `driver_profile_id` (required), `delivery_vehicle_id`, `reason`, `note` |
| POST | `/admin/delivery/deliveries/{job}/reassign` | `delivery.dispatch.reassign` | same, `reason` required |
| POST | `/admin/delivery/deliveries/{job}/cancel-assignment` | `delivery.dispatch.cancel_assignment` | `reason` (required, min 3) |
| GET | `/admin/delivery/deliveries/{job}/cash` | `deliveries.confirm_cash_collection` **or** `deliveries.view` | — |
| POST | `/admin/delivery/deliveries/{job}/confirm-cash` | `deliveries.confirm_cash_collection` | `note` |
| GET | `/admin/delivery/exceptions` | `deliveries.view` | `resolution_status` |
| PATCH | `/admin/delivery/exceptions/{exception}/resolve` | `delivery.dispatch.manage` | `resolution_status` = `resolved\|dismissed`, `resolution_notes` (required) |
| GET | `/admin/delivery/operations` | `reports.delivery.view` **or** `deliveries.view` | `date_from`, `date_to` (`Y-m-d`, filter on `fulfilment_date`) |

`GET /admin/delivery/board` returns `data` (rows), `counts` and the option lists used by
the screen (`drivers`, `vehicles`). A row carries the delivery reference, source
reference, production and dispatch status and label, fulfilment date, customer label,
zone, organisation, item count, assigned driver and vehicle, the recorded timestamps
(`assigned_at`, `accepted_at`, `arrived_at`, `collected_at`, `dispatched_at`,
`delivered_at`, `failed_at`), `failure_reason`, `has_proof`, `open_exceptions` and
`can_assign`.

`GET /admin/delivery/operations` returns `totals` (`deliveries`, `awaiting_dispatch`,
`assigned`, `in_transit`, `completed`, `failed`, `exceptions_open`), `drivers`,
`zones` and `fleet` (the fleet dashboard payload). It exposes no revenue or accounting
figure.

Assignment rejections (422) include: not packaged/handed over, delivered already,
cancelled order, driver not found, driver not available, driver capacity reached,
vehicle not dispatchable, vehicle belongs to another driver, vehicle already out, and
"record a reason for reassigning".

## 3. Driver workspace

| Method | Path | Permission | Body |
| --- | --- | --- | --- |
| GET | `/driver/deliveries` | `driver.deliveries.view_own` | — |
| GET | `/driver/deliveries/{job}` | `driver.deliveries.view_own` | — |
| POST | `/driver/deliveries/{job}/accept` | `driver.deliveries.accept` | — |
| POST | `/driver/deliveries/{job}/arrive` | `driver.deliveries.update` | — |
| POST | `/driver/deliveries/{job}/collect` | `driver.deliveries.collect` | — |
| POST | `/driver/deliveries/{job}/start` | `driver.deliveries.update` | — |
| POST | `/driver/deliveries/{job}/progress` | `driver.deliveries.update` | `note` (required, 3–500) |
| POST | `/driver/deliveries/{job}/complete` | `driver.deliveries.complete` | `recipient_name` (required, 2–120), `method` (only `recipient_confirmation`), `notes` |
| POST | `/driver/deliveries/{job}/exception` | `driver.deliveries.report_exception` | `category`, `description` (5–1000), `fail` (boolean) |

`GET /driver/deliveries` returns `current` (the first in-transit, then collected, then
assigned delivery), `sections` (`assigned`, `collected`, `in_transit`, `completed`,
`exceptions`) and `counts`.

A delivery payload contains the reference, order number, dispatch status and label,
customer label and phone, delivery address, zone and instructions, required-ready time,
the recorded timestamps, item names and quantities, `cash_delivery_fee_due` /
`cash_delivery_fee_amount`, `has_proof` and the reported exceptions. It never contains
another driver's delivery: every action re-checks ownership and answers `403` otherwise.

## 4. Customer tracking

| Method | Path | Auth | Notes |
| --- | --- | --- | --- |
| GET | `/orders/track/{orderNumber}` | public, throttle 20/min | Phase 18 endpoint; Phase 24 adds delivery milestones to `data.timeline` and the current delivery state to `data.production_progress.milestones[]` |

Timeline event shape: `{ "key": string, "at": ISO-8601, "label": string, "status": string|null }`,
sorted chronologically with a lifecycle tie-break. Delivery milestone labels:
`Delivery assigned to a driver`, `Driver accepted the delivery`,
`Driver arrived for collection`, `Collected from the restaurant`,
`On the way to you`, `Delivered`, `A delivery problem was reported`,
`The delivery could not be completed`, `Delivery assignment updated`.

`production_progress.milestones[]` carries `delivery_status` and `delivery_milestone`
for a delivery job, plus `delivered_at`. No driver identity, phone number, address or
note is present in the payload.

## 5. Broadcast channels

| Channel | Authorised | Events |
| --- | --- | --- |
| `private-delivery.operations` | dispatch staff, delivery operations and fleet visibility (`DeliveryChannelAccess::operations`) | `DeliveryAssignmentUpdated` |
| `private-delivery.driver.{userId}` | the signed-in driver only, plus Super Admin | `DeliveryAssignmentUpdated` |
| `tracking.{sha256(orderNumber)}` (public) | anyone holding the order reference | `order.tracking.updated`, `order.delivery.milestone` |

All Phase 24 events implement `ShouldDispatchAfterCommit`: a rolled-back assignment or
driver action publishes nothing.
