# Public Customer Experience, Reservation Lifecycle and Integration Remediation

Date: 2026-12-05
Branch: `reservation-system-remediation`

This report covers the remediation of the public customer experience, the
reservation lifecycle, reservation notifications, the delivery-zone link on
saved addresses, and the customer portal authentication states.

## 1. Reservation duration (1–24 hours)

- `ReservationAvailabilityService::buildWindow()` now treats an explicit
  `duration_minutes` as authoritative and derives the end from the start, so a
  24-hour booking crosses midnight instead of wrapping to the same clock time.
  A legacy `end_time` without a duration keeps the original same-day rule.
- The selected duration is validated against the configured policy
  (`min_duration_minutes` = 60, `max_duration_minutes` = 1440 by default).
- A duration booking must still start inside service hours; a booking that
  runs past closing is allowed only when it uses the duration selector.
- The public booking page offers every whole hour from 1 to 24 and shows the
  resolved end (`Ends 2026-12-07 at 19:00`).
- Customer-facing date ranges now repeat the end date when a booking crosses
  midnight (history list and reservation detail).

## 2. Reservation lifecycle

- `Reservation::TRANSITIONS` defines the allowed status changes, and
  `canTransitionTo()` exposes them. `completed` is reachable only from
  `confirmed`; every terminal status has no outgoing transition.
- `ReservationService::complete()` rejects anything that is not confirmed, so a
  new or merely accepted booking can never be completed directly.
- A cancelled or declined booking cannot be completed, reallocated or modified.

## 3. Reservation notifications

- `LifecycleNotifier::reservationEvent()` takes a `notifyStaff` flag. Every new
  reservation — including a table or seating-area booking that confirms
  immediately because its category needs no approval — now raises one
  in-app notification for staff holding `reservations.view`.
- Pending requests produce exactly one staff notification; staff actions on an
  existing booking are not echoed back to staff.

## 4. Delivery zones on saved addresses

- `customer_addresses.delivery_zone_id` links an address to a validated,
  active `delivery_zones` row (migration
  `2026_12_14_000001_add_delivery_zone_to_customer_addresses`).
- The address API accepts `delivery_zone_id`, rejects an inactive or unknown
  zone with a validation error, and returns `delivery_zone_id` plus
  `zone_name` for the customer's address book.
- The customer address page selects a zone from the live zone list and shows
  the linked zone on each saved address.

## 5. Customer portal and authentication

- The reservation history page now has status filters with counts, a loading
  state, an error state with retry, a session-expired state with a sign-in
  link, and pagination.
- The reservation detail page shows the full interval (including a cross-
  midnight end date), the payment hold deadline, and a busy state on cancel.
- The corporate and school portals handle an expired session by dropping the
  rejected token (`clearCustomerSession()`) and offering sign-in, and the
  school portal now distinguishes the verification gate from a permission
  problem.
- **Registration was broken**: the API requires `password_confirmation` but the
  form never sent it, so no customer could create an account. The form now has
  a confirm-password field, matches the 10-character minimum, and sends the
  confirmation value.

## 6. Verification

Backend (`docker compose exec api ./vendor/bin/phpunit`):

- Full suite: **1269 tests, 7701 assertions, 8 skipped, 0 failures**.
- New `PostPhase25ReservationRemediationTest` covers 1-hour and 24-hour
  durations, cross-midnight end dates, policy minimum/maximum rejection,
  availability derived from the duration, the completion transition guards,
  staff notification counts, and the address delivery-zone validation.

Frontend:

- `npx tsc -b` — clean.
- `npm run lint` — 0 errors (176 pre-existing warnings).

Browser checks (preview, real gestures):

- Public booking page lists 24 duration options (1–24 hours) and resolves a
  24-hour selection to the next day.
- Customer registration succeeds through the form and lands on the account.
- Reservation history renders the booking with filters and the full interval.
- Reservation detail shows both dates; cancelling through the button moves the
  booking to `cancelled` (confirmed in the database).
- An address saved with a delivery zone shows the zone name, and removing it
  deletes the address.
- Corporate and school portals render for a signed-in customer.
- An expired token on the history and school pages shows the session-expired
  message with a sign-in link.

## 7. Notes

- The whole-venue category still requires staff approval, so a public
  whole-venue booking starts as `pending`; table and seating-area bookings
  confirm immediately and notify the reservations desk.
- The development database has no bookable tables or seating areas, so table
  bookings could not be driven end to end in the browser; the 24-hour table
  path is covered by the feature tests.
