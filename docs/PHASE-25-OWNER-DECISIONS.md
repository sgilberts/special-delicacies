# Phase 25 — Owner Decisions Register

Every unresolved financial policy is recorded here. Phase 25 implements only
what the existing approved records already determine. Anything that would
require inventing an accounting, tax, credit, settlement or approval policy is
**blocked** and listed with the decision that unblocks it.

Legend for status:

- **PROCEED** — the behaviour is fixed by existing approved records and rules;
  implemented in this iteration.
- **BLOCKED** — requires owner approval; not implemented.
- **PARTIAL** — the record/visibility part is implemented; the behavioural part
  is blocked.

| ID | Area | Status | Blocking owner approval |
| --- | --- | --- | --- |
| D25-01 | Accounting basis | BLOCKED | Yes — formal statements |
| D25-02 | Income categories | PROCEED (registry only) | No for registry; yes for historical reclassification |
| D25-03 | Expense categories | PARTIAL | Yes — expense recording |
| D25-04 | Accounts receivable | PROCEED | No |
| D25-05 | Accounts payable | PARTIAL | Yes — payable recognition/approval |
| D25-06 | Customer credit limits | PARTIAL | Yes — enforcement policy |
| D25-07 | Partial payments | PROCEED (reporting only) | No — canonical allocations already exist |
| D25-08 | Supplier payments | BLOCKED | Yes |
| D25-09 | Cash reconciliation | BLOCKED | Yes |
| D25-10 | Bank reconciliation | BLOCKED | Yes |
| D25-11 | Gateway reconciliation | PARTIAL (verification vs settlement distinction only) | Yes — settlement evidence |
| D25-12 | Cost centres | PROCEED (registry only) | Yes — attribution rules |
| D25-13 | Tax and statutory charges | PARTIAL (read-only reporting of stored amounts) | Yes — rates, exemptions, inclusive/exclusive |
| D25-14 | Profit and loss | PARTIAL (operational summary only) | Yes — statutory methodology |
| D25-15 | Financial approval matrix | PARTIAL (independent approval for credit limits only) | Yes — thresholds and matrix |
| D25-16 | Financial periods | BLOCKED | Yes |
| D25-17 | Currency and FX | PROCEED (GHS-only preserved) | Yes — multi-currency |

---

## D25-01 — Accounting basis

**Question.** Is reporting based on cash received, invoice issuance, accrued
income, or a mixture?

**Finding.** The existing system reports a *mixture of operational measures* and
says so in the source: `FinancialReportService` documents that a quotation is
not an invoice, an invoice is not proof of payment, a pending transaction is not
a receipt, an approved refund is not a completed refund, and a credit note is
not a cash refund. There is no accrual ledger, no chart of accounts, no journal
and no revenue-recognition schedule.

**Options.**
1. Keep the operational mixture, each figure labelled by its own definition.
2. Introduce cash-basis accounting across the platform.
3. Introduce accrual accounting with a general ledger.

**Consequences.** Option 1 preserves the current meaning and is auditable but
cannot produce statutory statements. Options 2 and 3 require a chart of
accounts, journals, opening balances and a migration of historical records — far
beyond an extension and explicitly excluded.

**Recommendation.** Option 1. Continue the documented operational measures and
label every Phase 25 figure with its definition. Do not claim statutory
financial statements.

**Blocked by this decision.** Any statutory profit-and-loss, balance sheet,
trial balance or revenue-recognition report.

**Can proceed independently.** All operational reporting, classification
registries, receivables, payables register and credit-limit records.

**Owner approval required.** Yes, before any statutory statement is produced.

**Phase 25 action.** Operational measures retained; every new figure carries a
`definitions` block in its API response.

---

## D25-02 — Income categories

**Question.** How are income categories defined, who manages them, are they
hierarchical, and how do they link to records?

**Options.**
1. System-defined fixed list.
2. Administrator-configurable flat list with unique codes.
3. Administrator-configurable hierarchy.
4. Categories linked directly to products/services.

**Consequences.** A fixed list cannot reflect the business's actual income
streams and would need a migration per change. A hierarchy adds parent/child
integrity rules and roll-up reporting that no existing record can populate.
Linking categories to products/services would require rewriting historical
invoices, which is prohibited.

**Recommendation.** Option 2: administrator-configurable flat categories with a
unique code per type, activation/deactivation instead of deletion, and an
append-only event history. No automatic seeding of business-specific categories.

**Blocked by this decision.** Reclassifying historical receipts; category-driven
revenue-recognition reporting.

**Can proceed independently.** The registry itself, permissions, audit history.

**Owner approval required.** No for the registry. Yes before any historical
receipt is reclassified.

**Phase 25 action.** Implemented as `financial_categories` with
`category_type = income`, plus events and permissions. **No category rows are
seeded**; the owner defines the real list. No transaction is linked to a
category, because no existing record carries a category reference and adding one
retroactively would reclassify history.

---

## D25-03 — Expense categories

**Question.** Which expense categories are approved, can staff create them, and
how do expense records relate to supplier invoices, direct expenses, cash
payments and bank payments?

**Finding.** There is **no expense record** in the schema. Supplier invoices are
recorded claims (Phase 21 P7) and stock purchases are inventory movements, not
expenses.

**Options.**
1. Implement expense categories now and expense records later.
2. Implement categories and expense records together.
3. Defer both.

**Consequences.** Creating an expense record now would require an approved
accounting treatment for stock purchases (inventory vs expense) and an approval
matrix — both unresolved. Categories alone are inert but harmless and are the
prerequisite for expenses.

**Recommendation.** Option 1: implement the expense category registry; do not
implement expense records.

**Blocked.** Expense entry, expense approval, expense-driven P&L, cost-centre
attribution of expenses.

**Can proceed independently.** Expense category registry and its permissions.

**Owner approval required.** Yes, before any expense is recorded.

**Phase 25 action.** `financial_categories` with `category_type = expense`
implemented; no expense records, no automatic classification of stock purchases.

---

## D25-04 — Accounts receivable

**Question.** When does an amount become an enforceable receivable?

**Finding.** `commercial_documents` with `document_type = invoice`,
`status = issued`, `issued_at` set. Drafts, quotations, cancelled and voided
documents are excluded. The outstanding rule already exists in
`PaymentAllocationService::balance()`.

**Recommendation.** Keep exactly that rule. A quotation or draft invoice is
never a receivable. Implement receivables reporting and ageing over it.

**Owner approval required.** No.

**Phase 25 action.** Implemented: totals, current/overdue, ageing buckets,
invoice detail, payment and credit history — all read-only over canonical
records.

---

## D25-05 — Accounts payable

**Question.** When does a supplier invoice become an approved payable, and does
it need review before recognition?

**Finding.** Phase 21 stores supplier invoices as records with **no status, no
approval and no settlement** (owner decision P7). Introducing an approval status
would change an approved rule.

**Options.**
1. Present recorded supplier invoices as *recorded obligations*, clearly not
   approved payables.
2. Add an approval status and treat approved invoices as payables.
3. Add full payable settlement.

**Consequences.** Option 1 is honest and reversible. Options 2 and 3 rewrite an
owner-approved Phase 21 rule and need a migration strategy for existing rows.

**Recommendation.** Option 1.

**Blocked.** Payable approval, supplier payment, supplier balance settlement,
supplier ageing claims.

**Can proceed independently.** Read-only register and supplier totals.

**Owner approval required.** Yes for options 2 and 3.

**Phase 25 action.** Read-only payables register implemented with an explicit
`policy` statement in the response that supplier invoices are recorded claims,
not approved or settled payables.

---

## D25-06 — Customer credit limits

**Question.** Who sets, approves, changes, suspends and removes a credit limit;
how is available credit calculated; what happens when a transaction would
exceed it?

**Critical distinction.** Prepaid customer credit (Stage 4B ledger) is money the
customer already holds. A credit limit is a ceiling on permitted *outstanding
exposure*. They are never interchangeable and are never netted.

**Options for enforcement.**
1. Record limits, display exposure, enforce nothing (default off).
2. Enforce on new invoice issuance.
3. Enforce on order acceptance and invoice issuance.

**Consequences.** Enforcing before an approved policy exists could reject
legitimate orders during rollout and would change existing behaviour. Recording
without enforcing gives the owner real exposure data first.

**Recommendation.** Option 1 with an explicit configuration switch
(`financials.credit_limit_enforcement`, default `false`) so the decision is a
one-line change once approved. Independent approval is enforced now: the user
who proposes a limit cannot approve it.

**Permissions introduced (proposed mapping, owner may reassign).**
`financials.credit_limits.view`, `financials.credit_limits.set`,
`financials.credit_limits.approve`.

**Blocked.** Enforcement on order/invoice creation; automated rejection;
automatic excess handling.

**Can proceed independently.** Limit record, approval workflow, exposure and
available-credit display.

**Owner approval required.** Yes for enforcement and for the final permission
mapping.

**Phase 25 action.** Implemented with enforcement disabled and documented.

---

## D25-07 — Partial payments

**Question.** Which invoice types support partial payment and how do partial
payments interact with allocations, credit, credit notes and invoice status?

**Finding.** Partial payment already exists canonically: multiple verified
invoice-purpose receipts allocated across one or more invoices, with reversal as
a separate record. Phase 25 must not add a parallel partial-payment ledger.

**Recommendation.** Report existing partial payments; do not change the
allocation engine.

**Phase 25 action.** Receivables exposes original amount, active allocations,
applied credit, outstanding balance and payment history per invoice. No new
allocation code path. Overpayment prevention remains the existing rule (an
allocation cannot exceed the available receipt balance or the invoice balance).

---

## D25-08 — Supplier payments

**Question.** How may supplier obligations be settled — full, partial, multiple
payments, references, methods, confirmation?

**Status.** **BLOCKED.** Phase 21 explicitly excludes supplier payment and
settlement, and no payment-terms policy exists. Implementing a supplier payment
table would create a second settlement path beside the canonical payment
transactions without an approved design.

**Options.** (1) Record-only payables, no settlement. (2) Extend
`payment_transactions` with a supplier-payment purpose and allocate to supplier
invoices. (3) A separate supplier-payment table.

**Recommendation.** Option 2 when approved — it reuses the canonical receipt
table and allocation discipline instead of creating a parallel ledger. Option 3
is not recommended.

**Blocked.** Any "mark as paid", supplier balance settlement, supplier ageing
claims, supplier payment approval.

**Can proceed independently.** Payables register and supplier totals.

**Owner approval required.** Yes.

---

## D25-09 — Cash reconciliation

**Question.** How is cash recorded, counted, reviewed and reconciled, including
Phase 24 delivery-fee cash?

**Finding.** Cash receipts are confirmed through
`financials.payments.confirm_cash` and stored on `payment_transactions`. Driver
reports live on the delivery assignment and are separate from confirmation. No
cash-count, cash-session or discrepancy record exists.

**Status.** **BLOCKED.** A cash-control workflow needs an approved counting and
variance policy, a custodian model and a discrepancy treatment. None exists.

**Can proceed independently.** Displaying confirmed cash receipts and
distinguishing driver-reported from confirmed collection (already modelled).

**Owner approval required.** Yes.

---

## D25-10 — Bank reconciliation

**Question.** What statement sources and formats exist, and what are the
matching rules, tolerances and exception handling?

**Finding.** No bank-statement table, no import format, no bank account record
and no matching engine exist in the schema.

**Status.** **BLOCKED.** Implementing an import without an approved statement
format and matching policy would fabricate a reconciliation process.

**Owner approval required.** Yes — statement source, format, matching rules,
tolerances, duplicate detection, exception treatment.

---

## D25-11 — Payment-gateway reconciliation

**Question.** What settlement evidence exists for Paystack, Hubtel and Kora?

**Finding.** `payment_gateway_accounts`, `payment_transactions.provider_reference`
and verification timestamps exist. There is **no** settlement, payout or
bank-credit record. Verification proves the provider accepted the payment; it
does not prove funds reached the business bank account.

**Recommendation.** Keep the distinction explicit in the API and UI: verified,
received, and (not available) settled. Do not derive settlement from
verification.

**Status.** PARTIAL — the distinction is implemented in the operational summary;
settlement reconciliation is blocked on settlement evidence.

**Owner approval required.** Yes for any settlement import.

---

## D25-12 — Cost centres

**Question.** What cost-centre structure applies, who manages it, and does it
attribute income, expenses or both?

**Options.**
1. Fixed system list.
2. Administrator-configurable registry with activation/deactivation.
3. Registry plus automatic attribution rules.

**Consequences.** Option 3 would require assignment rules for records that carry
no cost-centre reference today, which would retroactively attribute history.

**Recommendation.** Option 2, with **no seeded rows** — the examples in the
brief (kitchen, restaurant operations, delivery, catering, corporate meals,
school meals, administration) are examples, not automatic categories.

**Blocked.** Attribution of transactions to cost centres and cost-centre P&L,
until an assignment policy exists.

**Can proceed independently.** Registry, permissions, audit history.

**Owner approval required.** Yes for attribution rules.

**Phase 25 action.** Registry implemented; no attribution.

---

## D25-13 — Tax and statutory charges

**Question.** Which taxes and statutory charges are configured, at what rates,
inclusive or exclusive, with what exemptions and rounding?

**Finding.** `commercial_documents.tax_amount` and
`commercial_document_lines.tax_rate` / `tax_amount` store whatever the document
service computed at issue time. There is no tax-rate registry, no effective-date
model and no exemption model. No rate is hardcoded in Phase 25.

**Status.** PARTIAL — read-only reporting of the tax amounts already stored on
issued documents, per currency and per period. No rate management, no rate
invention, no GRA compliance claim.

**Blocked.** Tax rate administration, effective-date rate changes, exemptions,
inclusive/exclusive configuration, statutory tax returns.

**Owner approval required.** Yes — rates and treatment must come from the owner
or a qualified adviser.

---

## D25-14 — Profit-and-loss methodology

**Question.** What exactly does the operational P&L measure, and which records
contribute to income, direct costs, operating expenses, refunds, credit notes
and adjustments?

**Finding.** Income can be measured as cash received (canonical receipts) or as
invoiced value; costs cannot be measured at all because no expense record
exists; recipe costing is an estimate, not a confirmed expense; inventory
purchases are stock movements, not expenses.

**Options.**
1. No P&L until expense records exist.
2. An *operational summary* of measures that do exist, each with a definition
   and explicitly excluding unsupported sections.
3. A P&L built from estimates.

**Recommendation.** Option 2. Option 3 is prohibited by the brief and would
mislead.

**Status.** PARTIAL. The operational summary reports: receipts received,
refunds confirmed, credit notes issued, outstanding receivables, recorded
supplier obligations and stored tax amounts — each labelled with its source. It
reports **no** surplus or deficit figure, because the cost side does not exist.

**Blocked.** Any profit or loss total, gross margin, direct cost or operating
expense figure; statutory compliance claims.

**Owner approval required.** Yes, for the cost-side model and any surplus/deficit
figure.

---

## D25-15 — Financial approval matrix

**Question.** Which actions require approval, and does approval have to be
independent? What are the thresholds?

**Finding.** Existing independent approval: refunds
(initiate vs approve), credit notes (create vs approve), credit reversals
(initiate vs approve). No threshold model exists anywhere.

**Recommendation.** Reuse the existing separation-of-duties pattern. For the one
new approval-bearing record (credit limits), enforce initiator ≠ approver on the
backend. Invent no thresholds.

**Blocked.** Expense approval, supplier invoice approval, supplier payment
authorisation, financial period closure approval, any threshold-based rule.

**Owner approval required.** Yes.

---

## D25-16 — Financial periods and corrections

**Question.** Can periods be locked, and how are corrections made after closure?

**Finding.** No financial-period record exists. Corrections today use the
established adjustment/reversal mechanisms (allocation reversal, credit
reversal, credit note, void with reason).

**Status.** **BLOCKED.** Period locking changes operational behaviour and needs
an approved correction process.

**Can proceed independently.** The existing adjustment and reversal mechanisms
are documented as the only correction path.

**Owner approval required.** Yes.

---

## D25-17 — Currency and foreign exchange

**Question.** Does Phase 25 stay GHS-only or support other currencies?

**Finding.** `currency` is stored per document, payment and supplier invoice.
`CurrencyTotals` already groups by currency and never sums across currencies.
No exchange-rate table exists.

**Recommendation.** Stay GHS-only in presentation; keep every total grouped by
currency; never invent an exchange rate; preserve the original transaction
currency and amount.

**Status.** PROCEED — implemented as currency-grouped totals with no
conversion. Multi-currency reporting and FX are blocked.

**Owner approval required.** Yes, for multi-currency or FX.
