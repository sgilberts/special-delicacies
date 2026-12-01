# Phase 21 — Inventory, Procurement and Supplier Management

**Phase:** 21
**Stack:** Laravel 13 API + React 19 administration portal, MySQL 8.4
**Companions:** `PHASE-21-IMPLEMENTATION-REPORT.md`

Phase 21 adds an operational stock ledger, stock counting, supplier records and a
two-stage procurement flow (requisition → purchase order → goods receipt → recorded
supplier invoice). Every stock figure is a **quantity**. No stock valuation, inventory
asset value, accounting journal or financial statement is produced anywhere in this phase.

---

## 1. Design rules the code enforces

| Rule | Where it lives |
|---|---|
| The stock ledger is append-only; a balance is derived from posted movements | `StockLedgerService`, `stock_movements`, `stock_balances` |
| A correction is a new movement, never an edit or delete | `StockMovementController` (no update/delete route exists) |
| Batches are always selected explicitly — never picked automatically for an issue | `StockMovementController::resolveBatch`, `StockBatchController` |
| Stock counts snapshot the system quantity, and approval is independent of counting | `StockCountService`, `stock_count_sessions.snapshot_at` |
| A count cannot be approved by the person who submitted it | `StockCountService::approve` |
| Transfers post both movements under one reference and commit together | `StockTransferService` |
| Requisitions and purchase orders have separate lifecycles and cannot be self-approved | `PurchaseRequisitionService`, `PurchaseOrderService` |
| An approved purchase order cannot be edited; a replacement order points at the cancelled one | `PurchaseOrderService::update`, `replacement` |
| Only the accepted quantity of a receipt enters stock | `GoodsReceiptService` |
| A supplier invoice is a recorded claim — never paid, allocated or settled | `SupplierInvoiceController`, `ProcurementReportService::invoices` |
| Supplier activity is raw operational counts — no score or rating | `ProcurementReportService::suppliers` |
| Demand visibility is read-only and menu-item level only | `DemandPlanningService` |
| Quantities and costs use BCMath with half-up rounding to the column scale | `Services/Inventory/Decimal.php` |

Idempotency keys are accepted on opening balances, issues, adjustments, wastage and
transfers, so a retried request cannot post the same movement twice.

---

## 2. Data model

Eleven additive migrations (`2026_12_03_000001` … `000011`). No existing table, column,
index or record is altered.

**Stock foundation** — `stock_categories`, `stock_units` (dimension + factor to base),
`stock_unit_conversions`, `stock_locations`, `stock_items`, `stock_item_location`
(per-location minimum), `stock_balances` (derived, one row per item/location/batch).

**Ledger and batches** — `stock_movements` (append-only, signed by `direction` `in`/`out`),
`stock_batches` (reference, received/remaining quantity, expiry).

**Counting** — `stock_count_sessions` (snapshot time, status, counter, reviewer) and
`stock_count_lines` (system quantity, physical quantity, variance).

**Suppliers and procurement** — `suppliers`, `supplier_stock_category`, `purchase_requisitions`
(+ lines, + events), `purchase_orders` (+ lines), `goods_receipts` (+ lines),
`supplier_invoices`.

Movement types: `opening_balance`, `goods_receipt`, `manual_issue`, `transfer_out`,
`transfer_in`, `adjustment_increase`, `adjustment_decrease`, `wastage`, `spoilage`,
`stock_count_reconciliation`.

Lifecycles:

- Requisition: `draft → submitted → approved | rejected`, and `cancelled` from `draft`.
- Purchase order: `draft → submitted → approved → partially_received → fully_received`,
  plus `cancelled`.
- Stock count: `counting → submitted → approved | rejected`.
- Batch: `accepted` (a quarantined status exists for future handling).

---

## 3. Permissions (24 new slugs)

Granted to `super-admin` only. Ordinary administrator roles are **not** widened; an
administrator must be given a Phase 21 permission deliberately.

| Area | Slugs |
|---|---|
| Inventory | `inventory.view`, `inventory.manage_items`, `inventory.manage_locations`, `inventory.view_movements`, `inventory.record_opening_balances`, `inventory.issue_stock`, `inventory.adjust_stock`, `inventory.record_wastage`, `inventory.manage_batches`, `inventory.manage_stock_counts`, `inventory.approve_stock_counts`, `inventory.transfer_stock`, `inventory.view_reports` |
| Procurement | `procurement.view`, `procurement.create_requisitions`, `procurement.approve_requisitions`, `procurement.manage_purchase_orders`, `procurement.approve_purchase_orders`, `procurement.receive_goods`, `procurement.manage_supplier_invoices`, `procurement.view_reports` |
| Suppliers | `suppliers.view`, `suppliers.manage`, `suppliers.view_reports` |

The `permission:` middleware is OR-based, so separation of duties is expressed with
distinct slugs **and** enforced again in the services:

```
procurement.create_requisitions     ≠ procurement.approve_requisitions
procurement.manage_purchase_orders  ≠ procurement.approve_purchase_orders
inventory.manage_stock_counts       ≠ inventory.approve_stock_counts
```

---

## 4. API

Every route sits inside the existing `auth:sanctum` + `EnsureStaffAccount` group and
carries its own `permission:` middleware. The envelope is
`{"success": true, "data": …, "message": …}`; validation errors are `422`, a missing
permission is `403`, an unknown record is `404`. Lists accept `page` and `per_page`
(capped at 100; reports cap at 200) and return a `meta` block.

### Inventory — `/api/v1/admin/inventory`

| Method | Endpoint | Permission |
|---|---|---|
| GET | `/summary` | `inventory.view` |
| GET | `/catalogue/units`, `/catalogue/categories`, `/catalogue/locations`, `/catalogue/items-for-selection` | `inventory.view` |
| POST/PUT | `/catalogue/categories[/{id}]` | `inventory.manage_items` |
| POST/PUT | `/catalogue/locations[/{id}]`, POST `/catalogue/locations/{id}/deactivate` | `inventory.manage_locations` |
| GET | `/items`, `/items/{id}` | `inventory.view` |
| POST/PUT | `/items[/{id}]`, PATCH `/items/{id}/status` | `inventory.manage_items` |
| GET | `/movements` | `inventory.view_movements` |
| POST | `/movements/opening-balance` | `inventory.record_opening_balances` |
| POST | `/movements/issue` | `inventory.issue_stock` |
| POST | `/movements/adjustment` | `inventory.adjust_stock` |
| POST | `/movements/wastage` | `inventory.record_wastage` |
| GET/POST | `/transfers` | `inventory.view_movements` / `inventory.transfer_stock` |
| GET | `/batches`, `/batches/{id}` | `inventory.view` |
| GET/POST | `/stock-counts`, `/stock-counts/{id}` | `inventory.view` / `inventory.manage_stock_counts` |
| POST | `/stock-counts/{id}/record`, `/submit` | `inventory.manage_stock_counts` |
| POST | `/stock-counts/{id}/approve`, `/reject` | `inventory.approve_stock_counts` |
| GET | `/reports/stock-on-hand`, `/low-stock`, `/movements`, `/batches`, `/wastage`, `/stock-counts`, `/balance-check` | `inventory.view_reports` |
| POST | `/balances/{itemId}/{locationId}/rebuild` | `inventory.manage_items` |

### Suppliers — `/api/v1/admin/suppliers`

`GET /`, `POST /`, `GET /{id}`, `PUT /{id}` (`suppliers.view` / `suppliers.manage`) and
`POST /{id}/deactivate` (`suppliers.manage`). A supplier is deactivated, never deleted.

### Procurement

| Method | Endpoint | Permission |
|---|---|---|
| GET/POST | `/admin/purchase-requisitions` | `procurement.view` / `procurement.create_requisitions` |
| GET/PUT | `/admin/purchase-requisitions/{id}` | `procurement.view` / `procurement.create_requisitions` |
| POST | `/admin/purchase-requisitions/{id}/submit`, `/cancel` | `procurement.create_requisitions` |
| POST | `/admin/purchase-requisitions/{id}/approve`, `/reject` | `procurement.approve_requisitions` |
| GET/POST | `/admin/purchase-orders` | `procurement.view` / `procurement.manage_purchase_orders` |
| GET/PUT | `/admin/purchase-orders/{id}` | `procurement.view` / `procurement.manage_purchase_orders` |
| POST | `/admin/purchase-orders/{id}/submit`, `/cancel`, `/replacement` | `procurement.manage_purchase_orders` |
| POST | `/admin/purchase-orders/{id}/approve` | `procurement.approve_purchase_orders` |
| GET/POST | `/admin/goods-receipts` | `procurement.view` / `procurement.receive_goods` |
| GET/POST | `/admin/supplier-invoices` | `procurement.view` / `procurement.manage_supplier_invoices` |
| GET | `/admin/procurement/reports/requisitions`, `/purchase-orders`, `/receipts`, `/invoices`, `/demand` | `procurement.view_reports` |
| GET | `/admin/procurement/reports/suppliers` | `procurement.view_reports` + `suppliers.view_reports` |

### Real-time

Broadcast on the existing private staff channel (`routes/channels.php`):

- `Inventory\StockMovementPosted` — a movement was posted.
- `Inventory\LowStockReached` — an item crossed its minimum threshold.
- `Procurement\ProcurementUpdated` — a requisition, order, receipt or invoice changed.

---

## 5. Administration portal

| Route | Screen | Guard |
|---|---|---|
| `/admin/inventory` | Overview: counters, low stock, expiring batches | `inventory.view` |
| `/admin/inventory/items` | Stock items + categories and locations | `inventory.view` (actions gate their own permission) |
| `/admin/inventory/operations` | Ledger, opening balance, issue, adjustment, wastage, transfers | `inventory.view` |
| `/admin/inventory/counts` | Count list, count entry, submit, independent review | `inventory.view` |
| `/admin/inventory/reports` | On hand, low stock, movements, batches, wastage, balance check | `inventory.view_reports` |
| `/admin/suppliers` | Supplier directory, record and activity | `suppliers.view` |
| `/admin/procurement/requisitions` | Requisitions, submit, approve/reject, cancel | `procurement.view` |
| `/admin/procurement/orders` | Purchase orders, approve, cancel, receive goods | `procurement.view` |
| `/admin/procurement/reports` | Requisitions, orders, receipts, invoices, supplier activity, demand | `procurement.view_reports` |

The sidebar group **Inventory & Procurement** only lists the entries the signed-in
account may open. Every mutating control is hidden unless the matching permission is
granted, and the API enforces the same permission regardless of the interface.

The interface states the phase's limits where a user would otherwise expect more:

- Low stock is measured against the configured minimum — no reorder quantity or purchase
  suggestion is generated.
- The expiring-batch window is an operational filter, not an approved policy.
- Supplier invoices are recorded claims — no paid status, payment or settlement.
- Supplier activity is raw counts — no score or rating.
- Ingredient-level demand is unavailable until Phase 22 defines recipes.

---

## 6. Reporting scope (R1)

Reports return quantities and operational counts only:

- **Stock on hand** — quantity per item and location, with the applicable minimum.
- **Low stock** — rows at or below the minimum.
- **Movements** — the ledger, filterable by item, location, type, date and reference.
- **Batches** — remaining quantity, receipt date, expiry and an expiring/expired status.
- **Wastage** — wastage and spoilage movements with per-item totals.
- **Balance check** — compares every derived balance with the ledger; a controlled
  rebuild is a separate administrative action.
- **Procurement** — requisitions, purchase orders with received progress, receipts,
  recorded invoices, supplier counts and read-only demand.

No stock valuation, asset value, journal entry, payable settlement or supplier score is
calculated in this phase.
