# Phase 24 — Fleet Management Guide

**Screen:** Admin → Delivery → Delivery Fleet (`/admin/delivery/fleet`)
**Permissions:** `fleet.view` to open; `fleet.manage_drivers`, `fleet.manage_vehicles`,
`fleet.manage_availability` to change anything.

## 1. What the screen shows

Three tabs:

- **Overview** — active/available/assigned/on-delivery/suspended drivers, active
  vehicles, active deliveries and the number awaiting dispatch.
- **Drivers** — one card per driver profile: reference (`DRV-0001`), staff account,
  status, availability, active deliveries, availability control and account-status
  control.
- **Vehicles** — one card per vehicle: reference (`VEH-0001`), registration, type,
  assigned driver, status and operational-status control.

## 2. Adding a driver

1. Open **Delivery Fleet → Drivers**.
2. Choose a **staff account** from the list. Only active staff accounts that do not
   already have a driver profile are offered.
3. Optionally override the display name and add a contact phone.
4. **Add driver.**

A driver profile is an operational record attached to the existing staff account. The
screen never creates a login, changes a role or grants a permission. A staff account can
have exactly one driver profile; a second attempt is rejected ("That staff account
already has a driver profile").

**Prerequisite:** the staff account must already hold the driver permissions
(`driver.deliveries.*`). The seeded `delivery-staff` role carries them; a custom role
must be given them in Staff & Permissions first, otherwise the person will have a driver
profile but an empty driver workspace.

## 3. Adding a vehicle

**Vehicles → Add a vehicle**: type (free text, e.g. `Motorbike`), unique registration
number, optional description. Vehicles are optional — a delivery can be assigned
without one. A vehicle can be marked `available`, `in_use`, `maintenance` or `retired`;
only `available` vehicles are offered in the Dispatch Centre.

There is no inspection, insurance or licensing field (owner decision **O7**).

## 4. Driver status and availability

| Field | Values | Who changes it |
| --- | --- | --- |
| Status | `active`, `inactive`, `suspended`, `archived` | `fleet.manage_drivers` |
| Availability | `available`, `on_break`, `unavailable` (manual); `assigned`, `on_delivery` (automatic) | `fleet.manage_availability` for the manual values |

Rules enforced on the server:

- only an **active** driver can take a delivery;
- `assigned` and `on_delivery` are computed from the driver's live deliveries and cannot
  be set by hand;
- a suspended or inactive driver is set to `unavailable` and cannot be assigned;
- **archiving** is refused while the driver holds an active delivery (assigned,
  collected or in transit) — complete or cancel those first;
- archiving keeps the profile and its delivery history; nothing is deleted.

## 5. Verification performed in acceptance

- Created a driver profile for the seeded delivery staff account → `DRV-0001`,
  availability "Available", 0 active deliveries.
- Added vehicle `GT-QA-24` → `VEH-0001`, status Available.
- The fleet dashboard counted the new records immediately (no reload needed beyond the
  screen's own refresh).

## 6. Blocked / not implemented

- Multi-drop capacity policy — a driver holds **one** active delivery (owner decision
  **O1**).
- Vehicle compliance fields and dispatch blocking on lapsed compliance (**O7**).
- Driver ratings, shifts and payroll data.
