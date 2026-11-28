# Stage 5.4 — Reservation Lifecycle Management

**Branch:** `stage-5.4-reservation-lifecycle`
**Base:** `stage-5.3-availability-engine` @ `66767fe699ab19a875df711089568025616b0feb` (PR #8 head)
**Scope:** Stage 5.4 only. Deposits, payments, refunds, notifications, reminders, customer self-service, recurring reservations and automatic no-show processing remain out of scope.

---

## 1. What this stage adds

The reservation record has existed since Stage 5.1, and Stage 5.3 built the availability engine and the transactional allocation guard. Both were **latent**: nothing wrote an allocation and nothing changed a status. Stage 5.4 makes them the only way a reservation is created, confirmed, modified, rescheduled, cancelled or closed.

One service owns every write:

```
App\Services\ReservationLifecycleService
```

It is the single caller of `ReservationAllocationGuard` in the application, so the guard is on the real booking path rather than in tests only.

---

## 2. Status model and transition table

The six statuses from Stage 5.1 are reused unchanged — no new status is introduced, and no deposit, expiry or check-in state is invented (those belong to the approved design's later stages).

`App\Models\Reservation::TRANSITIONS` is the authority:

| From | Permitted to |
|---|---|
| `requested` | `under_review`, `confirmed`, `cancelled` |
| `under_review` | `confirmed`, `cancelled` |
| `confirmed` | `completed`, `cancelled`, `no_show` |
| `cancelled` | — (terminal) |
| `completed` | — (terminal) |
| `no_show` | — (terminal) |

Consequences:

- A request may be confirmed directly (a phone booking needs no review step) or taken into review first.
- Only a confirmed booking can complete or no-show.
- Terminal statuses never change again: `ReservationLifecycleService::assertTransitionAllowed()` rejects any attempt with a 422 `invalid_transition`.
- Modification and rescheduling are refused for terminal reservations.

Every permitted transition writes a `reservation_status_histories` row **and** an `admin_audit_logs` entry inside the same database transaction.

---

## 3. Transaction boundaries

| Operation | Transaction content |
|---|---|
| Create | Insert reservation → guard each selected table (row locks) → insert allocations → history + audit |
| Review / confirm / cancel / complete / no-show | Lock the reservation row → re-check the transition → (confirm only) re-run the guard for the held allocations → change status → release allocations when terminal → history + audit |
| Update (details) | Lock the reservation row → capacity re-check when the party size changes → update → history + audit |
| Reschedule | Lock the reservation row → guard every replacement table **while the old allocation is still live** → release the old allocations → write the new allocations and the header → history + audit |

Availability (`ReservationAvailabilityService`) always runs **before** the transaction and is advisory. The guard runs **inside** it and is authoritative. Nothing releases an allocation before its replacement has passed the guard, and any failure rolls the whole operation back.

Audit and history rows are written inside the same transaction as the state change, so an audit failure cannot leave a reservation whose change was never recorded.

### Guard integration details

- Tables are locked in ascending id order, so two concurrent bookings take the row locks in the same order and cannot deadlock each other.
- Both the availability engine and the guard gained one optional parameter, `?int $ignoreReservationId`. A reschedule (and a re-confirmation) must not conflict with the allocation it is replacing. Every other reservation's allocation still blocks. Default `null` preserves the Stage 5.3 behaviour exactly.
- `TableAllocationConflictException` now renders itself as **409** with `{success: false, code, message}`. The message is generic; no other guest's reservation, table occupancy or dine-in order is disclosed.

---

## 4. Capacity and allocation rules

- A reservation holds one or more `reservation_table_allocations` rows; `requested_table_count` and `category` (`single_table` / `multiple_tables`) follow the number of tables actually allocated. `exclusive_venue` is not offered because the allocation model has no venue-level resource.
- Selected tables must belong to the reservation's venue, be active, be offered to reservations, and be in `available` operational state.
- Capacity is consumed by the tables allocated: a single table must seat the whole party; several tables must seat it together. No table-combination or buffer rule is invented.
- A party-size change on an existing reservation re-checks the capacity of the tables it already holds and is refused when they no longer seat the party.
- Dine-in protection is unchanged: an active dine-in order on a table blocks it until the order reaches a terminal status. There is no override and no estimated-duration release.

---

## 5. Permissions

Created by an idempotent migration (`2026_11_28_000008_add_reservation_lifecycle_permissions`) and mirrored in `RoleAndPermissionSeeder`, so a re-seed never removes a grant.

| Slug | Purpose |
|---|---|
| `reservations.view` | List and open reservations |
| `reservations.create` | Create a reservation; customer lookup for the booking form |
| `reservations.update` | Edit party size, customer and notes |
| `reservations.review` | Move a request into review |
| `reservations.confirm` | Confirm a reservation |
| `reservations.allocate.modify` | Reschedule or change the table allocation |
| `reservations.cancel` | Cancel with a reason |
| `reservations.complete` | Complete or mark a no-show |

Granted to **`admin`** and **`super-admin`** only, matching the Stage 5.2/5.3 pattern. No other staff role's access was broadened — see D-5D in the decision register, which records the wider role mapping as an owner decision rather than something this stage decides.

`reservations.update` is the one slug added beyond the Stage 5.0 catalogue, which had no slug for editing an existing reservation's details.

---

## 6. Error responses

| HTTP | Code | When |
|---|---|---|
| 401 | — | No authenticated session |
| 403 | — | Authenticated but not a staff account, or lacking the route's permission |
| 404 | — | Unknown reservation id (JSON body) |
| 409 | `reservation_conflict`, `maintenance_period`, `dine_in_occupancy`, `table_not_available`, `table_not_found` | The allocation guard refused the table |
| 422 | `invalid_transition` | The transition table forbids the change (`from_status`, `to_status` included) |
| 422 | `reservation_period_unavailable` | The venue itself refuses the period (`blockers[]` carries the Stage 5.3 reason codes) |
| 422 | `venue_not_eligible` | The Stage 5.3 availability endpoint's own venue check |
| 422 | validation errors | Malformed or missing fields, unknown venue/customer/table, capacity exceeded |

Conflict bodies contain only `success`, `code` and `message`.

---

## 7. Staff UI

`/admin/reservations` inside the existing admin shell:

- Register with search (reference, customer name, phone), status filter, date range, pagination; a table on desktop and a card list on mobile.
- Detail panel: booking, customer, notes, live and released allocations, full status history, and only the actions the reservation's own transition list permits.
- Create / edit / reschedule dialog with an advisory availability check and explicit table selection.
- Confirmation dialog for every consequential action; cancellation asks for a reason.
- Light / dark / system themes; no horizontal overflow at 375 px.

Frontend availability is advisory only. The backend re-runs the engine and the guard on submit, and a stale selection comes back as the 409 banner inside the dialog.

---

## 8. Known limitations

1. **No reservation deletion.** Cancelling is the way to close a reservation; history is never deleted. There is no hard-delete endpoint by design.
2. **`exclusive_venue` is not selectable** — the allocation model has no venue-level resource, so the category is derived as single/multiple table only.
3. **Cancellation reason is optional at the API level.** The UI always prompts for one; a direct API call may omit it.
4. **No time-based transitions.** Nothing completes or no-shows a reservation automatically; both are staff actions.
5. **Broader role grants are not decided here** (D-5D). Waiters currently cannot view reservations even though the Stage 5.0 catalogue suggested they might.
6. **The booking-form lookups** (`/admin/reservations/customers`, `/admin/reservations/venues`) return only id, name, phone, email / id, name, code, and are gated on the reservation write permissions rather than on customer or venue administration.
