# Phase 25 — Implementation Plan

Baseline: `89d5487939865c52372f9cc2ab9d08a19513f8b6`
Branch: `financial-management-enhancements`

This plan follows the mandated sequence. Steps marked **DONE (this iteration)**
are implemented and verified in this pass; steps marked **BLOCKED** wait for the
owner decision named in `docs/PHASE-25-OWNER-DECISIONS.md`.

| Step | Scope | Status |
| --- | --- | --- |
| 25.0 | Baseline and dependency verification | DONE |
| 25.1 | Financial discovery and owner decisions | DONE (documents) |
| 25.2 | Financial category management | DONE (registry; no expense recording) |
| 25.3 | Accounts receivable | DONE (reporting + ageing) |
| 25.4 | Customer credit limits | DONE (record + approval; enforcement disabled) |
| 25.5 | Accounts payable and supplier balances | PARTIAL (read-only register) |
| 25.6 | Cash and gateway reconciliation | PARTIAL (verified/received distinction only) |
| 25.7 | Bank reconciliation | BLOCKED (D25-10) |
| 25.8 | Cost centres and operational P&L | PARTIAL (registry + operational summary; no attribution, no surplus) |
| 25.9 | Tax and statutory charge tracking | PARTIAL (read-only stored amounts) |
| 25.10 | Refund and cancellation integration | DONE (read-only integration into the summary) |
| 25.11 | Financial approvals and period controls | PARTIAL (credit-limit independent approval; periods blocked) |
| 25.12 | Frontend, real-time integration and exports | DONE (management pages; no new broadcast channel; CSV export where authorised) |
| 25.13 | Integration, regression and acceptance | DONE (`PHASE-25-TEST-AND-ACCEPTANCE-REPORT.md`) |

---

## 25.0 — Baseline and dependency verification

Deliverables:

- Branch, HEAD, working-tree and PR state recorded in
  `docs/PHASE-25-DISCOVERY-AND-DESIGN.md` §1.
- Existing financial architecture read and documented (§2).
- Canonical source of truth per amount documented (§3).
- No source modified before this record was written.

Outcome: PR #40 and PR #41 are both merged into `main`; the Phase 25 branch is
clean at the merged head. No dependency on an unmerged correction exists.

## 25.1 — Discovery and owner decisions

Deliverables: this plan, the discovery/design document, the owner-decision
register and the dependency register.

## 25.2 — Financial category management

Additive migration, model, service, controller, form requests, routes,
permissions, frontend page, tests.

Rules enforced:

- `(category_type, code)` unique; codes normalised to upper case.
- Category type is immutable after creation.
- No hard delete; deactivate instead.
- Every create/update/activate/deactivate writes an append-only event row and
  an `admin_audit_logs` entry.
- Viewing requires `financials.categories.view`; income management requires
  `financials.categories.income.manage`; expense management requires
  `financials.categories.expense.manage`.
- No rows are seeded; the owner defines the real list.

## 25.3 — Accounts receivable

New read-only service over canonical records, exposing:

- Totals per currency: invoiced, active allocations, applied credit,
  outstanding, current, overdue.
- Ageing buckets computed from `expiry_date` against the reporting date in the
  application timezone.
- Invoice list with search, payer filter and status filter.
- Invoice detail with allocations, credit applications and credit notes.

No new balance calculation: the service calls
`PaymentAllocationService::balance()`.

## 25.4 — Customer credit limits

- One current limit per payer scope (customer or organisation).
- Lifecycle: `pending` → `approved` / `rejected`; approved → `suspended` →
  re-approved or `removed`.
- The proposer cannot approve or reject their own proposal (backend enforced).
- Exposure computed from outstanding issued invoices for the same payer and
  currency; prepaid credit reported separately and never netted.
- Enforcement gated behind `financials.credit_limit_enforcement` (default
  `false`); when `false`, no transaction is blocked and the API says so.

## 25.5 — Accounts payable

Read-only register of `supplier_invoices` with supplier-level totals, due-date
flagging and procurement references. The response states that Phase 21 supplier
invoices are recorded claims and that no settlement exists.

## 25.6 — Cash and gateway reconciliation

The operational summary separates:

- receipts verified and received (canonical cash in),
- cash receipts confirmed through the existing cash-confirmation permission,
- gateway-verified payments,
- provider settlement — **not available**, reported as `null` with a reason.

No new reconciliation record is created.

## 25.7 — Bank reconciliation

Not implemented. No statement source, format or matching policy has been
approved.

## 25.8 — Cost centres and operational P&L

- Cost-centre registry with codes, activation and event history; no seeded rows.
- Operational summary with documented definitions; no surplus/deficit figure.

## 25.9 — Tax and statutory charges

Read-only summary of `commercial_documents.tax_amount` and line-level
`tax_rate`/`tax_amount` already stored on issued documents, grouped by currency
and period. No rate registry, no rate defaults, no compliance claim.

## 25.10 — Refund and cancellation integration

The operational summary reports refund lifecycle counts and confirmed refund
amounts from `refund_requests`, and credit-note totals from
`commercial_documents`, without creating any refund or credit-note operation.

## 25.11 — Financial approvals and period controls

Independent approval implemented for credit limits. Period control blocked.

## 25.12 — Frontend

New administrative pages under a "Financial Management" navigation group:

- Financial Management hub (dashboard cards + policy banner)
- Income & Expense Categories
- Accounts Receivable (totals, ageing, invoice list, invoice detail modal)
- Accounts Payable (read-only register + supplier totals)
- Customer Credit Limits (propose, approve, reject, suspend, remove)
- Cost Centres (registry)
- Operational Summary (definitions, tax, refunds, gateway distinction)

All pages: responsive tables, search, date range, currency-aware totals,
pagination, confirmation dialogs for consequential actions, loading/empty/error
states, and permission-gated actions. No full-page reloads; navigation uses the
existing SPA router and API refresh pattern.

## 25.13 — Verification

- Backend: new feature tests plus the full existing suite on SQLite.
- MySQL: the same suite against a newly created disposable database
  `special_delicacies_phase25_test` (never `special_delicacies_db`).
- Frontend: TypeScript check, lint, production build, existing frontend tests.
- Browser: authenticated admin walk of every new page at desktop, tablet,
  mobile and narrow mobile, in light and dark theme, checking console errors and
  horizontal overflow.

---

## Ordering constraints

1. Migration → model → service → controller → routes → permissions.
2. Permissions must exist before route middleware is exercised in tests.
3. Frontend pages depend on the routes being registered and the permission
   slugs being returned by `/auth/me`.
4. No step may modify an existing financial rule; any step that would is
   re-scoped to reporting.
