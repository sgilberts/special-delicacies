# PHASE 19 — REPORTING AND MANAGEMENT OVERSIGHT
## IMPLEMENTATION REPORT

**Date:** 2026-12-01
**Branch:** `feature/phase-19-management-reporting`
**Baseline:** `a4c59f0` — "Add Payments and Kitchen & production filters to notification centre" (accepted Phase 18 head)

Every status below is one of: **implemented and verified**, **implemented but not tested**, **not automatically verified**, **not verified**.
Nothing is reported as verified unless a command or capture in this session showed it.

---

## 1. Baseline and scope

| Item | Value |
|---|---|
| Backend | Laravel 13 on PHP 8.4.28 |
| Database (runtime) | MySQL 8.4 |
| Frontend | React 19 + TypeScript + Tailwind 4 (Vite) |
| Migrations | **0 added.** Every report reads existing tables only. |
| New tables / columns | **None.** |
| New permissions | 14, all `reports.*` (see §4) |

**Branch note.** The session branch was created from `main` (`676d5c4`) rather than from the Phase 18 head. It was fast-forwarded to `origin/tracking-notification-system` (`a4c59f0`) before any Phase 19 file was written, so the accepted Phase 18 work is present and unmodified. No Phase 18 file was edited in this phase.

Scope delivered: read-only management reporting over catering requests, corporate and school meal programmes, production jobs, deliveries/dispatch, reservations, commercial documents, payment transactions, payment allocations, customer/organisation credit, refunds, credit notes, customer activity and operational exceptions.

Deliberately **not** delivered (would require records or policies that do not exist):

- no revenue-recognition measure — quoted value, accepted value, invoice value, verified receipts and credit notes stay separate and are never summed;
- no venue-capacity utilisation percentage — the application stores table capacity but no bookable operating period, so there is no denominator;
- no delivery on-time percentage or target — timing is reported only where both the committed ready time and the actual delivery completion time exist;
- no quotation deadline or ageing bucket — no response deadline exists on a quotation;
- no new ledger, no duplicate financial row, no invented customer segmentation.

---

## 2. Backend

### 2.1 Reporting services (`backend/app/Services/Reporting/`)

| File | Responsibility |
|---|---|
| `ReportPeriod.php` | Resolves `today` / `this_week` / `this_month` / `this_quarter` / `custom` in the business timezone (`Africa/Accra`), inclusive date boundaries, equal-length previous window, and rejects an inverted range with a 422. |
| `CurrencyTotals.php` | Integer minor-unit totals **per currency**. No cross-currency addition or conversion exists anywhere in the phase. |
| `BaseReportService.php` | Server-side pagination, two-decimal money formatting and search-term escaping shared by every report. |
| `OverviewReportService.php` | Management overview metrics, previous-period comparison with an explicit zero-baseline case, metric labels and definitions. |
| `CateringReportService.php` | Event catering: requests by status, linked quotations and invoices. |
| `ProgrammeReportService.php` | Corporate and school programmes: programme counts, service days, meal quantities, delivery occurrences. School output is aggregate only. |
| `ProductionReportService.php` | Production jobs (planned vs completed quantity, kitchen exceptions) and delivery performance. |
| `ReservationReportService.php` | Bookings, guests, multi-day bookings, deposit figures, and an explicit “utilisation not calculated” reason. |
| `FinancialReportService.php` | Quotations awaiting response, invoices/receivables, payments/allocations, refunds and credit notes. |
| `CustomerActivityReportService.php` | New and active customers, records attached to a customer, orders placed. |
| `ExceptionReportService.php` | Ten operational exception groups, each filtered by the caller's own permissions. |

Aggregation happens in SQL: `COUNT`/`SUM` with `CASE WHEN`, correlated `selectSub` subqueries and `leftJoinSub` aggregates. No report loads a full table into PHP and no report issues a per-row query (no N+1).

Outstanding balances reuse the rule already enforced by `PaymentAllocationService::balance()`: `invoice total − allocations that are not reversed − applied customer/organisation credit`, never below zero, expressed as the same SQL predicate.

### 2.2 API

13 read endpoints and 11 CSV exports under the existing `/api/v1/admin/reports` conventions — see `docs/PHASE-19-API.md`. All responses use the existing `{ success, data }` envelope.

### 2.3 CSV exports

Every export streams the **same filtered query** the screen uses (`BaseReportService::paginated()` and the `stream()` method share one query builder per report), so a download cannot disagree with the visible report. Every text cell is neutralised against spreadsheet formula injection (`=`, `+`, `-`, `@`, tab, CR) while numeric cells are left intact.

### 2.4 Verification (backend)

```
vendor/bin/phpunit --filter=ManagementReportingTest
OK (14 tests, 70 assertions)

php -d memory_limit=1024M vendor/bin/phpunit          # full suite
Tests: 833, Assertions: 4930, Errors: 7, Skipped: 5
```

The 7 errors are the pre-existing `LogicException: GD extension is not installed` image-upload tests (`AdminMenuItemTest`, `ChatFeatureTest`, `PaymentGatewayManagementTest`, `UserProfileTest`) recorded in the Phase 18 report; no reporting test fails.

The 14 new tests cover: inclusive first/last-day boundaries and the equal-length previous window; zero-baseline comparison; currency separation; the receivable balance rule with an active and a reversed allocation plus applied credit; pending/failed transactions excluded from verified receipts; unallocated receipts excluding reversed allocations; refund states kept distinct; the school report exposing no student identity or dietary detail; empty periods returning zeroed summaries; per-endpoint permission isolation; customer accounts blocked from every report route; CSV formula-injection neutralisation; the export carrying exactly the visible scope; and the seeded permission matrix (Super Admin 14, ordinary Admin 0).

---

## 3. Frontend

- New `/admin/reports` area (`AdminReportsPage`) inside the existing admin shell: 13 permission-filtered tabs, a period control shared across tabs, summary cards, filters, server-side paginated tables with search, drill-down links into the owning module, scoped CSV download, metric definitions, and loading / empty / error states.
- Components are split by concern under `components/admin/reports/`: `ReportControls`, `SummaryCards`, `DataTable`, `OverviewPanel`, `ExceptionsPanel`, `DataReportPanel`, `reportConfigs`.
- Pure helpers live in `lib/reports.ts` (period query params, export path, money and currency-total formatting, previous-period wording, status labels and tones, permission-based tab filtering) and are unit-tested.
- Sidebar entry “Management Reports” appears only for a user holding at least one `reports.*` permission; each tab additionally requires its own permission.
- Tables collapse to labelled cards below the `md` breakpoint; all colours come from the existing CSS variables, so Light/Dark/System themes work unchanged.
- No full-page reloads: every interaction is client-side state plus an axios request.

### 3.1 Verification (frontend)

```
node --experimental-strip-types --test tests/reporting.test.mjs        # 14 tests
node --experimental-strip-types --test tests/rbac-access.test.mjs \
  tests/customer-management.test.mjs tests/notification-filters.test.mjs \
  tests/reporting.test.mjs                                            # 56 tests, 0 failures
npx tsc -b                                                            # exit 0
npx oxlint src                                                        # 0 errors
npm run build                                                         # built successfully
```

### 3.2 Browser verification (signed in)

Signed in through the app's own login form with the seeded development super-admin account (`super-admin@special-delicacies.local`). Captured states:

| Check | Result |
|---|---|
| Sidebar “Management Reports” entry and `/admin/reports` route | **Passing** — 13 tabs rendered |
| Overview: 8 summary cards, metric list, definitions, drill-down links | **Passing** |
| Money cards show the previous totals per currency (not a “no previous data” label) | **Passing** |
| Event catering with two temporary records | **Passing** — both rows, guest counts, no empty state |
| Invoices & receivables | **Passing** — `INV-VERIFY-1`, outstanding `600.00` after a `400.00` active allocation, state “Partially paid” |
| Payments & allocations | **Passing** — `PAY-VERIFY-1`, `GH₵400.00` verified, `GH₵400.00` active allocated, `GH₵0.00` unallocated |
| Operational exceptions | **Passing** — groups and counts rendered, drill-down buttons present |
| Desktop breakpoint | **Passing** — real table, no horizontal overflow |
| Mobile breakpoint (675 px) | **Passing** — table wrapper hidden, rows rendered as cards, no horizontal overflow |
| Dark theme | **Passing** — `data-theme` switched to `dark` and the reports surface followed |
| Console errors | **None** |

The temporary verification records (one customer, two catering requests, one invoice, one payment, one allocation operation and one allocation) were created for the check and deleted afterwards; all six tables were confirmed back at their pre-check row counts.

**Not automatically verified in the browser:** the CSV download gesture (covered by feature tests including the formula-injection guard), the tab set for a role-restricted account (covered by unit and feature tests), and the System theme option (delegated to the existing `ThemeToggle`).

---

## 4. Permissions

Added to `RoleAndPermissionSeeder` and attached to **Super Admin only**:

`reports.dashboard.view`, `reports.catering.view`, `reports.corporate.view`, `reports.school.view`, `reports.production.view`, `reports.reservations.view`, `reports.quotations.view`, `reports.receivables.view`, `reports.payments.view`, `reports.refunds.view`, `reports.delivery.view`, `reports.customers.view`, `reports.exceptions.view`, `reports.export`.

The seeder's existing rule that excludes `financials.`, `chat.` and `customers.` prefixes from the ordinary `admin` role was extended to exclude `reports.` as well, so a re-seed never grants reporting to every administrator. Verified against the sandbox database: **Super Admin 14, Admin 0.**

Two consequences are deliberate:

- an operational reader (kitchen, delivery, waiter) gains nothing automatically;
- money already received, allocations and refunds additionally require a financial reporting grant (`reports.receivables.view`, `reports.payments.view`, `reports.refunds.view` or `financials.reports.view`). Without it, reservation and customer reports omit their financial columns and the overview hides the finance group.

CSV export routes require the report's own permission **and** `reports.export` (two middleware entries, so both must pass).

---

## 5. Preservation of earlier phases

- No migration, table, column, index or model was added or altered.
- No Phase 18 notification code, route, listener or preference was touched.
- No refund, payment, SMS or e-mail is triggered by any reporting path — every report is a `GET` that only reads.
- Existing `FinancialController` snapshot/transactions/export endpoints are unchanged; Phase 19 adds a separate reporting surface rather than reinterpreting them.
- Tests ran on the suite default SQLite in-memory database; no protected database was used for testing. The sandbox MySQL instance was used only for read-only query validation and the seeded dev account, and the temporary verification rows were removed.

---

## 6. Outstanding

- Owner review and acceptance of Phase 19.
- Reporting permissions must be granted to the roles that should see each report (Roles & Permissions); nothing beyond Super Admin has them by default.
- Venue utilisation, delivery on-time performance and quotation deadlines remain unimplemented **by design** until the owner defines bookable capacity/operating periods, a delivery target and a quotation response deadline respectively.
