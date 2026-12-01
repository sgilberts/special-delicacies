# Phase 25 — Receivables and Payables Guide

## 1. The one rule that governs every balance

An invoice balance is defined once, in
`App\Services\PaymentAllocationService::balance()`:

```
outstanding = invoice total
            − Σ(active payment allocations)
            − Σ(applied customer/organisation credit)
            floored at zero
```

- An allocation is **active** only while it has no reversal record. A reversal is
  a new row; the original allocation is never edited or deleted.
- Applied credit is a `customer_credit_ledger_entries` row of type `application`
  pointing at the invoice.
- A credit note is a separate commercial document. It reduces what a customer
  owes when it is issued, and it is never treated as a cash refund.

The receivables screens call that same rule (in SQL, with the identical
definition) so a list, an ageing total and the allocation engine cannot
disagree. The browser never calculates a balance.

## 2. What is a receivable

Only an **issued invoice**:

- `document_type = invoice`
- `status = issued`
- `issued_at` set

Not a receivable: a quotation, a draft invoice, a cancelled invoice, a voided
invoice, an order total, a quotation awaiting acceptance, a pending payment.

## 3. Partial payments

Partial payment already exists and Phase 25 does not change it. Multiple
verified invoice-purpose receipts can be allocated against one invoice (or one
receipt across several invoices) through `PaymentAllocationService`. Each
allocation records the balance before and after, the operation reference and the
allocating user. Over-allocation and over-payment are rejected by the canonical
service.

In **Receivables** you can see, per invoice: the invoice total, active
allocations, applied credit, outstanding balance, the payment state
(`unpaid` / `partially_paid` / `fully_paid`) and the full allocation history
including reversals with their reasons.

## 4. Ageing

| Bucket | Meaning |
| --- | --- |
| Current | Not yet due, or no due date recorded |
| 1–30 days | 1–30 days past the due date |
| 31–60 days | 31–60 days past the due date |
| 61–90 days | 61–90 days past the due date |
| Over 90 days | More than 90 days past the due date |

The due date is the invoice `expiry_date`. The reporting date is shown on the
summary (`as_of`) together with the application timezone, so an ageing figure is
always attributable to a specific date.

## 5. Supplier invoices and payables

A supplier invoice (Phase 21) is a **recorded claim**:

- it has a supplier, an invoice number, an invoice date, an amount, a currency,
  an optional due date supplied by the supplier, and optional purchase order and
  goods-receipt references;
- it has **no** approval status, **no** paid status and **no** payment record.

Phase 25 therefore reports:

- recorded totals per currency,
- a "past due date" observation (the supplier's own due date has passed),
- supplier totals per currency, derived from supplier invoices only.

It does **not** report a paid amount, an outstanding payable or a supplier
ageing claim, because the records to support those do not exist. Supplier
payments need the owner's approval (D25-08).

A purchase order is a commitment, never a payable. Supplier balances are never
derived from purchase orders.

## 6. Currency

Every total is grouped by currency. Nothing is converted and nothing is summed
across currencies. The original document currency is preserved.

## 7. Exports

CSV export is available on Receivables and Payables for users who also hold
`financials.reports.export`. Exported text cells are neutralised against
spreadsheet formula injection.

## 8. Frequently asked questions

**A customer says they paid but the invoice still shows outstanding.**
An invoice balance moves only through a payment allocation or applied credit. A
receipt that has not been allocated is an unallocated receipt, not a payment of
that invoice. Use Payment Allocations to allocate the receipt.

**Can I write off an old invoice?**
No. Writing off receivables is outside Phase 25 and is not authorised. Use the
existing credit-note or adjustment mechanisms with an audited reason.

**Can I mark a supplier invoice as paid?**
No. There is no supplier payment record. Doing so would state something the
records cannot support.

**Why is a fully paid invoice still in the "All invoices" filter but not in
"Open"?**
"Open" means outstanding above zero. A settled invoice has zero outstanding, so
it appears only under "All invoices" and in the settled count.
