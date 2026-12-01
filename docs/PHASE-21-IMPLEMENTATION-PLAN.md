# Phase 21 — Implementation Plan: Inventory, Procurement and Suppliers

**Phase:** 21
**Plan date:** 2026-12-01
**Status:** Planning only. **No implementation has started.**
**Prerequisite:** Owner approval of the open decisions in `PHASE-21-OWNER-DECISIONS.md` and clearance of the
recovery gate described in `PHASE-21-DISCOVERY-AND-DESIGN.md` §2.

---

## 1. Gates before the first migration (P21.1)

| Gate | Requirement | Current status |
|---|---|---|
| G1 Recovery | Verified, tested backup/restore of the database, media and `APP_KEY`, or a written owner risk acceptance | **NOT MET** |
| G2 Baseline | Phase 21 branch cut from the accepted integration baseline | **Met** — `phase-21-inventory-procurement` from `complete-crm-integration` |
| G2 Phase 20 | Phase 20 preserved and not reopened | **Met** — present in the baseline |
| G3 Decisions | Structural decisions S1–S4 approved (locations, categories, units, conversions) | **Open** |
| G4 Database safety | Disposable test schema procedure documented and rehearsed | **Partially** — `phpunit.mysql.xml` exists; disposable schema creation is a runbook step |
| G5 Scope | Phase 22 recipes/costing explicitly excluded | **Confirmed** |

P21.1 may not be applied to any shared environment until G1 and G3 are cleared. Foundation code and tests can be
written against SQLite before that, because they do not touch a shared database.

---

## 2. Work packages

Each package is independently reviewable, migrates forward only, and leaves the application bootable.

### P21.1 — Inventory foundation

**Scope.** Unit catalogue, stock locations, stock categories, stock items. Admin CRUD with search, filters,
pagination and permission gates.

**Migrations.**
- `2026_12_03_000001_create_stock_unit_tables.php` (`stock_units`, `stock_unit_conversions`)
- `2026_12_03_000002_create_stock_location_tables.php` (`stock_locations`)
- `2026_12_03_000003_create_stock_category_tables.php` (`stock_categories`)
- `2026_12_03_000004_create_stock_items_table.php` (`stock_items`)
- `2026_12_03_000005_add_inventory_permissions.php`

**Permissions.** `inventory.view`, `inventory.manage_items`, `inventory.manage_locations`.

**API.** `GET/POST/PATCH /admin/inventory/items`, `/admin/inventory/locations`, `/admin/inventory/categories`,
`/admin/inventory/units`.

**Frontend.** "Inventory & Procurement" nav section; Stock Items, Stock Locations pages.

**Tests.** Item validation (unique reference, base unit required), inactive item hidden from selection,
unit/category CRUD, permission enforcement (401/403), migration rollback.

**Exit criteria.** Items, locations, categories and units can be maintained; no stock quantity exists yet.

**Decision gates.** S1, S2, S3, S4 (seed values only).

---

### P21.2 — Stock ledger and balances

**Scope.** Append-only `stock_movements`, derived `stock_balances`, movement service, opening balances,
transfers, negative-stock guard, idempotency.

**Migrations.**
- `2026_12_03_000006_create_stock_movement_tables.php` (`stock_movements`, `stock_balances`)
- `2026_12_03_000007_add_stock_movement_permissions.php`

**Permissions.** `inventory.view_movements`, `inventory.adjust`, `inventory.reconcile`.

**API.** `GET /admin/inventory/levels`, `GET /admin/inventory/movements`, `POST /admin/inventory/transfers`,
`POST /admin/inventory/opening-balances` (permission-gated), `GET /admin/inventory/items/{id}/history`.

**Frontend.** Stock Levels, Stock Movements pages with filters by item, location, type and date.

**Tests.** Duplicate movement prevented by idempotency key; transfer posts both legs or neither; negative stock
rejected; balance equals sum of movements; concurrent receipt on MySQL does not lose an update.

**Exit criteria.** Every quantity change is a traceable movement; balances reconcile to the ledger.

**Decision gates.** S6, T1.

---

### P21.3 — Batches, expiry and alerts

**Scope.** Batch records, batch receipt hook, near-expiry/expired views, low-stock and out-of-stock views.

**Migrations.**
- `2026_12_03_000008_create_stock_batch_tables.php` (`stock_batches`)
- `2026_12_03_000009_add_batch_permissions.php`

**Permissions.** `inventory.manage_batches`.

**API.** `GET /admin/inventory/batches`, `GET /admin/inventory/expiring`, `GET /admin/inventory/alerts`.

**Frontend.** Batches & Expiry page; dashboard alert tiles.

**Tests.** Batch remaining quantity; expiry filtering; expired batch blocked from issue (per S10); per-category
tracking flags respected.

**Exit criteria.** Batch and expiry visibility works where enabled; no automatic consumption policy exists.

**Decision gates.** S9, S10, S11.

---

### P21.4 — Adjustments, wastage and stock counts

**Scope.** Adjustment and wastage recording, count session workflow with variance review, stale-line protection,
approval per decision S14.

**Migrations.**
- `2026_12_03_000010_create_stock_count_tables.php` (`stock_counts`, `stock_count_lines`)
- `2026_12_03_000011_add_stock_count_permissions.php`

**Permissions.** `inventory.count`, `inventory.approve_count`.

**API.** `POST /admin/inventory/adjustments`, `POST /admin/inventory/wastage`,
`POST /admin/inventory/counts`, `PATCH /admin/inventory/counts/{id}/lines`,
`POST /admin/inventory/counts/{id}/submit`, `POST /admin/inventory/counts/{id}/approve`.

**Frontend.** Wastage & Adjustments page; Stock Counts page with count sheet and variance review.

**Tests.** Variance computation; approval generates corrections once; a line with a later movement is marked
stale and not posted; approver ≠ counter when S14 approves independence; audit entry written.

**Exit criteria.** Counts reconcile without overwriting newer movements.

**Decision gates.** S12, S13, S14.

---

### P21.5 — Suppliers

**Scope.** Supplier profiles, supplied categories, duplicate prevention, deactivation, raw performance history.

**Migrations.**
- `2026_12_03_000012_create_supplier_tables.php` (`suppliers`, `supplier_stock_categories`, `supplier_notes`)
- `2026_12_03_000013_add_supplier_permissions.php`

**Permissions.** `suppliers.view`, `suppliers.create`, `suppliers.update`, `suppliers.deactivate`,
`suppliers.view_performance`.

**API.** `GET/POST/PATCH /admin/suppliers`, `POST /admin/suppliers/{id}/deactivate`,
`GET /admin/suppliers/{id}/performance`.

**Frontend.** Suppliers list and detail; performance tab showing raw counts only.

**Tests.** Duplicate detection; deactivation preserves history; delete refused when orders/invoices exist;
performance shows counts, never a score.

**Exit criteria.** Suppliers maintainable; no fabricated rating.

**Decision gates.** P9 (score), P8 (terms field optional).

---

### P21.6 — Purchase requisitions and approvals

**Scope.** Requisition lifecycle, lines, approval separation, conversion eligibility.

**Migrations.**
- `2026_12_03_000014_create_purchase_requisition_tables.php`
- `2026_12_03_000015_add_procurement_permissions.php`

**Permissions.** `procurement.view_requisitions`, `procurement.create_requisitions`,
`procurement.approve_requisitions`.

**API.** `GET/POST /admin/procurement/requisitions`, `POST .../{id}/submit`, `POST .../{id}/approve`,
`POST .../{id}/reject`.

**Frontend.** Purchase Requisitions page with status filters and approval dialog.

**Tests.** Requester cannot approve own requisition; rejected requisition cannot convert; permission enforcement;
audit history.

**Exit criteria.** Requisitions have their own lifecycle and never auto-become POs.

**Decision gates.** P1, P2.

---

### P21.7 — Purchase orders and goods received

**Scope.** PO creation from an approved requisition, immutable approved snapshot, partial receipts, accepted vs
rejected/damaged quantities, batch creation, over-receipt rejection.

**Migrations.**
- `2026_12_03_000016_create_purchase_order_tables.php`
- `2026_12_03_000017_create_goods_receipt_tables.php`

**Permissions.** `procurement.view_orders`, `procurement.create_orders`, `procurement.approve_orders`,
`procurement.receive_goods`, `procurement.verify_goods_receipt`.

**API.** `GET/POST /admin/procurement/orders`, `POST .../{id}/approve`,
`POST /admin/procurement/receipts`, `POST .../{id}/verify`.

**Frontend.** Purchase Orders list/detail; Goods Received entry with per-line accepted/rejected/damaged and
batch fields.

**Tests.** PO line snapshot unchanged after supplier price edit; partial receipt accumulates; over-receipt
rejected; stock movement only for accepted quantity; receipt idempotency.

**Exit criteria.** Receiving creates traceable stock; PO totals never change after approval.

**Decision gates.** P3, P4, P5, P6.

---

### P21.8 — Supplier invoices

**Scope.** Invoice recording linked to supplier, PO and receipts; duplicate prevention; outstanding balance;
no payment.

**Migrations.**
- `2026_12_03_000018_create_supplier_invoice_tables.php`

**Permissions.** `procurement.view_supplier_invoices`, `procurement.manage_supplier_invoices`.

**API.** `GET/POST/PATCH /admin/procurement/supplier-invoices`, `POST .../{id}/verify`.

**Frontend.** Supplier Invoices page with verification status and outstanding balance.

**Tests.** Duplicate `(supplier_id, invoice_number)` refused; status cannot become `paid`; outstanding equals
total minus verified payments (zero in Phase 21); permission enforcement.

**Exit criteria.** Payables recorded distinctly; no second ledger.

**Decision gates.** P7, P8.

---

### P21.9 — Demand connection and reporting

**Scope.** Read-only demand view (confirmed orders, approved production jobs) beside stock availability;
operational reports.

**Migrations.** None expected (read models over existing tables). If a reservation table is approved, add it
here.

**Permissions.** `inventory.view` plus report permissions per R1.

**API.** `GET /admin/inventory/demand`, `GET /admin/inventory/reports/stock-on-hand`,
`/movements-summary`, `/wastage`, `/low-stock`.

**Frontend.** Inventory Dashboard with demand comparison and report cards.

**Tests.** Quotations and unconfirmed requests excluded; confirmed orders included; no stock movement created by
reading demand; report totals reconcile with movements.

**Exit criteria.** Demand can be compared with available stock without premature deduction.

**Decision gates.** S7, S8, R1.

---

### P21.10 — Real-time, hardening, documentation and acceptance

**Scope.** Private inventory/procurement channels after commit; duplicate-event protection; reconnect refetch;
full SQLite and MySQL 8.4 suites; regression run; documentation.

**Deliverables.** Channel authorisation tests, `PHASE-21-API.md`, `PHASE-21-IMPLEMENTATION-REPORT.md`,
`PHASE-21-PERMISSIONS.md`, updated `docs/README.md`, responsive browser acceptance.

**Exit criteria.** Roadmap exit criteria met: stock movements traceable, purchasing auditable, production demand
comparable with available stock.

**Decision gates.** All, for the features they govern.

---

## 3. Sequence and dependencies

```
P21.1 ──► P21.2 ──► P21.3 ──► P21.4
              │                      
              └──► P21.5 ──► P21.6 ──► P21.7 ──► P21.8
                                                   │
                              P21.9 ◄──────────────┘
                                 │
                              P21.10
```

- P21.2 needs P21.1 (items, locations, units).
- P21.3 needs P21.2 (movements) and P21.7 for real batch receipt, but the schema and read models can land early.
- P21.5 is independent of P21.2 and may run in parallel.
- P21.6 needs P21.5; P21.7 needs P21.6 and P21.2; P21.8 needs P21.7.
- P21.9 needs P21.2 and P21.7.
- P21.10 needs everything.

---

## 4. Database migration strategy

1. One migration per bounded area; no mega-migration.
2. Additive only. No existing table is altered except optional nullable foreign keys.
3. Every migration has a tested `down()`; a rollback test is added alongside `MigrationRollbackVerificationTest`.
4. Indexes: `stock_movements(stock_item_id, stock_location_id, occurred_at)`, `stock_movements(source_type,
   source_id)`, `stock_balances` unique pair, `supplier_invoices(supplier_id, supplier_invoice_number)` unique.
5. Money `decimal(15,2)`, quantities `decimal(15,4)`, conversion factor `decimal(18,8)`.
6. Foreign keys: `restrictOnDelete` where history must survive (suppliers, items, locations).
7. No seed data beyond owner-approved catalogue rows; test fixtures live in factories.

---

## 5. Verification approach

| Step | Command / method |
|---|---|
| Backend unit + feature (fast) | `php artisan test` in the `api` container (SQLite `:memory:`) |
| MySQL 8.4 suite | `php artisan test -c phpunit.mysql.xml` against a **disposable** schema |
| Concurrency | Two-process receipt and count-approval test on MySQL |
| Migration up/down | Rollback test per new migration |
| Frontend | `npm run lint`, `npm run typecheck`, `npm run build` |
| Browser acceptance | Signed-in admin flows at mobile and desktop; permission-denied states |
| Regression | Orders, production, delivery, payments, credit, refunds, Phase 20 CRM/loyalty |

Disposable schema procedure: create `special_delicacies_p21_test_<timestamp>`, verify it is not
`special_delicacies_db`, migrate, run, drop.

---

## 5. Branch, commit and release rules

- Work stays on `phase-21-inventory-procurement`; no merge to `main` without explicit authorisation.
- No rebase, reset, amend or force-push.
- Each work package is a reviewable commit set with its tests.
- No deployment in Phase 21.

---

## 6. Definition of done

1. Every approved decision is implemented and recorded in the register.
2. Stock movements are append-only, traceable and reconcile to balances.
3. Purchasing records are distinct and auditable; no record implies payment without evidence.
4. Permissions are enforced server-side and mirrored in the UI.
5. SQLite and MySQL 8.4 suites pass, including concurrency tests.
6. Regression suites pass.
7. Documentation complete and indexed.
8. No Phase 20, financial or production behaviour changed.
