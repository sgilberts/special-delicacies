# Phase 27 — Operational Usage and Limitations

How management uses the intelligence area day to day, and what it deliberately
cannot do.

---

## 1. Where it lives

The **Intelligence** group appears in the admin sidebar only for a user who
holds at least one intelligence permission.

| Screen | Route | Permission |
| --- | --- | --- |
| Business Intelligence | `/admin/intelligence` | `business_intelligence.dashboard.view` |
| Ingredient Forecast | `/admin/intelligence/ingredient-forecast` | `forecasting.ingredients.view` |
| Production Forecast | `/admin/intelligence/production-forecast` | `forecasting.production.view` |
| Purchasing Suggestions | `/admin/intelligence/purchasing-suggestions` | `forecasting.purchasing.view` |
| Menu Planning | `/admin/intelligence/menu-planning` | `forecasting.menu.view` |
| Sales Intelligence | `/admin/intelligence/sales` | `business_intelligence.sales.view` |
| Reservation Trends | `/admin/intelligence/reservations` | `business_intelligence.reservations.view` **or** `business_intelligence.events.view` |
| Anomalies | `/admin/intelligence/anomalies` | `business_intelligence.anomalies.view` |
| Management Assistant | `/admin/intelligence/assistant` | `business_intelligence.ai_assistant.use` |

Export CSV buttons appear only for a user holding
`business_intelligence.forecasts.export` as well as the area permission.

## 2. Reading a forecast

Every forecast screen shows, in this order:

1. **Warnings** — what was excluded and why.
2. **Data freshness** — the age of each source; a source older than 48 hours is
   marked stale.
3. **Figures** — confirmed, expected and forecast-only demand kept apart.
4. **Method and reliability** — the method chosen and the rule that produced the
   rating.
5. **Definitions** — what each measure means.

A reader should treat the confirmed column as the commitment and the
forecast-only column as a projection. The two are never merged into one number
that looks authoritative.

## 3. Horizon

| Screen | Default | Allowed |
| --- | --- | --- |
| Ingredient forecast | 14 days | 7 / 14 / 21 / 28 |
| Production forecast | 7 days | 7 / 14 / 21 / 28 |
| Purchasing suggestions | 14 days | 7 / 14 / 21 / 28 |

The API accepts 1–56 days; the interface offers the four practical values.
Changing the horizon regenerates the forecast and records a new run.

## 4. What to do with the output

| Output | Correct use | Incorrect use |
| --- | --- | --- |
| Ingredient requirement | Decide what to order, then raise the requisition in Procurement | Treating the "to purchase" column as an order |
| Purchasing suggestion | Shortlist what to buy and from which supplier | Approving a purchase order from this screen |
| Production workload | Plan staffing and station load | Assuming a capacity limit exists — it does not |
| Menu planning | Review best sellers, weak demand and estimated margin | Publishing a menu or changing a price |
| Sales intelligence | Separate order value, invoices, receipts and refunds | Treating invoice value as cash received |
| Profitability | Estimated gross margin from recipe cost | Treating it as net profit — it is not reported |
| Anomalies | Decide what to investigate | Treating an indicator as proof of wrongdoing |
| Assistant | Get a quick, sourced summary | Treating the answer as an approval or an action |

## 5. Acknowledging an indicator

1. Open **Operational anomalies**.
2. Find the indicator; read the observed value, baseline, rule, explanation and
   evidence references.
3. Choose **Acknowledge**, optionally adding a note describing what was checked.
4. The card then shows who acknowledged it and when.

Acknowledging means "management has seen this". It does not resolve, close or
suppress the indicator, and it changes no operational record. The dialog states
this explicitly.

## 6. Using the assistant

Example questions the allowlist supports:

- What were my total sales last month?
- Which meals had the highest sales last month?
- What is my estimated gross margin this month?
- Which ingredients are likely to run short next week?
- What should I buy this week?
- What is the expected kitchen workload next week?
- Which kitchen stations experienced the most recorded delays?
- How did delivery performance compare with last month?

Each answer returns the tool used, the period applied, the figures, the sources,
the calculation basis and the limitations. A question that matches no tool
returns `unsupported` with example questions; a question that matches a tool the
user may not read returns `denied`.

The assistant is advisory. It cannot change a price, menu, recipe, payment,
reservation, contract, production schedule or purchase order.

## 7. Limitations — stated plainly

| Limitation | Effect |
| --- | --- |
| No operating-expense ledger | Net profit is never reported; only an estimated gross margin |
| No kitchen capacity standard | Capacity is reported as `not_configured`; no capacity breach is claimed |
| No preparation-time standard | Minutes per meal appear only where timestamps exist |
| No supplier lead-time field | Lead time is `not_recorded`; no lead-time ranking is produced |
| Substitutions not modelled | Menu planning does not suggest a substitute ingredient |
| Allergen data comes from the recipe version | Nothing is inferred or removed |
| Unconfirmed demand excluded | Quotations, drafts and pending requests do not inflate requirement |
| Reliability is a rule, not a probability | A "high" rating can still be wrong |
| Local deterministic assistant | Answers are composed from tool output; it is not a general chatbot |
| Exports are CSV only | No XLSX/PDF generation |

## 8. Operational notes

- Forecast generation and assistant questions are throttled (20/minute);
  acknowledgement is throttled at 30/minute. A burst of refreshes can return
  429 — wait a minute and retry.
- Each forecast generation records a run (`INT-YYYYMMDD-XXXXXX`) shown at the
  bottom of the page, so a printed figure can be traced to the run that produced
  it.
- Assistant exchanges are kept per user for audit, including refused questions
  and the provider used.
- The dashboard assembles eight sections in one call; a user sees only the
  sections their permissions allow.
