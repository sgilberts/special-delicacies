# Phase 27 — Forecasting Methods

How the Phase 27 forecasts are produced, what each figure means, and the limits
that are shown with every result.

Nothing in this document describes a statistical probability. Every figure is
arithmetic over records the application already holds, and every forecast is
accompanied in the interface by its method, its reliability category and the
data warnings that applied when it was generated.

---

## 1. The series

A forecast starts from a **daily series** built over a fixed history window
(`INTELLIGENCE_FORECAST_HISTORY_DAYS`, 90 days by default).

- Each day in the window is present, including days with no record.
- A day with no record contributes `0`, never a guess.
- The history window ends the day before the forecast starts, so a forecast
  never trains on the period it is predicting.

The response carries the series description (`from`, `to`, `days`,
`observations`, `non_zero_days`) so a reader can see how much of the window was
actually active.

## 2. Minimum history

Fewer than `intelligence.forecast.min_points` (14) daily observations and the
forecast is **refused**: the result reports `status: insufficient_data`, no
projected values are returned, and the interface shows only confirmed
commitments. The engine never extrapolates from a handful of points.

## 3. Candidate methods

All six methods are defined in `App\Services\Intelligence\Forecast\TimeSeriesForecaster`
and are evaluated locally — no external service is called.

| Key | Label | What it does |
| --- | --- | --- |
| `mean` | Historical mean | Constant projection at the average of the window. |
| `moving_average` | Moving average (7 days) | Average of the last 7 observations. |
| `weighted_moving_average` | Weighted moving average (14 days) | Last 14 observations, recent days weighted higher. |
| `exponential_smoothing` | Exponential smoothing (alpha 0.30) | Level smoothing with a fixed alpha of 0.30. |
| `seasonal_naive` | Day-of-week seasonal average | Per-weekday average across the window. |
| `linear_trend` | Least-squares linear trend | Straight-line fit through the window, projected forward. |

Projections are never negative. A projected day is rounded only for display.

## 4. Backtesting and the baseline

Every candidate is scored on **held-out** periods before it is used.

- Configuration: `horizon_days = 7`, `folds = 3`.
- For each fold the method is trained on the data before the fold and scored on
  the fold itself.
- The comparison baseline is a **naive last-value** forecast.
- Reported measures: MAE (mean absolute error), WAPE (weighted absolute
  percentage error), and the improvement over the naive baseline.

When all held-out actual values were zero, WAPE is reported as `null` rather
than as a misleading percentage. A method is never described as better than the
baseline unless the backtest says `beats_baseline: true`.

## 5. Reliability categories

Reliability is a documented rule set, not a confidence score.

| Category | Rule |
| --- | --- |
| `insufficient` | Fewer than 14 daily observations. |
| `low` | Fewer than 28 observations, or the series could not be backtested, or held-out error exceeds 50% of average demand. |
| `moderate` | At least 28 observations and held-out error within 50% of average demand. |
| `high` | At least 28 observations, held-out error within 25% of average demand, **and** the method beats the naive baseline. |

Thresholds live in `config/intelligence.php` under `forecast.reliability`.

## 6. Demand classification

Ingredient demand is never a single blended number. Each requirement line keeps
the following components apart:

| Component | Meaning |
| --- | --- |
| **Confirmed** | Approved production jobs, confirmed orders and confirmed recurring occurrences inside the window. |
| **Expected** | Commitments that are recorded but not yet approved (for example an expected recurring occurrence). |
| **Forecast-only** | Statistical demand for days without a commitment, derived from history. |

Unconfirmed quotations, draft orders and pending requests are **excluded** from
demand and the exclusion is stated in the warnings.

Gross requirement = confirmed + expected + forecast-only. Purchasing
requirement = gross requirement + minimum stock − available − incoming stock,
floored at zero.

## 7. Operational anomaly rules

Anomalies are indicator rules over recorded data, not accusations. The engine
(`App\Services\Intelligence\AnomalyDetectionService`) compares a 7-day window
with a 28-day baseline, and needs a baseline total of at least 5 before it
reports anything.

| Rule | Description |
| --- | --- |
| `orders.volume_spike` | Daily order volume against the preceding period. |
| `production.delays` | Production completed after its required ready time. |
| `production.alerts` | Preparation-delay alerts raised by the kitchen. |
| `delivery.failed` | Delivery attempts recorded as failed. |
| `inventory.wastage` | Recorded wastage and spoilage quantity. |
| `inventory.discrepancy` | Stock-count variance above 1 unit or 5%. |
| `finance.refunds` | Refund requests recorded. |
| `contracts.occurrence_gap` | Scheduled recurring occurrences without generated work. |
| `procurement.receipt_discrepancy` | Rejected or damaged quantity on a goods receipt. |

Each anomaly carries its observed value, the baseline, the rule that fired, the
evidence references, and a suggested investigation. Acknowledging one records
that management has reviewed it; it changes no operational record.

## 8. What the forecasts never do

- They do not create a requisition, purchase order, production job, order,
  reservation or contract.
- They do not change a price, menu, recipe, stock balance or payment.
- They do not report net profit. No operating-expense ledger is available, so
  only an **estimated gross margin** from recipe cost is reported, and only for
  items whose recipe cost is complete.
- They do not present a reliability category as a probability.
