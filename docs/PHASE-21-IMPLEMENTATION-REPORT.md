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
| Full backend suite | `php artisan test` with a throwaway test `APP_KEY` and `memory_limit=1024M` | **995 passed, 7 skipped, 5661 assertions, 0 failures** (72 s). Without an `APP_KEY` in the container the 55 tests that touch cookies or encryption error on `MissingAppKeyException`; without the raised memory limit the run exhausts the 128 MB default. Both are sandbox settings, not code defects |
| Migration rollback | temp SQLite database: `migrate` → `migrate:rollback --step=2` → `migrate` | both permission/catalogue migrations roll back and re-apply cleanly |
| Frontend types | `npx tsc --noEmit -p tsconfig.app.json` | clean |
| Frontend lint | `npx oxlint` on the eleven new/changed files | 0 errors (warnings are the same `set-state-in-effect` class the existing admin pages produce) |
| Routing and rendering | signed-in walkthrough of all nine routes | every route renders its own heading; no console errors |
| Create dialog | opened **New item** from the stock item list | dialog renders with SKU, category, unit, minimum, tracking and status fields |
| Ledger presentation | stock ledger rows | direction signs and tones correct: `+`/green for `in`, `−`/red for `out` |
| List interaction | stock item search for a missing term | request carries `search=…`, list empties and shows its empty state |
| Report tab | **Balance check** tab | reports “Every derived balance agrees with the ledger.” |
| Mobile layout | 675 px viewport on the overview and ledger | no horizontal page overflow (tables scroll inside their own container) |
| Mobile layout, all screens | 390 px viewport on the stock item list and the purchase order list | no horizontal page overflow (0 px on both) |
| Purchase order write path | browser: **New order** → submit → **Approve order** → **Receive goods** (1,000 delivered, 600 accepted, 400 rejected) | `PO-20261201-V2ZZ3M` reached `partially_received`; receipt `GRN-20261201-USJ3QW` recorded; the ledger posted a `goods_receipt` movement of 600 g and the receiving batch balance became 600 g |
| Supplier invoice | browser: **Record invoice** on the procurement reports screen | `SINV-20261201-JJ4PBM` stored as `P21-BROWSER-INV-001`, GHS 600.00, no paid status |
| Independent count approval | browser: super-admin approved `CNT-20261201-SXQF6H`, which the Phase 21 clerk had submitted | approved; reconciliation posted `MOV-20261201-SFSTSN` (−50 g); a self-approval attempt is rejected by `StockCountService::approve` |
| Expected rule violation | API issue of 99,999 g against a 1,650 g batch balance | `422` with `available`/`requested` context and, after the change in §8, no error-log entry |

A temporary super-admin account was created for the signed-in walkthrough and deleted
afterwards; no other record was created, changed or removed during verification.

**Defect found and fixed during verification:** the ledger rendered every movement as a
negative amount because the interface compared the API's `direction` against
`increase`/`decrease`, while the API uses `in`/`out`. `directionTone`/`directionSign` now
use the API values, and the ledger was re-checked.

**Not automatically verified:** creating a stock count and typing its physical quantities
in the browser — the count approved above was prepared in an earlier verification pass, so
only its review step was driven through the UI. The requisition create/approve pair was
verified through the API, not through the form.

The purchase order, receipt and invoice created by the walkthrough above are ordinary
operational records and remain in the development database: the ledger is append-only and
the procurement documents are auditable, so there is no delete path for them.

---

## 6. Owner acceptance checklist

- [ ] Approve the operational wording on the overview and reports (“quantities only”, no valuation).
- [ ] Confirm the initial catalogue seeded by `000011` matches the intended units, categories and locations.
- [ ] Assign the Phase 21 permissions to the roles that should hold them — no role other than `super-admin` received them.
- [ ] Confirm the separation-of-duties pairs are granted to different people (requisition create/approve, purchase order manage/approve, count manage/approve).
- [ ] Walk the two paths still unverified in §5 (creating a count and entering its physical quantities; raising a requisition through the form).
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

---

## 8. Error-log handling

`InventoryRuleException` (and therefore `InsufficientStockException` and the other Phase 21
rule violations) is a `422` validation failure, not a server error. It is now registered
with `$exceptions->dontReport(...)` in `bootstrap/app.php`, so a rejected request is answered
with the rule message and its `context` without writing a `local.ERROR` entry. Unexpected
failures are still reported as before.

**Pre-existing defect, not repaired in this phase:** a request to an authenticated API route
that does not send `Accept: application/json` is answered with a `500`
`Route [login] not defined.` instead of `401`, because the API has no route named `login`
and Laravel's `Authenticate` middleware tries to redirect there. It reproduces on routes
that predate Phase 21 (`/api/v1/admin/orders`), so it is outside this phase's scope; the
same route with a JSON `Accept` header correctly returns `401`. The minimal fix is
`$exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->expectsJson())`
in `bootstrap/app.php`, which needs owner authorisation because it changes API-wide
error handling.
