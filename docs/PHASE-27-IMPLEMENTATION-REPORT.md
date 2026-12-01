# Phase 27 — Implementation Report

AI-assisted forecasting and business intelligence.

This report describes what the repository contains after the Phase 27
implementation and states the evidence level for every claim. It does not
declare the phase accepted; that is the owner's decision.

Verification pass date: 2026-12-01.

---

## 1. Evidence legend

| Tag | Meaning |
| --- | --- |
| **IMPLEMENTED** | Present in the repository source |
| **TEST-VERIFIED** | Exercised by an automated PHPUnit or Node test in this session |
| **FRONTEND-CHECKED** | Type-checked, linted and built in this session |
| **BROWSER-VERIFIED** | Driven in the running application through the preview browser in this session |
| **NOT AUTOMATICALLY VERIFIED** | Not exercised end to end in this session |

## 2. Repository and branch baseline

| Item | Value |
| --- | --- |
| Branch | `forecasting-intelligence` |
| HEAD commit | `f08c140bfce03fb702a33c8df41dd137b6faac34` |
| Commit subject | `Implement complete Phase 27 intelligence suite and documentation` |
| Working tree at verification start | Clean |
| Merged into `main` | **No** |
| Deployed | **No** |
| Phase 28 / 29 started | **No** |

## 3. Backend implementation — IMPLEMENTED, TEST-VERIFIED

| Area | Source |
| --- | --- |
| Forecasting engine (6 methods, backtesting, reliability rules) | `app/Services/Intelligence/Forecast/TimeSeriesForecaster.php` |
| Ingredient demand forecast | `app/Services/Intelligence/IngredientDemandForecastService.php` |
| Production workload forecast | `app/Services/Intelligence/ProductionWorkloadForecastService.php` |
| Purchasing suggestions | `app/Services/Intelligence/PurchasingSuggestionService.php` |
| Menu planning insight | `app/Services/Intelligence/MenuPlanningInsightService.php` |
| Sales, profitability and operational performance | `app/Services/Intelligence/SalesProfitabilityInsightService.php`, `OperationalPerformanceService.php` |
| Reservation and event trends | `app/Services/Intelligence/ReservationEventTrendService.php`, `ContractDemandInsightService.php` |
| Operational anomalies | `app/Services/Intelligence/AnomalyDetectionService.php` |
| Management assistant | `app/Services/Intelligence/Assistant/{AssistantToolRegistry,QuestionGuard,DeterministicNarrator,ManagementAssistantService}.php` |
| Dashboard assembly | `app/Services/Intelligence/IntelligenceDashboardService.php` |
| API controllers | `app/Http/Controllers/Api/V1/Admin/Intelligence/*` |
| Configuration | `config/intelligence.php` |

### New migrations (2)

| Migration | Purpose |
| --- | --- |
| `2026_12_10_000001_create_phase_27_intelligence_tables.php` | Creates `intelligence_forecast_runs`, `intelligence_assistant_exchanges`, `intelligence_anomaly_acknowledgements` |
| `2026_12_10_000002_add_phase_27_intelligence_permissions.php` | Adds 14 permissions and grants them to the reporting and financial audiences |

No existing table is altered.

### Registered permissions (14)

`business_intelligence.view`, `business_intelligence.dashboard.view`,
`forecasting.ingredients.view`, `forecasting.production.view`,
`forecasting.purchasing.view`, `forecasting.menu.view`,
`business_intelligence.sales.view`, `business_intelligence.profitability.view`,
`business_intelligence.reservations.view`, `business_intelligence.events.view`,
`business_intelligence.ai_assistant.use`, `business_intelligence.anomalies.view`,
`business_intelligence.forecasts.export`, `business_intelligence.configuration.manage`.

Grant policy: `super-admin` receives all fourteen; roles holding
`reports.dashboard.view` receive the ten read-only operational permissions; roles
holding `reports.payments.view` additionally receive sales and profitability. No
role receives export or configuration automatically.

### API endpoints (20)

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/admin/intelligence/dashboard` | `business_intelligence.dashboard.view` |
| POST | `/admin/intelligence/ingredient-forecast` | `forecasting.ingredients.view` |
| GET | `/admin/intelligence/ingredient-forecast/export` | `forecasting.ingredients.view` + `business_intelligence.forecasts.export` |
| POST | `/admin/intelligence/production-forecast` | `forecasting.production.view` |
| GET | `/admin/intelligence/production-forecast/export` | `forecasting.production.view` + `business_intelligence.forecasts.export` |
| POST | `/admin/intelligence/purchasing-suggestions` | `forecasting.purchasing.view` |
| GET | `/admin/intelligence/purchasing-suggestions/export` | `forecasting.purchasing.view` + `business_intelligence.forecasts.export` |
| GET | `/admin/intelligence/menu-planning` | `forecasting.menu.view` |
| GET | `/admin/intelligence/sales` | `business_intelligence.sales.view` |
| GET | `/admin/intelligence/profitability` | `business_intelligence.profitability.view` |
| GET | `/admin/intelligence/reservations` | `business_intelligence.reservations.view` |
| GET | `/admin/intelligence/events` | `business_intelligence.events.view` |
| GET | `/admin/intelligence/anomalies` | `business_intelligence.anomalies.view` |
| POST | `/admin/intelligence/anomalies/{key}/acknowledge` | `business_intelligence.anomalies.view` |
| POST | `/admin/intelligence/assistant/ask` | `business_intelligence.ai_assistant.use` |
| GET | `/admin/intelligence/assistant/history` | `business_intelligence.ai_assistant.use` |
| GET | `/admin/intelligence/assistant/status` | `business_intelligence.ai_assistant.use` |
| GET | `/admin/intelligence/forecast-history` | `business_intelligence.view` |
| GET | `/admin/intelligence/forecast-history/{run}` | `business_intelligence.view` |
| GET | `/admin/intelligence/forecast-accuracy` | `business_intelligence.view` |

## 4. Frontend implementation — IMPLEMENTED, FRONTEND-CHECKED, BROWSER-VERIFIED

| Route | Page |
| --- | --- |
| `/admin/intelligence` | `AdminIntelligenceDashboardPage` |
| `/admin/intelligence/ingredient-forecast` | `AdminIngredientForecastPage` |
| `/admin/intelligence/production-forecast` | `AdminProductionForecastPage` |
| `/admin/intelligence/purchasing-suggestions` | `AdminPurchasingSuggestionsPage` |
| `/admin/intelligence/menu-planning` | `AdminMenuPlanningPage` |
| `/admin/intelligence/sales` | `AdminSalesInsightPage` |
| `/admin/intelligence/reservations` | `AdminReservationTrendsPage` |
| `/admin/intelligence/anomalies` | `AdminAnomaliesPage` |
| `/admin/intelligence/assistant` | `AdminIntelligenceAssistantPage` |

Shared presentation lives in `frontend/src/components/intelligence/IntelligenceUi.tsx`;
the typed API surface and all formatting live in `frontend/src/lib/intelligence.ts`.
Every route carries the same permission its endpoint requires, and the sidebar
"Intelligence" section is built from those permissions.

## 5. All nine screens — BROWSER-VERIFIED

Signed in as `super-admin@special-delicacies.local` in the running application
(Vite on 3000, Laravel on 8000, MySQL 8.4).

| # | Screen | Rendered | Heading | Live API data | Console errors |
| --- | --- | --- | --- | --- | --- |
| 1 | Business intelligence | Yes | Yes | Yes — 8 sections | None |
| 2 | Ingredient demand forecast | Yes | Yes | Yes | None |
| 3 | Production workload forecast | Yes | Yes | Yes | None |
| 4 | Purchasing suggestions | Yes | Yes | Yes | None |
| 5 | Menu planning insights | Yes | Yes | Yes | None |
| 6 | Sales intelligence | Yes | Yes | Yes — GH₵ | None |
| 7 | Reservation and event trends | Yes | Yes | Yes | None |
| 8 | Operational anomalies | Yes | Yes | Yes — 6 rules | None |
| 9 | Management assistant | Yes | Yes | Yes — answered live | None |

Every screen shows the API's own warnings, data freshness, method/reliability and
definitions. The sandbox dataset holds no orders, reservations or stock, so the
honest empty state is displayed rather than invented figures.

## 6. API integration — BROWSER-VERIFIED + API-VERIFIED

- The dashboard endpoint returns all eight sections in ~28 ms and the page renders
  every section the caller may read.
- The three forecast endpoints are POSTed by their pages and record a forecast run
  (visible on the page, e.g. `INT-20261201-KYJW6Y`).
- Permission enforcement confirmed at API level: the seeded waiter receives 403
  on export, sales and assistant endpoints.

## 7. Forecasting correctness — TEST-VERIFIED

Covered by `TimeSeriesForecasterTest` (10 tests) and `BusinessIntelligenceTest`
(11 tests):

- daily series fills missing days with zero;
- moving average, weighted moving average, exponential smoothing;
- day-of-week seasonal behaviour and least-squares linear trend;
- rolling-origin backtesting with a naive baseline comparison;
- zero actuals do not produce a misleading percentage error;
- insufficient history is refused, not extrapolated;
- reliability requires 28 observations for moderate and both accuracy and a
  baseline win for high;
- projections are never negative.

Ingredient demand composition is asserted to use confirmed work, approved
recipes, stock and incoming purchases, and to report a missing recipe instead of
inventing ingredients. Purchasing suggestions are asserted to create no purchase
order. Sales/profitability is asserted to keep order, invoice, receipt and refund
value apart. Reservation/event trends are asserted to separate requests from
confirmed business.

## 8. Backtesting and reliability — TEST-VERIFIED

Documented in `docs/PHASE-27-FORECAST-RELIABILITY.md`. The engine scores every
candidate on three held-out 7-day folds, compares against a naive last-value
baseline, and returns `method`, `backtest` and a `reliability` category whose
reason is generated from the rule that fired. Reliability is a rule, never a
probability.

## 9. Assistant interaction — BROWSER-VERIFIED

A genuine question was submitted through the assistant UI:

> "Which ingredients are likely to run short next week?"

Result: `ANSWERED`, tool `ingredients.shortages`, period 2026-12-01 to 2026-12-07,
answer composed from recorded stock and approved recipes, with calculation basis,
sources and limitations. The exchange was recorded and appears in the user's
recent questions.

Security probes (API evidence): instruction injection flagged and refused;
`DROP TABLE` refused; a request for customer/student personal data refused as
unsupported; waiter receives 403. Tool permissions are re-checked at execution
time. Provider is `local_deterministic`, `external: false`.

## 10. Anomaly acknowledgement — NOT AUTOMATICALLY VERIFIED (UI)

The sandbox dataset contains zero anomalies, so there was no indicator to
acknowledge without writing business records into the protected database, which
this pass was instructed not to do.

Evidence that does exist: the acknowledgement endpoint and its permission are
covered by the backend feature test; the UI renders the detected/acknowledged
distinction, opens a modal that states acknowledgement "does not change any
operational record", and shows actor and timestamp once present; the empty state
is honest; `intelligence_anomaly_acknowledgements` holds 0 rows, confirming no
genuine anomaly was acknowledged.

## 11. Export verification — API-VERIFIED, UI CLICK VERIFIED

| Check | Result |
| --- | --- |
| Correct endpoint per report | Yes — three dedicated export routes |
| Filters/horizon passed | Yes — `horizon_days` forwarded; filename carries the exact window |
| Backend enforces reporting permission | Yes — area permission **and** `forecasts.export`; waiter gets 403 |
| Response handled correctly | Blob download through the API client, filename from `Content-Disposition` |
| Filename and extension | `ingredient-forecast-<from>-to-<to>.csv` etc. |
| Headers and values | Header row verified on all three; no data rows because the dataset is empty |
| Amounts and currency | Numeric values emitted unrounded; currency stays in the sales response, not the forecast CSV |
| Dates | ISO `YYYY-MM-DD`, matching the API window |
| Formula injection prevented | Verified: `=`, `+`, `@`, tab are quoted-prefixed; plain numbers pass through |
| Unauthorised financial information not exported | Export re-runs the same service under the caller's own permissions |

**Defect fixed in this pass:** the three export controls were plain `<a href>`
links that could not send the staff bearer token, so the download would have been
refused with 401. They now download through the shared API client.

Browser-level status: the Export CSV button was clicked and produced no error
state, but the browser network buffer did not retain the blob request, so the
download is evidenced at the API level. Reported as such rather than claimed as a
captured file.

## 12. RBAC and security — TEST-VERIFIED + API-VERIFIED

Documented in `docs/PHASE-27-PERMISSIONS-AND-SECURITY.md`.

- 14 granular permissions; every endpoint carries its own middleware.
- Frontend RBAC tests: 12/12 pass.
- Backend tests assert per-endpoint denial, dashboard section limiting, assistant
  permission and tool-level permission enforcement.
- Live API check: waiter receives 403 on export, sales and assistant endpoints.

## 13. Privacy safeguards — IMPLEMENTED, TEST-VERIFIED

- No external AI provider is connected (`assistant.external_enabled = false`).
- No customer or student personal data is sent anywhere; the assistant tool set
  exposes aggregates and business references only.
- Assistant history is per user; answers carry sources, basis and limitations.
- A question asking for customer/student personal data returned `unsupported`.

## 14. Theme verification — BROWSER-VERIFIED

| Mode | Result |
| --- | --- |
| Light | All nine screens verified; body `rgb(250, 247, 242)` |
| Dark | All nine screens verified; body `rgb(25, 21, 18)`, text `rgb(245, 238, 229)`; cards, tables, badges, warning panels, inputs and modals legible |
| System | Provider resolves to the OS preference; renders light with no OS dark preference |

No Phase 27 colour tokens and no separate theme provider were introduced; the
existing design system is used throughout. Dark mode was exercised by applying the
same root attributes `ThemeProvider` applies, because the admin shell has no in-app
theme control and the preview browser resets stored preferences between loads.

## 15. Responsive verification — BROWSER-VERIFIED

| Viewport | Width | Horizontal overflow | Offenders |
| --- | --- | --- | --- |
| Mobile | 375 px | 0 px | none |
| Tablet | 768 px | 0 px | none |
| Desktop | 1280 px | 0 px | none |

Wide tables scroll inside the shared `TableShell` panel, which is intentional and
usable; no primary action or export control was clipped or hidden.

## 16. SPA navigation — BROWSER-VERIFIED

| Check | Result |
| --- | --- |
| Dashboard → report navigation without full reload | Yes |
| Sidebar links open the correct pages | Yes — 9 intelligence links present; click verified |
| Browser back / forward | Both verified on the intelligence routes |
| Permission-denied pages | API-level 403 verified; page uses the shared `ProtectedRoute` 403 component |
| Expired authentication | Redirects to `/admin/login` (observed during the session when the staff token was not replayed) |
| Direct URL refresh | Intelligence routes are registered in the client router and served by the SPA fallback |

## 17. Backend test results — TEST-VERIFIED

| Run | Command | Result |
| --- | --- | --- |
| Phase 27 | `php artisan test tests/Unit/TimeSeriesForecasterTest.php tests/Feature/BusinessIntelligenceTest.php` | **21 passed, 119 assertions, 0 failures** |
| Full regression | `php -d memory_limit=1024M ./vendor/bin/phpunit` | **1150 tests, 7002 assertions, 0 failures, 7 errors, 7 skipped** |

The seven errors are all `LogicException: GD extension is not installed` in
image-upload tests (`AdminMenuItemTest` ×4, `ChatFeatureTest`,
`PaymentGatewayManagementTest`, `UserProfileTest`). They are environmental, in
Phase 4/9/16 code, and unrelated to Phase 27. No test was skipped, weakened or
removed by this session.

## 18. Frontend type-check — FRONTEND-CHECKED

`npx tsc -b --pretty false` → **exit 0**, no diagnostics.

## 19. Lint result — FRONTEND-CHECKED

`npm run lint` (oxlint) → **0 errors, 167 warnings across 227 files**.
Phase 27 files only → **0 errors, 15 warnings**, all the repository's existing
`react(set-state-in-effect)` advisory. No rule or strictness was relaxed.

## 20. Production build result — FRONTEND-CHECKED

`npm run build` (`tsc -b` + Vite build + postbuild) → **exit 0**, bundles written,
`dist/index.html` produced, SPA fallback `.htaccess` written. No build errors and
no new warnings attributable to Phase 27.

## 21. Phase 19–26 regression results — TEST-VERIFIED

Covered by the full-suite run in §17: Reporting, Recipes, Inventory, Kitchen,
Finance, Delivery, CRM, Loyalty, Marketing, Contracts and recurring-meal suites all
pass, with the seven GD-only errors noted above. Frontend suites: rbac 12,
reports 14, customers 19, notifications 11 — all passing.

## 22. MySQL verification — TEST-VERIFIED

Engine: **MySQL 8.4.13**. Target: `special_delicacies_phase27_test`, created for
this run, identity confirmed before use, dropped afterwards.

| Run | Result |
| --- | --- |
| Phase 27 feature + unit | **21 tests, 119 assertions — OK** |
| Reporting + Finance + Recipes | **74 tests, 358 assertions — OK** |

The suite refuses any MySQL target not named `special_delicacies_*_test` and
blocks `special_delicacies_db`, `special_delicacies` and the prior-stage
databases. `special_delicacies_db` was never migrated, reset, truncated or seeded
by this session.

## 23. Documentation deliverables (10 of 10)

| # | Deliverable | File |
| --- | --- | --- |
| 1 | Discovery and baseline | `docs/PHASE-27-DISCOVERY-AND-BASELINE.md` |
| 2 | Architecture and design | `docs/PHASE-27-ARCHITECTURE.md` |
| 3 | Forecasting methodology | `docs/PHASE-27-FORECASTING-METHODS.md` |
| 4 | Reliability and backtesting | `docs/PHASE-27-FORECAST-RELIABILITY.md` |
| 5 | API reference | `docs/PHASE-27-API.md` |
| 6 | Permission and security design | `docs/PHASE-27-PERMISSIONS-AND-SECURITY.md` |
| 7 | Owner decisions and AI/privacy assessment | `docs/PHASE-27-OWNER-DECISIONS.md` |
| 8 | Testing and acceptance evidence | `docs/PHASE-27-TEST-AND-ACCEPTANCE-REPORT.md` |
| 9 | Operational usage and limitations | `docs/PHASE-27-OPERATIONS-GUIDE.md` |
| 10 | Final implementation report | `docs/PHASE-27-IMPLEMENTATION-REPORT.md` (this file) |

## 24. Files created and modified in this verification pass

### Modified

| File | Change |
| --- | --- |
| `frontend/src/lib/intelligence.ts` | `intelligenceExportUrl` replaced by `downloadIntelligenceExport`, an authenticated blob download through the shared API client |
| `frontend/src/pages/admin/AdminIngredientForecastPage.tsx` | Export is a button with busy state and error handling |
| `frontend/src/pages/admin/AdminProductionForecastPage.tsx` | Same |
| `frontend/src/pages/admin/AdminPurchasingSuggestionsPage.tsx` | Same |

### Created

| File |
| --- |
| `docs/PHASE-27-DISCOVERY-AND-BASELINE.md` |
| `docs/PHASE-27-ARCHITECTURE.md` |
| `docs/PHASE-27-FORECAST-RELIABILITY.md` |
| `docs/PHASE-27-PERMISSIONS-AND-SECURITY.md` |
| `docs/PHASE-27-OPERATIONS-GUIDE.md` |
| `docs/PHASE-27-TEST-AND-ACCEPTANCE-REPORT.md` |

No backend, migration, route, permission or test file was changed. No secrets,
credentials, environment files or customer data were added to the repository.

### Data written during verification

Browser verification generated additive intelligence audit rows in the sandbox
development database: 51 forecast runs and 11 assistant exchanges, plus 0 anomaly
acknowledgements. No operational or financial record was created, modified or
deleted — the database still holds 0 orders.

## 25. Outstanding limitations and owner decisions

| # | Item | Status |
| --- | --- | --- |
| 1 | Anomaly acknowledgement not exercised through the UI (no anomalies in the dataset) | Owner should acknowledge a real indicator when one appears |
| 2 | Export download evidenced at API level; browser blob not captured | Owner should click Export CSV once with data present |
| 3 | GD extension missing in the sandbox PHP image blocks 7 image-upload tests | Environment change, not Phase 27 |
| 4 | No operating-expense ledger, so net profit is never reported | Design decision D27-07 |
| 5 | No kitchen capacity or preparation-time standard | Design decision, reported as `not_configured` |
| 6 | No supplier lead-time field, so no lead-time ranking | Design decision, reported as `not_recorded` |
| 7 | Ingredient substitutions not modelled | Documented limitation |
| 8 | Assistant is local and deterministic; no external provider | Design decision D27-01, needs owner approval to change |
| 9 | "Summarise ingredient demand for the selected period" returns `unsupported` — intent matching requires one of the documented phrasings | Documented; example prompts are shown in the UI |

## 26. Confirmations

- **No merge into `main` occurred.** The branch remains `forecasting-intelligence`.
- **No deployment occurred.** No production environment was touched.
- **No commit was created by this pass** beyond the working tree; the branch and
  working tree are preserved.
- **`special_delicacies_db` was not migrated, reset, truncated or reseeded.**
- **`erm_db` was never accessed.**
- **No real financial transaction, payment, refund or settlement was triggered.**
- **No purchasing suggestion was approved; no price, recipe or menu was changed.**
- **No food-safety or allergen control was overridden.**
- **No customer or student personal information was exposed.**
- **No external AI provider was connected.**
- **Phase 28 and Phase 29 were not started.**

## 27. Acceptance classification

**CONDITIONALLY READY**

The core Phase 27 functionality is implemented, builds cleanly, passes its
automated tests on both SQLite and MySQL 8.4, and is verified in the running
application across all nine screens in light and dark mode at three breakpoints.
The export defect found in this pass is fixed and evidenced at API level.

Three non-blocking limitations remain, all external to the Phase 27 code:

1. The anomaly acknowledgement flow is covered by tests and rendered correctly,
   but could not be exercised through the UI because the dataset holds no
   anomalies and creating one would mean writing business records into the
   protected database.
2. The browser download of an export was clicked successfully but not captured as
   a file; the endpoint, permission and CSV content are evidenced directly.
3. Seven pre-existing image-upload tests error in this sandbox because PHP's GD
   extension is not installed in the container image. None is a Phase 27 test.

None of these is a Phase 27 defect, and no mandatory Phase 27 feature, security
control or financial-integrity rule is unmet.
