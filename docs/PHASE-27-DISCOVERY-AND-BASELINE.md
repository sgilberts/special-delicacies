# Phase 27 — Discovery and Baseline

What existed before Phase 27, what the phase was allowed to change, and the
state of the repository at the start of this verification pass.

Nothing in this document is a plan. It records the baseline the phase was built
against and the constraints it had to respect.

---

## 1. Repository baseline

| Item | Value |
| --- | --- |
| Branch | `forecasting-intelligence` |
| HEAD commit at verification start | `f08c140bfce03fb702a33c8df41dd137b6faac34` |
| Commit subject | `Implement complete Phase 27 intelligence suite and documentation` |
| Parent commit | `3c43e9f` — `Implement Phase 27 business intelligence and forecasting suite` |
| Working tree | Clean at verification start |
| Backend | Laravel 13, PHP 8.4 |
| Frontend | React 19, TypeScript, Vite, Tailwind CSS |
| Database | MySQL 8.4.13 |
| Auth | Laravel Sanctum (bearer token for staff, cookie session for customers) |
| Real time | Laravel Reverb + Laravel Echo (not used by Phase 27) |

## 2. What already existed

Phase 27 sits on top of the operational record. The phases it reads from, and
which it must not alter, are:

| Phase | Area | Records Phase 27 reads |
| --- | --- | --- |
| 19 | Management reporting | Reporting permission audiences, period conventions, export conventions |
| 20 | Recipes | Recipe versions, ingredient lines, yield, unit conversions, recipe cost |
| 21 | Inventory and procurement | Stock balances, batches, movements, wastage, purchase orders, supplier lead times |
| 22 | Kitchen and production | Production jobs, stations, preparation timestamps, ready times |
| 23 | Orders, reservations, catering | Orders, order items, reservations, catering requests, quotations |
| 24 | Delivery and fleet | Delivery outcomes (assistant tool only) |
| 25 | Financial management | Receipts, refunds, receivables, credit notes, deposits, customer credit |
| 26 | Contracts and recurring meals | Service contracts, recurring plans, occurrences, corporate and school meal demand |

## 3. Baseline findings that shaped the design

1. **No operating-expense ledger exists.** The application records payments,
   invoices, credit notes and recipe costs, but no operating expenses. A net
   profit figure would therefore have to be invented, so Phase 27 does not
   report one.
2. **Commercial-document value is not cash.** Invoices, quotations and credit
   notes already had distinct definitions in Phase 25. Phase 27 keeps them as
   separate measures and never nets them into "revenue".
3. **Kitchen capacity is not recorded.** There is no capacity table, no station
   duration standard and no preparation-time standard. Production forecasting
   therefore reports recorded history and explicitly states that capacity is
   not configured.
4. **Demand exists in several confirmed states.** Confirmed orders, approved
   catering, confirmed corporate and school quantities, confirmed recurring
   occurrences and confirmed reservation food commitments are all commitments;
   quotations and draft orders are not. Phase 27 keeps confirmed, expected and
   forecast-only demand as separate columns rather than one blended number.
5. **Reporting permissions were already granular.** Phase 19 established that a
   report is readable only with its own permission. Phase 27 follows the same
   pattern rather than adding one broad "intelligence" permission.
6. **No AI provider is connected.** There was no existing external AI
   integration, no credential and no data-processing agreement. Phase 27 was
   therefore designed to work without one.

## 4. Scope boundaries applied

Phase 27 may **read** any operational record it needs and may **write** only to
its own additive tables.

It must not:

- create, approve or submit a purchase requisition or purchase order;
- receive stock, change a stock balance, or post a movement;
- change a price, a recipe, a menu or a production job;
- record a payment, refund, credit note or allocation;
- send customer or student personal data to an external service;
- override food-safety or allergen controls.

These boundaries are enforced by construction: every Phase 27 service is
read-only against operational tables, and the only Phase 27 writes are the
forecast-run record, the assistant exchange record and the anomaly
acknowledgement record.

## 5. State of the ten required deliverables at verification start

| # | Deliverable | File | State at start |
| --- | --- | --- | --- |
| 1 | Discovery and baseline | `docs/PHASE-27-DISCOVERY-AND-BASELINE.md` | This document — created in this pass |
| 2 | Architecture and design | `docs/PHASE-27-ARCHITECTURE.md` | Created in this pass |
| 3 | Forecasting methodology | `docs/PHASE-27-FORECASTING-METHODS.md` | Existed |
| 4 | Reliability and backtesting | `docs/PHASE-27-FORECAST-RELIABILITY.md` | Created in this pass |
| 5 | API reference | `docs/PHASE-27-API.md` | Existed |
| 6 | Permission and security design | `docs/PHASE-27-PERMISSIONS-AND-SECURITY.md` | Created in this pass |
| 7 | Owner decisions and AI/privacy assessment | `docs/PHASE-27-OWNER-DECISIONS.md` | Existed |
| 8 | Testing and acceptance evidence | `docs/PHASE-27-TEST-AND-ACCEPTANCE-REPORT.md` | Created in this pass |
| 9 | Operational usage and limitations | `docs/PHASE-27-OPERATIONS-GUIDE.md` | Created in this pass |
| 10 | Final implementation report | `docs/PHASE-27-IMPLEMENTATION-REPORT.md` | Existed, updated in this pass |

## 6. What this verification pass changed

The verification pass did not rebuild Phase 27. It closed one real defect and
added documentation.

| Change | Reason |
| --- | --- |
| `frontend/src/lib/intelligence.ts` — `intelligenceExportUrl` replaced by `downloadIntelligenceExport` | The three forecast exports were plain `<a href>` links. Staff authentication uses a bearer token held in `sessionStorage`, which a plain link cannot send, so every export would have returned 401. The helper now downloads through the shared API client and reads the filename from `Content-Disposition`. |
| `AdminIngredientForecastPage`, `AdminProductionForecastPage`, `AdminPurchasingSuggestionsPage` | Export is now a button with a busy state and an error message, matching the existing `AdminFinancialsPage` and `DataReportPanel` download convention. |
| Documentation | Six of the ten required documents were missing. |

No backend, migration, permission or route change was needed: the backend
already enforced both the report permission and the export permission on every
export endpoint.
