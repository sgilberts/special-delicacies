# Phase 24 — Dependency Register

Every dependency below was verified against the running application during acceptance.
"Verified" means the dependency was exercised, not assumed.

## 1. Internal phase dependencies

| Dependency | What Phase 24 uses | Verified by |
| --- | --- | --- |
| Phase 17 — production and fulfilment | `production_jobs` row per delivery, `fulfilment_method = delivery`, `dispatch_status` state machine, `packaged_at`, `ready_at`, `collected_at`, `dispatched_at`, `delivery_completed_at`, `delivery_failed_at`; `ProductionWorkflowService::updateDispatch` | Full delivery suite; browser flow drove a job from `ready_for_dispatch` to `delivered` |
| Phase 18 — tracking and notifications | `TrackingTimeline`, `PaymentController::track`, `OrderTrackingUpdated` channel, `LifecycleNotifier` | Tracking tests; live customer timeline updated 189 ms after the driver completed the delivery |
| Phase 21 — inventory and procurement | None at runtime. Production packaging and ingredient issues are untouched. | Phase 21 regression suite (unchanged) |
| Phase 22 — recipes and production | None at runtime. Production job generation and recipe issue paths are untouched. | Phase 22 regression suite (unchanged) |
| Phase 23 — kitchen display and handover | Kitchen handover sets `ready_at` and `dispatch_status = awaiting_dispatch`; the dispatch lane starts from there | Phase 23 regression suite; dispatch board only lists packaged/ready jobs |
| Phase 16 — payments, refunds, credit | Read-only reference to order amounts; Phase 24 writes no financial column | `DeliveryFinancialIntegrityTest` |
| Phase 8 — delivery ordering and zones | `orders.order_type = delivery`, `delivery_zones`, delivery-fee method/status | Order tracking and dispatch board payloads |

## 2. Infrastructure dependencies

| Dependency | Version in this environment | Requirement | Verified by |
| --- | --- | --- | --- |
| PHP | 8.4.28 | Laravel 13 runtime | Test suite run inside the `api` container |
| MySQL | 8.4.13 | Row-level locking (`lockForUpdate`), unique indexes, second-precision timestamps | Delivery suite on SQLite (default) and the MySQL suite in an isolated disposable database |
| Laravel | 13.x | Framework | `composer.lock` |
| Laravel Reverb | bundled with Laravel | Realtime delivery and tracking broadcasts | Live tracking update observed in the browser |
| React + Vite | per `frontend/package.json` | Admin and public screens | TypeScript, lint, production build |

## 3. External service dependencies

None. Phase 24 introduces no third-party API, credential or webhook. Payment gateway
credentials remain a Phase 8/16 database setting and are not used by any Phase 24 path.

## 4. Data dependencies

| Data | Source | Notes |
| --- | --- | --- |
| Staff accounts | `users` (seeded staff + admin-created) | A driver profile cannot be created without an active staff account that has no profile yet |
| Delivery zones | `delivery_zones` | Read-only; the dispatch board shows the zone name |
| Production jobs | `production_jobs` | Phase 24 only mutates the dispatch columns it owns |
| Order status history | `order_status_histories` | Written by the order service when production/dispatch mirrors progress |

## 5. Blocking dependencies

None blocking the implemented scope. The open policy dependencies are listed in
`PHASE-24-OWNER-DECISIONS.md` (O1–O7).
