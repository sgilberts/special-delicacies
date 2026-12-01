# Phase 25 — Financial Management Guide

## 1. What Phase 25 adds

Phase 25 extends the existing Special Delicacies financial architecture with
records that **classify, expose and control** what the application already
records. It adds no second ledger.

| Added | Not added |
| --- | --- |
| Income and expense category registry with history | A second chart of accounts or journal |
| Cost-centre registry | Automatic attribution of transactions |
| Customer/organisation credit-limit records with independent approval | Enforcement of limits on orders or invoices (disabled) |
| Receivables view with ageing over the canonical balance rule | A second invoice balance |
| Read-only payables register | Supplier payments or settlement |
| Operational summary with documented definitions | A statutory profit-and-loss statement |
| Refund and credit-note visibility in one place | A second refund or credit-note path |

## 2. Where it lives

Navigation → **Finance**:

- Financial Overview — `Financial Management → Financial Overview`
- Categories — `Financial Management → Categories`
- Receivables — `Financial Management → Receivables`
- Payables — `Financial Management → Payables`
- Credit Limits — `Financial Management → Credit Limits`
- Cost Centres — `Financial Management → Cost Centres`
- Operational Summary — `Financial Management → Operational Summary`

Each item appears only when the signed-in user holds its view permission. The
existing workspaces (dashboard, payment allocations, deposits and credit,
refunds, credit notes, credit reversals) are unchanged and remain the place
where financial operations are performed.

## 3. Daily use

### Classify financial activity

1. Open **Categories**.
2. Choose the **Income** or **Expense** tab.
3. **New category** → enter a code (upper-cased automatically), a name and an
   optional description.
4. To retire a category, use the power icon. It is deactivated, never deleted;
   every change appears in the category's history with the acting user.

A category never reclassifies a historical receipt. If a past receipt was
misclassified, correct it through the existing adjustment mechanisms — not by
editing a category.

### Watch what customers owe

**Receivables** shows, per currency:

- total outstanding, and the ageing of that amount (current, 1–30, 31–60,
  61–90, over 90 days past the due date),
- how many invoices are open, overdue, partially paid, unpaid and settled.

Click an invoice to see its canonical balance, every active or reversed
allocation, applied credit and any credit notes. All figures come from the
payment allocation engine; the page never calculates a balance itself.

An invoice with no due date is always **current**, never overdue.

### Review supplier obligations

**Payables** lists recorded supplier invoices and supplier totals. The page
states plainly that supplier invoices are recorded claims: the application has
no supplier payment record, so no paid amount and no outstanding payable balance
is shown.

### Control credit exposure

**Credit Limits** records an approved ceiling on a payer's outstanding exposure:

1. **Propose limit** → choose customer or organisation, amount, currency,
   effective/expiry date and a reason.
2. A different user with approval permission approves or rejects it. The
   proposer cannot approve their own proposal.
3. The approved limit shows the payer's exposure, available credit and prepaid
   credit — reported separately, never netted.

While enforcement is off, a limit informs decisions; it does not block an order
or an invoice.

### Read the operational summary

**Operational Summary** reports, for a date range:

- receipts actually received (cash in, not revenue),
- refunds by lifecycle state,
- credit notes issued (not refunds),
- outstanding receivables at period end,
- recorded supplier obligations,
- tax already stored on issued invoices,
- gateway verification, with settlement explicitly unavailable,
- every section that cannot be produced yet, with the decision that blocks it.

## 4. Permissions

| Capability | Permission |
| --- | --- |
| See categories | `financials.categories.view` |
| Manage income categories | `financials.categories.income.manage` |
| Manage expense categories | `financials.categories.expense.manage` |
| See receivables | `financials.receivables.view` |
| See payables | `financials.payables.view` |
| See credit limits | `financials.credit_limits.view` |
| Propose/amend limits | `financials.credit_limits.set` |
| Approve/reject/suspend/remove limits | `financials.credit_limits.approve` |
| See cost centres | `financials.cost_centres.view` |
| Manage cost centres | `financials.cost_centres.manage` |
| See the operational summary | `financials.operational_summary.view` |
| Export any of the above as CSV | `financials.reports.export` (in addition) |

Super Admin holds every permission intrinsically. Mutating permissions are not
granted to ordinary administrators by default.

## 5. What to tell the owner

- Category lists start empty: they must reflect the business, not a guess.
- Cost centres start empty for the same reason.
- Credit limits are recorded but not enforced until the policy is approved.
- No supplier payment, bank reconciliation, cash-count workflow, tax rate
  administration or profit figure exists yet, because each needs an owner
  decision recorded in `docs/PHASE-25-OWNER-DECISIONS.md`.
