# Stage 5.4 — Reservation Lifecycle API

All endpoints live under `/api/v1`, require a Sanctum **staff** session (`auth:sanctum` + `EnsureStaffAccount`), and enforce the listed permission server-side. A hidden button is never the authorisation.

Response envelope: `{ "success": true, "data": …, "message"?: "…" }`. Lists add `meta: { current_page, last_page, per_page, total }`.

---

## 1. Lookups used by the booking form

### `GET /admin/reservations/customers?search=`
Permission: `reservations.create` **or** `reservations.update`.

Returns up to 10 active, non-archived customers matching name, phone or email:

```json
{ "success": true, "data": [{ "id": 12, "name": "Ama Mensah", "phone": "0209000001", "email": "ama@example.test" }] }
```

### `GET /admin/reservations/venues`
Permission: `reservations.create` **or** `reservations.update` **or** `reservations.allocate.modify`.

```json
{ "success": true, "data": [{ "id": 1, "name": "Main Dining Room", "code": "MAIN", "operational_status": "active", "reservation_enabled": true }] }
```

---

## 2. Register and detail

### `GET /admin/reservations`
Permission: `reservations.view`.

Query parameters: `status` (one of the six statuses), `venue_id`, `date_from` (`Y-m-d`), `date_to` (`Y-m-d`), `search` (reference / customer name / phone), `page`, `per_page` (1–100, default 20).

Each row:

```json
{
  "id": 41, "reference": "RES-20261128-98D070", "status": "confirmed", "category": "single_table",
  "customer": { "id": 12, "name": "Ama Mensah", "email": "ama@example.test", "phone": "0209000001" },
  "venue": { "id": 1, "name": "Main Dining Room", "code": "MAIN" },
  "reservation_date": "2026-12-20", "start_time": "19:00", "end_time": "21:00",
  "guest_count": 3, "requested_table_count": 1,
  "tables": [{ "allocation_id": 8, "table_id": 3, "table_number": "V1", "capacity": 4 }],
  "created_at": "2026-11-28T22:48:00+00:00"
}
```

### `GET /admin/reservations/{id}`
Permission: `reservations.view`.

Adds `organisation`, `special_instructions`, `internal_notes`, `created_by`, `updated_at`, `is_terminal`, `allowed_transitions` (drives the UI actions), `allocations` (including released rows, with `released_at`) and `status_history` (`previous_status`, `new_status`, `action`, `reason`, `changed_by`, `created_at`).

---

## 3. Lifecycle operations

### `POST /admin/reservations` — permission `reservations.create`

```json
{
  "customer_id": 12, "venue_id": 1, "reservation_date": "2026-12-20",
  "start_time": "19:00", "end_time": "21:00", "guest_count": 3,
  "table_ids": [3], "special_instructions": "Anniversary dinner.",
  "internal_notes": null, "organisation_id": null
}
```

`201 Created` with the detail payload. The reservation starts as `requested` and its tables are held immediately.

| Failure | Response |
|---|---|
| Missing/invalid field, unknown customer/venue/table, table from another venue, table not offered to reservations, capacity exceeded | `422` + `errors` |
| Venue closed / outside hours / reservations disabled | `422` `reservation_period_unavailable` + `blockers[]` |
| Table in maintenance, occupied by another reservation or a live dine-in order | `409` + reason code |

### `PUT /admin/reservations/{id}` — permission `reservations.update`

Accepts only `customer_id`, `organisation_id`, `guest_count`, `special_instructions`, `internal_notes`, `reason`. Period, venue and tables are deliberately absent — those move through reschedule. A party size the held tables cannot seat is refused with `422` on `guest_count`.

### `POST /admin/reservations/{id}/review` — permission `reservations.review`
Body: `{ "reason": "…" }` (optional). `requested → under_review`.

### `POST /admin/reservations/{id}/confirm` — permission `reservations.confirm`
Body: `{ "reason": "…" }` (optional). `requested|under_review → confirmed`. The held allocations are re-proved through the guard inside the transaction; a table that has since been taken returns `409`.

### `POST /admin/reservations/{id}/reschedule` — permission `reservations.allocate.modify`

```json
{ "venue_id": 1, "reservation_date": "2026-12-21", "start_time": "18:00", "end_time": "20:00", "guest_count": 3, "table_ids": [2], "reason": "Guest asked to move." }
```

Every field is optional; at least one of `venue_id`, `reservation_date`, `start_time`, `end_time`, `guest_count`, `table_ids` must be present. Omitted values keep the current ones. The replacement is proved before the old allocation is released; a refusal leaves the reservation exactly as it was.

### `POST /admin/reservations/{id}/cancel` — permission `reservations.cancel`
Body: `{ "reason": "…" }` (optional, stored on the history row). Terminal; releases allocations; never refunds, credits or reverses anything.

### `POST /admin/reservations/{id}/complete` — permission `reservations.complete`
`confirmed → completed`. Releases allocations.

### `POST /admin/reservations/{id}/no-show` — permission `reservations.complete`
`confirmed → no_show`. Releases allocations. No automatic no-show policy exists.

---

## 4. Error bodies

```json
{ "success": false, "code": "reservation_conflict", "message": "Table is already allocated to an overlapping reservation." }
```

```json
{ "success": false, "code": "invalid_transition", "message": "A cancelled reservation cannot be changed to confirmed.", "from_status": "cancelled", "to_status": "confirmed" }
```

```json
{ "success": false, "code": "reservation_period_unavailable", "message": "This venue cannot take a reservation for the requested period.", "blockers": [{ "code": "venue_closure", "message": "Venue is closed during this period." }] }
```

A conflict never names another reservation, customer or dine-in order.

---

## 5. Stage 5.3 availability endpoint (extended)

`GET /admin/reservations/availability` — permission `reservations.availability.view` — now accepts an optional `reservation_id`. It excludes that reservation's own live allocations from the overlap evaluation, so a reschedule can evaluate the period it is moving to before releasing what it holds. Results remain advisory; the guard decides under lock.
