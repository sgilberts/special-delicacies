# Phase 27 — Architecture and Design

How the forecasting and business-intelligence area is put together, and why.

Everything described here is present in the repository. Nothing is planned or
hypothetical.

---

## 1. Layering

```
React pages (9)                     frontend/src/pages/admin/Admin*Forecast* etc.
   │  axios (bearer token)         frontend/src/lib/api.ts
   ▼
API routes                          backend/routes/api.php  → /admin/intelligence/*
   │  permission middleware
   ▼
Controllers                         app/Http/Controllers/Api/V1/Admin/Intelligence/*
   │
   ▼
Domain services                     app/Services/Intelligence/*
   │
   ├── Forecast engine             Forecast/TimeSeriesForecaster.php
   ├── Assistant                   Assistant/*
   └── Shared support              Support/IntelligenceSupport.php
   │
   ▼
Existing operational tables + three additive Phase 27 tables
```

Each layer has one job:

- **Controllers** validate input, apply the permission middleware and shape the
  JSON envelope. They contain no business arithmetic.
- **Services** read the operational records, build the demand picture and call
  the forecast engine. A service never writes to an operational table.
- **The forecast engine** is pure arithmetic over a numeric series. It has no
  database access, which is why it is unit-tested directly.
- **Shared support** holds the period resolution, freshness calculation and the
  warning/definition builders used by every service, so the same rule is not
  reimplemented per screen.

## 2. Response envelope

Every intelligence endpoint returns the platform's standard envelope:

```json
{ "success": true, "data": { ... } }
```

Errors use the existing exception handler. A denied permission returns 403
before the controller runs, so no partial data is ever assembled for a user who
may not read it.

Every result that contains figures also carries, in the same payload:

- `warnings` — why a figure may be incomplete;
- `definitions` — what each measure means;
- `data_freshness` — the age of each source;
- `limitations` — what the system cannot say (assistant, anomalies, menu);
- the forecast's own `method`, `reliability` and `backtest`.

The interface renders these rather than paraphrasing them, so a reader cannot
see a number without its caveat.

## 3. Storage

Phase 27 adds exactly three tables. No existing table is altered.

| Table | Purpose | Retention |
| --- | --- | --- |
| `intelligence_forecast_runs` | One row per generated forecast: reference, domain, method, horizon, generator, summary, accuracy | Audit history of what was produced and when |
| `intelligence_assistant_exchanges` | One row per question: reference, question, selected tool, status, answer, provider, duration, flags | Per-user question history |
| `intelligence_anomaly_acknowledgements` | One row per acknowledged indicator: rule key, note, actor, timestamp | Review trail |

All three are additive and independent of operational records. Deleting them
would not change any order, stock balance, payment or production job.

## 4. Demand composition (ingredient forecast)

The ingredient forecast deliberately keeps four demand states apart instead of
producing one blended figure:

| State | Source | Meaning |
| --- | --- | --- |
| **Confirmed** | Confirmed orders, approved catering, confirmed corporate/school quantities, confirmed recurring occurrences, confirmed reservation food commitments | A commitment the business has accepted |
| **Expected** | Approved but not yet confirmed work in the current window | Likely, not promised |
| **Forecast-only** | The statistical projection for the remainder of the horizon | A projection, not a commitment |
| **Unconfirmed** | Quotations, draft orders, pending requests | Excluded from requirement, listed in `unresolved` if they could not be matched |

Requirement is then reduced by recorded availability:

```
gross requirement = confirmed + expected + forecast-only   (per ingredient)
purchasing requirement = gross − available stock − committed stock − incoming stock (floored at zero)
```

Recipe versions, yield and unit conversions come from the approved recipe
version. Where a line cannot be resolved to a stock item or a recipe, it is
listed in `unresolved` with its reason instead of being guessed.

## 5. Production workload

Production forecasting reports what is recorded and refuses to invent the rest:

- forecast meals from the same engine, over confirmed production and orders;
- station workload only where a station is recorded on historical jobs;
- minutes per meal only where preparation timestamps exist;
- `capacity.status = not_configured` with an explicit message, because no
  capacity standard exists in the schema.

## 6. Purchasing suggestions

Suggestions are advisory by construction:

- the service returns rows; it has no writer;
- each row carries an `explanation` array (the arithmetic) and an `advisory`
  sentence;
- the response carries a `safeguards` list stating that no requisition,
  purchase order, approval or receipt is created;
- supplier lead time is reported as `not_recorded` where the accepted
  procurement data has no lead-time field, rather than estimated.

## 7. Financial separation

`SalesProfitabilityInsightService` keeps four independent measures and never
nets them:

| Measure | Definition |
| --- | --- |
| Order value | Grand total of delivered and completed orders |
| Invoice value | Issued or accepted invoices — a receivable, not cash |
| Receipts | Successful payment transactions received — cash |
| Refunds | Confirmed refunds — cash out |
| Credit notes | Issued credit — a reduction, never a cash refund |
| Outstanding receivables | Open balances per currency, reported separately |

Profitability reports an **estimated gross margin** from recipe cost and states
its cost-coverage percentage. `net_profit` is `null` with a reason, because no
operating-expense ledger exists.

## 8. Anomaly detection

`AnomalyDetectionService` compares a short window against a longer baseline for
six documented rules (order volume, production delays, kitchen alerts, failed
deliveries, wastage, stock-count discrepancy).

- Every indicator carries the observed value, the baseline, the rule and the
  source references that produced it.
- Severity is an indication for review, never an accusation about a person.
- Acknowledgement records that management has seen the indicator. It does not
  change the indicator's own state and does not resolve anything.

## 9. Management assistant

```
question → QuestionGuard → intent match over AssistantToolRegistry
        → tool permission re-check → tool executes a reporting query
        → DeterministicNarrator composes the answer from the tool result
```

- The registry is an **allowlist of 14 tools**. There is no free-form SQL path.
- `QuestionGuard` flags instruction-injection and SQL patterns and refuses them
  with an explanation; the exchange is still recorded.
- The tool re-checks the caller's permission at execution time, so a user
  without the financial permission cannot obtain financial figures by asking.
- The narrator composes sentences from the tool's own figures, period and
  basis. It does not generate prose about data it was not given.
- `provider` is recorded on every exchange. The only supported value is
  `local`; `external_enabled` is `false`.

## 10. Frontend

Nine pages, one shared component module (`components/intelligence/IntelligenceUi.tsx`)
and one shared library (`lib/intelligence.ts`).

- All formatting lives in `lib/intelligence.ts`; no arithmetic is done in the
  browser.
- `IntelligenceUi.tsx` provides the metric, reliability, warning, freshness,
  method and definition panels so every screen presents caveats identically.
- The pages reuse the existing inventory UI primitives (`Panel`, `StatCard`,
  `TableShell`, `Modal`, `StatusPill`) and the platform's design tokens, so
  light/dark/system theming comes from the existing provider with no Phase 27
  colour tokens.
- Each route carries the same permission its API endpoint requires, so a user
  who may not read an area does not see the link and cannot open the page.
