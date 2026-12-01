# Phase 26 — Billing and Integration Guide

How recurring meal service connects to orders, production, delivery, commercial
documents and the financial ledger — and, just as importantly, what it does not
create.

---

## 1. The single-pipeline principle

Phase 26 adds **no** second order engine, **no** second invoice, and **no**
second ledger. Every meal that is served is an ordinary `orders` row that the
existing kitchen, delivery and payment modules already handle.

Verified structure:

| Existing pipeline | How Phase 26 uses it |
| --- | --- |
| `orders`, `order_items`, `order_status_history` (Phase 2/13) | `OccurrenceOrderService` writes exactly these three rows for a confirmed occurrence |
| `ProductionJobService::attemptSyncFromOrder()` (Phase 17/22/23) | Called after the order commits; the resulting job id is stored on the occurrence |
| Delivery zones, dispatch, fleet (Phase 8/24) | Used through the order's normal delivery fields |
| `CommercialDocument` + `PaymentAllocationService` (Phase 16/25) | **Read only** — invoice history and outstanding balance on a contract |
| `AuditService` | Every Phase 26 mutation is audited |

---

## 2. What the order contains

When an occurrence is converted:

| Order field | Source |
| --- | --- |
| `order_number` | `OrderService::generateOrderNumber()` |
| `customer_id` / `organisation_id` | The contract's organisation (owner customer) |
| `idempotency_key` | `occ-<sha1(occurrence_key)>` — the duplicate guard |
| `order_type` | `delivery` when the contract location has a delivery zone **and** an address, otherwise `pickup` |
| `delivery_address` | The contract location address |
| `customer_name` / `customer_phone` / `customer_email` | The contract's primary contact |
| `customer_notes` | Contract reference · plan reference · service date · occurrence reference |
| `status` | `pending` — the normal starting state |
| `payment_method` / `payment_status` | `cash` / `pending` |
| `subtotal`, `total`, `grand_total` | Frozen contract `unit_price` × confirmed quantity |
| Order item `unit_price` | The occurrence's frozen `unit_price` — **never** the current menu price |
| Order item `special_instructions` | Contract reference + plan dietary notes |

Money is computed in minor units with
`PaymentAllocationService::toMinorUnits()` / `formatMinorUnits()`, the same
helpers the rest of the application uses.

**Contract price snapshot:** the occurrence copies `unit_price`, `price_version`
and `currency` at generation. Approving a price amendment bumps the plan version
and affects future occurrences only; an occurrence that already exists — and the
order it produced — keeps the price it was generated with.

---

## 3. Invoices and balances

- Phase 26 **never** creates a `commercial_documents` row, never issues an
  invoice, never charges a card and never writes a ledger entry.
- The contract detail shows invoice history and an outstanding balance **only**
  from documents already linked to occurrences:
  `recurring_service_occurrences.commercial_document_id` →
  `orders.commercial_document`, valued with
  `PaymentAllocationService::invoiceOutstandingMinor()`.
- Phase 26 does not set that link itself; it is set by the existing
  commercial-document workflow when an invoice is raised for an order.
- Until an invoice exists, a contract shows no financial history — which is the
  correct state, not an error.

Who sees financial figures:

| Audience | Requirement |
| --- | --- |
| Staff | `contracts.view` for the contract, plus `financials.receivables.view` for invoice history and balance |
| Organisation representative | Membership permission `financials.view` (set per membership by the organisation administrator) |

---

## 4. What is deliberately not produced

| Not produced | Reason |
| --- | --- |
| Automatic invoice per occurrence / week / month | D26-09 — billing frequency is recorded, issuance is not automated |
| Pro-rating, advance or arrears scheduling | D26-09 |
| Credit note or refund for a cancelled, reduced or missed service | D26-08 / D26-16 |
| Deposit requirement or credit limit from a contract | D26-10 — Phase 25 stays authoritative |
| Service suspension for non-payment | D26-10 |
| A new payment, receipt or ledger table | Out of scope by design |

---

## 5. Integration map

```
contract ──► plan ──► occurrence ──(confirm)──► order ──► production job ──► kitchen / delivery
                          │                        │
                          │                        └──► commercial document (existing workflow)
                          └── frozen price / quantity snapshot          │
                                                                        └──► payment allocations (existing)
```

Nothing in the diagram is a Phase 26 copy of an existing record: the contract and
plan are the only new *business* records, and the occurrence is a scheduling
record that always points at the existing order.

---

## 6. Verifying the integration on a real environment

1. **One order per occurrence** — generate an order twice; the second call returns
   `created: false` and the same `order.id`. `orders` count stays at one.
2. **Price snapshot** — set the menu item price above the contract price, generate
   the order, and confirm the order item's `unit_price` equals the contract price.
3. **Pipeline hand-off** — after generating the order, the order appears in the
   normal order register, gets a production job (when the order qualifies) and
   follows the usual statuses. The occurrence's `production_job_id` is set.
4. **No parallel ledger** — the eight Phase 26 tables are the only new tables; none
   holds money, invoices, payments or receipts.
5. **Contract financial view** — with an invoice raised through the existing
   workflow, the contract detail shows that document and its outstanding amount,
   calculated by the shared allocation engine.

Steps 1–3 were verified on MySQL 8.4.13 during the Phase 26 acceptance run (see
`docs/PHASE-26-TEST-AND-ACCEPTANCE-REPORT.md`). Steps 4–5 were verified by schema
inspection and by reading the code; they were not exercised end to end with a
real invoice.

---

## 7. Operational checklist before billing a contract

- [ ] The contract is `active` and its plans are `active`.
- [ ] Occurrences are generated for the billing period.
- [ ] Every served occurrence has a confirmed quantity and a generated order.
- [ ] The agreed price and version are the ones you expect on the occurrence.
- [ ] Invoices are raised through the existing commercial-document workflow, not
      from the contract screen.
- [ ] Outstanding balances are read from the allocation engine, not recalculated
      by hand.
