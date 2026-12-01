# Phase 25 — Implementation Report: Advanced Financial Management

**Phase:** 25 (25.0 – 25.13; three packages partial, four blocked by owner decision)
**Status:** implemented and verified; **not accepted** — owner review outstanding
**Date:** 2026-12-01
**Branch:** `financial-management-enhancements`
**Baseline:** `89d5487939865c52372f9cc2ab9d08a19513f8b6`
**Companions:** `PHASE-25-DISCOVERY-AND-DESIGN.md`, `PHASE-25-OWNER-DECISIONS.md`,
`PHASE-25-IMPLEMENTATION-PLAN.md`, `PHASE-25-API.md`, `PHASE-25-FINANCIAL-MANAGEMENT-GUIDE.md`,
`PHASE-25-RECEIVABLES-AND-PAYABLES-GUIDE.md`, `PHASE-25-CREDIT-LIMITS-AND-APPROVALS-GUIDE.md`,
`PHASE-25-RECONCILIATION-GUIDE.md`, `PHASE-25-DEPENDENCY-REGISTER.md`,
`PHASE-25-TEST-AND-ACCEPTANCE-REPORT.md`

---

## 1. What was built

Phase 25 adds **classification, control and reporting records around the existing
financial tables**. It does not create a second ledger, a second payment record, a
second invoice balance or a second refund path. Every amount the new screens show is
read from the canonical Phase 16 / Phase 21 records through the existing rule
services; nothing is recomputed in a controller or in the browser.

| Package | Scope | Delivered |
|---|---|---|
| 25.2 | Income and expense categories | yes — registry, append-only event history, audit log. No expense recording (D25-03 open) |
| 25.3 | Accounts receivable | yes — totals per currency, ageing, invoice list and invoice detail; balance from `PaymentAllocationService::balance()` |
| 25.4 | Customer credit limits | yes — record, independent approval, suspend, remove; **enforcement disabled** (D25-06) |
| 25.5 | Accounts payable | partial — read-only supplier-invoice register and supplier totals. **No payment, no settlement** (D25-08) |
| 25.6 | Cash and gateway reconciliation | partial — verified/received receipts and gateway-verified payments separated; provider settlement reported as unavailable (D25-11) |
| 25.7 | Bank reconciliation | **not built** — no statement source or matching policy approved (D25-10) |
| 25.8 | Cost centres and operational P&L | partial — cost-centre registry only; operational summary, **no profit/surplus/loss figure** (D25-12, D25-14) |
| 25.9 | Tax and statutory charges | partial — read-only totals of amounts already stored on issued documents. No rate registry (D25-13) |
| 25.10 | Refund and cancellation integration | yes — read-only refund lifecycle counts and credit-note totals in the summary |
| 25.11 | Financial approvals and period controls | partial — independent approval for credit limits; period locking **not built** (D25-16) |
| 25.12 | Frontend, real-time and exports | yes — seven administrative pages, permission-gated navigation, CSV export where authorised. No new broadcast channel |
| 25.13 | Integration, regression and acceptance | yes — see `PHASE-25-TEST-AND-ACCEPTANCE-REPORT.md` |

Approved to proceed: **D25-02**, **D25-04**, **D25-07**, **D25-12**, **D25-17** (registry /
reporting scope only). Every other decision keeps the restrictive default recorded in the
register: where the default would itself be a business rule, the capability is disabled and
the response says which decision blocks it.

## 2. Database

Two additive migrations. No existing table, column, index or record is altered, and no
historical financial row is rewritten.

| Migration | Tables |
|---|---|
| `2026_12_08_000001_create_phase_25_financial_tables` | `financial_categories`, `financial_category_events`, `cost_centres`, `cost_centre_events`, `customer_credit_limits`, `customer_credit_limit_events` |
| `2026_12_08_000002_add_phase_25_financial_permissions` | 11 permission rows; view slugs granted to every role holding `financials.view`; all 11 granted to `super-admin` |

Design points:

- `financial_categories` is unique on `(category_type, code)`; the type is immutable after
  creation and categories are deactivated, never deleted.
- `cost_centres` is unique on `code`; no centre is seeded.
- `customer_credit_limits` holds one row per proposal with a nullable `customer_id` /
  `organisation_id` pair (exactly one is required, enforced in the service). Approving a
  new limit removes the previous live limit for the same payer and currency, so a payer
  never has two live ceilings.
- Every event table is append-only and references its parent with `restrictOnDelete`, so a
  record with history cannot be hard-deleted.

Both migrations were applied to the development database in this sandbox (`migrate:status`
reports both as `Ran`); the API answers with the new permissions present.

## 3. Backend

### Services

| Service | Responsibility |
|---|---|
| `Finance\FinancialCategoryService` | Create / edit / activate / deactivate categories; type-scoped permission check; append-only event row plus `admin_audit_logs` entry on every change |
| `Finance\CostCentreService` | Registry CRUD-by-patch, activation, event history, audit log |
| `Finance\ReceivablesService` | Outstanding invoices, per-currency totals, ageing buckets, invoice detail, payer exposure; delegates every balance to `PaymentAllocationService::balance()` |
| `Finance\CustomerCreditLimitService` | Proposal lifecycle, self-approval refusal, exposure per payer and currency, available credit, enforcement state |
| `Finance\PayablesService` | Read-only `supplier_invoices` register, per-currency totals, supplier totals, due-date observations, explicit "no settlement" policy block |
| `Finance\OperationalSummaryService` | Receipts by method, gateway-verified vs provider-settled, refunds by status, credit notes, tax from stored amounts, receivables/payables, `not_available` sections |
| `Finance\Money` | Minor-unit formatting helper shared by the new services |

### Rules enforced in the backend

- A financial rule violation raises `FinanceRuleException`, rendered as `422`
  `{ success: false, message, context }` and excluded from the error log — the same pattern
  the inventory and kitchen rule exceptions already use.
- Category creation/editing requires the manage permission **for that category's own type**,
  checked in the service because route middleware can only prove one of the two slugs.
- A credit limit cannot be approved or rejected by the person who proposed it.
- Only `document_type = invoice` with `status = issued` is a receivable; a quotation opened
  as a receivable returns `404`.
- Currencies are never combined: every total is reported per currency.
- Credit-limit enforcement reads `config('financials.credit_limit_enforcement')`, default
  `false` (`FINANCIAL_CREDIT_LIMIT_ENFORCEMENT`). While `false`, no order, invoice or
  allocation is blocked and every response says so.

### API

27 endpoints under `/api/v1/admin/financials`, each behind its own permission and
`throttle:30,1` on mutations. Full reference: `PHASE-25-API.md`.

| Group | Endpoints |
|---|---|
| Categories | list, create, show, update, set active |
| Receivables | list, summary, detail, `export.csv` |
| Payables | list, summary, suppliers, `export.csv` |
| Credit limits | list, propose, show, approve, reject, suspend, remove |
| Cost centres | list, create, show, update, set active |
| Operational summary | summary, `export.csv` |

List endpoints return the established paginated envelope (`data` + `meta`), produced through
the shared `FinanceResponses` trait.

### Permissions introduced

`financials.categories.view`, `financials.categories.income.manage`,
`financials.categories.expense.manage`, `financials.receivables.view`,
`financials.payables.view`, `financials.credit_limits.view`,
`financials.credit_limits.set`, `financials.credit_limits.approve`,
`financials.cost_centres.view`, `financials.cost_centres.manage`,
`financials.operational_summary.view`.

Viewing follows the existing financial-dashboard audience; mutations go to `super-admin`
only until the owner maps them to finance roles (D25-15).

## 4. Frontend

Seven administrative pages under the existing Finance navigation group. Each navigation item
appears only for the capability it needs, so a user with receivables access never sees
payables.

| Route | Page | Purpose |
|---|---|---|
| `/admin/financials/management` | Financial Management hub | Entry cards plus policy banner stating what is not yet available |
| `/admin/financials/categories` | Income & Expense Categories | Registry, filters, create/edit, activate/deactivate with reason |
| `/admin/financials/receivables` | Accounts Receivable | Per-currency totals, ageing, invoice list, invoice detail (allocations, credit, credit notes) |
| `/admin/financials/payables` | Accounts Payable | Read-only register and supplier totals with the "recorded claim" policy block |
| `/admin/financials/credit-limits` | Customer Credit Limits | Propose, approve, reject, suspend, remove; exposure and available credit |
| `/admin/financials/cost-centres` | Cost Centres | Registry with activation and history |
| `/admin/financials/operational-summary` | Operational Summary | Receipts, refunds, credit notes, tax, receivables, payables, and the `not_available` list with decision ids |

Shared UI kit in `components/finance/FinanceUi.tsx` (page shell, table wrapper, status
pill, empty/error/loading states, money formatting) and typed API helpers in
`lib/finance.ts`. Pages use the SPA router and the existing refresh pattern — no full-page
reloads, no new broadcast channel, no client-side balance arithmetic.

## 5. Configuration

`config/financials.php` adds two entries:

- `credit_limit_enforcement` — `false` unless `FINANCIAL_CREDIT_LIMIT_ENFORCEMENT` is a
  truthy value. Recording a limit never turns enforcement on.
- `ageing_buckets` — the five reporting buckets (current, 1–30, 31–60, 61–90, over 90 days
  past the due date). An invoice without a due date is always current.

No other environment variable is required for Phase 25.

## 6. Deliberately not built

| Capability | Decision | Why |
|---|---|---|
| Expense recording, payable recognition, supplier payment | D25-03, D25-05, D25-08 | Would create a second expense/settlement record and change how money is recorded |
| Credit-limit enforcement | D25-06 | Changes what the application allows; needs an approved policy |
| Cash counting, bank statement import, gateway settlement matching | D25-09, D25-10, D25-11 | No approved workflow, statement format or settlement source |
| Cost-centre attribution of financial records | D25-12 | Needs attribution rules; a registry without attribution cannot produce a P&L |
| Tax rate registry, exemptions, inclusive/exclusive handling | D25-13 | A rate registry is a compliance claim |
| Profit / surplus / loss | D25-01, D25-14 | The cost side does not exist, so no profit figure can be true |
| Period locking and corrections | D25-16 | Changes operational behaviour |
| Multi-currency and FX | D25-17 | GHS-only behaviour preserved |

Each blocked section of the operational summary is returned as `null` **with** its decision
id and a reason, so a reader can see that the figure is withheld rather than zero.

## 7. Files

Backend (new): `app/Exceptions/FinanceRuleException.php`, six controllers under
`app/Http/Controllers/Api/V1/Admin/Finance/`, seven services under `app/Services/Finance/`,
six models (three of them append-only event records), two migrations, six feature tests under
`tests/Feature/Finance/`, `config/financials.php`.

Backend (changed): `bootstrap/app.php` (rule exception rendering), `routes/api.php`.

Frontend (new): seven pages under `pages/admin/`, `components/finance/FinanceUi.tsx`,
`lib/finance.ts`.

Frontend (changed): `App.tsx` (routes), `components/admin/AdminLayout.tsx` (navigation).

Documentation (new): this report and the nine companion documents listed at the top.

## 8. Verification

Summarised here, detailed in `PHASE-25-TEST-AND-ACCEPTANCE-REPORT.md`:

- Backend full suite on SQLite: **1122 tests, 6772 assertions, 7 skipped, 0 failures**.
- Phase 25 finance suite: **40 tests, 163 assertions**, passing on SQLite and on the
  disposable MySQL database `special_delicacies_phase25_test`.
- Frontend: TypeScript build clean, lint 0 errors, production build succeeds, existing node
  suites 56/56, all 122 registered SPA routes answer the document.
- Browser: every new page walked signed in at desktop and mobile, with no console errors,
  no failed requests and no horizontal overflow.

## 9. Status

Implemented and verified. **Not accepted:** the owner still has to approve the decisions in
`PHASE-25-OWNER-DECISIONS.md` that gate enforcement, expense recording, supplier payment,
reconciliation, tax handling, cost attribution and any profit statement. Nothing in this
phase changes an existing financial operation, and every withheld figure is reported as
withheld rather than as zero.
