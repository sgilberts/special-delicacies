# Phase 23 — Kitchen Display System and Advanced Kitchen Operations

Completion report for the kitchen command centre delivered on the `kitchen-display-system` branch.

## Objective

Give the kitchen a single operational surface for every piece of preparation work the platform
generates — ordinary restaurant orders, event catering and bulk orders, corporate meal programmes,
school meal programmes and reservation-linked service — without duplicating the Phase 17 production
job, which stays the source of truth.

## What was built

### Data (additive migrations only)

| Table | Purpose |
| --- | --- |
| `kitchen_stations` | Configured preparation stations with display order, active flag, category mapping and staff assignment. |
| `production_batches` | Traceable batch / bulk preparation runs with planned and actual quantity, status and exception notes. |
| `production_batch_jobs` | Source allocation per batch: production job, allocated quantity and approved quantity, so every batch keeps its own order/item traceability. |
| `production_alerts` | Delay alerts raised from a job's own deadline, with a deduplication key (`production_job_id` + deadline) so a scan is idempotent. |

Nothing existing was altered destructively; `production_jobs` only gained station and assignment relations.

### Backend

- `KitchenQueueService` — the live queue and summary: stage counts, per-source and per-station
  breakdown, overdue detection, safety-critical dietary counts.
- `KitchenStationService` — station configuration, category mapping and staffing.
- `ProductionBatchService` — batch creation from queue allocations, start, complete (actual quantity)
  and cancel, with source jobs left untouched on cancel.
- `KitchenAlertService` — delay scanning, alert listing and acknowledgement.
- `KitchenController` + `routes/api.php` — the `/api/v1/admin/kitchen/*` surface (queue, detail,
  assigned work, stations, jobs lifecycle, quality check, packaging, handover, batches, alerts).
- `KitchenQueueUpdated` event on the private `kitchen.operations` channel, plus per-station
  `kitchen.station.{id}` channels authorized in `routes/channels.php`.
- `ProductionChannelAccess` scopes which source types a user may see, reusing the Phase 17 rules.

### Permissions

Eleven new slugs are created by `2026_12_05_000004_add_phase_23_permissions.php` and granted to
`super-admin` and `kitchen-staff` only. No financial slug is involved.

`kitchen.view`, `kitchen.operate`, `kitchen.stations.manage`, `kitchen.assign`,
`kitchen.batches.manage`, `kitchen.quality_check`, `kitchen.packaging`, `kitchen.handover`,
`kitchen.alerts.manage`, `kitchen.history.view`, `kitchen.dietary.view`.

### Frontend

- `AdminKitchenDisplayPage` at `/admin/kitchen-display`, gated on `kitchen.view`, with four tabs:
  Command centre (summary cards, stage/source/station filters, live queue), Stations, Batches and
  Alerts.
- Detail drawer: preparation items, dietary and allergen instructions (safety-critical warnings are
  called out and must be acknowledged), assignment, quality check, packaging, handover and activity
  history.
- `useKitchenRealTime` subscribes to the kitchen channels through Reverb and debounces refreshes, so
  the queue updates without polling.
- A "Kitchen Display" entry was added to the Operations section of the admin navigation.

## Verification

| Check | Result |
| --- | --- |
| `php artisan test --filter=Kitchen` | 38 passed, 154 assertions (queue, stations, batches, alerts, RBAC, real-time channels) |
| `npx tsc -b` | clean |
| `npm run lint` | 0 errors (132 pre-existing warnings elsewhere in the app) |
| `npm run verify:spa` against the dev proxy | 111 routes serve the SPA document |
| Kitchen display in the running app | Board, Stations, Batches and Alerts render; every `/admin/kitchen/*` call returns 200; the header delay scan posts `alerts/scan` and reports its result; no console errors; no horizontal overflow at 375px |

`verify:spa` reports six missing-asset expectations (`/assets/*`, `/img/*`) that the Vite dev server
answers with the SPA document instead of a 404. That is dev-server behaviour on this stack, not a
routing regression.

## Known limits

- The kitchen display shows the queue only; editing the underlying production job stays in Phase 17.
- `ready_for_dispatch` work leaves the kitchen lane and is completed in the delivery lane.
- Delay alerts are raised by the scan (header action or scheduler), never invented client-side.
