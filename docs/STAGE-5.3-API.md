# Stage 5.3 — Availability API

**Endpoint:** `GET /api/v1/admin/reservations/availability`
**Permission:** `reservations.availability.view`
**Behaviour:** read-only evaluation. It never creates, holds or confirms a reservation, and it returns no customer or order detail.

---

## 1. Permission

Registered by migration `2026_11_28_000006_add_reservation_availability_permission.php` and listed in `RoleAndPermissionSeeder`:

| Field | Value |
| --- | --- |
| Name | Check Reservation Availability |
| Slug | `reservations.availability.view` |
| Description | Evaluate table availability for a requested reservation period |
| Granted to | `admin`, `super-admin` |
| Not granted to | `waiter-waitress`, `kitchen-staff`, `delivery-staff` (unchanged) |

The capability is separate from venue configuration because it reports live table occupancy and will be needed by front-desk staff in Stage 5.4. No existing permission was widened.

---

## 2. Request

| Query parameter | Type | Rules |
| --- | --- | --- |
| `venue_id` | integer | required, must exist in `venues` |
| `date` | string | required, `Y-m-d` |
| `start_time` | string | required, `H:i` |
| `end_time` | string | required, `H:i`, strictly later than `start_time` |
| `party_size` | integer | required, 1–65535 |

Example:

```
GET /api/v1/admin/reservations/availability?venue_id=4&date=2026-12-24&start_time=19:00&end_time=21:00&party_size=4
```

Send `Accept: application/json` (as the SPA does) so authentication failures render as JSON.

---

## 3. Success response — `200`

```json
{
  "success": true,
  "data": {
    "available": true,
    "venue": { "id": 4, "name": "Main Dining Room", "code": "MAIN" },
    "period": {
      "date": "2026-12-24",
      "start_time": "19:00",
      "end_time": "21:00",
      "starts_at": "2026-12-24T19:00:00+00:00",
      "ends_at": "2026-12-24T21:00:00+00:00",
      "timezone": "Africa/Accra"
    },
    "party_size": 4,
    "blockers": [],
    "eligible_tables": [
      { "id": 12, "table_number": "T4", "capacity": 6, "table_type": "standard", "operational_status": "available" }
    ],
    "unavailable_tables": [
      {
        "id": 11,
        "table_number": "T3",
        "capacity": 2,
        "table_type": "standard",
        "operational_status": "available",
        "reasons": [
          { "code": "insufficient_capacity", "message": "Table seats 2 guests; the party has 4." }
        ]
      }
    ],
    "counts": { "eligible": 1, "unavailable": 1, "total": 2 }
  }
}
```

### Venue-level refusal

When a venue restriction applies (closed, outside hours, closure, reservations disabled), `available` is `false`, `blockers` carries one or more reasons and `eligible_tables` is empty:

```json
{
  "success": true,
  "data": {
    "available": false,
    "blockers": [
      { "code": "crosses_closing_time", "message": "The requested period extends past the venue closing time." }
    ],
    "eligible_tables": [],
    "unavailable_tables": [],
    "counts": { "eligible": 0, "unavailable": 0, "total": 3 }
  }
}
```

Reason codes are listed in `docs/STAGE-5.3-AVAILABILITY-ENGINE.md` §3–§4.

---

## 4. Errors

| Status | When | Body |
| --- | --- | --- |
| `401` | No valid staff session | `{"success": false, "message": "Unauthenticated."}` |
| `403` | Staff without `reservations.availability.view` | `{"success": false, "message": "Forbidden. You do not have permission to perform this action."}` |
| `422` | Invalid input (bad date/time, party size, unknown venue, end ≤ start) | Laravel validation error with `errors` keyed by field |
| `422` | Venue exists but is not accepting reservations | `{"success": false, "code": "venue_not_eligible", "message": "This venue is not accepting reservations."}` |

An unknown `venue_id` is reported as a validation error on `venue_id` (the `exists` rule runs first). A defensive `404` covers a venue deleted between validation and lookup.

---

## 5. What is never returned

- Customer names, phone numbers, e-mails or identifiers.
- Order numbers, statuses, totals or any order detail.
- Reservation references or internal notes.

Exclusions are explained only by stable reason codes and generic messages, so the response is safe for any staff member holding the permission.
