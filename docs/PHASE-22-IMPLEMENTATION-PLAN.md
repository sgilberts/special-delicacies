# Phase 22 — Implementation Plan

**Phase:** 22 — Recipe Management, Bill of Materials, Ingredient Requirements and Recipe Costing
**Status:** P22.0 and P22.1 complete; P22.2 onward gated on `PHASE-22-OWNER-DECISIONS.md`
**Date:** 2026-12-01
**Baseline:** `recipe-management-system` @ `f33e47729a9dea4111c5096a74878f8314adf62c`

---

## 1. Gate status

| Step | Deliverable | Status |
|---|---|---|
| P22.0 | Baseline and dependency verification | **COMPLETE** — `PHASE-22-DEPENDENCY-REGISTER.md` |
| P22.1 | Discovery, design and owner decisions | **COMPLETE** — `PHASE-22-DISCOVERY-AND-DESIGN.md`, this register's companion `PHASE-22-OWNER-DECISIONS.md` |
| P22.2 | Recipe catalogue and lifecycle | **BLOCKED** on R1, R2, R3, R4, R5, R15, R17 |
| P22.3 | Ingredients, units and versioning | **BLOCKED** on R6, R7, R15 |
| P22.4 | Ingredient requirement calculation | **BLOCKED** on R11 |
| P22.5 | Availability and shortage analysis | **BLOCKED** on R18 |
| P22.6 | Recipe costing | **BLOCKED** on R8, R9, R10, R16 |
| P22.7 | Production ingredient issuing | **BLOCKED** on R12, R13 (optional scope) |
| P22.8 | Frontend and real-time | follows P22.2–P22.6 |
| P22.9 | Testing and regression | follows implementation |
| P22.10 | Final review and acceptance report | follows P22.9 |

Approving the recommended defaults for R1–R6, R8–R11, R15–R18 unblocks every step except P22.7;
R12 and R13 decide whether P22.7 is in scope at all.

---

## 2. Work packages

### P22.2 — Recipe catalogue and lifecycle
- Migrations: `recipe_categories`, `recipes` (+ Phase 22 permission migration).
- Models: `RecipeCategory`, `Recipe`.
- Services: `RecipeService` (create/update draft, archive, menu-item association).
- Controllers + routes + FormRequests + API resources; server-side search, filter, sort, pagination.
- Tests: create, edit draft, validation, menu association, archive, permission matrix.

### P22.3 — Ingredients, units and versioning
- Migrations: `recipe_versions`, `recipe_ingredients`, `recipe_steps`, `recipe_approvals`.
- Services: `RecipeVersionService`, `RecipeIngredientService`.
- Unit compatibility through `StockLedgerService::toBaseQuantity()` semantics; reject incompatible
  units and negative/zero quantities; duplicate-row rule per stock item.
- Immutability guard on approved versions; new draft version forks the current approved one.
- Tests: versioning, approval separation, immutability, unit compatibility, historical references.

### P22.4 — Ingredient requirement calculation
- Migrations: `ingredient_requirement_runs`, `ingredient_requirement_lines`.
- Service: `IngredientRequirementService` reusing `DemandPlanningService` constants.
- Sources: confirmed orders and approved production jobs only; unresolved lines (no menu link, no
  approved recipe) reported, never guessed.
- Consolidated requirement report aggregating by stock item **and base unit** only.
- Tests: inclusion/exclusion of every source status, scaling, unit conversion, snapshot reproducibility.

### P22.5 — Availability and shortage analysis
- Read `stock_balances` per location; compute required/available/shortage/threshold.
- No transfer, reservation, requisition or deduction.
- Tests: per-location separation, shortage maths, batch visibility, no side effects on the ledger.

### P22.6 — Recipe costing
- Migration: `recipe_cost_snapshots`.
- Service: `RecipeCostingService` (latest accepted goods-receipt cost → approved PO fallback → no cost).
- Batch cost, portion cost, menu comparison with margin and food-cost percentages; currency separation.
- Tests: cost source selection, conversion, missing-cost handling, snapshot immutability, margin maths,
  and a test asserting no `menu_items.price` write path exists.

### P22.7 — Production ingredient issuing (only if R12 approved)
- Migration: `production_ingredient_issues`.
- Service posts through `StockLedgerService::post()` with `manual_issue`, `source_type = production_job`
  and an idempotency key; stores the movement id.
- Tests: authorised/unauthorised issue, duplicate submission, negative-stock rejection, partial
  production, planned vs issued vs consumed reporting, rollback.

### P22.8 — Frontend and real time
- `src/lib/recipes.ts`, `src/components/recipes/*`, six screens, permission-gated sidebar group
  **Production Management**, lazy routes.
- Events after commit on the private staff channel; no cost figures on the wire.
- Responsive sweep at 390 / 675 / 1280 px; light, dark and system themes.

### P22.9 — Testing and regression
- Phase 22 feature suite on SQLite.
- MySQL 8.4 run against a disposable `special_delicacies_mysql_test` database (decimal and locking
  behaviour).
- Full regression suite (Phases 1–21) — baseline to beat: 1002 tests, 5661 assertions, 0 failures.
- `npx tsc --noEmit -p tsconfig.app.json`, `npx oxlint`, `npm run build`.
- Browser acceptance of every changed route, including one full create → submit → approve → calculate
  → cost flow, with the test records removed afterwards.

### P22.10 — Final review
- `PHASE-22-IMPLEMENTATION-REPORT.md`, `PHASE-22-API.md`, `PHASE-22-RECIPE-MANAGEMENT-GUIDE.md`,
  `PHASE-22-RECIPE-COSTING-GUIDE.md`, `PHASE-22-INGREDIENT-REQUIREMENTS-GUIDE.md`,
  `PHASE-22-TEST-AND-ACCEPTANCE-REPORT.md`.
- Full git diff review, database-safety confirmation, outstanding-decision list.
- No merge, no deploy, no Phase 23–25 work.

---

## 3. Database safety plan

1. Phase 22 migrations are **additive only**: new tables, new indexes, new permissions. No Phase 21
   table, column, index or record is altered.
2. The permission migration grants the new slugs to `super-admin` only, matching Phase 21.
3. Migrations are developed and replayed against a disposable `special_delicacies_*_test` database
   first (`phpunit.mysql.xml`), then reviewed before the owner authorises applying them to
   `special_delicacies_db`.
4. The development database is only migrated through the environment's `migrate` service, which runs
   `php artisan migrate --force --seed`; the append-only ledger is never rebuilt or truncated.
5. `tests/TestCase.php` is unchanged: the suite cannot reach `special_delicacies_db`.
6. Rollback: every migration has a `down()` that drops only what it created, in reverse dependency
   order, and never touches Phase 21 data.

---

## 4. Test plan (detail)

| Area | Tests |
|---|---|
| Recipe CRUD | create, edit draft, required fields, menu association, archive, historical references |
| Versioning | draft version, submit, approve, reject, unauthorised approval, creator/approver separation, immutability, new version, historical order version preservation |
| Requirements | confirmed orders in, quotations/unconfirmed/cancelled/queued out, scaling, unit conversion, incompatible units, snapshot reproduction, consolidation, unrelated items never merged |
| Availability | correct location balances, shortage maths, location separation, batch references, no transfer, no deduction, no requisition |
| Consumption (if approved) | authorised/unauthorised issue, duplicate prevention, negative-stock prevention, partial production, planned vs actual, wastage, batch selection, movement traceability, rollback |
| Costing | cost source, conversion, batch/portion cost, currency separation, missing cost, snapshot, menu comparison, margin maths, no menu-price change, no valuation or journal |
| Food safety | allergen recording, dietary flags, unverified state, restricted information, no public exposure |
| RBAC | unauthenticated 401, every Phase 22 slug, cost and margin visibility separated from recipe view, customer scope unaffected |
| Regression | Phases 1–21 full suite; inventory balances, ledger history, purchase orders, receipts, unpaid invoices, orders, menu prices, production, financial records unchanged |

---

## 5. Sequencing rule

A step starts only when every decision it depends on is recorded as approved. Steps that do not depend
on an open decision proceed immediately; nothing is stubbed with an invented policy in the meantime.
