# PHASE 28 — BASELINE AND MODULE INVENTORY

**Phase:** 28 — Full-system integration, end-to-end QA and release-readiness validation
**Status of this document:** read-only discovery, completed before any test or remediation
**Application:** Special Delicacies (Laravel 13 API + React 19 SPA + MySQL 8.4)

---

## 1. Repository identity

| Item | Value |
|---|---|
| Repository | `github.com/sgilberts/special-delicacies` |
| Branch at start | `system-integration-qa` |
| HEAD commit at start | `32279bcf2f2291b630d0ac7181fadc52f612530c` |
| HEAD subject | `Merge pull request #45 from sgilberts/forecasting-intelligence` |
| HEAD committed | 2026-12-01 18:48:56 +0000 |
| Working tree at start | **clean** — `git status --short` returned 0 lines |
| Tracked modifications | none |
| Untracked files | none |
| Local branches | `main` @ `32279bc`, `system-integration-qa` @ `32279bc` |
| Remote | `origin` → `https://github.com/sgilberts/special-delicacies.git` |
| Remote sync | both local branches point at `origin/main`; `origin/system-integration-qa` no longer exists (branch was merged/closed on the remote) |

### 1.1 Phase 27 acceptance baseline

Phase 27 verification recorded `f08c140` as its HEAD. The current HEAD is **`32279bc`**, which
is the merge commit that brought the accepted `forecasting-intelligence` branch into the line via
pull request #45. `f08c140` is therefore an ancestor, and the accepted Phase 27 implementation is
present in the current tree. Confirmed by the presence of the Phase 27 artefacts listed in §6.

### 1.2 Git safety in this phase

No history was rewritten, no branch was deleted, nothing was reset, cleaned, stashed, force-pushed
or deployed. No merge to `main` was performed and no pull request was merged. Branch creation and
switching were not required: the session was already on a feature branch
(`system-integration-qa`) whose HEAD equals the accepted baseline, so all Phase 28 work was done
in place on that branch.

---

## 2. Actual phase history

The repository carries phase/stage reports for the work delivered so far (`docs/`, 106 files):

| Stage | Evidence document(s) present |
|---|---|
| Foundation, auth, RBAC | `PHASE-1…PHASE-3` material inside `docs/` and `README.md` |
| Menu management | `PHASE-4-MENU-MANAGEMENT.md` |
| Tables and QR ordering | `PHASE-5-TABLES-AND-QR-MANAGEMENT.md` |
| Customer dine-in ordering | `PHASE-6-CUSTOMER-DINE-IN-ORDERING.md` |
| Administration | `PHASE-9-ADMINISTRATION.md` |
| Customer identity and organisations | `PHASE-11B5-CUSTOMER-IDENTITY-ORGANISATION-FOUNDATION-REPORT.md` |
| Commercial documents and financial architecture | `PHASE-11B6-COMMERCIAL-DOCUMENTS-FINANCIAL-ARCHITECTURE-REPORT.md` |
| Stage 4B deposits and credit | `STAGE-4B-*` (4 documents) |
| Stage 4C refunds, credit notes, reversals | `STAGE-4C-*` (4 documents) |
| Stage 4D financial reporting and reconciliation | `STAGE-4D-*` (6 documents) |
| Phases 14–26 (school, contracts, recurring meals, inventory, recipes, kitchen, delivery, CRM, loyalty, marketing, finance) | migrations `2026_11_*` … `2026_12_09_*`, permission migrations per phase |
| Phase 27 — AI forecasting and business intelligence | `PHASE-27-*` (10 documents) |
| Phase 28 — this phase | `docs/PHASE-28-*` (this set) |

---

## 3. Backend structure

```
backend/
├── app/
│   ├── Console/            artisan commands (reservations:expire-holds, kitchen:scan-delays, credentials:rotate)
│   ├── Contracts/          SmsOtpDelivery interface
│   ├── Events/             30 event classes (orders, delivery, production, inventory, procurement, chat, financial)
│   ├── Exceptions/         Contract/Finance/Inventory/Stock/Otp/Provider domain exceptions
│   ├── Http/               Controllers (Api/V1, Api/V1/Admin/…), Middleware, Requests
│   ├── Mail/
│   ├── Models/             151 Eloquent models
│   ├── Providers/
│   └── Services/           ~70 services incl. Finance, Inventory, Procurement, Kitchen, Delivery,
│                           Recipes, Contracts, Intelligence, Reporting, Crm, Loyalty, Marketing
├── bootstrap/app.php       routing, middleware aliases, exception rendering
├── config/                 Laravel config
├── database/
│   ├── migrations/         110 migrations
│   └── seeders/            AdminUserSeeder, DatabaseSeeder, DeliveryZoneSeeder, ReservationSeeder,
│                           RestaurantSettingSeeder, RoleAndPermissionSeeder, StaffUserSeeder
├── routes/                 api.php (778 Route:: calls), channels.php, console.php, web.php
├── tests/                  Feature/ (126 files, incl. Finance, Inventory, Kitchen, Procurement,
│                           Recipes, Delivery, Crm, Loyalty, Marketing, Reporting), Unit/ (2 files)
├── phpunit.xml             in-memory SQLite profile
└── phpunit.mysql.xml       disposable MySQL profile
```

## 4. Frontend structure

```
frontend/
├── src/
│   ├── app/providers/      AuthContext, ThemeContext/ThemeProvider (data-theme, localStorage)
│   ├── components/         admin/, public/, ui/, intelligence/
│   ├── hooks/
│   ├── lib/                api client, intelligence helpers, export helpers
│   ├── pages/              public, customer, admin (incl. 9 intelligence pages)
│   └── types/
├── tests/                  4 Node test files (rbac-access, customer-management,
│                           notification-filters, reporting) — 56 assertions across 4 suites
├── scripts/                build-vite.mjs, postbuild.js (SPA fallback), verify-spa-routes.mjs
├── deploy/nginx/           SPA fallback for ServBay Nginx
└── vite.config.ts          dev + build configuration
```

## 5. Database, routes, permissions, tests

| Inventory | Count | Command / source |
|---|---|---|
| Tables | **166** | `information_schema.tables` |
| Migrations applied | **110** | `migrations` table, `php artisan migrate:status` |
| Foreign keys | **425** | `information_schema.table_constraints` |
| Unique constraints | **331** | `information_schema.statistics` |
| Permissions (DB) | **263** | `permissions` table after seeding |
| Roles | **6** | `roles`: Admin, Super Admin, Waiter/Waitress, Kitchen Staff, Delivery Staff, Dispatch Manager |
| API routes | **732** (726 under `api/v1`) | `php artisan route:list --json` |
| Frontend routes | **134** | `src/App.tsx` (`npm run verify:spa` counts 134) |
| Backend test files | **128** (126 Feature, 2 Unit) | `find tests -name '*Test.php'` |
| Backend test methods | **1,150** | `grep -rhoE 'public function test_'` |
| Frontend test suites | **4** files, 56 passing tests | `npm run test:*` |

### 5.1 API surface by prefix (top 12)

```
 112  api/v1/customer/…          104  throttle:20,1          65  EnsureCustomerFullyVerified
 571  EnsureStaffAccount          112  EnsureCustomerAccount   23  EnsureSchoolOrganisation
 684  auth:sanctum                49  throttle:60,1           26  throttle:10,1
```

Routes are grouped by module prefix: `admin/{menu,customers,crm,orders,kitchen,delivery,
financials,deposits,contracts,recurring-plans,recurring-occurrences,customer-credit,refunds,
credit-notes,credit-reversals,staff,roles,inventory,procurement,suppliers,recipes,production,
intelligence,reports,audit-logs,settings,content,chat,fleet,delivery-zones,seating-areas,
reservations,weekly-menus,school-orders,corporate-orders,vouchers,loyalty,marketing}`,
`customer/…`, `driver/deliveries`, and public `menu`, `orders`, `payments/*`, `reservations/*`,
`catering/*`, `table-lookup/*`, `delivery-zones`.

### 5.2 Frontend route inventory (134)

Public: `/`, `/about`, `/menu`, `/gallery`, `/contact`, `/catering`, `/catering/track`,
`/reservations`, `/reservations/:reference`, `/delivery`, `/delivery/checkout`,
`/delivery/confirmation/:orderNumber`, `/payment/result`, `/track-order`, `/table`, `/table/:token`.

Customer: `/account` and 30 nested account routes (organisations, contracts, corporate orders,
schools, deposits, documents, payments, reservations, catering, loyalty, feedback, marketing,
notifications, addresses).

Admin: `/admin/login`, `/admin/password/{forgot,reset}`, and ~90 admin routes covering dashboard,
menu, tables, QR, waiter, kitchen, kitchen-display, production, delivery, fleet, dispatch,
customers, CRM, commercial documents, finance (11 routes), inventory (7), procurement (3),
suppliers, recipes, reservations, seating, contracts, recurring meals, school orders,
corporate orders, vouchers, loyalty, marketing, staff, roles, audit logs, reports, settings,
content, chat, reverb, and the 9 intelligence routes.

---

## 6. Module classification

Every expected module was checked against the actual tree. `IMPLEMENTED` means source, migration,
route, permission and test coverage were all located.

| # | Module (Phase 28 §2) | Classification | Evidence |
|---|---|---|---|
| 1 | Laravel backend / React SPA / API architecture | IMPLEMENTED | `backend/app`, `frontend/src`, 732 API routes |
| 2 | Sanctum authentication, staff/customer separation | IMPLEMENTED | `EnsureStaffAccount`, `EnsureCustomerAccount`, `ResolveRememberedApiToken`; `AuthController`, `CustomerController` |
| 3 | Database-backed RBAC | IMPLEMENTED | `roles`, `permissions`, `role_permissions`, `EnsureUserHasPermission`, `RoleAndPermissionSeeder` (263 permissions) |
| 4 | Audit logging | IMPLEMENTED | `AdminAuditLog`, `CustomerAuditLog`, `AuditService`, `/admin/audit-logs` |
| 5 | Design system / themes | IMPLEMENTED | `ThemeProvider` (`data-theme`, `data-resolved-theme`), `ThemeToggle`; see P4-28-01 for the unused `ThemeSelector` |
| 6 | Health and readiness | IMPLEMENTED | `/up` (Laravel health) and `/api/v1/health` |
| 7 | Public website, hero carousel, menu, gallery, moments | IMPLEMENTED | `MenuController`, `AdminWebsiteContentController`, `RestaurantSetting` (19 rows) |
| 8 | Guest ordering, pickup, delivery, online payment | PARTIALLY IMPLEMENTED | pickup + cash verified end-to-end; delivery requires an online gateway and **no gateway is configured** in this environment |
| 9 | Order confirmation and public tracking | IMPLEMENTED | `/orders/track/{orderNumber}`, `TrackingTimeline` |
| 10 | Customer registration/login/recovery | IMPLEMENTED | `/customers/{register,login,password/*}` |
| 11 | Email and phone verification | PARTIALLY IMPLEMENTED | email verification implemented; phone OTP refuses while `SMS_PROVIDER` is empty (`UnavailableSmsOtpDelivery`) — by design |
| 12 | Customer profile, addresses, feature gating | IMPLEMENTED | `/customer/profile`, `/customer/addresses`, `EnsureCustomerFullyVerified` on 65 routes |
| 13 | Organisations, membership, representatives, isolation | IMPLEMENTED | `Organisation`, `OrganisationMembership`, `OrganisationAuthorization`, `EnsureOrganisationPermission` |
| 14 | CRM, segmentation, loyalty, rewards, vouchers, marketing | IMPLEMENTED | `AdminCrmCustomerController`, `Loyalty*`, `Voucher*`, `Marketing*`, `/admin/{crm,loyalty,vouchers,marketing}` |
| 15 | Quotations, invoices, lifecycle, credit notes | IMPLEMENTED | `CommercialDocument*`, `CreditNoteService`, `/admin/commercial-documents`, `/admin/financials/credit-notes` |
| 16 | Payment gateways (Paystack, Hubtel, Korapay) | IMPLEMENTED, NOT CONFIGURED | `PaymentGateway`, `GatewayPaymentService`, `/admin/payment-gateways`; `payment_gateways` table has 0 rows |
| 17 | Payment transactions, references, allocation, reversal | IMPLEMENTED | `PaymentTransactionService`, `PaymentAllocationService`, `/admin/payment-allocations` |
| 18 | Deposits and independent verification | IMPLEMENTED | `DepositService`, `DepositReceiptService`, `/admin/deposits` |
| 19 | Customer/organisation credit, limits, applications, reversals | IMPLEMENTED | `CustomerCreditService`, `CustomerCreditReversalService`, `/admin/customer-credit`, `/admin/financials/{credit-limits,credit-reversals}` |
| 20 | Refunds and refund lifecycle | IMPLEMENTED | `RefundService`, `/admin/financials/refunds` |
| 21 | Financial categories, receivables, payables, cost centres, dashboards, reports, reconciliation | IMPLEMENTED | `/admin/financials/*` (11 routes), `Reporting` services, `FinancialCategory`, `CostCentre` |
| 22 | Tables, QR ordering, dine-in, waiter, KDS | IMPLEMENTED | `RestaurantTable`, `TableQr`, `QrCodeService`, `/admin/{tables,qr-codes,waiter,kitchen-display}` |
| 23 | Production, kitchen stations, batches, alerts | IMPLEMENTED | `ProductionBatch*`, `KitchenStation`, `ProductionAlert`, `/admin/{production,kitchen/*}` |
| 24 | Inventory: items, stock, movements, counts, batches, transfers | IMPLEMENTED | `Inventory` services, `/admin/inventory/*` |
| 25 | Recipes, BOM, costing, ingredient issuing | IMPLEMENTED | `Recipe*`, `RecipeCostingService`, `IngredientRequirementRun`, `/admin/recipes`, `/admin/ingredient-requirements` |
| 26 | Procurement, suppliers, PO, goods receipt, supplier invoices | IMPLEMENTED | `Procurement` services, `/admin/procurement/*`, `/admin/suppliers` |
| 27 | Delivery fleet, dispatch, drivers, tracking, completion | IMPLEMENTED | `Delivery/*`, `DriverProfile`, `/admin/delivery/{board,operations,exceptions,fleet}`, `/driver/deliveries` |
| 28 | Reservations, capacity, deposits, cancellation | IMPLEMENTED | `ReservationService`, `ReservationAvailabilityService`, `ReservationPricingService`, `/admin/reservations`, public `/reservations/*` |
| 29 | Catering and event enquiries | IMPLEMENTED | `CateringRequest*`, `CateringOrderService`, `/catering/*`, `/admin/catering` |
| 30 | Contracts, approval, amendment, renewal | IMPLEMENTED | `ServiceContract*`, `/admin/contracts/*` |
| 31 | Recurring plans, occurrences, idempotency, order handoff | IMPLEMENTED | `RecurringPlan`, `RecurringOccurrence`, `/admin/recurring-{plans,occurrences}` |
| 32 | School and corporate meal operations | IMPLEMENTED | `School*`, `CorporateMeal*`, `/admin/{school-orders,corporate-orders}` |
| 33 | Phase 27 intelligence (9 views, assistant, anomalies, exports) | IMPLEMENTED | `Intelligence*` services/models, 3 tables, 9 frontend pages; **one endpoint was broken — see D-28-01** |
| 34 | Real-time broadcasting (Reverb, Echo, private channels) | PARTIALLY IMPLEMENTED | 17 channel authorisation rules in `routes/channels.php`; Reverb server **not running** in this environment (`BROADCAST_CONNECTION=log`, `VITE_BROADCAST_DRIVER=none`) |
| 35 | Queues and scheduler | IMPLEMENTED, WORKER NOT RUNNING | `QUEUE_CONNECTION=database`; 2 scheduled commands; no persistent worker process |
| 36 | Backup and recovery | NOT IMPLEMENTED (in app) | no application-level backup job; recovery exercised manually in this phase (§PHASE-28-BACKUP-AND-RECOVERY-REPORT.md) |

---

## 7. Real-time, queue and scheduler configuration

* **Broadcasting driver:** `log` in this environment (`BROADCAST_CONNECTION=log`); `null` in tests.
* **Reverb:** `laravel/reverb v1.14.0` installed, `/admin/reverb` page and `reverb.monitor` channel
  exist, but no Reverb server process is started by the environment. The SPA runs with
  `VITE_BROADCAST_DRIVER=none` and falls back to polling.
* **Private channels (17 rules):** `App.Models.User.{id}`, `orders.waiter`, `orders.kitchen`,
  `orders.{orderId}`, `orders.delivery`, `orders`, `financials`, `reverb.monitor`,
  `chat.staff.{userId}`, `chat.conversation.{conversationId}`, `production.{kitchen,packaging,dispatch}`,
  `production.job.{jobId}`, `inventory.operations`, `procurement.operations`,
  `kitchen.operations`, `kitchen.station.{stationId}`, `delivery.operations`,
  `delivery.driver.{userId}`. Each re-checks `is_active` plus role/permission on subscribe.
* **Queue:** `database` driver; `jobs` and `failed_jobs` tables; 0 rows in both at baseline.
* **Scheduler (`routes/console.php`):**
  * `reservations:expire-holds` — every minute, `withoutOverlapping()`
  * `kitchen:scan-delays` — every five minutes, `withoutOverlapping()`
  * Confirmed live with `php artisan schedule:list`.

## 8. Payment gateway and external service dependencies

| Dependency | State at baseline |
|---|---|
| Paystack / Hubtel / Korapay | Code + admin configuration UI present; **0 gateways configured**; webhook signature verification implemented |
| Arkesel SMS | Disabled (`SMS_PROVIDER` empty); API refuses phone verification rather than pretending to send |
| Mail | `MAIL_MAILER=log` in this environment (no delivery) |
| Reverb websocket | Not running |

## 9. Orphaned / unused / inconsistent artefacts found

| # | Finding | Detail |
|---|---|---|
| O-28-01 | Unused component `frontend/src/components/ui/ThemeSelector.tsx` | Not imported anywhere; the reachable control is `components/public/ThemeToggle.tsx`. Recorded as P4-28-01, not removed in this phase. |
| O-28-02 | Two migration files share the timestamp prefix `2026_12_02_000003` (`add_phase_24_permissions`, `create_voucher_tables`) | Ordering is still deterministic (filename sort); no collision in the `migrations` table. |
| O-28-03 | `GET /api/v1/admin/intelligence/menu-planning` returned HTTP 500 | Broken accepted Phase 27 endpoint with no test coverage. Fixed as **D-28-01**. |
| O-28-04 | `admin/delivery/dispatch` route name does not exist | The real routes are `/admin/delivery/{board,operations}`; the frontend route `/admin/delivery/dispatch` maps to the operations board. No stale navigation found. |
| O-28-05 | Validation errors omit `success:false` while other error responses include it | Response-convention inconsistency; see P4-28-02. |
| O-28-06 | No persistent queue worker and no Reverb server in this environment | Operational limitation of the preview environment, documented rather than "fixed" by inventing infrastructure. |

No route, page or permission was removed or refactored during discovery.

---

## 10. Test infrastructure verified before testing

| Capability | Result |
|---|---|
| Isolated SQLite profile | `phpunit.xml` pins `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:` with `force="true"` on both `env` and `server` |
| Disposable MySQL profile | `phpunit.mysql.xml` + `BASE44_MYSQL_TEST_DATABASE` |
| Destructive-test guard | `tests/TestCase.php` refuses any connection that is not `:memory:`/`*_test.sqlite` or `special_delicacies_*_test`, and explicitly lists `special_delicacies_db`, `erm_db`-era stage databases and the preview database as protected. Verified by reading the guard and by running both profiles. |
| Browser infrastructure | Platform preview browser (signed-out by default; signed in through the app's own form for admin verification) |

### 10.1 Protected databases

`special_delicacies_db` and `erm_db` were **never** truncated, reset, dropped, reseeded or used as a
test target. The only databases created in this phase were disposable:
`special_delicacies_mysql_test`, `special_delicacies_mysql_chunk{1..4}_test`,
`special_delicacies_migration_check_test`, `special_delicacies_restore_check_test`.
`erm_db` does not exist on this server at all.

---

## 11. Environment limitations recorded at baseline

| Limitation | Consequence | Action |
|---|---|---|
| PHP CLI `memory_limit` was 128 MB | A single-process run of the 1,150-test suite aborted with `Allowed memory size exhausted` inside `RouteFileRegistrar` | Raised to 2048 MB in the environment image; suite re-run in six isolated chunks in the meantime |
| GD extension missing | 6 tests in 4 files errored with `LogicException: GD extension is not installed` | GD added to the environment image; the 4 affected files re-run and passed |
| No `.env` file in the container | PHPUnit 12 reported the suppressed `.env` read as a warning on every test | An inert, comment-only `.env` is mounted read-only from the environment repository |
| No queue worker process | Queued notification jobs are not drained automatically | Verified with a one-off `queue:work --once`; documented |
| No Reverb server | Live push cannot be exercised end to end | Channel authorisation verified by test; push documented as environment-limited |

## 12. MySQL version evidence

```
$ docker compose … exec -T db mysql -uroot -e "SELECT VERSION(), @@version_comment;"
version        comment
8.4.13         MySQL Community Server - GPL
```

The target production engine is **MySQL 8.4.11**. The isolated test server available in this
environment is **8.4.13**. Every MySQL result in this phase is therefore reported as
"MySQL 8.4.13" and **must not** be read as direct verification against 8.4.11. The patch
difference is within the same 8.4 LTS line; no 8.4-specific behaviour was worked around.
