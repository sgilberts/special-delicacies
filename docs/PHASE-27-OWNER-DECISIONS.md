# Phase 27 — Owner Decisions

Decisions taken for the Phase 27 forecasting and business-intelligence work.
Each one is reflected in the source; none requires a credential.

| # | Decision | Rationale | Where it lives |
| --- | --- | --- | --- |
| 1 | The assistant runs **locally and deterministically** by default. No external AI provider is enabled. | Business data must not leave the platform without explicit owner approval, and an answer must be reproducible from records. | `config/intelligence.php` → `assistant.provider = local`, `assistant.external_enabled = false` |
| 2 | Every answer is produced by an **allowlisted tool**, never by free-form generation over the database. | Keeps answers traceable to a reporting query and prevents arbitrary SQL. | `App\Services\Intelligence\Assistant\AssistantToolRegistry` |
| 3 | Each tool **re-checks the caller's own permission** before it runs. | The assistant must never widen a user's access. | `AssistantToolRegistry::availableFor()` and each tool's `permissions` entry |
| 4 | Questions are inspected for instruction-injection and SQL patterns and refused with an explanation. | The assistant must not be steerable into arbitrary queries or unsafe instructions. | `App\Services\Intelligence\Assistant\QuestionGuard` |
| 5 | Forecasts are **advisory only**. No operational record is created or changed. | Management remains the decision-maker; existing approval workflows stay authoritative. | All Phase 27 services are read-only apart from their own run/acknowledgement records |
| 6 | Reliability is a **documented rule set**, never a probability. | A false sense of statistical confidence would mislead purchasing decisions. | `TimeSeriesForecaster::reliability()`, `docs/PHASE-27-FORECASTING-METHODS.md` |
| 7 | **Net profit is not reported.** Only an estimated gross margin from recipe cost is shown, and only where cost data is complete. | The application holds no operating-expense ledger; a profit figure would be fabricated. | `SalesProfitabilityInsightService` |
| 8 | Sales, commercial-document value, cash receipts and refunds stay **separate measures**. | An invoice is not proof of payment and a credit note is not a cash refund. | `SalesProfitabilityInsightService`, the sales page |
| 9 | Permission grants are **granular** and never implied by a neighbouring capability. | A manager may need sales insight without profitability, or purchasing suggestions without production. | `2026_12_10_000002_add_phase_27_intelligence_permissions.php` |
| 10 | Intelligence records are stored in **additive tables** only. | No existing table or reporting definition is altered by Phase 27. | `2026_12_10_000001_create_phase_27_intelligence_tables.php` |
| 11 | Assistant exchanges are retained per user for audit, with the provider recorded. | A future approved provider can be distinguished from the local one. | `intelligence_assistant_exchanges` |
| 12 | Currency is **GHS** in the interface while the API keeps each figure's own currency where one is recorded. | Matches the platform's existing financial presentation. | `frontend/src/lib/intelligence.ts`, sales response `currency` |
