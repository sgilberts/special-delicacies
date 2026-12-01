# Phase 21 — Owner Decision Register: Inventory, Procurement and Suppliers

**Phase:** 21 (P21.0)
**Register date:** 2026-12-01
**Status:** **All 25 decisions are OPEN.** No default below is an approval.
**Companion document:** `PHASE-21-DISCOVERY-AND-DESIGN.md`

---

## 1. How to read this register

Each entry states the exact question, the realistic alternatives with their financial and operational
consequences, a **recommended safe default** (the most conservative option that lets the system work without
inventing policy), which Phase 21 capability the answer blocks, and whether implementation can proceed
independently while the row stays open.

The recommended default is **not** an approval. Where a row is open, the implementation plan either defers the
capability or builds it in a neutral, configurable form with the conservative behaviour active. Nothing in this
register authorises a price, threshold, term, rating or policy.

---

## 2. Summary register

| ID | Decision | Recommended default | Blocks | Status |
|---|---|---|---|---|
| S1 | Stock locations and warehouse structure | Two locations: Main Store, Kitchen Store | Location-scoped stock, transfers | OPEN |
| S2 | Approved stock item categories | Four: Ingredients, Packaging, Consumables, Finished Goods | Item creation, batch rules | OPEN |
| S3 | Approved units of measurement | kg, g, L, ml, piece, pack, carton | Item units, conversions | OPEN |
| S4 | Unit conversion policy | Global same-dimension only; cross-dimension needs item rule | Conversions, receipts in purchase units | OPEN |
| S5 | Stock valuation method | No valuation until approved; quantity-only reporting | Valuation reports, COGS | OPEN |
| S6 | Negative stock permitted | No | Issuing, adjustments | OPEN |
| S7 | Stock reservation required | No reservation in Phase 21 | Reserved-stock view | OPEN |
| S8 | Exact point stock is deducted | No automatic deduction in Phase 21 | Issuing/consumption automation | OPEN |
| S9 | FIFO vs FEFO | No automatic policy; explicit batch choice | Batch issuing UX | OPEN |
| S10 | Batch/expiry tracking by category | Batches on Ingredients; expiry on perishable Ingredients only | Batch/expiry features | OPEN |
| S11 | Minimum stock and reorder thresholds | Per-item minimum only; no auto-reorder | Alerts, reorder suggestions | OPEN |
| S12 | Stock adjustment approval | Record + audit; no second approver | Adjustment workflow | OPEN |
| S13 | Wastage/spoilage approval | Record + audit; manager permission required | Wastage workflow | OPEN |
| S14 | Stock-count approval | Independent approval required | Count approval, corrections | OPEN |
| P1 | Requisition approval workflow | One approver, different from requester | Requisition lifecycle | OPEN |
| P2 | Purchase approval thresholds | Single approval level regardless of amount | Tiered approvals | OPEN |
| P3 | PO modification rules | No edit after approval; cancel and re-issue | PO editing | OPEN |
| P4 | Partial goods receipt | Allowed | Receiving | OPEN |
| P5 | Excess delivery acceptance | Rejected; accepted only up to ordered quantity | Receiving | OPEN |
| P6 | Damaged/rejected goods handling | Record as rejected; no stock movement | Receiving, returns | OPEN |
| P7 | Supplier invoice verification | Record only; no "paid" status; duplicate blocked | Payables | OPEN |
| P8 | Supplier payment terms | No default term; due date captured as supplied | Invoice due dates | OPEN |
| P9 | Supplier performance criteria | Show raw counts only; no score | Performance screen | OPEN |
| R1 | Inventory reporting requirements | Operational stock and movement reports only | Report set | OPEN |
| T1 | Stock transfer approval | No approval; two-movement transaction | Transfers | OPEN |

---

## 3. Stock structure

### S1 — Stock locations and warehouse structure

**Question.** Which physical stock locations exist, and may stock be held at more than one location?

**Options.**
- **A. Single store.** One location. Simplest; cannot tell kitchen stock from reserve stock.
- **B. Main Store + Kitchen Store.** Two locations, explicit transfers between them.
- **C. Full structure.** Main Store, Kitchen Store, Bar Store, Cold Room, Freezer.

**Consequences.** More locations increase traceability and control but add transfer steps and count effort.
Fewer locations are simpler but hide where stock physically is, which weakens wastage and expiry control.

**Recommended default.** **B** — Main Store and Kitchen Store. It proves the location-scoped ledger without
imposing an unconfirmed physical layout.

**Blocks.** Location-scoped balances, transfers, count scope. Item and movement tables can be built with a
location foreign key regardless.

**Can implementation continue independently?** **Yes** — the schema is location-based; only the seeded rows
depend on the answer.

---

### S2 — Approved stock item categories

**Question.** Which stock categories does the restaurant actually use?

**Options.**
- **A. Ingredients only.** Narrow; packaging and consumables have no home.
- **B. Ingredients, Packaging, Consumables, Finished Goods.** Covers the brief's stated scope.
- **C. B expanded** with Cleaning, Uniforms, Equipment, Retail.

**Consequences.** Categories drive batch/expiry rules, reporting and purchasing grouping. Too few forces
misclassification; too many fragments reporting.

**Recommended default.** **B**.

**Blocks.** Item creation seed data, category-level batch/expiry defaults.

**Can implementation continue independently?** **Yes** — categories are a table; the owner can add rows later
without a migration.

---

### S3 — Approved units of measurement

**Question.** Which units may staff use?

**Options.**
- **A. Metric mass/volume only** (kg, g, L, ml).
- **B. A plus count units** (piece, pack, carton, bottle, bag).
- **C. B plus restaurant-specific units** (sachet, tin, crate, bunch) to be named by the owner.

**Consequences.** Each unit must have a defined base unit and precision. Invented units create inconsistent
stock (a "pack" of what size?). Packaging units need an approved pack size to convert to pieces.

**Recommended default.** **B**, with pack/carton sizes captured per item only where the owner supplies them.

**Blocks.** Item base/purchase units, conversion rules, receipt quantities.

**Can implementation continue independently?** **Yes** — units are rows; unknown units stay unused.

---

### S4 — Unit conversion policy

**Question.** May the system convert between units automatically, and under what rules?

**Options.**
- **A. Same-dimension global only** (kg↔g, L↔ml), cross-dimension refused.
- **B. A plus per-item approved cross-dimension rules** (e.g. 1 L of a specific oil = X kg).
- **C. Free conversion** with a guessed density.

**Consequences.** C produces wrong quantities and wrong costs. A is safe but blocks purchasing a liquid by
weight. B is accurate but needs the owner to supply factors.

**Recommended default.** **A**, extended by B only where the owner supplies an explicit factor.

**Blocks.** Purchasing in a unit different from the stock unit, recipe conversions (Phase 22).

**Can implementation continue independently?** **Yes** — the conversion table and refusal path are buildable;
no factor is invented.

---

## 4. Stock control

### S5 — Stock valuation method

**Question.** How is stock valued for reporting?

**Options.**
- **A. No valuation in Phase 21.** Quantity-only reporting.
- **B. Weighted average cost.**
- **C. FIFO cost layers.**
- **D. Latest purchase price.**

**Consequences.** Valuation affects cost of sales, margin and financial reporting. B/C require cost capture on
every receipt and a valuation policy for wastage. D is simple but distorts margin when prices move.

**Recommended default.** **A** — quantity-only in Phase 21; capture `unit_cost` on receipts so a method can be
applied later without re-entry.

**Blocks.** Valuation reports, cost of sales, Phase 22 costing inputs.

**Can implementation continue independently?** **Yes** — costs are captured but not aggregated into a valuation.

---

### S6 — Negative stock permitted

**Question.** May a stock balance go below zero?

**Options.**
- **A. Never.** Movement rejected when it would go negative.
- **B. Allowed with a permission and reason.**
- **C. Allowed silently.**

**Consequences.** C hides receiving errors and makes counts meaningless. B is operationally flexible but needs
strict audit. A forces timely receiving, which is the correct control but can block service if staff forget.

**Recommended default.** **A**, with an explicit "receive first" error message.

**Blocks.** Issuing, adjustments, count corrections when a balance is insufficient.

**Can implementation continue independently?** **Yes** — the guard is one condition in the movement service.

---

### S7 — Stock reservation required

**Question.** Must stock be reserved for confirmed demand before it is issued?

**Options.**
- **A. No reservation.** Available = on hand.
- **B. Reserve on confirmed order**, release on cancellation/completion.
- **C. Reserve on production schedule approval.**

**Consequences.** Reservation protects confirmed commitments but adds a second quantity concept and release
rules. Without recipes (Phase 22) reservation can only apply to finished goods, not ingredients.

**Recommended default.** **A** in Phase 21; revisit with Phase 22 recipes.

**Blocks.** Reserved-stock view, availability calculations for production.

**Can implementation continue independently?** **Yes** — reservations are a separate table and service.

---

### S8 — Exact point stock is deducted

**Question.** At which event does stock actually leave the ledger?

**Options.**
- **A. No automatic deduction in Phase 21.** Staff record issues/consumption explicitly.
- **B. On production job start.**
- **C. On production completion.**
- **D. On order confirmation.**

**Consequences.** D deducts before production and cannot represent wastage or returns. B/C are plausible but
depend on the kitchen's real process and on recipes. Guessing produces phantom consumption.

**Recommended default.** **A** — explicit issue/consumption recording, with the event configurable once the
owner defines the kitchen process.

**Blocks.** Automatic consumption, production-linked stock deduction.

**Can implementation continue independently?** **Yes** — manual issue movements work without the answer.

---

## 5. Batch and expiry

### S9 — FIFO versus FEFO issuing

**Question.** When stock is issued from batches, which batch is used first?

**Options.**
- **A. No automatic policy** — the operator selects the batch.
- **B. FIFO** (oldest received first).
- **C. FEFO** (soonest expiry first).

**Consequences.** FEFO reduces spoilage for perishables but can be wrong for non-perishables. FIFO ignores
expiry. Automatic selection without approval could silently consume near-expiry stock.

**Recommended default.** **A** — explicit selection, with FIFO/FEFO offered as a suggested sort.

**Blocks.** Automatic batch issuing, expiry-driven consumption.

**Can implementation continue independently?** **Yes** — both dates are stored; selection stays explicit.

---

### S10 — Batch and expiry tracking by category

**Question.** Which categories require batch tracking, and which require expiry dates?

**Options.**
- **A. None.**
- **B. Batches for Ingredients; expiry for perishable Ingredients only.**
- **C. Batches and expiry for every category.**
- **D. Per-item flags only.**

**Consequences.** C burdens packaging and consumables with meaningless dates. A loses traceability for
recalls and spoilage. D is flexible but depends on correct setup per item.

**Recommended default.** **B**, with per-item override (D) available.

**Blocks.** Batch receipt, expiry alerts, expired-stock blocking.

**Can implementation continue independently?** **Yes** — flags exist per category and item; the seeded values
are the only dependency.

---

## 6. Thresholds, adjustments and counts

### S11 — Minimum stock and reorder threshold policies

**Question.** Are thresholds per item, per item+location, or per category, and do they trigger suggestions?

**Options.**
- **A. Per item minimum only; no reorder suggestions.**
- **B. Per item+location minimum and reorder threshold with suggestions.**
- **C. Category defaults inherited by items.**

**Consequences.** Per-location thresholds are more accurate but need more setup. Suggestions must never create
purchase orders automatically.

**Recommended default.** **A** in Phase 21; B when locations are confirmed.

**Blocks.** Low-stock alerts granularity, reorder suggestions.

**Can implementation continue independently?** **Yes** — thresholds are nullable columns; alerts read them.

---

### S12 — Stock adjustment approval

**Question.** Which manual adjustments require a second approver?

**Options.**
- **A. Record with permission and audit; no second approver.**
- **B. Approval above a quantity or value threshold** (threshold to be supplied).
- **C. Always independent approval.**

**Consequences.** A is fast but relies on audit review. C is strong but can stall operations. B needs a number
the owner has not supplied.

**Recommended default.** **A**, with the approval hook present but inactive.

**Blocks.** Adjustment approval workflow.

**Can implementation continue independently?** **Yes** — the movement records `approved_by` as nullable.

---

### S13 — Wastage and spoilage approval

**Question.** Who may record wastage/spoilage, and does it need approval?

**Options.**
- **A. Manager permission, recorded and audited, no second approver.**
- **B. Any stock handler records; manager approves.**
- **C. Approval always.**

**Consequences.** Wastage is a cost; unapproved recording can hide theft or poor handling. Over-approval causes
staff to stop recording, which is worse for control.

**Recommended default.** **A**.

**Blocks.** Wastage workflow, wastage reporting.

**Can implementation continue independently?** **Yes**.

---

### S14 — Stock-count approval

**Question.** Must a stock count be approved independently before corrections are posted?

**Options.**
- **A. No approval; the counter posts corrections.**
- **B. Independent approval required.**
- **C. Approval above a variance threshold** (threshold to be supplied).

**Consequences.** A lets one person overwrite the ledger. B is the standard control and is achievable. C needs
a threshold.

**Recommended default.** **B** — the counter submits, a different staff member approves.

**Blocks.** Count approval and correction posting.

**Can implementation continue independently?** **Yes** — counting and variance review work; only the final
posting waits.

---

## 7. Procurement

### P1 — Purchase requisition approval workflow

**Question.** Who creates, reviews and approves a requisition, and must the approver be independent?

**Options.**
- **A. Requester submits; a different staff member with approval permission approves.**
- **B. Requester may approve their own requisition.**
- **C. Multi-step review then approval.**

**Consequences.** B removes the control entirely. C adds latency. A is the standard separation of duties.

**Recommended default.** **A**, enforced server-side (`approved_by ≠ requested_by`).

**Blocks.** Requisition lifecycle, PO conversion.

**Can implementation continue independently?** **Yes** — the rule is a validation.

---

### P2 — Purchase approval thresholds

**Question.** Do purchase amounts require different approval levels?

**Options.**
- **A. Single approval level for all amounts.**
- **B. Tiered approval** (amount bands to be supplied).
- **C. No approval — any purchaser may commit spend.**

**Consequences.** C is unacceptable financial control. B needs owner-supplied bands and named approvers.

**Recommended default.** **A** until bands are supplied; the schema stores the approval level so B is additive.

**Blocks.** Tiered approvals, emergency purchasing.

**Can implementation continue independently?** **Yes**.

---

### P3 — Purchase-order modification rules

**Question.** May an approved PO be edited?

**Options.**
- **A. No edit after approval; cancel and re-issue.**
- **B. Editable until first receipt, with re-approval.**
- **C. Freely editable.**

**Consequences.** C destroys the snapshot the supplier received and corrupts receipt matching. A is safest and
preserves audit history.

**Recommended default.** **A**.

**Blocks.** PO editing UI.

**Can implementation continue independently?** **Yes** — the snapshot is immutable by design.

---

### P4 — Partial goods receipt policy

**Question.** May goods be received in several deliveries against one PO?

**Options.**
- **A. Allowed** — each receipt records what arrived.
- **B. Single receipt only.**

**Consequences.** B is unrealistic for most suppliers and would force false "received" entries.

**Recommended default.** **A**.

**Blocks.** Receiving, PO status transitions.

**Can implementation continue independently?** **Yes**.

---

### P5 — Excess delivery acceptance policy

**Question.** What happens when a supplier delivers more than ordered?

**Options.**
- **A. Reject the excess** — accepted quantity cannot exceed ordered minus already accepted.
- **B. Accept with an authorised exception and reason.**
- **C. Accept automatically.**

**Consequences.** C creates unapproved spend and unmatched invoices. A is safe and simple.

**Recommended default.** **A**, with B available only through a separate permission once approved.

**Blocks.** Receiving validation.

**Can implementation continue independently?** **Yes**.

---

### P6 — Damaged and rejected goods handling

**Question.** How are damaged, short or rejected goods recorded?

**Options.**
- **A. Record rejected/damaged quantities on the receipt line; create stock only for accepted quantity.**
- **B. Record and create a supplier return document.**
- **C. Do not record.**

**Consequences.** A is the minimum honest record and prevents paying for unusable goods. B adds a returns
workflow that needs supplier agreement.

**Recommended default.** **A**; B deferred.

**Blocks.** Receiving quality capture, discrepancy reporting.

**Can implementation continue independently?** **Yes**.

---

### P7 — Supplier invoice verification rules

**Question.** What must be verified before a supplier invoice is accepted, and can it ever be marked paid?

**Options.**
- **A. Record only, with duplicate prevention; no paid status; Phase 25 owns payment.**
- **B. Match to PO and receipts (3-way) before acceptance.**
- **C. Accept and mark paid on receipt.**

**Consequences.** C fabricates payment. B is strong but needs a variance tolerance. A is honest and unblocks
recording.

**Recommended default.** **A**, with B added when tolerances are approved.

**Blocks.** Supplier invoice records, payables reporting.

**Can implementation continue independently?** **Yes** — no payment integration is required.

---

### P8 — Supplier payment terms

**Question.** What payment terms apply (e.g. net 7/14/30, on delivery)?

**Options.**
- **A. No default; capture the due date as stated on each invoice.**
- **B. Standard terms per supplier.**
- **C. Terms per purchase order.**

**Consequences.** A avoids inventing a term and still supports due-date reporting. B/C require owner-supplied
terms.

**Recommended default.** **A**.

**Blocks.** Due-date automation, ageing buckets beyond a raw due date.

**Can implementation continue independently?** **Yes**.

---

### P9 — Supplier performance measurement criteria

**Question.** Which measurable criteria define supplier performance, and is a score required?

**Options.**
- **A. Show raw counts and lists only** (orders, on-time deliveries, rejected quantities, returns). No score.
- **B. Weighted score** from owner-supplied weights.
- **C. Subjective rating.**

**Consequences.** A is honest and useful. B needs weights and a definition of "on time". C is not measurable.

**Recommended default.** **A**.

**Blocks.** Performance scoring, supplier ranking.

**Can implementation continue independently?** **Yes** — raw history is derived from real records.

---

## 8. Reporting and transfers

### R1 — Inventory reporting requirements

**Question.** Which inventory reports are required, and who may see cost data?

**Options.**
- **A. Operational only:** stock on hand by location, movements, low stock, expiring, wastage, counts.
- **B. A plus valuation and purchase spend.**
- **C. A plus supplier and margin analytics.**

**Consequences.** Cost and spend data are commercially sensitive and should be permission-separated. Valuation
depends on S5.

**Recommended default.** **A** in Phase 21; B when S5 is approved and a financial permission is granted.

**Blocks.** Report set and export permissions.

**Can implementation continue independently?** **Yes**.

---

### T1 — Stock transfer approval

**Question.** Do transfers between locations require approval?

**Options.**
- **A. No approval; both movements posted atomically by a permitted user.**
- **B. Destination confirms receipt; no approver.**
- **C. Independent approval before posting.**

**Consequences.** C is heavy for daily kitchen movement. A is simple and auditable. B models physical reality
(in-transit) but needs a pending state.

**Recommended default.** **A**.

**Blocks.** Transfer workflow.

**Can implementation continue independently?** **Yes**.

---

## 9. Approval record

| ID | Decision | Approved answer | Approved by | Date |
|---|---|---|---|---|
| S1–S14, P1–P9, R1, T1 | All rows above | **None — all open** | — | — |

When the owner approves a row, record the chosen option, the approver and the date here, then update the
corresponding default in the implementation plan. A recommended default is never treated as an approval.

---

## 10. What can be implemented before approval

The following are **neutral foundations** that do not encode any open policy and can proceed once the recovery
gate (§2 of the discovery document) is cleared:

1. `stock_units`, `stock_locations`, `stock_categories`, `stock_items` — with no seeded policy values beyond
   the approved defaults.
2. `stock_movements` + `stock_balances` ledger with append-only writes, idempotency and the negative-stock guard
   (S6 default: no).
3. `stock_batches` schema (unused until S10).
4. `suppliers` and deactivation rules.
5. Permission slugs and route scaffolding.
6. Read-only stock, movement and supplier list screens.

Everything that depends on an open decision — automatic issuing, valuation, approval workflows, scoring,
reorder automation, invoice matching — stays deferred or inactive.
