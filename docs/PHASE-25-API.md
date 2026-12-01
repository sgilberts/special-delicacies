# Phase 25 — API Reference

Base URL: `/api/v1`
Authentication: Sanctum bearer token (staff guard). Every endpoint below also
requires an active staff account and its own permission; the permission shown is
enforced by route middleware **and** by the service where the rule needs more
than a single slug (category type, self-approval).

All responses use the established shape:

```json
{ "success": true, "data": …, "meta": { "current_page": 1, "last_page": 1, "per_page": 25, "total": 3 } }
```

A violated financial rule returns `422` with `{ "success": false, "message": "…" }`.
A missing permission returns `403`. Unknown records return `404`.

---

## 1. Financial categories

| Method | Path | Permission | Purpose |
| --- | --- | --- | --- |
| GET | `/admin/financials/categories` | `financials.categories.view` | List categories. Filters: `type` (income/expense), `active`, `search`, `page`, `per_page` |
| POST | `/admin/financials/categories` | `financials.categories.income.manage` for `category_type=income`; `financials.categories.expense.manage` for `expense` | Create a category |
| GET | `/admin/financials/categories/{id}` | `financials.categories.view` | Category plus its append-only event history |
| PATCH | `/admin/financials/categories/{id}` | the manage permission for the category's own type | Edit `code`, `name`, `description` |
| POST | `/admin/financials/categories/{id}/active` | the manage permission for the category's own type | `{ "is_active": true|false, "reason": "…" }` |

Create body:

```json
{ "category_type": "income", "code": "RESTAURANT-SALES", "name": "Restaurant sales", "description": "Dine-in and takeaway", "is_active": true }
```

Rules: `(category_type, code)` is unique, the code is upper-cased, the type is
immutable after creation, and a category is deactivated rather than deleted.
Creating a category whose type the caller cannot manage is refused with `403`
even though the route middleware only proves one of the two manage permissions.

## 2. Accounts receivable

| Method | Path | Permission | Purpose |
| --- | --- | --- | --- |
| GET | `/admin/financials/receivables` | `financials.receivables.view` | Outstanding issued invoices. Filters: `status` (`open`, `overdue`, `partially_paid`, `unpaid`, `all`), `search`, `from`, `to`, `currency`, `as_of`, `page`, `per_page` |
| GET | `/admin/financials/receivables/summary` | `financials.receivables.view` | Totals per currency, ageing buckets and open-invoice counts |
| GET | `/admin/financials/receivables/{documentId}` | `financials.receivables.view` | Canonical balance, active allocations, applied credit and credit notes for one invoice |
| GET | `/admin/financials/receivables/export.csv` | `financials.receivables.view` **or** `financials.reports.export` | CSV stream of the same rows |

Only `document_type = invoice` with `status = issued` is a receivable. The
outstanding figure is `PaymentAllocationService::balance()` — total minus active
allocations minus applied credit, floored at zero. No balance is recalculated in
the controller or in the browser.

## 3. Accounts payable

| Method | Path | Permission | Purpose |
| --- | --- | --- | --- |
| GET | `/admin/financials/payables` | `financials.payables.view` | Recorded supplier invoices. Filters: `supplier_id`, `currency`, `from`, `to`, `search`, `as_of` |
| GET | `/admin/financials/payables/summary` | `financials.payables.view` | Recorded totals per currency and past-due-date observations |
| GET | `/admin/financials/payables/suppliers` | `financials.payables.view` | Supplier totals per currency |
| GET | `/admin/financials/payables/export.csv` | `financials.payables.view` **or** `financials.reports.export` | CSV stream |

Every response carries a `policy` block stating that supplier invoices are
recorded claims with no payment or settlement record. There is deliberately no
write endpoint: supplier payment is blocked on D25-08.

## 4. Customer credit limits

| Method | Path | Permission | Purpose |
| --- | --- | --- | --- |
| GET | `/admin/financials/credit-limits` | `financials.credit_limits.view` or `financials.credit_limits.set` | List limits with exposure and available credit. Filters: `status`, `currency`, `search` |
| POST | `/admin/financials/credit-limits` | `financials.credit_limits.set` | Propose a limit (status `pending`) |
| GET | `/admin/financials/credit-limits/{id}` | view or set | Limit, event history, prepaid credit, enforcement state |
| POST | `/admin/financials/credit-limits/{id}/approve` | `financials.credit_limits.approve` | Approve (proposer cannot approve their own) |
| POST | `/admin/financials/credit-limits/{id}/reject` | `financials.credit_limits.approve` | Reject with a reason |
| POST | `/admin/financials/credit-limits/{id}/suspend` | `financials.credit_limits.approve` | Suspend an approved limit |
| POST | `/admin/financials/credit-limits/{id}/remove` | `financials.credit_limits.approve` | Remove an approved or suspended limit |

Propose body:

```json
{
  "customer_id": 12,
  "organisation_id": null,
  "currency": "GHS",
  "limit_amount": "5000.00",
  "effective_date": "2026-12-01",
  "expiry_date": null,
  "reason": "Trading terms approved by the owner"
}
```

Exactly one of `customer_id` / `organisation_id` is required. Only one proposal
may await a decision per payer and currency. Approving a new limit removes the
previous live limit for the same payer, so a payer always has at most one live
ceiling. `enforcement.enabled` is `false` unless
`FINANCIAL_CREDIT_LIMIT_ENFORCEMENT` is `true`; while it is `false` no order or
invoice is blocked.

## 5. Cost centres

| Method | Path | Permission | Purpose |
| --- | --- | --- | --- |
| GET | `/admin/financials/cost-centres` | `financials.cost_centres.view` | List cost centres. Filters: `active`, `search` |
| POST | `/admin/financials/cost-centres` | `financials.cost_centres.manage` | Create |
| GET | `/admin/financials/cost-centres/{id}` | `financials.cost_centres.view` | Centre plus event history |
| PATCH | `/admin/financials/cost-centres/{id}` | `financials.cost_centres.manage` | Edit `code`, `name`, `description` |
| POST | `/admin/financials/cost-centres/{id}/active` | `financials.cost_centres.manage` | Activate/deactivate |

No cost centre is seeded and no financial record is attributed to one.

## 6. Operational summary

| Method | Path | Permission | Purpose |
| --- | --- | --- | --- |
| GET | `/admin/financials/operational-summary` | `financials.operational_summary.view` | Operational measures for a period. Filters: `from`, `to` (defaults to the current month) |
| GET | `/admin/financials/operational-summary/export.csv` | `financials.operational_summary.view` **or** `financials.reports.export` | CSV stream |

Response sections: `receipts` (by currency, by payment method, gateway verified,
provider settlement **unavailable**), `refunds` (by lifecycle status),
`credit_notes`, `tax` (amounts already stored on issued invoices and the rates
observed), `receivables`, `payables`, `not_available` (each blocked section with
its decision id) and `definitions`.

There is no `profit`, `surplus` or `loss` field: the cost side does not exist.

---

## 7. Permissions introduced

| Slug | Description |
| --- | --- |
| `financials.categories.view` | View income and expense categories and their change history |
| `financials.categories.income.manage` | Create, edit, activate and deactivate income categories |
| `financials.categories.expense.manage` | Create, edit, activate and deactivate expense categories |
| `financials.receivables.view` | View receivables, ageing and invoice payment history |
| `financials.payables.view` | View recorded supplier invoices and supplier totals |
| `financials.credit_limits.view` | View credit limits and exposure |
| `financials.credit_limits.set` | Propose, amend, suspend and remove credit limits |
| `financials.credit_limits.approve` | Approve or reject a proposed credit limit |
| `financials.cost_centres.view` | View the cost-centre registry |
| `financials.cost_centres.manage` | Create, edit, activate and deactivate cost centres |
| `financials.operational_summary.view` | View the operational summary, tax totals and refund tracking |

View permissions are granted to every role that already holds `financials.view`.
Mutating permissions are granted only to `super-admin`; the owner assigns them
deliberately after reviewing the proposed mapping.

## 8. Errors specific to Phase 25

| Status | Example message |
| --- | --- |
| 422 | `An income category with the code CATERING already exists.` |
| 422 | `A credit limit must be approved by someone other than the person who proposed it.` |
| 422 | `A credit limit for this payer is already awaiting a decision.` |
| 422 | `Only an approved credit limit can be suspended.` |
| 422 | `A credit limit must belong to exactly one customer or one organisation.` |
| 403 | `You do not have permission to manage expense categories.` |
