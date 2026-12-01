# Phase 27 — Forecast Reliability and Backtesting

How a forecast is scored before it is shown, and what the reliability category
does and does not mean.

A reliability category is a **documented rule applied to a measured error**. It
is not a probability, not a confidence interval and not a guarantee.

---

## 1. Backtesting procedure

Implemented in `TimeSeriesForecaster::backtest()`.

| Setting | Value | Source |
| --- | --- | --- |
| Horizon scored per fold | 7 days | `intelligence.forecast.backtest.horizon_days` |
| Number of folds | 3 | `intelligence.forecast.backtest.folds` |
| Baseline | Naive last-value forecast | `TimeSeriesForecaster::backtest()` |

For each fold the candidate method is trained only on the observations that
precede the fold and then scored on the fold itself. The training window never
includes the period being scored.

Reported per run:

| Field | Meaning |
| --- | --- |
| `status` | `evaluated` or the reason it could not be evaluated |
| `folds` | Number of folds actually scored |
| `mae` | Mean absolute error across the scored folds |
| `wape` | Weighted absolute percentage error; `null` when the actual total is zero |
| `baseline_mae` / `baseline_wape` | The same measures for the naive baseline |
| `mean_actual` | Average actual demand in the scored folds |
| `beats_baseline` | Whether the method's MAE is lower than the baseline's |
| `improvement_percentage` | Improvement over the baseline, when defined |
| `reason` / `notes` | Why a measure is unavailable |

A zero actual total yields `wape: null` rather than a division-by-zero
percentage, which would read as a perfect or infinite score.

## 2. Method selection

`selectMethod()` backtests every candidate and returns the one with the lowest
held-out MAE. When no candidate can be scored, the engine falls back to the
historical mean and the reliability is reported as low with the reason stated.

The method actually used is always returned in the payload as `method` and
`method_label`, and the interface prints it above the figures.

## 3. Reliability categories

Implemented in `TimeSeriesForecaster::reliability()`. Thresholds come from
`config/intelligence.php`.

| Category | Condition |
| --- | --- |
| **Insufficient data** | Fewer than 14 daily observations. No projection is returned. |
| **Low reliability** | Fewer than 28 observations; **or** the series could not be backtested; **or** held-out error exceeds 50% of average demand; **or** the method does not beat the naive baseline. |
| **Moderate reliability** | At least 28 observations and held-out error within 50% of average demand. |
| **High reliability** | At least 28 observations, held-out error within 25% of average demand, **and** the method beats the naive baseline. |

The reason string shown to the user is generated from the rule that actually
fired, so a reader sees "Only 21 daily observations; at least 28 are needed for
a moderate rating" rather than a bare badge.

`metrics` are returned with the category (`observations`, `mae`,
`mean_actual`, `mae_ratio`, `beats_baseline`) so the rating can be checked
against its arithmetic.

## 4. Insufficient data and zero-demand periods

- Below 14 observations the result is `status: insufficient_data`. No points are
  returned and the interface shows only confirmed commitments.
- A day with no record contributes `0` to the series. It is never interpolated
  from neighbouring days.
- A long run of zeros legitimately produces a forecast of zero. That is a real
  answer, not a failure, and the reliability rule still applies.
- Missing days inside the window are filled with zero and counted in `days`,
  while `observations` and `non_zero_days` let a reader see how sparse the
  window was.

## 5. Stale data

`data_freshness` reports, per source, the latest record and its age in hours.
A source older than `intelligence.freshness.stale_after_hours` (48) is flagged
`stale: true` and shown as such on the page. A forecast built on stale inputs is
still produced — but the staleness is visible next to it, not hidden.

## 6. Period boundaries

- The history window ends the day **before** the forecast starts, so no fold or
  projection trains on the period it predicts.
- The forecast horizon is inclusive of its first day and spans exactly
  `horizon_days` days; the window is echoed back as `window.from` / `window.to`
  so the dates on screen match the dates in the arithmetic.
- Period presets (today, this week, this month, this quarter, custom) are
  resolved server-side, so the browser cannot send a range the API would not
  accept.

## 7. What reliability does not mean

- It is not the probability that the forecast is correct.
- It does not account for a future promotion, price change or one-off event.
- It does not make a forecast authoritative over a confirmed order. Confirmed
  commitments always outweigh a projection, and the two are shown separately.
- A "high" rating means only that this method beat a naive baseline on the last
  three held-out folds. It can still be wrong.

## 8. Test coverage

`tests/Unit/TimeSeriesForecasterTest.php` covers, against the engine directly:

- filling missing days with zero;
- moving average projection;
- weighted moving average following recent values;
- exponential smoothing;
- day-of-week seasonal behaviour;
- linear trend;
- refusal on insufficient history;
- backtest MAE and comparison with the naive baseline;
- zero actuals not producing a misleading percentage error;
- the 28-observation moderate threshold;
- the high rating requiring both accuracy and beating the baseline;
- projections never going negative.

`tests/Feature/BusinessIntelligenceTest.php` covers the same rules as they
appear through the API, together with the demand composition, the financial
separation and the assistant's tool permissions.
