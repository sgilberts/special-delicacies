# Phase 27 — API Reference

All endpoints are under `/api/v1/admin/intelligence` and require an authenticated
staff session (Laravel Sanctum). Every endpoint carries its **own** permission;
no Phase 27 permission is implied by another. Successful responses use the
application's standard envelope:

```json
{ "success": true, "data": { } }
```

---

## Permissions

| Permission | Covers |
| --- | --- |
| `business_intelligence.view` | Forecast history, forecast accuracy |
| `business_intelligence.dashboard.view` | Intelligence dashboard |
| `forecasting.ingredients.view` | Ingredient demand forecast |
| `forecasting.production.view` | Production workload forecast |
| `forecasting.purchasing.view` | Purchasing suggestions |
| `forecasting.menu.view` | Menu planning insight |
| `business_intelligence.sales.view` | Sales intelligence |
| `business_intelligence.profitability.view` | Estimated gross margin |
| `business_intelligence.reservations.view` | Reservation trends |
| `business_intelligence.events.view` | Event / catering demand |
| `business_intelligence.anomalies.view` | Operational anomalies, acknowledgement |
| `business_intelligence.ai_assistant.use` | Management assistant |
| `business_intelligence.forecasts.export` | CSV exports (in addition to the domain permission) |
| `business_intelligence.configuration.manage` | Intelligence configuration review |

`super-admin` receives all of them. Read-only areas are additionally granted to
roles that already hold `reports.dashboard.view`, and the financial-intelligence
permissions to roles holding `reports.payments.view`.

## Dashboard

`GET /dashboard` — `business_intelligence.dashboard.view`

Returns `generated_at`, `warnings`, `data_freshness` and a `sections` map. A
section is present only when the caller holds that section's permission:
`ingredient_forecast`, `purchasing`, `production`, `sales`, `profitability`,
`reservations`, `events`, `anomalies`.

## Forecasts

All three forecast endpoints accept the same body and are rate limited to
20 requests per minute.

| Method | Path | Permission |
| --- | --- | --- |
| `POST` | `/ingredient-forecast` | `forecasting.ingredients.view` |
| `POST` | `/production-forecast` | `forecasting.production.view` |
| `POST` | `/purchasing-suggestions` | `forecasting.purchasing.view` |

Request body:

| Field | Type | Notes |
| --- | --- | --- |
| `horizon_days` | integer, 1–56, optional | Defaults to `intelligence.forecast.default_horizon_days` (14). |
| `location_id` | integer, optional | Must exist in `stock_locations`. |

Response sections: `generated_at`, `window` (`from`, `to`, `horizon_days`,
`location_id`), `forecast` (method, points, history, backtest, reliability),
domain sections, `warnings`, `data_freshness`, `definitions`, and `run`
(reference and timestamp of the stored forecast run).

Ingredient additionally returns `demand` (forecast/confirmed/expected meals and
per-menu-item portions), `ingredients` (per-ingredient requirement components),
`summary` and `unresolved` (recorded lines that could not be matched).

### Exports

| Method | Path | Permissions |
| --- | --- | --- |
| `GET` | `/ingredient-forecast/export` | `forecasting.ingredients.view` + `business_intelligence.forecasts.export` |
| `GET` | `/production-forecast/export` | `forecasting.production.view` + `business_intelligence.forecasts.export` |
| `GET` | `/purchasing-suggestions/export` | `forecasting.purchasing.view` + `business_intelligence.forecasts.export` |

Exports are streamed CSV. Values that begin with `=`, `+`, `-`, `@`, tab or
carriage return are prefixed with an apostrophe to prevent spreadsheet formula
injection.

## Insight endpoints

| Method | Path | Permission | Period parameters |
| --- | --- | --- | --- |
| `GET` | `/menu-planning` | `forecasting.menu.view` | `preset`, `from`, `to` |
| `GET` | `/sales` | `business_intelligence.sales.view` | `preset`, `from`, `to` |
| `GET` | `/profitability` | `business_intelligence.profitability.view` | `preset`, `from`, `to` |
| `GET` | `/reservations` | `business_intelligence.reservations.view` | `preset`, `from`, `to` |
| `GET` | `/events` | `business_intelligence.events.view` | `preset`, `from`, `to` |

`preset` is one of `today`, `this_week`, `this_month`, `this_quarter`,
`custom`; `from` and `to` are `Y-m-d` and are used for a custom range. The
resolved range is returned as `period` (`label`, `from`, `to`).

## Operational anomalies

| Method | Path | Permission | Notes |
| --- | --- | --- | --- |
| `GET` | `/anomalies` | `business_intelligence.anomalies.view` | 7-day window, 28-day baseline |
| `POST` | `/anomalies/{key}/acknowledge` | `business_intelligence.anomalies.view` | 30/min, body `note` (max 500) |

`{key}` is the anomaly key returned by the list. Acknowledging a key that is not
currently detected returns `404`. The acknowledgement records the acting user,
the severity at the time and the optional note; it changes no operational
record.

## Management assistant

| Method | Path | Permission | Notes |
| --- | --- | --- | --- |
| `GET` | `/assistant/status` | `business_intelligence.ai_assistant.use` | Provider status, tools available to the caller |
| `GET` | `/assistant/history` | `business_intelligence.ai_assistant.use` | The caller's own last 50 exchanges |
| `POST` | `/assistant/ask` | `business_intelligence.ai_assistant.use` | 20/min |

`ask` body:

| Field | Type | Notes |
| --- | --- | --- |
| `question` | string, 3–500, required | Natural-language question. |
| `from`, `to` | `Y-m-d`, optional | Period override for the selected tool. |

Answer `status` is one of `answered`, `insufficient_data`, `denied`,
`unsupported`, `provider_unavailable`. Every answer includes the tool used, the
period applied, `sources`, `basis`, `assumptions`, `limitations`, `warnings`,
the provider, `prompt_injection_flagged` and `duration_ms`.

## Forecast history and accuracy

| Method | Path | Permission | Notes |
| --- | --- | --- | --- |
| `GET` | `/forecast-history` | `business_intelligence.view` | `domain` (`ingredient`, `production`, `purchasing`, `event`), `page`, `per_page` |
| `GET` | `/forecast-history/{run}` | `business_intelligence.view` | One stored run with parameters, summary and warnings |
| `GET` | `/forecast-accuracy` | `business_intelligence.view` | Last 10 runs with a recorded backtest |

Accuracy is measured on held-out periods against a naive baseline and is not a
guarantee of future performance.
