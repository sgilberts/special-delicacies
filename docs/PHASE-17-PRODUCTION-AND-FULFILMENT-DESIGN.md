# Phase 17 — Production Planning and Fulfilment

## Design and Discovery (P17.1)

Status: discovery complete, design approved for implementation.
Branch at start of phase: `financial-workflow-integration` (HEAD `db0b95e`).
Phase 16 baseline verified in the working tree: commercial documents, payment
schedules, allocations, deposits, credit and refunds are present
(`app/Services/CommercialDocument*`, `PaymentAllocationService`, `DepositService`,
`CustomerCreditService`, `RefundService`), together with the Phase 16 completion
report `docs/PHASE-16-QUOTATIONS-INVOICING-AND-ADVANCED-PAYMENTS-COMPLETION-REPORT.md`.

---

## 1. What already exists (reused, not rebuilt)

### 1.1 Orders and the kitchen

| Area | Existing implementation | Reuse decision |
| --- | --- | --- |
| Ordinary orders | `Order`, `OrderItem`, `OrderService`, `OrderStatusHistory` | Canonical commercial record. Production jobs reference it. |
| Order lifecycle | `Order::VALID_TRANSITIONS` + `OrderService::updateStatus()` (permission gate, payment-before-preparation gate, status history, broadcast) | Production transitions delegate to it; no parallel order status machine. |
| Order-level kitchen dashboard | `frontend/src/pages/admin/KitchenDashboard.tsx` (`/admin/kitchen`) | Left intact. It shows dine-in ticket flow; Phase 17 adds the cross-source production queue beside it. |
| Catering production | `CateringOrderDetail::STAGE_*` / `TRANSITIONS`, `CateringFulfilmentService` | Reused as the catering stage map. Production jobs for catering mirror their stage into it. |
| Catering production page | `AdminCateringProductionPage.tsx` (`/admin/catering/production`) | Left intact. |
| School production sheet | `SchoolProductionService::forDate()`, `AdminSchoolProductionPage.tsx` (`/admin/school-orders/production`) | Reused as the read-only safety view. Phase 17 adds persistent jobs and packaging. |
| Delivery management | `delivery_staff_id` on `Order`, `DeliveryZone`, `DeliveryDashboard.tsx` (`/admin/delivery`), `OrderOutForDelivery`/`OrderDelivered` events | Reused for the ordinary delivery lane. Phase 17 adds a unified dispatch queue over production jobs. |
| Delivery occurrences | `CorporateMealOrderDay`, `SchoolMealOrderDay` (each carries its own date, zone, address, fee, and — for school — its own `status`, `dispatched_at`, `completed_at`) | Reused verbatim. One production job per occurrence; never collapsed. |
| Delivery fees | `orders.delivery_fee`, `delivery_fee_payment_status`, per-occurrence `delivery_fee` | Untouched. Phase 17 never recalculates or duplicates a fee. |

### 1.2 Dietary and allergen foundation (Phase 14)

- `SchoolDietaryRequirement` (school-level structured requirements),
- `SchoolStudentDietaryRequirement` (per-student, includes severity),
- `SchoolMealOrderItemDietaryInstruction` — the **frozen snapshot** written at
  submission, with `severity` = `safety_critical` | `advisory`,
  `ingredients_to_avoid`, `preparation_instructions`,
  `packaging_instructions`, `cross_contact_instructions`.

Reuse decision: production jobs copy that snapshot into their own
`production_job_dietary_warnings` rows at generation time. The production copy is
never rewritten from a later school/student edit; a post-acceptance change is
recorded as a **new** warning row flagged `requires_review`, and the job is put on
hold until an authorised decision is recorded.

### 1.3 Notifications, broadcasting, audit

- Broadcasting: Laravel Reverb/Echo. `routes/channels.php` already defines private
  operational channels (`orders.kitchen`, `orders.delivery`, `orders.waiter`,
  `orders`, `financials`, per-order `orders.{id}`, per-user and chat channels).
- Events: `App\Events\BaseOrderEvent` (+ `OrderPreparing`, `OrderReady`,
  `OrderDelivered`, `OrderOutForDelivery`, `OrderCancelled`, `OrderCompleted`),
  `OrderTrackingUpdated` (public capability channel addressed by
  `sha256(order_number)`), `FinancialPaymentUpdated`.
- Audit: `AuditService::log()` writes `admin_audit_logs` with actor, action,
  entity, old/new values.
- Notifications: transactional mail (`App\Mail\*`) and an SMS contract
  (`App\Contracts\SmsOtpDelivery`, `UnavailableSmsOtpDelivery`). There is **no**
  general-purpose notification-preferences table. Phase 17 therefore emits
  in-app/broadcast operational notifications and records a
  `production_job_events` row per notification-worthy event; it does **not** claim
  email/SMS delivery.

### 1.4 Permissions

- `Permission` / `Role` models; `EnsureUserHasPermission` middleware; permission
  strings follow `domain.action` (`orders.prepare`, `catering.production.view`,
  `school_orders.production.view`, `delivery.orders.dispatch`, `financials.*`).
- `RoleAndPermissionSeeder` defines `super-admin`, `admin`, `waiter-waitress`,
  `kitchen-staff`, `delivery-staff`. Re-seeding **syncs** each role's permission
  list, so any permission a role must keep has to be added to the seeder itself.
- Existing kitchen role grants: `menu.view`, `orders.view`, `orders.prepare`,
  `orders.ready`, `weekly_menus.view`, `corporate_orders.view`.
- Existing delivery role grants: `menu.view`, `orders.view`, `delivery_zones.view`,
  `delivery.orders.{view,assign,dispatch,deliver}`.

---

## 2. What is missing (the gap Phase 17 closes)

1. No cross-source production record: ordinary, catering, corporate and school
   work live in four unrelated surfaces, with no shared queue, reference or
   history.
2. No persistent production lifecycle. Catering has stages; school has a read-only
   sheet; ordinary orders use the order status; corporate has none.
3. No immutable production snapshot: the school dietary snapshot exists, but
   nothing freezes the accepted menu/quantity/delivery facts for kitchen work.
4. No idempotent production generation and no concurrency guard.
5. No safety acknowledgement record.
6. No school meal label or packaging verification record.
7. No unified dispatch queue over corporate/school occurrences.
8. No customer/organisation view of production milestones.
9. No production permissions, no production audit, no production broadcast.

---

## 3. Proposed production architecture

### 3.1 One job table, one source column

`production_jobs` is the single operational record. Each row:

- `source_type` ∈ `order` | `catering` | `corporate` | `school`
- `source_id` — the source module's own id (order id, catering request id,
  corporate meal order id, school meal order id)
- `source_order_id` — the `orders.id` the job ultimately belongs to (nullable only
  where a source has no order yet; eligibility requires one)
- `occurrence_key` — `single` for order/catering, the existing
  `occurrence_key`/day id for corporate/school occurrences
- `reference` — human production reference `PRD-YYYYMMDD-000123`
- immutable snapshot columns: fulfilment method, required date/time, location,
  zone, delivery instructions, customer/organisation display label, kitchen notes

Unique index `(source_type, source_id, occurrence_key)` is the idempotency
contract. Generation is additionally serialised by `SELECT … FOR UPDATE` on the
source row, so two concurrent requests produce exactly one job.

### 3.2 Child tables

| Table | Purpose |
| --- | --- |
| `production_job_items` | Frozen item lines: name, quantity, meal type, student/group label, dietary profile, notes, per-line packaging verification and label state. |
| `production_job_dietary_warnings` | Frozen dietary/allergen snapshot per job (and optionally per line) with severity, cross-contact instructions, acknowledgement and review flags. |
| `production_job_events` | Append-only operational history: created, status change, assignment, acknowledgement, packaging, label, dispatch, cancellation, review. |
| `production_package_checks` | Per-line verification record (correct meal/student/quantity/label/dietary/batch). |

No financial column is added anywhere in the production schema. Production can
never mutate `payment_status`, allocations, deposits, credit or invoices.

### 3.3 Lifecycle

```
queued → accepted → preparing → preparation_completed → quality_check
       → ready_for_packaging → packaged → ready_for_collection ─┐
                                        → ready_for_dispatch ──┤
                                                                → completed
any non-terminal → cancelled
quality_check / preparation_completed → preparing   (authorised rework)
```

Guards enforced in the service, inside a transaction with `lockForUpdate`:

- packaging cannot start before `ready_for_packaging`;
- `preparation_completed` requires every `safety_critical` warning acknowledged;
- `packaged` requires every line verified (school and corporate always; ordinary
  and catering when the job has more than one line or a safety warning);
- `ready_for_dispatch` only for delivery fulfilment, `ready_for_collection` only
  for pickup/collection;
- `completed` only from `ready_for_collection` (pickup handover) or from a
  delivered dispatch;
- a cancelled source order cancels the job and blocks further transitions;
- a job `requires_review` cannot leave `preparing`/`quality_check` until reviewed.

### 3.4 Fulfilment architecture

- **Pickup/collection** — job reaches `ready_for_collection`, staff records
  handover (`collected_at`, `collected_by`), job → `completed`. No dispatch row.
- **Delivery** — job reaches `packaged` → `ready_for_dispatch`, then the dispatch
  lane: `awaiting_dispatch → assigned → collected_by_driver → in_transit →
  delivered | failed`. Delivery completion moves the job to `completed`.
- **Catering** — job mirrors its stage into `CateringOrderDetail` through the
  existing `CateringFulfilmentService` transition map (delivery vs service
  distinction preserved by `CateringRequest::fulfilment_method`).
- **Corporate/school occurrences** — one job per occurrence; school occurrence
  status (`scheduled`/`dispatched`/`completed`) continues to be driven by the
  existing school endpoint, and the production dispatch mirrors into it.

---

## 4. Additive database changes

1. `production_jobs` (+ indexes on status, source_type, fulfilment_date,
   required_ready_at; unique `reference`; unique idempotency index).
2. `production_job_items`.
3. `production_job_dietary_warnings`.
4. `production_job_events`.
5. `production_package_checks`.
6. `production` / `delivery.dispatch` permissions + grants migration.

No existing table is altered except a nullable `production_job_id` back-reference
is **not** added to source tables — the job carries the relationship, so Phase 1–16
schemas stay untouched.

---

## 5. Required permissions

| Permission | Purpose |
| --- | --- |
| `production.view` | Open the production queue (own/eligible jobs). |
| `production.view_all` | See every source type and organisation. |
| `production.manage` | Generate jobs, edit kitchen notes, assign stations. |
| `production.update_status` | Move a job through the lifecycle. |
| `production.assign_station` | Assign a kitchen station. |
| `production.view_dietary_warnings` | See dietary/allergen detail. |
| `production.acknowledge_safety_warnings` | Record a safety acknowledgement. |
| `production.packaging.view` | Open the packaging queue. |
| `production.packaging.manage` | Start packaging, confirm readiness. |
| `production.labels.generate` | Generate labels. |
| `production.labels.reprint` | Reprint an issued label. |
| `production.packaging.verify` | Verify a package line. |
| `delivery.dispatch.view` | Open the dispatch queue. |
| `delivery.dispatch.manage` | Record dispatch operational changes. |
| `delivery.dispatch.assign` | Assign delivery staff. |
| `delivery.dispatch.update_status` | Move a dispatch through its statuses. |
| `delivery.dispatch.complete` | Record delivery completion or failure. |

Grants: `super-admin` all; `admin` all non-financial; `kitchen-staff` view,
status, dietary view, acknowledge, packaging view/manage/verify, labels
generate/reprint; `delivery-staff` dispatch view/assign/update_status/complete and
`production.view` (queue filtered to dispatchable jobs).

No financial permission is granted to kitchen or delivery roles.

---

## 6. Real-time event design

| Event | Channels | Payload |
| --- | --- | --- |
| `ProductionJobCreated` | `production.kitchen`, `production.packaging`, `production.dispatch` | reference, source_type, fulfilment_method, required_ready_at, safety_warning_count, status |
| `ProductionJobUpdated` | the above + `production.job.{id}` | reference, previous/new status, dispatch_status, safety flags, overdue flag |
| `ProductionJobDispatched` | `production.dispatch`, `production.job.{id}` | reference, dispatch_status |

All implement `ShouldDispatchAfterCommit`, carry **no** customer contact details,
addresses, student names or financial figures. Authorised detail is re-fetched
from the API. Channel authorisation mirrors the route permissions, and
`production.job.{id}` additionally requires the subscriber to hold a production
permission; customers receive only the existing hashed public tracking channel.

Customer/organisation tracking reuses `OrderTrackingUpdated` (already fired by
`OrderService::updateStatus`) plus a new minimal `ProductionProgressUpdated` on
the same hashed channel carrying a coarse milestone label only.

---

## 7. Testing strategy

| Layer | Coverage |
| --- | --- |
| SQLite feature tests (fast feedback) | generation per source type, ineligibility, idempotency, lifecycle guards, dietary snapshot immutability, acknowledgement enforcement, label generation/reprint, packaging verification, pickup vs dispatch separation, dispatch lifecycle, permissions/isolation, broadcast-after-commit. |
| MySQL 8.4, isolated disposable schema | concurrent generation, concurrent status transitions, unique-constraint idempotency, multi-occurrence handling. |
| Regression | the full existing suite must stay green (customer identity, RBAC, commercial documents, payments, catering, corporate, school, reservations, Phase 16). |
| Browser | kitchen queue, job detail, safety warnings, transitions, packaging + label preview, dispatch assignment/completion, customer tracking, responsive + themes. |

---

## 8. Integration risks

1. **Order status coupling.** Production transitions mirror into `Order` status;
   `OrderService::updateStatus` refuses gateway orders that are unpaid. A
   production job for an unpaid gateway order must therefore stop at `accepted`
   and surface the payment block rather than bypassing it.
2. **Catering stage drift.** Two stage machines (catering + production) must not
   disagree. Production mirrors into `CateringOrderDetail` first and aborts if the
   catering transition is invalid.
3. **School occurrence status.** Existing school endpoint already moves occurrence
   status; production dispatch mirrors it and refuses to regress.
4. **Seeder sync.** New role grants must live in `RoleAndPermissionSeeder`, or a
   re-seed strips them.
5. **Multi-occurrence fee duplication.** Jobs never carry a fee; the occurrence row
   remains the only fee holder.
6. **Privacy.** Kitchen payloads expose organisation/school label, student
   `display_label` or `school_reference` only — never contact details or balances.

---

## 9. Unresolved operational decisions (owner input needed)

1. **Kitchen operating hours and preparation lead times** — not configured
   anywhere in the repository. Phase 17 therefore schedules strictly by the
   required fulfilment date/time already stored by each source module and flags
   overdue work; it invents no lead time or capacity.
2. **Kitchen stations** — no station model exists. Phase 17 ships a minimal,
   free-text station label on the job plus an audit event, gated by
   `production.assign_station`; a full station architecture awaits approval.
3. **Priority ranking** — no approved prioritisation formula exists. Phase 17
   exposes only the stored fulfilment time and an overdue flag.
4. **School labelling convention** — labels use the existing `SchoolStudent`
   `display_label`/`school_reference` and `SchoolMealGroup` label. Any additional
   convention needs owner approval.
5. **Production capacity / staff-to-station rules** — not modelled; not invented.
6. **Notification transport** — email/SMS delivery is not claimed; only in-app and
   broadcast operational signals are emitted.
