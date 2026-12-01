# PHASE 19 — METRIC DEFINITIONS

Every figure exposed by the management reports is listed here with its source table, its date basis, what it includes and excludes, and — where relevant — what is deliberately **not** calculated.

Three rules apply to every metric in this document:

1. **No invented measure.** A figure exists only because an authoritative record already stores it.
2. **Currency separation.** Amounts are summed per currency and returned as `{currency, amount}` rows. No conversion, no combined total.
3. **Period basis.** `from`/`to` are inclusive calendar dates in the business timezone (`Africa/Accra`). The comparison window is the immediately preceding window of the same number of days.

---

## 0. Period presets

| Preset | Window |
|---|---|
| `today` | Today in the business timezone |
| `this_week` | Monday → Sunday of the current week |
| `this_month` | First → last day of the current month |
| `this_quarter` | First → last day of the current quarter |
| `custom` | The supplied `from` and `to` dates, inclusive; an inverted range is rejected |

`previous` = the same number of days immediately before `from`. A zero baseline produces `percent: null` and `direction: "new"`; it never produces an infinite percentage.

---

## 1. Management overview (`/admin/reports/overview`)

Operational metrics use the selected period unless marked **snapshot**.

| Metric | Definition | Source | Basis |
|---|---|---|---|
| `catering_requests` | Catering requests created in the period | `catering_requests` | `created_at` |
| `catering_awaiting_restaurant_action` | Requests created in the period still `received`, `under_review`, `awaiting_clarification` or `quotation_preparation` | `catering_requests.status` | `created_at` |
| `catering_awaiting_customer_response` | Requests created in the period whose status is `quotation_issued` | `catering_requests.status` | `created_at` |
| `quotations_issued` | Quotations issued in the period | `commercial_documents` (`quotation`) | `issued_at` |
| `quotations_accepted` | Quotations accepted by the customer in the period | `commercial_documents` | `accepted_at` |
| `quotations_declined` | Quotations declined by the customer in the period | `commercial_documents` | `declined_at` |
| `quotations_awaiting_response` | **Snapshot** of quotations whose status is `issued`. No deadline exists, so nothing is “overdue” | `commercial_documents` | — |
| `corporate_programmes_active` | **Snapshot** of corporate meal orders with status `approved` | `corporate_meal_orders` | — |
| `corporate_programmes_awaiting_approval` | **Snapshot** with status `pending_approval` | `corporate_meal_orders` | — |
| `school_programmes_active` | **Snapshot** of school meal orders with status `approved` | `school_meal_orders` | — |
| `school_programmes_awaiting_approval` | **Snapshot** with status `pending_approval` | `school_meal_orders` | — |
| `scheduled_meal_quantity` | Meals on **approved** corporate and school service days inside the period | `corporate_meal_order_items` + `corporate_meal_order_days`, `school_meal_order_items` + `school_meal_order_days` | `service_date` |
| `production_jobs` | Production jobs whose fulfilment date is inside the period | `production_jobs` | `fulfilment_date` |
| `production_completed` | Those jobs with status `completed` | `production_jobs` | `fulfilment_date` |
| `production_incomplete` | Those jobs that are neither `completed` nor `cancelled` | `production_jobs` | `fulfilment_date` |
| `deliveries_scheduled` | Delivery production jobs inside the period | `production_jobs` (`fulfilment_method = delivery`) | `fulfilment_date` |
| `deliveries_completed` | Those with `dispatch_status = delivered` | `production_jobs` | `fulfilment_date` |
| `deliveries_failed` | Those with `dispatch_status = failed` | `production_jobs` | `fulfilment_date` |
| `reservations` | Reservations starting in the period, every status | `reservations` | `starts_at` |
| `reservation_guests` | Party size of those reservations, excluding `cancelled`, `declined` and `expired` | `reservations.party_size` | `starts_at` |
| `new_customers` | Customer accounts created in the period | `customers` | `created_at` |
| `open_exceptions` | Open exception items the **current user** may see (see §13) | exception groups | mixed |

Commercial and financial metrics are returned only when the caller holds the relevant grant:

| Metric | Definition | Source | Basis | Requires |
|---|---|---|---|---|
| `quoted_value` | Total of quotations issued in the period. **Not** an invoice and **not** a receipt | `commercial_documents.total` | `issued_at` | `reports.quotations.view` or a financial reporting grant |
| `accepted_value` | Total of quotations accepted in the period | `commercial_documents.total` | `accepted_at` | as above |
| `invoice_value_issued` | Total of invoices issued in the period. An invoice is not proof of payment | `commercial_documents.total` | `issued_at` | financial reporting grant |
| `outstanding_receivables` | **Snapshot** across issued, unvoided invoices: total − active allocations − applied credit, floored at zero | see §7 | — | financial reporting grant |
| `verified_receipts` | Successful payment transactions reported in the period | `payment_transactions` (`status = succeeded`) | `reporting_date` | financial reporting grant |
| `active_allocations` | Allocations made in the period that have no reversal | `payment_allocations` | `allocated_at` | financial reporting grant |
| `unallocated_receipts` | Successful receipts in the period not covered by an active allocation. **Not** an invoice payment | `payment_transactions` − active allocations | `reporting_date` | financial reporting grant |
| `refunds_awaiting_action` | Refunds requested in the period still `requested`, `approved`, `submitting` or `submitted` | `refund_requests` | `requested_at` | financial reporting grant |
| `refunds_completed` | Refunds confirmed in the period | `refund_requests` (`status = confirmed`) | `confirmed_at` | financial reporting grant |
| `refund_amounts_awaiting` / `refund_amounts_completed` | Amount of those refunds, per currency | `refund_requests.amount` | as above | financial reporting grant |
| `credit_note_adjustments` | Credit notes issued in the period. An adjustment, not a cash refund | `commercial_documents` (`credit_note`) | `issued_at` | financial reporting grant |

**Never computed:** revenue, recognised income, gross margin, profit, cash-flow position, or any single “total sales” figure that adds quotations, invoices, receipts or credit notes together.

---

## 2. Event catering (`/admin/reports/catering`)

| Figure | Definition |
|---|---|
| `requests` | Catering requests created in the period |
| `by_status` | Count per stored status |
| `quotations_prepared` | Requests in the period with a linked quotation row |
| `quotations_issued` | Linked quotation status `issued`, `accepted`, `declined` or `expired` |
| `quotations_accepted` / `quotations_declined` | Linked quotation status `accepted` / `declined` |
| `awaiting_restaurant_action` | `received`, `under_review`, `awaiting_clarification`, `quotation_preparation` |
| `awaiting_customer_response` | `quotation_issued` |
| `quoted_value` | Sum of linked quotation totals, per currency |
| `accepted_value` | Sum of linked quotation totals where the quotation is `accepted` |
| `invoice_value` | Sum of linked invoice totals, per currency. Not proof of payment |
| `invoices` | Requests in the period with a linked invoice |

Row columns: request reference, event, status, event date, guest count, linked quotation number/status/value, linked invoice number/value, requested timestamp, drill-down to `/admin/catering`.

---

## 3. Corporate programmes (`/admin/reports/corporate`)

A **programme** is one weekly meal order. A **scheduled delivery** is one production job for one service day. They are counted separately so one recurring programme is never reported as one completed delivery.

| Figure | Definition |
|---|---|
| `programmes` | Programmes created in the period |
| `by_status`, `active`, `awaiting_approval` | Snapshot counts by stored status |
| `service_days` | Service days of **approved** programmes falling inside the period |
| `meal_quantity` | Meals ordered across those service days |
| `deliveries_scheduled` | Production jobs (`source_type = corporate`) with a fulfilment date in the period |
| `deliveries_completed` / `deliveries_failed` / `deliveries_pending` | Those with `dispatch_status` `delivered` / `failed` / anything else |

Row columns: programme reference, status, service days in period, meal quantity, completed/scheduled deliveries, order value.

---

## 4. School programmes (`/admin/reports/school`)

Identical to §3 with `source_type = school`, plus:

| Figure | Definition |
|---|---|
| `standard_quantity` | Meals on approved service days whose `dietary_profile = standard` |
| `special_quantity` | Meals on those days outside the standard profile, **aggregated only** |

**Privacy rule:** the report never selects `school_students`, `student_id`, `student_label`, per-student notes or dietary instruction text. Only aggregated quantities leave the service. A test asserts that a student name and an allergy note present on an item never appear in the response.

---

## 5. Production and fulfilment (`/admin/reports/production`)

| Figure | Definition |
|---|---|
| `jobs` | Production jobs with a fulfilment date in the period |
| `by_status`, `by_source` | Count per stored status / source type (`order`, `catering`, `corporate`, `school`) |
| `planned_quantity` | Sum of `production_job_items.quantity` for those jobs |
| `completed_quantity` | The same sum restricted to jobs with status `completed` |
| `incomplete_jobs` | Jobs neither `completed` nor `cancelled` |
| `quality_exceptions` | Jobs with `requires_review = true` |
| `packaged_jobs` | Jobs with `packaged_at` set |
| `scheduled_dispatches` | Delivery jobs in the period |

**Never computed:** kitchen capacity, throughput rate, preparation time target or waste percentage.

---

## 6. Delivery performance (`/admin/reports/delivery`)

| Figure | Definition |
|---|---|
| `scheduled` | Delivery production jobs with a fulfilment date in the period |
| `by_dispatch_status` | Count per stored dispatch status |
| `completed` / `failed` / `pending` | `delivered` / `failed` / anything else |
| `timing.measurable` | Jobs with **both** `required_ready_at` and `delivery_completed_at` |
| `timing.completed_on_or_before_required` | Measurable jobs where `delivery_completed_at ≤ required_ready_at` |
| `timing.completed_after_required` | The remainder of the measurable jobs |

**No on-time percentage and no delivery target.** The only comparison available is “completed after the committed ready time”, stated with its measurable count so the denominator is visible. Jobs without both timestamps are excluded from timing rather than assumed late or on time.

---

## 7. Invoices and receivables (`/admin/reports/receivables`)

Applies the rule already enforced by `PaymentAllocationService::balance()`:

```
outstanding = invoice.total
            − SUM(payment_allocations.amount without a reversal)
            − SUM(customer_credit_ledger_entries.amount where entry_type = 'application')
outstanding = max(0, outstanding)
```

| Figure | Definition |
|---|---|
| `invoices` | Issued, unvoided invoices whose `issue_date` falls in the period (optionally only those with an outstanding balance) |
| `invoice_value` | Sum of those invoice totals |
| `allocated` | Active allocations against them (reversed allocations excluded) |
| `credit_applied` | Applied customer/organisation credit |
| `outstanding` | The formula above, floored at zero |
| `payment_state` | `unpaid` when nothing is settled, `fully_paid` when nothing is outstanding, otherwise `partially_paid` |

`due_date` is the invoice's stored `expiry_date`. **No ageing bucket, overdue label or penalty is derived from it.**

---

## 8. Payments and allocations (`/admin/reports/payments`)

| Figure | Definition |
|---|---|
| `transactions` | Payment transactions whose `reporting_date` is in the period, every status |
| `by_status` | Count per stored status |
| `verified_receipts` | Sum of `amount` where `status = succeeded` |
| `pending_value` | Sum where `status = pending` — **not** a receipt |
| `failed_value` | Sum where `status` is `failed` or `cancelled` — **not** a receipt |
| `active_allocated` | Allocations on successful receipts with no reversal |
| `reversed_allocated` | Allocations with a reversal row; never counted as active |
| `unallocated` | Successful receipt amount minus active allocations, floored at zero per receipt. **Not** an invoice payment |

---

## 9. Refunds and adjustments (`/admin/reports/refunds`)

Refund states are kept exactly as the Phase 4C records store them and are never collapsed:

| Figure | Meaning |
|---|---|
| `requested` | Recorded against a verified receipt; no approval yet |
| `approved` | Approved internally, not yet sent to the provider |
| `submitted` | `submitting` + `submitted`: sent (or being sent) to the provider, outcome unconfirmed |
| `confirmed` | Provider confirmed the refund completed |
| `failed` | Provider refund failed |
| `rejected` | Rejected internally |

`amounts_by_status` totals every refund requested in the period, per currency. `credit_notes.issued` and `credit_notes.value` come from credit notes issued in the period and are reported separately: **a credit note is an adjustment, not a cash refund**, and the two are never added.

---

## 10. Reservations and venue (`/admin/reports/reservations`)

| Figure | Definition |
|---|---|
| `bookings` | Reservations whose `starts_at` falls inside the period, every status |
| `by_status`, `by_mode` | Count per stored status / resource mode (`table`, `seating_area`, `venue`) |
| `guests` | Party size excluding `cancelled`, `declined`, `expired` |
| `multi_day` | Bookings whose start and end fall on different calendar days |
| `confirmed`, `pending`, `completed`, `cancelled_or_declined` | Status groupings |
| `allocated_tables`, `allocated_venues` | Reservation allocations of that resource type for bookings in the period |
| `deposits_required`, `amount_paid` | Per currency, only for callers with a financial reporting grant |
| `utilisation` | `{ available: false, reason }` |

**Venue utilisation is not calculated.** A utilisation percentage needs a bookable capacity and a bookable operating period. The application stores `restaurant_tables.capacity` but no operating period, so any percentage would be an assumption. The reason is returned in the payload and shown in the UI.

**No full-day classification:** no explicit full-day flag exists, so only the multi-day distinction is reported.

---

## 11. Quotations awaiting response (`/admin/reports/quotations`)

| Figure | Definition |
|---|---|
| `quotations` | Quotations with an `issued_at` inside the period, default status filter `issued` |
| `value` | Sum of their totals, per currency |
| `days_since_issued` | Calendar days from `issued_at` to now — **information only** |

**No deadline, no overdue state, no ageing bucket:** a quotation has no response deadline in the data model, so nothing is classified as late.

---

## 12. Customer activity (`/admin/reports/customers`)

| Figure | Definition |
|---|---|
| `new_customers` | Customer accounts created in the period |
| `active_customers` | Customers with at least one catering request, reservation or commercial document created in the period |
| `orders_placed` | Restaurant orders created in the period. Guest orders carry only a name and phone on the order, so they are counted here but **never attributed to a customer record** |
| `catering_requests`, `reservations`, `documents_issued`, `payments_received` | Counts for the period |
| Row counts | Per customer: catering requests, reservations, commercial documents, and (with a financial grant) successful payments |

**No segmentation, loyalty, lifetime value, churn score or campaign attribution** is derived.

---

## 13. Operational exceptions (`/admin/reports/exceptions`)

Each group exists because a source record is in a state that needs action. Counts are snapshots of the current state, except where a period column is stated.

| Group | Condition | Drill-down |
|---|---|---|
| `catering_awaiting_review` | Requests created in the period with status `received`, `under_review`, `awaiting_clarification` or `quotation_preparation` | `/admin/catering` |
| `quotations_awaiting_response` | Quotations with status `issued` | `/admin/commercial-documents` |
| `invoices_with_outstanding_balance` | Issued, unvoided invoices with outstanding > 0 (§7 formula) | `/admin/commercial-documents` |
| `production_incomplete` | Production jobs with `fulfilment_date ≤ today`, neither `completed` nor `cancelled` | `/admin/production` |
| `quality_control_exceptions` | Jobs with `requires_review = true`, neither `completed` nor `cancelled` | `/admin/production` |
| `deliveries_pending` | Delivery jobs `awaiting_dispatch`, `assigned`, `collected_by_driver` or `in_transit` | `/admin/production/dispatch` |
| `deliveries_failed` | Delivery jobs with `dispatch_status = failed` | `/admin/production/dispatch` |
| `reservations_awaiting_action` | Reservations `pending` or `awaiting_payment` | `/admin/reservations` |
| `payment_verification_failures` | Payment transactions reported in the period with status `failed` | `/admin/financials` |
| `refunds_awaiting_processing` | Refunds `requested`, `approved`, `submitting` or `submitted` | `/admin/refunds` |

A group is omitted entirely when the caller lacks its permission, so `open_exceptions` on the overview is always the total the caller is allowed to see. **No severity ranking, SLA or due date is assigned** — none exists in the source data.
