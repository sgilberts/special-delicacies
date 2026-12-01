# Phase 21 — Implementation Report: Inventory, Procurement and Supplier Management

**Phase:** 21
**Status:** implemented and technically verified; **owner acceptance outstanding**
**Date:** 2026-12-01
**Branch:** `inventory-procurement-system`
**Companion:** `PHASE-21-INVENTORY-PROCUREMENT.md`

---

## 1. What was built

| Package | Scope | Delivered |
|---|---|---|
| P21.1 | Stock foundation: categories, units, conversions, locations, items, derived balances | yes |
| P21.2 | Append-only ledger with opening balances, issues, adjustments, wastage and spoilage | yes |
| P21.3 | Batches and expiry visibility, explicit batch selection on issue | yes |
| P21.4 | Atomic transfers between locations | yes |
| P21.5 | Stock counts: snapshot, counting, submission, independent approval, reconciliation | yes |
| P21.6 | Operational inventory reporting and a balance consistency check | yes |
| P21.7 | Supplier directory and raw operational activity | yes |
| P21.8 | Purchase requisitions with independent approval | yes |
| P21.9 | Purchase orders, goods receiving and supplier invoice recording | yes |
| P21.10 | Procurement reporting and read-only demand visibility | yes |
| P21.11 | Administration portal for all of the above | yes |

Approved owner decisions S1–S14, P1–P9 and R1 are reflected in the implementation.
Where a decision leaves a capability unapproved, the capability is absent rather than
guessed: there is no reorder suggestion, no automatic batch selection, no stock valuation,
no supplier score, no payable settlement and no ingredient-level demand.

---

## 2. Database

Eleven additive migrations:

```
2026_12_03_000001_create_stock_foundation_tables
2026_12_03_000002_create_supplier_tables
2026_12_03_000003_create_purchase_requisition_tables
2026_12_03_000004_create_purchase_order_tables
2026_12_03_000005_create_stock_batch_tables
2026_12_03_000006_create_goods_receipt_tables
2026_12_03_000007_create_stock_ledger_tables
2026_12_03_000008_create_supplier_invoice_tables
2026_12_03_000009_create_stock_count_tables
2026_12_03_000010_add_phase_21_permissions
2026_12_03_000011_seed_phase_21_catalogue
```

No existing table, column, index or record is altered. `000010` grants the 24 new
permissions to `super-admin` only; `000011` seeds the approved initial catalogue
(units, categories, locations) without touching operational data.

`000010` and `000011` are reversible: the two permission-based migrations that previously
failed on rollback were corrected in this branch, and the rollback was re-run (see §5).

---

## 3. Backend

**Models (20):** StockItem, StockCategory, StockUnit, StockUnitConversion, StockLocation,
StockItemLocation, StockBalance, StockBatch, StockMovement, StockCountSession,
StockCountLine, Supplier, PurchaseRequisition, PurchaseRequisitionLine,
PurchaseRequisitionEvent, PurchaseOrder, PurchaseOrderLine, GoodsReceipt,
GoodsReceiptLine, SupplierInvoice.

**Services:** `Decimal` (BCMath, half-up), `ReferenceGenerator`, `StockLedgerService`,
`StockCountService`, `StockTransferService`, `InventoryReportService`,
`PurchaseRequisitionService`, `PurchaseOrderService`, `GoodsReceiptService`,
`ProcurementReportService`, `DemandPlanningService`.

**Controllers:** seven inventory controllers, five procurement controllers plus the
supplier directory and two report controllers.

**Events / channels:** `Inventory\StockMovementPosted`, `Inventory\LowStockReached`,
`Procurement\ProcurementUpdated`, broadcast on the private staff channel.

**Routes:** 60+ endpoints under `/api/v1/admin/...`, each with its own `permission:`
middleware and throttling on every mutating route.

---

## 4. Administration portal

Nine lazy-loaded screens under `/admin`, plus a permission-filtered
**Inventory & Procurement** sidebar group:

| Route | Screen |
|---|---|
| `/admin/inventory` | Overview: counters, low stock, expiring batches |
| `/admin/inventory/items` | Stock items; categories and locations |
| `/admin/inventory/operations` | Ledger, opening balance, issue, adjustment, wastage, transfers |
| `/admin/inventory/counts` | Count list, count entry, submit, independent review |
| `/admin/inventory/reports` | On hand, low stock, movements, batches, wastage, balance check |
| `/admin/suppliers` | Supplier directory, record and activity |
| `/admin/procurement/requisitions` | Requisitions: create, submit, approve/reject, cancel |
| `/admin/procurement/orders` | Purchase orders: create, approve, cancel, receive goods |
| `/admin/procurement/reports` | Requisitions, orders, receipts, invoices, supplier activity, demand |

Shared presentation lives in `src/lib/inventory.ts` (types, decimal/date formatting,
status tones) and `src/components/inventory/InventoryUi.tsx` (page header, panel, tabs,
status pill, modal, field, table shell, pager, stat card). No business rule is duplicated
in the client — the API remains authoritative.

---

## 5. Verification

| Check | Command / method | Result |
|---|---|---|
| Phase 21 test suite | `php artisan test tests/Feature/Inventory tests/Feature/Procurement` | 84 tests, **311 assertions, 0 failures**. PHPUnit labels each test a warning because the sandbox container has no `backend/.env`; the message is the suppressed Dotenv file read, not a failed assertion |
| Migration rollback | temp SQLite database: `migrate` → `migrate:rollback --step=2` → `migrate` | both permission/catalogue migrations roll back and re-apply cleanly |
| Frontend types | `npx tsc --noEmit -p tsconfig.app.json` | clean |
| Frontend lint | `npx oxlint` on the eleven new/changed files | 0 errors (warnings are the same `set-state-in-effect` class the existing admin pages produce) |
| Routing and rendering | signed-in walkthrough of all nine routes | every route renders its own heading; no console errors |
| Create dialog | opened **New item** from the stock item list | dialog renders with SKU, category, unit, minimum, tracking and status fields |
| Ledger presentation | stock ledger rows | direction signs and tones correct: `+`/green for `in`, `−`/red for `out` |
| List interaction | stock item search for a missing term | request carries `search=…`, list empties and shows its empty state |
| Report tab | **Balance check** tab | reports “Every derived balance agrees with the ledger.” |
| Mobile layout | 675 px viewport on the overview and ledger | no horizontal page overflow (tables scroll inside their own container) |

A temporary super-admin account was created for the signed-in walkthrough and deleted
afterwards; no other record was created, changed or removed during verification.

**Defect found and fixed during verification:** the ledger rendered every movement as a
negative amount because the interface compared the API's `direction` against
`increase`/`decrease`, while the API uses `in`/`out`. `directionTone`/`directionSign` now
use the API values, and the ledger was re-checked.

**Not automatically verified:** the write paths behind the new screens (creating an item,
posting a movement, creating and approving a count, raising a requisition or order,
receiving goods, recording an invoice). They are covered by the feature suite at the API
level, but the browser walkthrough deliberately did not create records so that no test
data was left in the database.

---

## 6. Owner acceptance checklist

- [ ] Approve the operational wording on the overview and reports (“quantities only”, no valuation).
- [ ] Confirm the initial catalogue seeded by `000011` matches the intended units, categories and locations.
- [ ] Assign the Phase 21 permissions to the roles that should hold them — no role other than `super-admin` received them.
- [ ] Confirm the separation-of-duties pairs are granted to different people (requisition create/approve, purchase order manage/approve, count manage/approve).
- [ ] Walk the write paths in §5 that were not exercised in the browser.
- [ ] Confirm the expiring-batch window (30 days by default) is acceptable as an operational filter.

---

## 7. Known limitations

- Ingredient-level demand is unavailable until Phase 22 defines recipes; the demand screen
  says so explicitly.
- Supplier invoices are recorded only — no payment, paid status, allocation or settlement.
- Stock quantities are quantities; no valuation or cost of stock is calculated.
- The Phase 21 test suite warns instead of passing silently in the sandbox because the
  container has no `backend/.env`. It does not affect assertions; a local ServBay run with
  an `.env` file reports clean passes.
