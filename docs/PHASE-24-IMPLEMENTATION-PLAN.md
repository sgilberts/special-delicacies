# Phase 24 — Implementation Plan

Each work package below is implemented on `main` (merged with PR #40) unless marked
otherwise. The milestone-ordering correction was completed after the merge, on branch
`reorder-delivery-milestones`.

| # | Work package | Delivered | Tests |
| --- | --- | --- | --- |
| P24.1 | Schema and permissions | `driver_profiles`, `delivery_vehicles`, `delivery_assignment_events`, `delivery_proofs`, `delivery_exceptions`; four `production_jobs` columns; fifteen permission slugs; `config/delivery.php` | `FleetManagementTest`, `DriverWorkspaceTest` |
| P24.2 | Fleet records | `DeliveryFleetService` (drivers, vehicles, availability, archive, dashboard); `DriverProfile`, `DeliveryVehicle` models | `FleetManagementTest` |
| P24.3 | Fleet administration API and screen | `DeliveryFleetController`, `/admin/fleet/*`, `AdminFleetPage` | `FleetManagementTest` |
| P24.4 | Dispatch command centre | `DeliveryDispatchService` (board, counts, assign, reassign, cancel, cash confirmation, present); `DeliveryDispatchController`; `AdminDispatchCentrePage` | `DispatchAssignmentTest` |
| P24.5 | Driver workspace | `DriverDeliveryService` (accept, arrive, collect, start, progress, complete, exception); `DriverWorkspaceController`; `DriverWorkspacePage` | `DriverWorkspaceTest` |
| P24.6 | Customer tracking | Delivery milestones contributed to `TrackingTimeline`; `ProductionPresenter` exposes the current delivery state; `DeliveryTrackingMilestone` broadcast | `DeliveryTrackingAndBroadcastTest`, `DeliveryMilestoneOrderingTest` |
| P24.7 | Evidence and exceptions | `DeliveryProof` (recipient confirmation), `DeliveryException` with resolution, dispatch exception queue | `DriverWorkspaceTest`, `DeliveryTrackingAndBroadcastTest` |
| P24.8 | Realtime | `DeliveryAssignmentUpdated` (private operations + driver channels), `DeliveryTrackingMilestone` (order tracking channel), channel authorisation in `routes/channels.php`, `DeliveryChannelAccess` | `DeliveryTrackingAndBroadcastTest` |
| P24.9 | Delivery operations reporting | `/admin/delivery/operations`, `AdminDeliveryOperationsPage` (volumes, driver workload, zones, fleet readiness) | Covered by dispatch board tests |
| P24.10 | Financial integrity | Completion and dispatch never touch order amounts or payment status; cash fee confirmation is a separate dispatcher action | `DeliveryFinancialIntegrityTest` |
| P24.11 | **Milestone-ordering correction** | `TrackingTimeline`: canonical delivery lifecycle with prerequisite gating, deterministic same-second ordering, mirrored order statuses suppressed when the delivery lane presents them, "Delivery started" and "Delivered" milestones added | `DeliveryMilestoneOrderingTest` (6 tests) |

## Ordering correction — what changed and why

Before the correction the customer timeline appended delivery milestones after the order
status history and sorted the combined list by timestamp only:

- collection and completion were only represented by the mirrored order statuses
  (`Out for delivery`, `Delivered`), so the delivery lane's own start and completion
  events never appeared;
- because MySQL timestamps have second precision, `Out for delivery` (written when the
  driver collected) could sort before `Collected from the restaurant` — a later state
  before the event it depends on;
- milestones that were never recorded could not be told apart from milestones that were
  simply missing.

The correction:

1. derives each delivery milestone from the record that owns it
   (`dispatch_assigned_at` / assignment events, `driver_accepted_at`,
   `driver_arrived_at`, `collected_at`, `dispatched_at`, `delivery_completed_at`,
   `delivery_failed_at`, exception events);
2. emits a milestone only when its own timestamp exists, and emits `On the way to you`
   only after collection and `Delivered` only after the delivery started;
3. sorts by timestamp and then by a fixed lifecycle sequence, so milestones recorded in
   the same second still read in process order;
4. hides the two mirrored order statuses (`out_for_delivery`, `delivered`) when the
   delivery lane presents the same fact, so no delivery fact is shown twice or early.

The timeline stays read-only: no new timestamp, status or financial value is written by
the tracking layer.

## Sequencing constraints

- P24.1 → P24.2 → P24.4 (dispatch needs fleet records) → P24.5 → P24.6.
- P24.6 depends on the Phase 17 `production_jobs` timestamps and the Phase 18 tracking
  timeline; it must not be implemented before either exists.
- P24.8 depends on Reverb being available in the target environment; the pages fall back
  to the Phase 18 polling behaviour when the socket is unavailable.

## Out of scope

See `PHASE-24-OWNER-DECISIONS.md` §3 and the blocked items O1–O7.
