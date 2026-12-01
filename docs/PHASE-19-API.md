# PHASE 19 — MANAGEMENT REPORTING API

All endpoints are read-only (`GET`), live under the existing `/api/v1` prefix inside the staff-authenticated group (`auth:sanctum` + `EnsureStaffAccount`), and return the existing envelope:

```json
{ "success": true, "data": { } }
```

A permission failure returns `403` with `{ "success": false, "message": "Forbidden. You do not have permission to perform this action." }`. An invalid period returns `422` with Laravel's validation errors. Customer accounts are rejected by the staff guard.

---

## 1. Common query parameters

| Parameter | Values | Notes |
|---|---|---|
| `preset` | `today`, `this_week`, `this_month` (default), `this_quarter`, `custom` | Resolved in `Africa/Accra` |
| `from`, `to` | `YYYY-MM-DD` | Required when `preset=custom`; inclusive; `from` after `to` is rejected with `422` |
| `page` | integer ≥ 1 | Server-side pagination |
| `per_page` | 1–100, default 25 | |
| `search` | ≤ 100 characters | Matches the columns listed per report |

Every response carries the resolved window:

```json
"period": {
  "preset": "this_month", "from": "2026-12-01", "to": "2026-12-31",
  "label": "1 Dec 2026 – 31 Dec 2026", "days": 31, "timezone": "Africa/Accra",
  "previous": { "from": "2026-10-31", "to": "2026-11-30", "label": "31 Oct 2026 – 30 Nov 2026" }
}
```

Paginated reports additionally return:

```json
"pagination": { "page": 1, "per_page": 25, "total": 12, "last_page": 1 }
```

---

## 2. Endpoints

| Method | Path | Permission | Filters |
|---|---|---|---|
| GET | `/admin/reports/overview` | `reports.dashboard.view` | period |
| GET | `/admin/reports/catering` | `reports.catering.view` | period, `status`, `search` (reference, event name, contact) |
| GET | `/admin/reports/corporate` | `reports.corporate.view` | period, `status`, `search` (reference, contact) |
| GET | `/admin/reports/school` | `reports.school.view` | period, `status`, `search` (reference, contact) |
| GET | `/admin/reports/production` | `reports.production.view` | period, `status`, `source_type` (`order`,`catering`,`corporate`,`school`), `search` (job/source reference) |
| GET | `/admin/reports/delivery` | `reports.delivery.view` | period, `dispatch_status`, `search` |
| GET | `/admin/reports/reservations` | `reports.reservations.view` | period, `status`, `resource_mode`, `search` |
| GET | `/admin/reports/quotations` | `reports.quotations.view` | period, `status` (default `issued`), `customer_id`, `organisation_id`, `search` |
| GET | `/admin/reports/receivables` | `reports.receivables.view` | period, `only_outstanding` (`true` default / `false`), `search` |
| GET | `/admin/reports/payments` | `reports.payments.view` | period, `status`, `payment_method` (`cash`,`gateway`), `search` |
| GET | `/admin/reports/refunds` | `reports.refunds.view` | period, `status`, `search` |
| GET | `/admin/reports/customers` | `reports.customers.view` | period, `new_only` (`true`/`false`), `search` |
| GET | `/admin/reports/exceptions` | `reports.exceptions.view` | period |

### 2.1 Overview response

```json
"data": {
  "period": { }, "commercial_visible": true, "financial_visible": true,
  "metrics": [
    { "key": "catering_requests", "label": "Catering requests received",
      "definition": "Catering requests created in the period.", "format": "count",
      "value": 12, "previous": 9, "change": { "percent": 33.3, "absolute": 3, "direction": "up" } },
    { "key": "verified_receipts", "label": "Verified payment receipts", "format": "money",
      "definition": "Successful payment transactions reported in the period.",
      "value": [{ "currency": "GHS", "amount": "4200.00" }],
      "previous": [{ "currency": "GHS", "amount": "3900.00" }] }
  ],
  "notes": ["…"]
}
```

- `change.percent` is `null` when the previous value is `0`; `change.direction` is then `"new"` (or `"flat"` when both are zero).
- Money metrics never carry a `change` object: they list `value` and `previous` per currency.
- `commercial_visible` / `financial_visible` tell the client which groups it may render.

### 2.2 Table reports

Every table report returns `period`, `summary`, `rows`, `pagination`, `definitions`. `definitions` is a map of `figure → plain-language definition` rendered under the table.

| Report | Summary keys | Row keys |
|---|---|---|
| catering | `requests`, `by_status`, `quotations_prepared`, `quotations_issued`, `quotations_accepted`, `quotations_declined`, `awaiting_restaurant_action`, `awaiting_customer_response`, `quoted_value`, `accepted_value`, `invoice_value`, `invoices` | `id`, `reference`, `status`, `request_type`, `event_name`, `event_date`, `guest_count`, `contact_name`, `created_at`, `quotation_number`, `quotation_status`, `quotation_total`, `quotation_currency`, `invoice_number`, `invoice_status`, `invoice_total`, `invoice_currency`, `link` |
| corporate / school | `programmes`, `by_status`, `active`, `awaiting_approval`, `service_days`, `meal_quantity`, `deliveries_scheduled`, `deliveries_completed`, `deliveries_failed`, `deliveries_pending` (+ school: `standard_quantity`, `special_quantity`, `privacy`) | `id`, `reference`, `status`, `days_in_period`, `meal_quantity`, `deliveries_scheduled`, `deliveries_completed`, `deliveries_failed`, `total`, `currency`, `created_at`, `link` |
| production | `jobs`, `by_status`, `by_source`, `planned_quantity`, `completed_quantity`, `incomplete_jobs`, `quality_exceptions`, `packaged_jobs`, `scheduled_dispatches` | `id`, `reference`, `source_type`, `source_label`, `source_reference`, `status`, `fulfilment_method`, `fulfilment_date`, `kitchen_station`, `dispatch_status`, `requires_review`, `planned_quantity`, `link` |
| delivery | `scheduled`, `by_dispatch_status`, `completed`, `failed`, `pending`, `timing{measurable, completed_on_or_before_required, completed_after_required, note}` | `id`, `reference`, `source_type`, `source_label`, `source_reference`, `dispatch_status`, `fulfilment_date`, `location_label`, `dispatched_at`, `delivery_completed_at`, `delivery_failed_at`, `delivery_failure_reason`, `link` |
| reservations | `bookings`, `by_status`, `by_mode`, `guests`, `multi_day`, `confirmed`, `pending`, `completed`, `cancelled_or_declined`, `allocated_tables`, `allocated_venues`, `utilisation{available,reason}`, and with a financial grant `deposits_required`, `amount_paid` | `id`, `reference`, `status`, `resource_mode`, `payment_status`, `party_size`, `starts_at`, `ends_at`, `contact_name`, `customer_name`, `organisation_name`, `link`; financial keys only with the grant |
| quotations | `quotations`, `value` | `id`, `document_number`, `payer`, `issue_date`, `status`, `total`, `currency`, `issued_at`, `last_updated_at`, `days_since_issued`, `link` |
| receivables | `invoices`, `invoice_value`, `allocated`, `credit_applied`, `outstanding` | `id`, `document_number`, `payer`, `issue_date`, `due_date`, `total`, `allocated_amount`, `credit_applied_amount`, `outstanding_balance`, `currency`, `payment_state`, `link` |
| payments | `transactions`, `by_status`, `verified_receipts`, `pending_value`, `failed_value`, `active_allocated`, `reversed_allocated`, `unallocated` | `id`, `transaction_reference`, `payer`, `payment_method`, `provider`, `payment_purpose`, `amount`, `currency`, `status`, `verified`, `active_allocated_amount`, `reversed_allocated_amount`, `unallocated_amount`, `received_at`, `link` |
| refunds | `refunds`, `by_status`, `requested`, `awaiting_approval`, `approved`, `submitted`, `confirmed`, `failed`, `rejected`, `amounts_by_status`, `credit_notes{issued,value}` | `id`, `refund_reference`, `payment_reference`, `payer`, `amount`, `currency`, `status`, `requested_at`, `approved_at`, `submitted_at`, `confirmed_at`, `failed_at`, `rejected_at`, `requested_by_name`, `provider`, `link` |
| customers | `new_customers`, `active_customers`, `orders_placed`, `catering_requests`, `reservations`, `documents_issued`, `payments_received` | `id`, `name`, `email`, `phone`, `is_active`, `catering_requests`, `reservations`, `documents`, `payments` (with grant), `created_at`, `link` |

Money values are returned as two-decimal strings with the row's own `currency`. Summary money values are arrays of `{ currency, amount }`.

### 2.3 Exceptions response

```json
"data": {
  "period": { },
  "summary": { "open_exceptions": 4, "groups_with_exceptions": 3, "groups_visible": 10 },
  "groups": [
    { "key": "invoices_with_outstanding_balance", "label": "Invoices with an outstanding balance",
      "definition": "…", "count": 3, "link": "/admin/commercial-documents", "financial": true }
  ]
}
```

Groups the caller may not see are omitted entirely.

---

## 3. CSV exports

| Path | Requires |
|---|---|
| `/admin/reports/catering/export.csv` | `reports.catering.view` **and** `reports.export` |
| `/admin/reports/corporate/export.csv` | `reports.corporate.view` **and** `reports.export` |
| `/admin/reports/school/export.csv` | `reports.school.view` **and** `reports.export` |
| `/admin/reports/production/export.csv` | `reports.production.view` **and** `reports.export` |
| `/admin/reports/delivery/export.csv` | `reports.delivery.view` **and** `reports.export` |
| `/admin/reports/reservations/export.csv` | `reports.reservations.view` **and** `reports.export` |
| `/admin/reports/quotations/export.csv` | `reports.quotations.view` **and** `reports.export` |
| `/admin/reports/receivables/export.csv` | `reports.receivables.view` **and** `reports.export` |
| `/admin/reports/payments/export.csv` | `reports.payments.view` **and** `reports.export` |
| `/admin/reports/refunds/export.csv` | `reports.refunds.view` **and** `reports.export` |
| `/admin/reports/customers/export.csv` | `reports.customers.view` **and** `reports.export` |

- Accept the same filters as the matching report (`preset`/`from`/`to` and the report's own filters); pagination parameters are ignored.
- Stream the **same filtered query** as the screen, so the file cannot disagree with the visible report.
- Response: `text/csv; charset=UTF-8`, filename `<report>-<from>-to-<to>.csv`.
- Every text cell starting with `=`, `+`, `-`, `@`, tab or carriage return is prefixed with `'` to neutralise spreadsheet formula injection; purely numeric cells are left untouched.
- Reservation and customer exports include their financial columns only when the caller also holds a financial reporting grant.

---

## 4. Not exposed

There is no endpoint for revenue, recognised income, margin, venue utilisation, delivery on-time performance, quotation ageing, or any aggregated “total sales” figure. Those measures either do not exist in the data model or have no agreed definition, and Phase 19 does not invent them.
