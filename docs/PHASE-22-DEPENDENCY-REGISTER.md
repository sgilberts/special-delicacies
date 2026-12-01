# Phase 22 — Dependency Register

**Phase:** 22 — Recipe Management, Bill of Materials, Ingredient Requirements and Recipe Costing
**Status:** dependency verification complete
**Date:** 2026-12-01
**Baseline:** branch `recipe-management-system`, HEAD `f33e47729a9dea4111c5096a74878f8314adf62c`

Every row was checked against the working tree and, where a run was possible, against the running
sandbox stack. `CONFIRMED` means the artifact exists and behaves as described; `VERIFIED` means it
was also exercised (test run or HTTP call). `BLOCKED` would mean a dependency is missing.

---

## 1. Phase 21 integration

| ID | Dependency | Evidence | Status |
|---|---|---|---|
| D-01 | Phase 21 is present in the integration baseline | `f33e477` merges PR #37 `inventory-procurement-system`; all 11 `2026_12_03_*` migrations are `Ran` on the dev database | CONFIRMED |
| D-02 | Phase 21 backend suite passes | full suite: 1002 tests, 5661 assertions, 0 failures, 7 skipped | VERIFIED |
| D-03 | Stock items | `stock_items` (`sku`, `name`, `stock_category_id`, `base_unit_id`, `tracks_batches`, `tracks_expiry`, `minimum_stock_quantity`, `menu_item_id`, `is_active`) + `App\Models\StockItem` with `isEligibleAt()`, `minimumAt()` | CONFIRMED |
| D-04 | Stock categories | `stock_categories` (`slug`, `name`, `is_active`, `sort_order`) | CONFIRMED |
| D-05 | Stock units and conversions | `stock_units` (`code`, `dimension`, `factor_to_base`), `stock_unit_conversions` (`stock_item_id` nullable = global, `factor`) | CONFIRMED |
| D-06 | Stock locations and item-location settings | `stock_locations`, `stock_item_location` (`minimum_stock_quantity`, `is_active`) | CONFIRMED |
| D-07 | Stock batches and expiry | `stock_batches` (`batch_reference`, `received_quantity`, `remaining_quantity`, `expiry_date`, status); explicit selection enforced in `StockLedgerService` | CONFIRMED |
| D-08 | Append-only stock ledger | `stock_movements` (signed `direction` in/out, `base_quantity`, `unit_id`, `unit_cost`, `source_type/id/reference`, `idempotency_key` unique, `occurred_at`); no update/delete route | CONFIRMED |
| D-09 | Derived stock balances | `stock_balances` unique on `(item, location, batch_key)`, written only inside `StockLedgerService::postWithinTransaction` | CONFIRMED |
| D-10 | Single writer + concurrency guard | `SELECT … FOR UPDATE` on the item row and on the balance row; `InsufficientStockException` on a negative result | VERIFIED (`tests/Feature/Inventory/StockConcurrencyTest.php`, `StockLedgerTest.php`) |
| D-11 | Minimum-stock thresholds | item-level and per-location override; `LowStockReached` dispatched when the new balance crosses it | CONFIRMED |
| D-12 | Wastage and adjustments | movement types `wastage`, `spoilage`, `adjustment_increase`, `adjustment_decrease` with mandatory reason | CONFIRMED |
| D-13 | Stock counts | `stock_count_sessions` / `stock_count_lines`, snapshot, independent approval, reconciliation movement | CONFIRMED |
| D-14 | Suppliers | `suppliers`, `supplier_stock_category`, deactivate-not-delete | CONFIRMED |
| D-15 | Purchase requisitions | `purchase_requisitions` + lines + events, independent approval | CONFIRMED |
| D-16 | Purchase orders and purchase costs | `purchase_orders` (`currency`), `purchase_order_lines` (`quantity`, `received_quantity`, `unit_id`, `unit_price` `18,4`, `line_total`) | CONFIRMED |
| D-17 | Goods receipts | `goods_receipts` / `goods_receipt_lines`; accepted-only posting; `GoodsReceiptService` writes `unit_cost` onto the movement | CONFIRMED |
| D-18 | Supplier invoices | `supplier_invoices` — recorded claim only, `currency` + total `amount`, no paid status | CONFIRMED |
| D-19 | Demand planning (read-only) | `Services/Procurement/DemandPlanningService.php` with the authoritative confirmed-order and approved-production status lists | CONFIRMED |
| D-20 | Decimal precision helper | `Services/Inventory/Decimal.php` (BCMath; quantity `18,3`, unit cost `18,4`, money `18,2`) | VERIFIED (inventory tests) |

## 2. Adjacent modules Phase 22 must reuse

| ID | Dependency | Evidence | Status |
|---|---|---|---|
| D-21 | Menu items and categories | `menu_items` (`price` `10,2`, `is_available`), `menu_categories`; **no variant/size table exists** | CONFIRMED |
| D-22 | Order items | `order_items` (`menu_item_id` nullable, frozen `item_name`, `quantity`, `line_total`) | CONFIRMED |
| D-23 | Order lifecycle | `pending → confirmed → preparing → ready → out_for_delivery → delivered → completed`, `cancelled` | CONFIRMED |
| D-24 | Production jobs | `production_jobs` (`source_type`, `source_id`, `occurrence_key`, status ladder, snapshot, no financial column) | CONFIRMED |
| D-25 | Production job items | `production_job_items` (`source_item_type`, `source_item_id`, frozen `item_name`, integer `quantity`) — **no `menu_item_id`**; a recipe is resolved through the source row | CONFIRMED |
| D-26 | Other demand sources | `catering_request_items`, `corporate_meal_order_items`, `school_meal_order_items` all carry a nullable `menu_item_id` | CONFIRMED |
| D-27 | Dietary and allergen data | `ProductionJobDietaryWarning`, `SchoolDietaryRequirement`, `SchoolDietaryChangeLog`, order-item instructions | CONFIRMED |
| D-28 | RBAC | `Permission` / `Role` tables, `EnsureUserHasPermission` (OR-based), `EnsureStaffAccount`, `auth:sanctum` | CONFIRMED |
| D-29 | Audit | `AuditService::log()` → `admin_audit_logs`, sensitive-key filtering | CONFIRMED |
| D-30 | Broadcasting | Reverb service on 8080; private staff channel in `routes/channels.php`; `Inventory\*` and `Procurement\*` events | CONFIRMED |
| D-31 | Frontend conventions | `AdminLayout.tsx` permission-gated sidebar; lazy admin routes in `App.tsx`; `src/lib/inventory.ts` + `src/components/inventory/InventoryUi.tsx` shared UI | CONFIRMED |
| D-32 | Test safety | `tests/TestCase.php` protected-database guard, SQLite pinning, `phpunit.mysql.xml` targeting `special_delicacies_mysql_test` | VERIFIED (guard is exercised by every test run) |

## 3. Environment dependencies

| ID | Dependency | Evidence | Status |
|---|---|---|---|
| D-33 | MySQL 8.4 | `mysql Ver 8.4.13` in the `db` service | VERIFIED |
| D-34 | PHP BCMath | was **missing**; 71 inventory/procurement test errors before the fix | FIXED — `Dockerfile.backend` in the environment repo now installs `bcmath` and `gd`; suite green after rebuild |
| D-35 | PHP GD | was **missing**; 4 image-upload tests errored | FIXED (same change) |
| D-36 | Composer / npm installs at container start | `deps` and `web` services install from the committed lockfiles into named volumes | VERIFIED (stack healthy, `composer install` completed) |
| D-37 | Migrations applied to the dev database | `php artisan migrate:status` → all 93 `Ran` | VERIFIED |

## 4. Dependency conclusions

- Phase 21 is genuinely integrated in the baseline branch; nothing in Phase 22 needs to be written
  against an assumed inventory API.
- Two data-shape facts constrain the design and are recorded in `PHASE-22-DISCOVERY-AND-DESIGN.md`:
  menu items have **no variants**, and production lines resolve to a menu item only through their
  source row.
- Purchase-cost evidence for R8 exists in two forms only (accepted goods-receipt unit cost and approved
  PO line price); supplier invoice totals cannot be used as unit costs without an allocation policy.
- No dependency is missing. The only open items are the **owner decisions** in
  `PHASE-22-OWNER-DECISIONS.md`, which are policy, not missing functionality.
