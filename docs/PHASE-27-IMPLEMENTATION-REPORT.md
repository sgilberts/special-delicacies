# Phase 27 — Implementation Report

AI-assisted forecasting and business intelligence.

This report describes what the repository contains after the Phase 27
implementation and states the evidence level for every claim. It does not
declare the phase accepted; that is the owner's decision.

---

## 1. Evidence legend

| Tag | Meaning |
| --- | --- |
| **IMPLEMENTED** | Present in the repository source |
| **TEST-VERIFIED** | Exercised by an automated PHPUnit test |
| **FRONTEND-CHECKED** | Type-checked, linted and route-verified |
| **BROWSER-VERIFIED** | Driven in the running application through the preview browser |
| **NOT AUTOMATICALLY VERIFIED** | Not exercised end to end in this session |

## 2. What Phase 27 delivers

A management decision-support area that reads existing records and produces
advisory forecasts, insight and evidence-based indicators. It creates no
operational records and changes none.

### Backend — IMPLEMENTED, TEST-VERIFIED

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
| Management assistant (allowlisted tools, question guard) | `app/Services/Intelligence/Assistant/*` |
| Dashboard assembly | `app/Services/Intelligence/IntelligenceDashboardService.php` |
| API controllers | `app/Http/Controllers/Api/V1/Admin/Intelligence/*` |
| Configuration | `config/intelligence.php` |

Additive storage only — no existing table is altered:

- `intelligence_forecast_runs`
- `intelligence_assistant_exchanges`
- `intelligence_anomaly_acknowledgements`

Migration `2026_12_10_000002_add_phase_27_intelligence_permissions.php` adds the
granular permissions and grants them to `super-admin` and to the existing
reporting and financial audiences.

### Frontend — IMPLEMENTED, FRONTEND-CHECKED, BROWSER-VERIFIED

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

Shared presentation lives in `frontend/src/components/intelligence/IntelligenceUi.tsx`
and the typed API surface in `frontend/src/lib/intelligence.ts`. Every route
carries the same permission its endpoint requires, and the sidebar section is
built from those permissions, so a user only sees the areas they may open.

## 3. Verification performed in this session

### Automated

| Check | Command | Result |
| --- | --- | --- |
| Backend feature + unit tests | `php artisan test --filter='BusinessIntelligenceTest\|TimeSeriesForecasterTest'` | 21 tests, 119 assertions, all passing (`vendor/bin/phpunit` reports `OK (10 tests)` and `OK (11 tests)` for the two classes) |
| Frontend type check | `npx tsc -b` | Clean, no diagnostics |
| Frontend lint | `npm run lint` | 0 errors (167 pre-existing style warnings across the codebase) |
| RBAC navigation tests | `npm run test:rbac` | 12/12 pass |
| SPA route inventory | `SPA_BASE_URL=http://127.0.0.1:3000 npm run verify:spa` | 134 registered routes serve the SPA document, including all nine Phase 27 routes. The six reported failures are the dev server answering missing static assets with the SPA fallback, which is production-server behaviour that does not apply to `vite dev`. |

### Browser

Signed in with the repository's seeded development super-admin account and
opened every Phase 27 screen:

- Dashboard renders its live sections (ingredient forecast, production outlook,
  order value, estimated margin, reservation confirmation, event guests,
  operational indicators), with data warnings and freshness rows.
- Ingredient, production and purchasing forecast pages generate their result,
  show the forecast method with its reliability badge, the requirement/workload
  tables, the safeguards and the definitions.
- Menu planning, sales intelligence, reservation/event trends, anomalies and the
  assistant all load their data, including the event section and the estimated
  gross-margin section that load under their own permissions.
- The Intelligence sidebar section and its entries are present for the
  super-admin, and the assistant page renders on the mobile viewport.

The sandbox database holds no recorded future demand, so several screens
correctly report "insufficient data" / "no records" instead of inventing
figures. That is the documented behaviour, not a defect.

### Not automatically verified

- Submitting a question to the assistant through the interface. The tool
  selection, permission re-check, guard and answer composition are covered by
  the backend feature test; the browser round-trip would leave a permanent
  exchange record, so it was left for the owner to try.
- Acknowledging an anomaly through the interface. The endpoint and its 404
  behaviour are covered by the backend test; the browser flow writes a
  permanent acknowledgement.

## 4. Limitations carried by design

- No operating-expense ledger exists, so net profit is not reported; only an
  estimated gross margin from complete recipe costs.
- Sales value, commercial-document value, cash receipts and refunds are separate
  measures and are never summed into a single revenue figure.
- Forecast reliability is a rule-based category, not a probability.
- The assistant is deterministic and local. No external provider is enabled.
- Forecasts, suggestions and indicators are advisory. Requisitions, purchase
  orders, production jobs and menus stay under the existing approval workflows.

## 5. Documentation

- `docs/PHASE-27-FORECASTING-METHODS.md` — series, methods, backtesting,
  reliability rules, demand classification, anomaly rules.
- `docs/PHASE-27-API.md` — endpoints, permissions, request and response shapes.
- `docs/PHASE-27-OWNER-DECISIONS.md` — the decisions register.
