# Phase 22 — Discovery and Technical Design

**Phase:** 22 — Recipe Management, Bill of Materials, Ingredient Requirements and Recipe Costing
**Status:** P22.0 complete; P22.1 design presented; **implementation gated on the owner decisions in `PHASE-22-OWNER-DECISIONS.md`**
**Date:** 2026-12-01
**Companions:** `PHASE-22-OWNER-DECISIONS.md`, `PHASE-22-DEPENDENCY-REGISTER.md`, `PHASE-22-IMPLEMENTATION-PLAN.md`

This document records what the repository actually contains before any Phase 22 code is written.
Every statement below was read from the working tree or produced by a command run in this
sandbox; nothing is assumed from an earlier phase report alone.

---

## 1. P22.0 — Baseline verification

### 1.1 Git state

| Item | Value |
|---|---|
| Current branch | `recipe-management-system` |
| HEAD commit | `f33e47729a9dea4111c5096a74878f8314adf62c` |
| HEAD subject | `Merge pull request #37 from sgilberts/inventory-procurement-system` |
| Working tree | clean — no modified, staged, untracked or stashed files |
| Git locks | none (`git status` reports no index lock; no other process holds the repo) |
| Remote | `origin` = `https://github.com/sgilberts/special-delicacies.git` |
| `origin/main` | `3195c8a` — the Phase 17 era. Phase 18–21 are **not** on `main` |
| `origin/recipe-management-system` | absent (the session branch is local until the platform pushes it at the end of a turn) |
| Existing Phase 22 branch | none (`git branch -a` has no `phase-22-*` ref) |

**Integration baseline.** Phase 21 is integrated in the current branch, not on `main`.
The merge commit `f33e477` is the acceptance point of PR #37 (`inventory-procurement-system`),
and the branch also carries Phases 18, 19 and 20. Per the phase brief ("if Phase 21 exists on a
feature branch rather than the current integration branch, establish the approved integration
baseline before proceeding"), this branch **is** that baseline: it contains the accepted Phase 21
work and nothing else pending.

Branch naming: the brief asks for `phase-22-recipe-management`. Branch creation and switching are
performed by the platform for this session, and the session branch is `recipe-management-system`.
No reset, clean, stash, rebase, force-push, branch deletion or merge to `main` was performed, and
none will be.

### 1.2 Test baseline (executed, not quoted)

```
docker compose ... exec -T api sh -lc \
  'cd /workspace/backend && php -d memory_limit=1024M vendor/bin/phpunit'
```

```
Tests: 1002, Assertions: 5661, Skipped: 7 — 0 failures, 0 errors (74 s)
```

This matches the Phase 21 report's recorded result (995 passed + 7 skipped). The suite covers
Phases 1–21 including `tests/Feature/Inventory` (9 files) and `tests/Feature/Procurement` (6 files).

**Environment defect found and fixed during P22.0.** The sandbox backend image installed
`pdo_mysql zip pcntl` but **not** `bcmath` or `gd`. Before the fix the same command produced
**62 errors and 13 failures**:

- 71 of them `Call to undefined function App\Services\Inventory\bcadd()` — the entire inventory and
  procurement suite, because `Services/Inventory/Decimal.php` is BCMath-based;
- 4 of them `LogicException: GD extension is not installed.` — menu-item, profile-photo, favicon and
  chat-image uploads.

`bcmath` and `gd` are application requirements (`Decimal.php`, `ChatService.php`), so the environment
image (`Dockerfile.backend` in the Base44 environment repo) now installs both. The change is queued
for validation; the sandbox image was rebuilt and the suite above is the post-fix run. This is an
environment fix only — no application source was changed.

### 1.3 Database state

| Item | Value |
|---|---|
| Engine | MySQL **8.4.13** (`mysql --version` in the `db` service) |
| Development database | `special_delicacies_db` — **protected**, not used for any Phase 22 experiment |
| Migrations on disk | 93 |
| Migrations applied | all 93 (`php artisan migrate:status` → `Ran`) |
| Phase 21 migrations | `2026_12_03_000001` … `2026_12_03_000011` — all `Ran` |
| Phase 22 migrations | none — none will be written until the schema-shaping decisions are approved |

Test-database safety is already enforced by `tests/TestCase.php`:

- the suite is pinned to in-memory SQLite (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`), forced in
  three environment stores so a container `DB_CONNECTION=mysql` cannot win;
- `special_delicacies_db` is on the `PROTECTED_DATABASES` list and the guard runs both in
  `createApplication()` and again in `setUpTraits()`;
- a MySQL run is accepted only for a `special_delicacies_*_test` name that is not protected
  (`phpunit.mysql.xml` targets `special_delicacies_mysql_test`).

Phase 22 will reuse this guard unchanged.

---

## 2. Architecture actually in the tree

### 2.1 Backend (Laravel 13, PHP 8.4)

- 115 Eloquent models in `app/Models`, 95 PHP files under `app/Services`, 1,214-line `routes/api.php`.
- Layering convention: thin controller → `FormRequest` validation → service holding the rule →
  `AuditService::log()` → event dispatch after commit.
- Response envelope `{"success": true, "data": …, "message": …}`; `422` validation,
  `403` permission, `404` unknown record; list endpoints return `meta` (`page`, `per_page`, capped).
- Every mutating admin route carries its own `permission:` middleware plus `throttle:`.

### 2.2 Phase 21 inventory and procurement (the dependency)

**Migrations** — `2026_12_03_000001` … `000011`:

| Migration | Tables |
|---|---|
| `000001` stock foundation | `stock_units`, `stock_categories`, `stock_locations`, `stock_items`, `stock_unit_conversions`, `stock_item_location` |
| `000002` suppliers | `suppliers`, `supplier_stock_category` |
| `000003` requisitions | `purchase_requisitions` + lines + events |
| `000004` purchase orders | `purchase_orders`, `purchase_order_lines` |
| `000005` batches | `stock_batches` |
| `000006` goods receipts | `goods_receipts`, `goods_receipt_lines` |
| `000007` ledger | `stock_movements`, `stock_balances` |
| `000008` supplier invoices | `supplier_invoices` |
| `000009` stock counts | `stock_count_sessions`, `stock_count_lines` |
| `000010` permissions | 24 slugs, granted to `super-admin` only |
| `000011` catalogue seed | units, categories, locations |

**Stock ledger (`Services/Inventory/StockLedgerService.php`, 450 lines).** `post()` is the single
writer. It locks the `stock_items` row `FOR UPDATE`, converts the entered unit to the item's base
unit, locks the derived `stock_balances` row (keyed `item/location/batch_key`), rejects any negative
result (`InsufficientStockException`), writes `stock_movements` and the balance in one transaction,
returns an existing movement when the idempotency key repeats, audits, then dispatches
`StockMovementPosted` and `LowStockReached`. **Nothing else in the application writes
`stock_balances`.**

Movement types: `opening_balance`, `goods_receipt`, `manual_issue`, `transfer_out`, `transfer_in`,
`adjustment_increase`, `adjustment_decrease`, `wastage`, `spoilage`,
`stock_count_reconciliation`. `stock_movements` is append-only: no update or delete route exists and
the model has no delete path.

**Decimal rules (`Services/Inventory/Decimal.php`).** BCMath throughout, half-up rounding at the
storage scale: quantities `18,3`, unit costs `18,4`, money `18,2`. No PHP float arithmetic on a
quantity or an amount.

**Units.** `stock_units` carry a `dimension` (`mass|volume|count|package`) and a nullable
`factor_to_base`. Global conversions exist only between same-dimension units (kg↔g, L↔ml); package
units have no global factor, so any package conversion is item-specific in
`stock_unit_conversions` (`stock_item_id` not null).

**Batches.** Always selected explicitly; a batch-tracked item cannot move without one; an expired
batch cannot be issued. No automatic FIFO/FEFO selection exists.

**Purchase cost data that exists today** (needed for R8):

- `purchase_orders.currency` (char 3, default `GHS`);
- `purchase_order_lines.unit_price` (`18,4`) + `unit_id` + `quantity`;
- `stock_movements.unit_cost` (`18,4`) — written by `GoodsReceiptService` from the approved PO line
  when the accepted quantity enters stock, i.e. a per-item history of **accepted** purchase costs;
- `supplier_invoices` store a total `amount` (`18,2`) and a `currency`, **not** unit costs.

There is no valuation, no weighted average, no journal and no payable settlement anywhere in Phase 21.

**Permissions.** DB-driven `Permission`/`Role`; `EnsureUserHasPermission` is OR-based; services
enforce separation of duties again (requisition create ≠ approve, PO manage ≠ approve, count manage ≠
approve). Phase 21 granted its 24 slugs to `super-admin` only.

**Audit and real time.** `AuditService` → `admin_audit_logs`. Events
`Inventory\StockMovementPosted`, `Inventory\LowStockReached`, `Procurement\ProcurementUpdated`
broadcast on the private staff channel; Reverb runs on port 8080.

### 2.3 Menu

`menu_categories` (`name`, `slug`, `sort_order`, `is_active`) and `menu_items`
(`category_id`, `name`, `slug`, `description`, `price` `decimal(10,2)`, `image_path`,
`is_available`, `sort_order`).

**No size/portion variant table exists** — there is no `menu_item_variant`, `item_size` or price matrix
anywhere in `app/` or `database/`. (`weekly_menu_items`, referenced by corporate and school orders, is
a weekly meal *plan* entry pointing at a menu item, not a size variant of one.) A menu item has exactly
one price. There is also no currency column on a menu item: menu prices are implicitly GHS (the same
assumption `config/loyalty.php` and every commercial-document default already make).

### 2.4 Orders and demand sources

`orders.status`: `pending → confirmed → preparing → ready → out_for_delivery → delivered →
completed`, plus `cancelled`. `order_items` freeze `item_name`, `unit_price`, `quantity` and keep a
nullable `menu_item_id`.

Every other demand source also keeps a nullable `menu_item_id` plus a frozen name:

| Source | Table | Menu link | Frozen quantity type |
|---|---|---|---|
| Restaurant order | `order_items` | `menu_item_id` (nullable) | integer |
| Catering | `catering_request_items` | `menu_item_id` (nullable) | `decimal(18,3)` |
| Corporate meals | `corporate_meal_order_items` | `menu_item_id` (nullable) | integer |
| School meals | `school_meal_order_items` | `menu_item_id` (nullable) | integer |

This is the key finding for requirement calculation: **a recipe can be resolved from any demand
source through `menu_item_id`, and a line without a menu link must be reported as unresolved, never
guessed from its name.**

### 2.5 Production

`production_jobs` carry `source_type` (`order|catering|corporate|school`), `source_id`,
`source_order_id`, `occurrence_key` (unique with source), `status`
(`queued → accepted → preparing → preparation_completed → quality_check → ready_for_packaging →
packaged → ready_for_collection → ready_for_dispatch → completed`, plus `cancelled`), a frozen
`snapshot`, and no financial column.

`production_job_items` freeze `item_name`, `quantity` (integer), `source_item_type`
(`order_item|catering_request_item|corporate_meal_order_item|school_meal_order_item`),
`source_item_id`, dietary/label fields — **no menu_item_id and no price**. Resolving a production
line to a menu item therefore means: `source_item_type` → source row → its `menu_item_id`.

`Services/Procurement/DemandPlanningService.php` already defines the authoritative demand windows:

```php
CONFIRMED_ORDER_STATUSES = [confirmed, preparing, ready, out_for_delivery]
APPROVED_PRODUCTION_STATUSES = [accepted, preparing, preparation_completed, quality_check,
                                ready_for_packaging, packaged, ready_for_collection, ready_for_dispatch]
```

and states in its own payload that ingredient-level demand is unavailable until Phase 22 defines
recipes. Phase 22 must reuse these constants rather than define a second opinion about what counts
as demand.

### 2.6 Kitchen, dietary and allergens

`ProductionJobDietaryWarning` already freezes `restriction_type`, `allergen`, `severity`,
`ingredients_to_avoid`, `preparation_instructions` per production line, and
`SchoolDietaryRequirement` / `SchoolDietaryChangeLog` hold school-level rules. Customer-facing
allergy notes arrive on order items (`special_instructions`) and school dietary profiles. There is
**no** recipe-level allergen or dietary vocabulary today.

### 2.7 Frontend (React 19 + TypeScript + Vite 8 + Tailwind)

- `src/components/admin/AdminLayout.tsx` builds the sidebar from permission checks; the Phase 21
  group is **Inventory & Procurement** with 9 entries, each gated by its own permission.
- Phase 21 screens are flat files under `src/pages/admin/` (`AdminInventoryPage`,
  `AdminStockItemsPage`, `AdminStockOperationsPage`, `AdminStockCountsPage`,
  `AdminInventoryReportsPage`, `AdminSuppliersPage`, `AdminPurchaseRequisitionsPage`,
  `AdminPurchaseOrdersPage`, `AdminProcurementReportsPage`) and are lazy-loaded from `src/App.tsx`.
- Shared Phase 21 presentation lives in `src/lib/inventory.ts` (428 lines: types, decimal/date
  formatting, status tones) and `src/components/inventory/InventoryUi.tsx` (178 lines: page header,
  panel, tabs, status pill, modal, field, table shell, pager, stat card).
- The client holds no business rule: every figure comes from the API.

---

## 3. Constraints the design must respect

| # | Constraint | Evidence |
|---|---|---|
| C1 | A menu item is not a stock item and must never be used as one | `stock_items.menu_item_id` is documented "informational only"; no recipe exists yet |
| C2 | No second ledger; only `StockLedgerService::post()` may change stock | `stock_balances` written only there; movements append-only |
| C3 | No stock valuation, no FIFO/FEFO, no accounting journal | Phase 21 report §6 and `Decimal` docblock |
| C4 | No automatic requisition, PO, transfer, reservation or deduction | Phase 21 decisions S/P register; demand planning is read-only |
| C5 | Quantities are `18,3`, unit costs `18,4`, money `18,2`, BCMath only | `Decimal.php`, migrations |
| C6 | Menu items have no variants and no currency column | `create_menu_categories_and_items_tables`, no variant table found |
| C7 | Production lines and order lines freeze names and carry nullable menu links | models and migrations cited in §2.4–2.5 |
| C8 | Existing lifecycle vocabulary is `draft → submitted → approved/rejected`, `cancelled`, immutable-after-approval, independent approver | Phase 21 requisitions, POs, stock counts |
| C9 | Permissions are DB-driven, additive, granted to `super-admin` only by a migration | `000010_add_phase_21_permissions` |
| C10 | `special_delicacies_db` is protected; tests are pinned to SQLite or a `*_test` MySQL database | `tests/TestCase.php` |

---

## 4. Proposed Phase 22 architecture

> Every element marked **[D]** depends on an owner decision and is not implemented until that
> decision is recorded as approved in `PHASE-22-OWNER-DECISIONS.md`.

### 4.1 Data model (additive migrations only)

| Table | Purpose | Depends on |
|---|---|---|
| `recipe_categories` | operational grouping for recipes (independent of menu categories) | — |
| `recipes` | the stable identity: reference, name, category, menu item link, lifecycle state, current approved version pointer | R1, R2 |
| `recipe_versions` | immutable numbered versions: yield, portions, instructions, dietary/allergen flags, cost snapshot, approval actor/timestamp, change summary | R4, R5, R15 |
| `recipe_ingredients` | one row per stock item in a version: `stock_item_id`, `quantity`, `unit_id`, `base_quantity`, preparation notes, role, position | R6, R7 |
| `recipe_steps` | ordered preparation / cooking / presentation / food-safety steps, equipment | — |
| `recipe_approvals` | append-only approval/rejection events with actor, reason, version | R3 |
| `recipe_cost_snapshots` | frozen per-version cost: source method, currency, batch cost, portion cost, missing-cost lines, computed at/by | R8, R10 |
| `ingredient_requirement_runs` | one calculation: source type/id, recipe version set, requested output, actor, timestamp, basis hash | R11 |
| `ingredient_requirement_lines` | per stock item/location: required quantity in base unit, available, shortage, source line references | R11, R18 |
| `production_ingredient_issues` | an authorized issue of an ingredient to a production job, with idempotency key and the `stock_movement_id` it produced | R12, R13 |

Design rules baked into the schema:

- `recipes.menu_item_id` is a nullable FK (`nullOnDelete`) — a menu item may exist without a recipe
  and a recipe may be authored before the menu item is published;
- `recipe_versions` are never updated after approval (service-enforced, plus a `status` that has no
  path back to draft);
- every requirement line and issue row stores the **recipe version id**, so a later edit cannot
  rewrite history;
- no `recipe_ingredients.menu_item_id`: ingredients are stock items only (C1);
- no balance column anywhere: availability is read from `stock_balances`.

### 4.2 Services

| Service | Responsibility |
|---|---|
| `RecipeService` | create/update draft, archive, menu-item association, category management |
| `RecipeVersionService` | new draft version from an approved one, submit, approve/reject, immutability guard |
| `RecipeIngredientService` | ingredient rows, unit compatibility, duplicate-row rule, base-quantity conversion |
| `IngredientRequirementService` | demand window → recipe version → scaled base quantities → shortage by location |
| `RecipeCostingService` | per-ingredient cost from the approved source, batch/portion cost, margin comparison, snapshot |
| `ProductionIngredientIssueService` | authorized issue → `StockLedgerService::post()` → issue row, idempotent |

All arithmetic goes through `Services/Inventory/Decimal.php`; no new decimal helper is introduced.

### 4.3 Calculation formulas

Requirement scaling (per recipe version):

```
batchMultiplier      = requiredOutput / yieldQuantity            (scale 6, half-up)
ingredientBaseQty    = ingredientQuantity × batchMultiplier      (converted to base unit)
requirementPerItem   = Σ ingredientBaseQty over every demand line using that version
shortage(location)   = max(0, requirement − available(location))  (never negative)
```

Ingredient cost (operational estimate only):

```
unitCostBase  = purchaseUnitCost ÷ conversionFactorToBase        (scale 6)
lineCost      = ingredientBaseQty × unitCostBase                 (rounded to money, scale 2)
batchCost     = Σ lineCost            (only when every ingredient has a verified cost)
portionCost   = batchCost / portionCount                          (only when portionCount > 0)
```

Menu comparison (only when the cost currency equals the menu currency):

```
marginAmount = menuPrice − portionCost
marginPct    = marginAmount / menuPrice × 100
foodCostPct  = portionCost / menuPrice × 100
```

A recipe with any missing cost input reports **no cost** and names the missing ingredients. It never
reports `0.00` (R16, and the phase brief §12.2).

### 4.4 API surface (proposed, all permission-gated and throttled)

```
GET    /api/v1/admin/recipes                        recipes.view
POST   /api/v1/admin/recipes                        recipes.create
GET    /api/v1/admin/recipes/{id}                   recipes.view
PUT    /api/v1/admin/recipes/{id}                   recipes.update          (draft only)
POST   /api/v1/admin/recipes/{id}/archive           recipes.archive
GET    /api/v1/admin/recipes/{id}/versions          recipes.view
POST   /api/v1/admin/recipes/{id}/versions          recipes.manage_versions
PUT    /api/v1/admin/recipe-versions/{id}/ingredients   recipes.manage_ingredients
PUT    /api/v1/admin/recipe-versions/{id}/steps         recipes.manage_ingredients
POST   /api/v1/admin/recipe-versions/{id}/submit        recipes.submit
POST   /api/v1/admin/recipe-versions/{id}/approve       recipes.approve
POST   /api/v1/admin/recipe-versions/{id}/reject        recipes.approve
GET    /api/v1/admin/recipes/{id}/cost                  recipes.view_costs
POST   /api/v1/admin/recipe-versions/{id}/cost          recipes.calculate_costs
GET    /api/v1/admin/ingredient-requirements            ingredient_requirements.view
POST   /api/v1/admin/ingredient-requirements/calculate  ingredient_requirements.calculate
GET    /api/v1/admin/ingredient-requirements/{id}       ingredient_requirements.view
GET    /api/v1/admin/recipes/reports/{report}           recipes.view_reports
POST   /api/v1/admin/production-ingredient-issues       production_ingredients.issue   (R12)
```

### 4.5 Frontend

A new permission-gated sidebar group **Production Management** (the existing sidebar has no
production/recipe group; the Kitchen dashboard is a role workspace, not an admin section):

| Route | Screen |
|---|---|
| `/admin/recipes` | register with search, filters, pagination, sorting |
| `/admin/recipes/new` | create draft |
| `/admin/recipes/:id` | detail: profile, ingredients, steps, versions, approval history, audit |
| `/admin/recipes/:id/edit` | draft editor (ingredients + steps) |
| `/admin/recipes/costing` | cost report and menu comparison |
| `/admin/recipes/requirements` | requirement calculation, availability and shortages |
| `/admin/recipes/reports` | register, change history, issue report |

Shared presentation will follow the Phase 21 pattern (`src/lib/recipes.ts` + a `RecipeUi` component
reusing the existing tokens), so no second design system is introduced.

### 4.6 Real time

Reuse the private staff channel and the existing event conventions: `Recipe\RecipeUpdated` and
`Recipe\RequirementCalculated` (no cost figures on the wire; a cost event would be limited to
holders of `recipes.view_costs`). Events fire after the commit, as Phase 21 does.

---

## 5. Explicit non-goals for Phase 22

Stock valuation, FIFO/FEFO, accounting journals, supplier payments, payable settlement, automatic
menu-price changes, automatic stock deduction, automatic reservation, automatic requisition/PO
creation, automatic batch selection, substitution workflow (unless R14 is approved), wastage
percentages (unless R7 is approved), tax/overhead/freight allocation (unless R9 is approved), a second
inventory or financial ledger, and any Phase 23–25 work.

---

## 6. Risks

| Risk | Mitigation |
|---|---|
| Ingredient quantities silently rounded and drifting from the ledger | single `Decimal` helper, base-unit storage, `18,3`, tests assert exact strings |
| A recipe edit retroactively changing a historical requirement | version ids frozen on every requirement/issue row; approved versions immutable |
| Costing mistaken for valuation | every label says "estimated ingredient cost"; no stock value is stored |
| Menu price changed by a costing screen | no write path to `menu_items.price` from Phase 22 at all |
| Requirement calculation becoming a second demand model | reuse `DemandPlanningService` constants verbatim |
| Production lines with no menu link inflating demand silently | unresolved lines reported explicitly in the run output |
| Stock movement created without authorization | issues go through `StockLedgerService::post()` with a permission check and an idempotency key |
