# Phase 25 — Discovery and Design
## Advanced Financial Management, Receivables, Payables, Cost Centres and Financial Controls

Status: discovery complete. Design recorded before implementation.
Baseline commit: `89d5487939865c52372f9cc2ab9d08a19513f8b6`

---

## 1. Verified baseline (Phase 25.0)

### 1.1 Repository and Git

| Item | Observed value |
| --- | --- |
| Working branch | `financial-management-enhancements` (the Phase 25 branch already created for this work) |
| HEAD commit | `89d5487939865c52372f9cc2ab9d08a19513f8b6` |
| HEAD subject | `Merge pull request #41 from sgilberts/reorder-delivery-milestones` |
| Working tree | clean — no uncommitted modifications, no untracked files |
| Local branches | `main`, `financial-management-enhancements` |
| Remote branches | `origin/main` only |
| Remote | `https://github.com/sgilberts/special-delicacies.git` |
| PR #40 (Phase 24 delivery fleet and dispatch) | MERGED 2026-12-01T14:46:33Z into `main` |
| PR #41 (delivery milestone ordering correction) | MERGED 2026-12-01T15:12:34Z into `main` |
| Latest approved integration baseline | `89d5487` — identical to the head of `main` |

Branch-naming note: the Phase 25 branch in this repository is
`financial-management-enhancements`. The instruction proposed the name
`phase-25-advanced-financial-management`; that branch does not exist and was not
created, because creating a second Phase 25 branch beside the existing one would
fork the work for no benefit. The existing branch was verified clean at the
approved baseline and is used as-is. Nothing was reset, stashed, force-pushed,
deleted or merged.

### 1.2 Stack observed in the sandbox

| Layer | Observed |
| --- | --- |
| Backend framework | Laravel Framework 13.43.0 (`laravel/framework: ^13.0`), PHP `^8.3` |
| Frontend | React 19.3, TypeScript 7.0, Tailwind CSS 4.3, Vite 8.3 |
| Database | MySQL Community Server 8.4.13 (`mysql:8.4` image) |
| Auth | Laravel Sanctum staff and customer guards, `permission:` middleware over an RBAC table |
| Real time | Laravel Reverb / Echo (`BROADCAST_CONNECTION=reverb`) |
| Tests | PHPUnit, default in-memory SQLite, opt-in disposable MySQL via `BASE44_MYSQL_TEST_DATABASE` |

### 1.3 Protected database

`special_delicacies_db` is the application database served by the `mysql`
compose service. It was **not** accessed, migrated, seeded or modified during
Phase 25.0. `Tests\TestCase` independently refuses to run against it
(`PROTECTED_DATABASES`), and a MySQL test run is accepted only for a
`special_delicacies_*_test` database that is not on that list.

---

## 2. Existing financial architecture (verified by reading the source)

### 2.1 Stage 4A — payment transactions and allocations

| Artifact | Location |
| --- | --- |
| `payment_transactions` | `2026_11_24_000003_create_payment_transactions_table.php`, extended by `2026_11_25_000010_create_payment_allocation_tables.php` |
| `payment_allocation_operations` | `2026_11_25_000010_create_payment_allocation_tables.php` |
| `payment_allocations` | same migration |
| `payment_allocation_reversals` | same migration |
| `App\Services\PaymentTransactionService` | receipt creation, verification, cash confirmation |
| `App\Services\PaymentAllocationService` | eligibility, preview, allocate, reverse, balances |
| `App\Http\Controllers\Api\V1\Admin\PaymentAllocationController` | `/api/v1/admin/financials/payment-allocations/*` |

Canonical rules read from the code:

- Only `payment_purpose = invoice`, `status = succeeded`, verified and received
  receipts with **no** `order_id` are eligible for invoice allocation.
- An allocation is *active* only while it has no `payment_allocation_reversals`
  row. Reversal is a new row, never a delete.
- **Invoice outstanding balance** =
  `total − Σ(active allocations) − Σ(customer_credit_ledger_entries where entry_type = 'application')`,
  floored at zero. This single rule is implemented in
  `PaymentAllocationService::balance()` and re-used by the receivables report.
- Money is handled as decimal strings converted to integer minor units
  (`PaymentAllocationService::toMinorUnits` / `formatMinorUnits`) and stored in
  `DECIMAL(14,2)` / `DECIMAL(18,2)` columns. Phase 25 follows the same
  convention and adds no floating-point arithmetic.

### 2.2 Stage 4B — deposits and customer credit

| Artifact | Location |
| --- | --- |
| `customer_credit_ledger_entries`, deposit tables | `2026_11_26_000003_create_stage4b_credit_and_deposit_tables.php` |
| `App\Services\CustomerCreditService` | append-only credit ledger: `designation` (receipt → credit), `application` (credit → invoice), `reversal` |
| `App\Services\DepositService`, `DepositReceiptService` | advance/deposit classification and verification |
| `App\Services\CustomerFinancialOverviewService` | customer-level rollup |

The ledger is append-only. Phase 25 reads it and never writes to it. Prepaid
credit (`designation`/`application`/`reversal` entries) is a *liability to the
customer*; it is not, and must never be presented as, a credit limit.

### 2.3 Stage 4C — refunds, credit notes, credit reversals

| Artifact | Location |
| --- | --- |
| `refund_requests`, `refund_events` | `2026_11_27_000001_create_refund_requests_and_events_tables.php` |
| `credit_reversal_requests` | `2026_11_27_000003_create_credit_reversal_requests_table.php` |
| `credit_note_link` on commercial documents | `2026_11_27_000002_add_credit_note_link_to_commercial_documents.php` |
| `App\Services\RefundService`, `CreditNoteService`, `CustomerCreditReversalService`, `Stage4cPolicy` | lifecycle, approval, provider submission |

Lifecycle already implemented: requested → approved/rejected → submitted →
confirmed / failed / reconciled. Approval is permission-separated
(`financials.refunds.initiate` vs `financials.refunds.approve`). Phase 25
presents these records and adds no second refund or credit-note path.

### 2.4 Stage 4D — financial reporting and reconciliation

- `App\Services\Reporting\FinancialReportService` (Phase 19 REPORT F–I):
  quotations, receivables (no ageing), payments, refunds, with CSV streams.
- `App\Services\Reporting\BaseReportService`, `ReportPeriod`, `CurrencyTotals`
  — per-currency totals, never summed across currencies.
- `App\Http\Controllers\Api\V1\Admin\FinancialController` —
  `/admin/financials/snapshot`, `/transactions`, `/reconciliation` (the
  reconciliation endpoint currently returns the transaction register),
  `/export.csv`.
- `financial_transactions` reporting fields on `payment_transactions`
  (`reporting_date`, `received_at`, `status`).
- There is **no** reconciliation-record table, no bank-statement table and no
  gateway-settlement table in the schema. Stage 4D is reporting over payment
  transactions, not a reconciliation engine.

### 2.5 Phase 16 — commercial documents and payment workflows

`commercial_documents` carries `document_type` (quotation / invoice /
credit_note), `status`, `issue_date`, `expiry_date` (the invoice due date),
`currency`, `subtotal`, `discount_amount`, `tax_amount`, `total`, void fields
and `commercial_document_payment_schedules` (instalment dates). Only `issued`
invoices participate in receivables; drafts, quotations, cancelled and voided
documents do not.

### 2.6 Phase 19 — management reporting

`ReportingController` exposes `/admin/reports/{overview,catering,corporate,school,production,delivery,reservations,quotations,receivables,payments,refunds,customers,exceptions}`
plus CSV exports, each behind its own `reports.*.view` permission and
`reports.export`.

### 2.7 Phase 21 — suppliers and procurement

`suppliers`, `supplier_invoices`, `purchase_orders`, `goods_receipts`,
`stock_ledger_*`. `2026_12_03_000008_create_supplier_invoice_tables.php`
records explicitly (owner decision P7) that a supplier invoice is **a record
only**: no paid status, no payment transaction, no settlement. `amount`,
`currency`, `invoice_date`, optional `due_date` (only when the supplier supplied
one), `purchase_order_id`, `goods_receipt_id`, `recorded_by`, and a
`(supplier_id, normalized_invoice_number)` uniqueness rule.

### 2.8 Phase 24 — delivery and cash-on-delivery

`delivery_assignments`, `delivery_assignment_events`, `delivery_exceptions`,
`orders.delivery_fee_payment_method` / `delivery_fee_payment_status` /
`delivery_fee_confirmed_at` / `delivery_fee_confirmed_by`. A driver reports
collection; a separate confirmation step with
`financials.payments.confirm_cash` creates the canonical cash receipt. Delivery
fee cash is recorded on the order's own payment fields and is not merged with
online food payment.

### 2.9 Permissions and approval mechanisms

`RoleAndPermissionSeeder` defines the canonical permission list and role map.
Later phases add permissions through additive migrations
(`2026_11_25_000011_add_payment_allocation_permissions.php` is the pattern:
`updateOrCreate` by slug, grant view permissions to roles that already hold the
related view permission, grant mutations to `super-admin` only). Separation of
duties is enforced in services because the `permission:` middleware is OR-based.
`App\Services\AuditService` writes `admin_audit_logs` with old/new values.

---

## 3. Canonical source of truth for every financial amount

| Amount | Canonical source | Never derived from |
| --- | --- | --- |
| Order value | `orders.total` / `orders.grand_total` | cart, quotation |
| Quotation value | `commercial_documents.total` where `document_type = quotation` | invoice |
| Invoice value | `commercial_documents.total` where `document_type = invoice` and `status = issued` | order total |
| Receipt received | `payment_transactions` where `status = succeeded` and `received_at` set | order `payment_status` alone |
| Pending payment | `payment_transactions.status = pending` | receipt totals |
| Failed/cancelled payment | `payment_transactions.status in (failed, cancelled)` | receipts |
| Active allocation | `payment_allocations` without a `payment_allocation_reversals` row | invoice status |
| Reversed allocation | `payment_allocation_reversals` row | deletion |
| Prepaid customer credit | `customer_credit_ledger_entries` (append-only) | invoice balance |
| Outstanding receivable | `PaymentAllocationService::balance()` rule | order status |
| Supplier payable | `supplier_invoices.amount` (recorded obligation, **not** approved, **not** settled) | purchase order value |
| Refund states | `refund_requests` + `refund_events` | order cancellation |
| Credit note | `commercial_documents` where `document_type = credit_note` | refund |
| Tax stored on a document | `commercial_documents.tax_amount`, `commercial_document_lines.tax_rate` / `tax_amount` | a hardcoded rate |
| Provider settlement | **does not exist** in the schema | gateway verification |
| Bank-confirmed receipt | **does not exist** in the schema | provider callback |

---

## 4. Design of the Phase 25 extension

Phase 25 adds **classification, visibility and control records** around the
canonical financial records. It adds no second ledger, no second payment table,
no second invoice balance, no second refund path.

### 4.1 New additive tables

| Table | Purpose | Notes |
| --- | --- | --- |
| `financial_categories` | income and expense categories (`category_type` = income/expense) | unique `(category_type, code)`; `is_active`; `is_system`; no hard delete |
| `financial_category_events` | append-only change history | create / update / activate / deactivate |
| `cost_centres` | configurable cost-centre registry | unique `code`; `is_active`; no hard delete; **no rows seeded** |
| `cost_centre_events` | append-only change history | |
| `customer_credit_limits` | approved exposure ceiling per customer/organisation | one current row per payer scope; approval fields |
| `customer_credit_limit_events` | append-only change history | set / approve / reject / suspend / remove |

No existing table is altered. No existing column is renamed, dropped or
retyped. No historical financial row is rewritten.

### 4.2 Services

| Service | Responsibility |
| --- | --- |
| `Finance\FinancialCategoryService` | create/update/activate/deactivate with duplicate prevention and audit |
| `Finance\CostCentreService` | create/update/activate/deactivate with duplicate prevention and audit |
| `Finance\CustomerCreditLimitService` | propose → approve/reject → suspend → remove, self-approval rejection, exposure calculation |
| `Finance\ReceivablesService` | outstanding, current/overdue, ageing buckets, invoice detail — reuses `PaymentAllocationService` |
| `Finance\PayablesService` | read-only supplier payable register and supplier balances |
| `Finance\OperationalSummaryService` | operational cash-and-obligation summary with documented definitions and explicit unsupported sections |

### 4.3 Calculation definitions (fixed, not policy)

- **Outstanding receivable**: `PaymentAllocationService::balance()` — invoice
  total minus active allocations minus applied credit, floored at zero.
- **Overdue**: outstanding > 0 and the invoice `expiry_date` is before the
  reporting date in the application timezone. An invoice with no `expiry_date`
  is *current*, never overdue.
- **Ageing buckets**: days past `expiry_date` → `current` (not yet due or no due
  date), `1-30`, `31-60`, `61-90`, `over_90`.
- **Customer exposure** (for credit-limit display): sum of outstanding balances
  of that payer's issued invoices in the limit's currency. Prepaid credit is
  reported separately and never subtracted from exposure or added to available
  credit.
- **Available credit**: `max(0, approved_limit − exposure)`. Display only while
  enforcement is disabled.
- **Supplier payable**: `supplier_invoices.amount` for invoices recorded in the
  period; there is no settlement record, so no "paid" figure is produced and no
  outstanding balance is asserted as settled or unpaid beyond the recorded
  amount.
- **Operational receipts**: `payment_transactions` with `status = succeeded` and
  `received_at` inside the period. This is **cash received**, not revenue.

### 4.4 Enforcement posture

- Credit-limit **enforcement** is disabled by default
  (`config('financials.credit_limit_enforcement')`, env
  `FINANCIAL_CREDIT_LIMIT_ENFORCEMENT`). Limits are recorded and displayed;
  they do not block existing or new transactions until the owner approves the
  enforcement policy (D25-06).
- All new endpoints are permission-gated on the backend; frontend gating is
  presentation only.
- Financial mutations are wrapped in `DB::transaction`, use
  `lockForUpdate` where a limit or balance is read before it is written, and
  record an audit event.

### 4.5 Real time

No new broadcast channel is introduced. The existing
`FinancialPaymentUpdated` event already covers payment changes; Phase 25
configuration records (categories, cost centres, credit limits) change rarely
and are refreshed through the normal authenticated API read, which is the
established pattern for configuration. Broadcasting financial amounts to a new
channel would add exposure without a workflow that needs it.

---

## 5. What this iteration does not do

Listed in full, with the decision that blocks each, in
`docs/PHASE-25-OWNER-DECISIONS.md` and `docs/PHASE-25-DEPENDENCY-REGISTER.md`.
Summary: supplier payments and settlement, credit-limit enforcement, cash
reconciliation workflow, bank statement import, gateway settlement
reconciliation, expense recording, statutory P&L, tax rate management,
financial period locking, approval thresholds and multi-currency.
