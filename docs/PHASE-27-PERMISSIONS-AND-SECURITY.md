# Phase 27 — Permissions and Security Design

How access to forecasting and business intelligence is controlled, and what the
system refuses to do.

Phase 27 adds no authentication mechanism. It uses the existing Sanctum staff
token, the existing role/permission tables and the existing `permission:`
middleware.

---

## 1. The fourteen permissions

Migration `2026_12_10_000002_add_phase_27_intelligence_permissions.php` adds
fourteen permissions. They are additive; no existing permission is renamed,
removed or re-granted.

| Slug | Name | Grants |
| --- | --- | --- |
| `business_intelligence.view` | View Business Intelligence | Open the intelligence area |
| `business_intelligence.dashboard.view` | View Intelligence Dashboard | Read the management dashboard |
| `forecasting.ingredients.view` | View Ingredient Demand Forecast | Read ingredient demand and its assumptions |
| `forecasting.production.view` | View Production Forecast | Read production workload and capacity limits |
| `forecasting.purchasing.view` | View Purchasing Suggestions | Read advisory purchasing suggestions |
| `forecasting.menu.view` | View Menu Planning Insights | Read menu insights and recipe-cost estimates |
| `business_intelligence.sales.view` | View Sales Intelligence | Read sales trend and order-value analysis |
| `business_intelligence.profitability.view` | View Profitability Intelligence | Read estimated gross-margin analysis |
| `business_intelligence.reservations.view` | View Reservation Intelligence | Read reservation demand trends |
| `business_intelligence.events.view` | View Event Demand Intelligence | Read catering and event demand trends |
| `business_intelligence.ai_assistant.use` | Use Management AI Assistant | Ask questions through approved tools |
| `business_intelligence.anomalies.view` | View Operational Anomalies | Read evidence-based indicators |
| `business_intelligence.forecasts.export` | Export Forecasts | Download authorised forecast exports |
| `business_intelligence.configuration.manage` | Manage Intelligence Configuration | Review configuration and provider status |

## 2. Grant policy

| Audience | Receives |
| --- | --- |
| `super-admin` | All fourteen |
| Roles that already hold `reports.dashboard.view` | The ten read-only operational intelligence permissions (not sales, not profitability, not export, not configuration) |
| Roles that already hold `reports.payments.view` | `business_intelligence.sales.view` and `business_intelligence.profitability.view` |
| Everyone else | Nothing |

No role is granted export or configuration automatically. Financial
intelligence stays with the financial reporting audience. This is recorded as
owner decision D27-03 in `docs/PHASE-27-OWNER-DECISIONS.md`.

## 3. Route enforcement

Every endpoint is declared in `routes/api.php` inside the
`admin/intelligence` prefix with its own `permission:` middleware. There is no
group-level fallback permission.

- A forecast read requires its own `forecasting.*.view`.
- An export requires **both** the area permission and
  `business_intelligence.forecasts.export` — two middleware entries, so both
  must pass.
- The assistant requires `business_intelligence.ai_assistant.use`.
- Anomaly acknowledgement requires `business_intelligence.anomalies.view`.
- Write-shaped endpoints carry a throttle: `throttle:20,1` on forecast
  generation and assistant questions, `throttle:30,1` on acknowledgement.

Because the middleware runs before the controller, a denied request never
reaches the service, so no figures are assembled for an unauthorised caller.

## 4. Assistant security

The assistant is the highest-risk surface, so it has four independent controls.

1. **Allowlist, not generation.** `AssistantToolRegistry` holds 14 tools. There
   is no path from a question to raw SQL.
2. **Intent matching.** A question that matches no tool returns `unsupported`
   with the list of example questions. It does not fall back to a generic query.
3. **Execution-time permission re-check.** `availableFor()` and the execution
   path compare the tool's declared permissions with the caller's effective
   permissions *at the moment the tool runs*. A user who may not read
   profitability cannot obtain a margin figure by asking politely, and the
   assistant never widens access.
4. **Question guard.** `QuestionGuard` inspects the question for
   instruction-injection and SQL patterns and refuses with an explanation,
   setting `prompt_injection_flagged` on the exchange record.

Additional limits: questions are capped at 500 characters, the assistant
history is capped at 50 rows, and a requested range is capped at 366 days.

**No external provider is enabled.** `assistant.provider` is `local` and
`assistant.external_enabled` is `false`. No customer or student personal data
leaves the platform because nothing leaves the platform.

## 5. Privacy safeguards

| Safeguard | Implementation |
| --- | --- |
| No external AI call | Local deterministic provider only; `external_enabled = false` |
| No customer/student personal data in answers | The tool set exposes aggregates and business references, not customer or student records |
| Personal data not sent to any service | No outbound request exists in the assistant path |
| Question history is per user | `intelligence_assistant_exchanges` is read through the caller's own scope |
| Answers carry their sources | `sources`, `basis` and `limitations` are returned and displayed |
| No invented facts | The narrator composes from the tool's own figures; missing data yields `insufficient_data` |

## 6. Export safety

Exports are CSV, streamed by `IntelligenceResponses::csv()`.

- **Formula injection is neutralised.** `csvSafe()` prefixes a single quote on
  any value beginning with `=`, `+`, `-`, `@`, tab or carriage return, unless
  the whole value is a plain number. A supplier or ingredient name cannot become
  a spreadsheet formula.
- **Amounts keep their meaning.** Numeric strings are emitted as numbers; no
  rounding or re-formatting is applied at export time.
- **Dates are ISO.** The filename carries the exact forecast window, and date
  columns use the same values the API returned.
- **Permission is enforced before streaming.** An unauthorised caller receives
  403, not an empty file.
- **Only the caller's own view is exported.** The export runs the same service
  with the same inputs as the screen, so a user cannot export a wider dataset
  than they can read.

## 7. Data-integrity safeguards

- Phase 27 services hold no writer for operational tables. There is no code path
  from an intelligence endpoint to an order, stock balance, payment, recipe,
  production job or purchase order.
- Purchasing suggestions are advisory: the response lists the safeguards it
  respects, and no requisition, order, approval or receipt is created.
- Acknowledgement records review only. It does not resolve, close or suppress an
  indicator, and the interface says so in the confirmation dialog.
- Forecast runs, assistant exchanges and acknowledgements are additive audit
  records; removing them would not alter any operational or financial record.

## 8. Test evidence

`tests/Feature/BusinessIntelligenceTest.php` asserts, among other things:

- every endpoint rejects a caller without its permission;
- the dashboard limits its sections to the permissions the caller holds;
- the assistant requires its own permission;
- the assistant answers only through allowlisted tools and enforces the tool's
  permission at execution time;
- an anomaly is acknowledgeable, and the acknowledgement is attributed.

Frontend access is additionally asserted by `frontend/tests/rbac-access.test.mjs`.
