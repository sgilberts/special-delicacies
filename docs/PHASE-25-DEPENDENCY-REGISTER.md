# Phase 25 — Dependency Register

Each entry names what Phase 25 work depends on, whether the dependency is
satisfied, and what is blocked while it is not.

## 1. Satisfied dependencies (verified in the repository)

| ID | Dependency | Evidence | Status |
| --- | --- | --- | --- |
| DEP-01 | Phase 24 merged into `main` | PR #40 merged 2026-12-01T14:46:33Z | SATISFIED |
| DEP-02 | Milestone-ordering correction merged | PR #41 merged 2026-12-01T15:12:34Z | SATISFIED |
| DEP-03 | Canonical payment transaction and allocation tables | `2026_11_24_000003`, `2026_11_25_000010` | SATISFIED |
| DEP-04 | Canonical invoice balance rule | `PaymentAllocationService::balance()` | SATISFIED |
| DEP-05 | Customer credit ledger (append-only) | `2026_11_26_000003`, `CustomerCreditService` | SATISFIED |
| DEP-06 | Refund, credit-note and credit-reversal lifecycle | `2026_11_27_000001`–`000004`, Stage 4C services | SATISFIED |
| DEP-07 | Issued commercial invoices with due date | `commercial_documents.expiry_date` | SATISFIED |
| DEP-08 | Supplier invoice records | `2026_12_03_000008` | SATISFIED |
| DEP-09 | RBAC permission middleware | `EnsureUserHasPermission`, `RoleAndPermissionSeeder` | SATISFIED |
| DEP-10 | Audit service | `AuditService::log()` writing `admin_audit_logs` | SATISFIED |
| DEP-11 | Reporting primitives (period, currency totals) | `ReportPeriod`, `CurrencyTotals` | SATISFIED |
| DEP-12 | Reverb / Echo infrastructure | `BROADCAST_CONNECTION=reverb`, `FinancialPaymentUpdated` | SATISFIED (not extended) |
| DEP-13 | Isolated test database guard | `Tests\TestCase` protected-database list | SATISFIED |
| DEP-14 | MySQL 8.4 service | `mysql:8.4` compose service, server 8.4.13 | SATISFIED |

## 2. Unsatisfied dependencies (blocking features)

| ID | Missing dependency | Blocks | Resolution |
| --- | --- | --- | --- |
| BLK-01 | Approved accounting basis (D25-01) | Statutory P&L, balance sheet, trial balance | Owner decision |
| BLK-02 | Expense records and accounting treatment for stock purchases (D25-03) | Expense entry, expense approval, cost side of any P&L | Owner decision + design |
| BLK-03 | Payable recognition and approval rule (D25-05) | Payable approval, supplier ageing claims | Owner decision |
| BLK-04 | Supplier payment design (D25-08) | Supplier settlement, "paid" status, supplier balances as settled/unsettled | Owner decision |
| BLK-05 | Credit-limit enforcement policy (D25-06) | Blocking orders/invoices over the limit | Owner decision; config switch ready |
| BLK-06 | Cash-control and counting policy (D25-09) | Cash sessions, counts, variances, cash reconciliation review | Owner decision |
| BLK-07 | Bank statement source and matching rules (D25-10) | Statement import, matching, bank reconciliation | Owner decision |
| BLK-08 | Provider settlement evidence (D25-11) | Gateway settlement reconciliation | Provider statement/API access + owner decision |
| BLK-09 | Cost-centre attribution rules (D25-12) | Attributing income/expenses to cost centres, cost-centre P&L | Owner decision |
| BLK-10 | Tax rates, treatment and exemptions (D25-13) | Tax rate administration, statutory tax returns | Owner or adviser decision |
| BLK-11 | Approval matrix and thresholds (D25-15) | Expense/supplier/payment/period approvals | Owner decision |
| BLK-12 | Financial period model and correction policy (D25-16) | Period locking, closed-period reporting | Owner decision |
| BLK-13 | Multi-currency and FX policy (D25-17) | Consolidated cross-currency totals, FX gain/loss | Owner decision |

## 3. Internal dependencies of this iteration

| Component | Depends on |
| --- | --- |
| Financial category pages | `financials.categories.*` permissions present in `/auth/me` |
| Receivables service | `PaymentAllocationService::balance()`, `commercial_documents`, credit ledger |
| Credit-limit service | `customers`, `organisations`, receivables exposure, `financials.credit_limits.*` |
| Payables register | `supplier_invoices`, `suppliers`, `purchase_orders`, `goods_receipts` |
| Operational summary | `payment_transactions`, `refund_requests`, `commercial_documents`, `supplier_invoices` |
| Frontend hub | all of the above routes |

## 4. External dependencies

| Dependency | Impact |
| --- | --- |
| Payment gateways (Paystack, Hubtel, Kora) | No settlement data available; only verification is recorded |
| Bank | No statement source configured |
| Ghana Revenue Authority rules | Tax rates and treatment must be confirmed by the owner/adviser; none invented |

## 5. Constraints that must not be violated

- `special_delicacies_db` is never used for experimental or destructive work.
- No existing financial table is altered, no historical row rewritten.
- No second ledger, payment table, invoice balance or refund path.
- No merge, deployment or history rewrite.
- Phase 26 or later is not started.
