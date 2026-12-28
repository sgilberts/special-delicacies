# Staff payment notifications and dashboard

## Notifications

`ServicePaymentNotifier` runs after a provider-verified or staff-confirmed payment has committed. A browser returning from checkout never triggers it. The older reservation flow only emailed the restaurant.

- **One per payment and staff member.** The key is the payment id, so repeated callbacks add nothing.
- **Content.** Customer and reference, service type and reference, payment and invoice references, method, time, this payment, previously paid, paid to date, total, outstanding and payment status. Stored in the new `details` column.
- **Link.** Staff who can open the record go to it: `/admin/reservations?reservation=`, `/admin/catering?request=`, `/admin/corporate-orders?order=` or `/admin/school-orders?order=`. Finance staff without access to that module go to the invoice.
- **Who.** Staff who can both open the record and see its amounts, plus staff with `financials.view`. Access is checked again whenever the notification is shown.

Migration: `2026_12_28_000001_add_details_to_staff_notifications` adds one nullable column.

## Dashboard

The section on `/admin` uses three read-only endpoints under `/api/v1/admin/dashboard/services`:

| Endpoint | Returns |
| --- | --- |
| `GET /` | Counts and totals for each section, and recent payments |
| `GET /{reservations,bookings,bulk}` | Records with `state`, `financial_status`, `outstanding`, `search`, `page`, `per_page` |
| `GET /{source}/{id}/payments` | Payment history for one record |

- **Reservations** are table and seating-area bookings, **bookings** are whole-venue bookings, **bulk** is catering, bulk, corporate and school orders.
- All counts, totals, filters and pages are calculated in the database from the invoice ledger.
- Cancelled and declined work, and reservations not yet agreed, are not counted as owed.

| Section | Needed to view | Needed for amounts |
| --- | --- | --- |
| Reservations, bookings | `reservations.view` or `.manage` | `reservations.financials.view` |
| Catering and bulk | `catering.requests.view` or `catering.orders.view` | `financials.view` or `commercial_documents.view` |
| Corporate, school | `corporate_orders.*`, `school_orders.*` | `financials.view` or `commercial_documents.view` |

Without financial access the server leaves out amounts and invoice numbers, and refuses payment filters and payment history. These rules live in `ServiceAccess`.

## Tests

`ServicePaymentLifecycleTest`, `tests/service-financials.test.mjs`.

## Limits

- The dashboard page itself still needs `orders.view`, `staff.view` or `settings.view`, as before.
- The corporate, school and catering pages already show amounts to staff who can open them. That was not changed.
- On tablets the record table scrolls sideways inside its box.
