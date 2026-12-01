# Phase 25 — Test and Acceptance Report

**Phase:** 25
**Branch:** `financial-management-enhancements`
**Baseline:** `89d5487939865c52372f9cc2ab9d08a19513f8b6`
**Date:** 2026-12-01
**Companion:** `PHASE-25-IMPLEMENTATION-REPORT.md`

Every figure below was produced by a command run against this branch. Where a check was
not performed, it is listed under §7 rather than described as passing.

---

## 1. Environment used

| Item | Value |
|---|---|
| Stack | `docker compose` project `app` (`mysql`, `api`, `queue`, `reverb`, `web`) |
| API | PHP 8.4.28, Laravel, PHPUnit 12.5.45 |
| Web | Vite dev server on host port 3000, API on host port 8000 |
| Development database | `special_delicacies_db` (both Phase 25 migrations `Ran`) |
| SQLite run | in-memory, forced by `tests/TestCase.php` |
| MySQL run | disposable database `special_delicacies_phase25_test` (never `special_delicacies_db`) |
| Browser | preview browser, signed in through the app's own login form with the seeded development super-admin documented in the environment setup notes |

`APP_KEY` has to be exported for any manual `phpunit`/`artisan` run in this container.
`php artisan test` prints a `file_get_contents(...)` warning per test here (the Collision
printer reads a file that does not exist); `vendor/bin/phpunit` is used instead, so the
results below carry no warnings.

## 2. Backend — Phase 25 suite

`vendor/bin/phpunit tests/Feature/Finance`

| File | Tests | Covers |
|---|---|---|
| `FinancialCategoryManagementTest` | 8 | Create, duplicate code, immutable type, type-scoped permission, deactivate-not-delete, event history, audit log, validation |
| `ReceivablesAgeingTest` | 8 | Partially paid invoice reported with the canonical balance, draft/quotation exclusion, ageing buckets from the due date, summary/list consistency, currencies never combined, detail with allocations and credit, quotation refused, permission |
| `CustomerCreditLimitTest` | 10 | Proposal, single live limit per payer, self-approval refusal, reject/suspend/remove lifecycle, exposure and available credit, enforcement disabled by default, permission split between set and approve |
| `PayablesRegisterTest` | 4 | Recorded supplier invoice appears with the no-settlement policy, totals per currency, supplier totals from invoices not purchase orders, permission |
| `CostCentreManagementTest` | 4 | Empty registry, create, duplicate code, deactivation keeps history, permission |
| `OperationalSummaryTest` | 6 | Credit note not counted as refund, refund lifecycle states counted separately, tax from stored amounts only, `not_available` sections carry their decision id, permission |

**Result: 40 tests, 163 assertions, 0 failures.**

## 3. Backend — regression

| Run | Command | Result |
|---|---|---|
| Full suite, SQLite | `vendor/bin/phpunit` | **1122 tests, 6772 assertions, 7 skipped, 0 failures** (1m 41s) |
| Phase 25 suite, MySQL | `BASE44_MYSQL_TEST_DATABASE=special_delicacies_phase25_test vendor/bin/phpunit -c phpunit.mysql.xml tests/Feature/Finance` | **40 tests, 163 assertions, 0 failures** (21s) |
| Full suite, MySQL | `BASE44_MYSQL_TEST_DATABASE=special_delicacies_phase25_test vendor/bin/phpunit -c phpunit.mysql.xml` | **1122 tests, 6784 assertions, 2 skipped, 0 failures** (8m 14s) |

The MySQL runs are the ones that exercise locking, unique indexes and decimal handling on
the engine the application actually uses. `tests/TestCase.php` refuses any database that is
not in-memory SQLite or a disposable `special_delicacies_*_test` database, so the
development database cannot be reset by a test run.

### API smoke checks (read-only)

Against the running API with a super-admin bearer token; no record was created or changed.

| Request | Result |
|---|---|
| `GET /api/v1/admin/financials/receivables/export.csv` | `200`; header row `Invoice,Payer,"Issue date","Due date",Currency,"Invoice total","Active allocations","Credit applied",Outstanding,Ageing` |
| `GET /api/v1/admin/financials/payables/export.csv` | `200`; header row `Reference,Supplier,"Supplier invoice","Invoice date","Due date",Currency,"Recorded amount","Purchase order","Goods receipt","Due date passed",Settlement` |
| `GET /api/v1/admin/financials/operational-summary/export.csv` | `200`; header row `Section,Detail,Currency,Amount,Count`, first data row the requested period |

## 4. Frontend — static and unit checks

| Check | Command | Result |
|---|---|---|
| TypeScript project build | `npx tsc -b` | exit 0, no diagnostics |
| Lint | `npm run lint` (oxlint) | **0 errors**, 152 warnings across 211 files. 16 of those warnings are in the nine new finance files and come from the same React hooks advisory family (`set-state-in-effect` and friends) the existing admin pages already report — no error-severity finding anywhere |
| Production build | `npm run build` | success (`✓ built in 870ms`, SPA fallback written) |
| RBAC tests | `npm run test:rbac` | 12 pass, 0 fail |
| Customer tests | `npm run test:customers` | 19 pass, 0 fail |
| Notification tests | `npm run test:notifications` | 11 pass, 0 fail |
| Reporting tests | `npm run test:reports` | 14 pass, 0 fail |

Node suites total **56 pass, 0 fail**.

## 5. Frontend — SPA route verification

`npm run verify:spa` against the built SPA on `http://127.0.0.1:4173`:

- **122 registered routes** each answered `200` with the SPA document, including all seven
  new `/admin/financials/*` routes.
- The script also probes three deliberately missing assets and expects `404`. Against
  `vite preview` they answer `200` with the SPA document, which is the preview server's own
  history fallback. These **6 sub-failures are unrelated to Phase 25**: the commit touches
  neither the preview server configuration nor any asset path, so the probe's expectation
  and `vite preview`'s fallback simply disagree. They are reported here rather than
  presented as passing.

## 6. Browser acceptance walk

Driven in the preview browser against the running stack.

**Signed-out check.** Every `/admin/financials/*` route redirects to `/admin/login` when
there is no session — the gate works as intended.

**Signed-in walk** (seeded development super-admin, through the app's own login form):

| Page | Desktop heading rendered | Mobile (375px) horizontal overflow | Console errors | Failed requests |
|---|---|---|---|---|
| `/admin/financials/management` | yes | 0 px | none | none |
| `/admin/financials/categories` | yes | 0 px | none | none |
| `/admin/financials/receivables` | yes | 0 px | none | none |
| `/admin/financials/payables` | yes | 0 px | none | none |
| `/admin/financials/credit-limits` | yes | 0 px | none | none |
| `/admin/financials/cost-centres` | yes | 0 px | none | none |
| `/admin/financials/operational-summary` | yes | 0 px | none | none |

No page showed a permission notice or an error state. Captured states:

- Financial Management hub — the "extends, does not replace" banner, the six capability
  cards and the "What Phase 25 does not do" list.
- Accounts Receivable — per-currency summary cards, filters and the "How these figures are
  calculated" disclosure; empty state "No invoices match these filters".
- Customer Credit Limits — the "recorded and reported only" banner naming D25-06, the
  propose action, filters and the empty state.
- Income & Expense Categories at mobile width — tabs, search, "New income category" and the
  explanatory footer, no horizontal scroll.
- Operational Financial Summary at desktop and mobile — the "No profit or loss figure is
  reported" banner, period filters, reporting timezone `Africa/Accra`, and the six summary
  cards, each reading "No receipts / refunds / credit notes / outstanding invoices /
  supplier invoices / tax in this period" because the development database holds none.

**Data states.** The development database has no issued invoices, supplier invoices,
categories, cost centres or credit limits, so every new page correctly showed its empty
state rather than a fabricated figure — which is the behaviour the design requires.

## 7. Not verified in this pass

| Item | Status |
|---|---|
| Write interactions in the browser (create a category, propose and approve a credit limit, activate/deactivate a cost centre) | **not driven in the browser** — covered by the 40 feature tests; creating a category leaves a row that cannot be hard-deleted, so the flow was not exercised against the development database |
| CSV export download in the browser | **not downloaded through the UI** — the three streams were fetched directly with an authenticated request instead (see §3), so the button-to-download gesture itself is unverified |
| Dark theme | **not checked** in this pass |
| Populated receivables / payables screens (non-empty tables, invoice detail modal) | **not exercised** — the development database has no invoices in the period |
| Provider settlement, bank reconciliation, supplier payment, expense recording | **not applicable** — deliberately not built (see the implementation report §6) |

None of the above changes an acceptance verdict for what was built; they are coverage gaps
to close when the owner seeds real financial data or approves the blocked decisions.

## 8. Acceptance

| Package | Verdict |
|---|---|
| 25.2 Categories | accepted on evidence above |
| 25.3 Receivables | accepted on evidence above |
| 25.4 Credit limits | accepted on evidence above (enforcement off by design) |
| 25.5 Payables register | accepted as a read-only register |
| 25.6 Reconciliation split | accepted as reporting only |
| 25.8 Cost centres / operational summary | accepted as registry + operational measures, no profit figure |
| 25.9 Tax reporting | accepted as read-only stored amounts |
| 25.10 Refund integration | accepted as read-only |
| 25.11 Credit-limit approval | accepted; period controls not built |
| 25.12 Frontend | accepted on the browser walk above |

**Overall: implemented and verified, not accepted.** The remaining decisions in
`PHASE-25-OWNER-DECISIONS.md` (enforcement, expense recording, supplier payment, cash and
bank reconciliation, gateway settlement, tax policy, cost attribution, profit methodology,
period controls, multi-currency) are owner decisions, not engineering gaps.
