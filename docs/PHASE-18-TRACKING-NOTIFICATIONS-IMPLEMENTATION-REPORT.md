# PHASE 18 — TRACKING, NOTIFICATIONS AND CUSTOMER EXPERIENCE
## IMPLEMENTATION REPORT

**Date:** 2026-12-01
**Branch:** `tracking-notification-system`
**Commit:** `75db44f` — "Implement shared tracking architecture and notification system"
**Design:** none issued separately; the scope in the owner's Phase 18 authorization is the reference.

Every status below is one of: **implemented and verified**, **implemented but not tested**, **not automatically verified**, **not verified**. Nothing is reported as verified unless a command or capture in this session showed it.

---

## 1. Implementation baseline

| Item | Value |
|---|---|
| Backend | Laravel 13 on PHP 8.4.28 |
| Database (runtime) | MySQL 8.4 |
| Frontend | React 19 + TypeScript + Tailwind 4 (Vite) |
| Migrations | 77 total; **1 added in Phase 18** (`2026_12_01_100001_create_tracking_notification_tables`) |
| Services, dependencies, secrets | **None added.** The existing compose setup and mail/SMS configuration are reused. |

The migration is additive only: three new tables, no existing column altered, renamed or dropped. Every accepted Phase 12–17 schema and every financial record is untouched.

---

## 2. Scope delivered

| Requirement | Surface |
|---|---|
| Public request and order tracking | `GET /orders/track/{orderNumber}` now returns `timeline` and `next_step`; the public catering tracking and reservation status pages render the same timeline. |
| Authenticated customer tracking and history | Notification centre at `/account/notifications` with filters, unread count, mark-read and communication history. |
| Organisation tracking and history | `GET /customer/organisations/{organisation}/notifications`, gated by the representative's `view` permission. |
| Catering request, quotation and order updates | `LifecycleNotifier::cateringEvent()` records every `CateringRequestEvent` milestone. |
| Corporate weekly programme updates | `LifecycleNotifier::corporateEvent()` notifies active organisation representatives. |
| School programme updates | `LifecycleNotifier::schoolEvent()` notifies the school's active representatives. |
| Reservation status, confirmation and reminders | `LifecycleNotifier::reservationEvent()` records every reservation milestone alongside the existing e-mail. |
| Invoice, payment, deposit and receipt notifications | `LifecycleNotifier::documentIssued()` records quotation/invoice issue; `paymentReceived()` records every received payment and deposit (gateway, cash, delivery fee, online and staff-verified deposits); reservation deposits ride the existing reservation notifier. |
| Production, dispatch and delivery notifications | `productionStageChanged()` records the kitchen stages (queued, accepted, preparation completed, quality check, ready for packaging, packaged); order status changes record `confirmed`, `preparing`, `ready`, `out_for_delivery`, `delivered`, `completed` and `cancelled`. |
| A consistent experience across surfaces | One `TrackingTimeline` service (backend) and one `TrackingTimeline` component (frontend) render the same milestones everywhere. |

---

## 3. Data model (new tables only)

### 3.1 `customer_notifications`

One row per recipient per lifecycle milestone — the customer-visible record of something that already happened in an authoritative business record.

- `customer_id` (nullable, cascades on delete), `organisation_id` (nullable, nulls on delete).
- `recipient_type`: `customer` | `guest`. A guest record is communication history only and never appears in an account inbox (`forInbox()` scope).
- `recipient_email`, `recipient_phone`: the address the message was addressed to at the time.
- `category`: `order`, `catering`, `corporate`, `school`, `reservation`, `document`, `payment`, `production`.
- `event`, `title`, `body`, `subject_type` / `subject_id` (polymorphic pointer to the business record), `subject_reference`, `action_path`.
- `channels`: JSON of per-channel outcome (`in_app`, `email`, `sms`).
- `read_at`: null until the customer reads it.
- `dedupe_key` (unique, 191 chars): idempotency. The key is `"<lifecycle key>:<recipient key>"`, so a retried request or a duplicated event can never double-notify.

Indexes: `(customer_id, read_at, created_at)`, `(organisation_id, created_at)`, `(category, created_at)`.

### 3.2 `notification_deliveries`

One row per channel attempt, so the communication history can show what was actually sent.

- `customer_notification_id` (cascades), `channel` (`in_app` | `email` | `sms`), `status` (`sent` | `failed` | `skipped`), `detail` (failure message), `created_at`.

`skipped` records a channel the customer switched off or an unconfigured transport; `failed` records a transport error. Neither affects the business record.

### 3.3 `notification_preferences`

- `customer_id` (unique, cascades), `email_enabled` (default true), `sms_enabled` (default true).

In-app notifications are always recorded: they are the customer's own communication history. Only the external channels can be switched off, and the API reports `in_app_enabled: true` unconditionally.

---

## 4. Backend services

### 4.1 `NotificationService` — the single entry point

`dispatch(array $message)` resolves recipients, records the notification once per recipient through its dedupe key, then delivers on the enabled channels and stores each channel's outcome.

Recipients, in order of precedence:

1. `customer_id` / `customer_ids` — signed-in customers.
2. `organisation_id` + `notify_organisation` — every active organisation representative.
3. `email` / `phone` — a guest recipient, used only when no account recipient resolved.

E-mail reuses the application's configured mailer; SMS reuses the existing `SmsOtpDelivery` contract. Both are non-blocking for the caller: a transport failure is recorded as `failed` and never rolls back or blocks the business change that produced the message. `deliver_email` / `deliver_sms` let a caller suppress a channel it already delivered itself (reservation and commercial-document notifiers keep their existing single e-mail).

### 4.2 `LifecycleNotifier` — the bridge from business change to message

| Method | Called from | Dedupe key |
|---|---|---|
| `orderStatusChanged()` | `OrderService::updateStatus()` after the transaction commits | `order.<id>.<status>` |
| `cateringEvent()` | `CateringRequestService` after the event row is written | `catering.<id>.<action>.<eventId>` |
| `reservationEvent()` | `ReservationNotifier` | `reservation.<id>.<event>.<detail hash>` |
| `documentIssued()` | `CommercialDocumentNotifier` | `document.<id>.issued` |
| `corporateEvent()` | `CorporateMealOrderService` | `corporate.<id>.<action>.<eventId>` |
| `schoolEvent()` | `SchoolMealOrderService` | `school.<id>.<action>.<eventId>` |
| `paymentReceived()` | `PaymentTransactionService::recordGatewaySuccess()` / `confirmCash()` / `confirmDeliveryFeeCash()`, `DepositReceiptService::complete()` | `payment.<transaction id>.received` |
| `productionStageChanged()` | `ProductionWorkflowService::transition()` | `production.<job id>.<status>` |

Two deliberate rules keep the message set clean:

- **No duplicate milestone.** The kitchen stages the order status already mirrors (`preparing`, `ready`, `completed`) are excluded from `PRODUCTION_NOTIFIABLE`, so the customer receives one message per milestone, not one per system that recorded it.
- **Read the linked record, not a cached relation.** A broadcast event pre-loads a partial order (`id, order_number, order_type, status`) onto the payment transaction, so `paymentReceived()` re-reads the order and reservation through their relations instead of using the cached instance. Without that, the recipient's `customer_id` was absent from the loaded model and no notification was recorded.

Every hook runs after the authoritative record is committed, and none of them mutates it. A notification problem is therefore never able to reject an order status change, a reservation decision or a document issue.

### 4.3 `TrackingTimeline` — the unified read-only timeline

Six builders (`order`, `catering`, `reservation`, `document`, `corporate`, `school`) return `{current_status, next_step, events}`. Each event is `{key, at, label, status}` built only from records the owning service already wrote (order status history, catering events, reservation history, commercial-document history, programme order events). Labels and next-step copy are customer-facing constants on the service, so public tracking and the account view can never drift apart.

The presenters expose the result without changing any existing field: `CateringPresenter`, `ReservationPresenter`, `CorporateOrderPresenter`, `SchoolOrderPresenter` and `CustomerCommercialDocumentController` add `timeline` and `next_step` next to their existing payload.

---

## 5. API

| Method | Route | Notes |
|---|---|---|
| GET | `/customer/notifications` | Filters `category`, `unread`, `per_page` (5–100). Returns records, `unread_count`, pagination. |
| POST | `/customer/notifications/{notification}/read` | 404 for another customer's record. Throttle 120/min. |
| POST | `/customer/notifications/read-all` | Returns the number marked. Throttle 60/min. |
| GET | `/customer/notifications/preferences` | Channel preferences. |
| PATCH | `/customer/notifications/preferences` | `email_enabled`, `sms_enabled` (both required booleans). Throttle 30/min. |
| GET | `/customer/organisations/{organisation}/notifications` | Organisation history; requires `view` on that organisation. |

`/orders/track/{orderNumber}` gained `timeline` and `next_step`; the response still excludes customer contact data and internal IDs.

---

## 6. Frontend

- **`/account/notifications`** (`NotificationCentrePage`) — category filter, unread-only toggle, per-item and bulk mark-read, and the e-mail/SMS preference switches. A successful change dispatches `special-delicacies:notifications-updated` so the badge updates without a reload.
- **`NotificationBell`** in the public header — renders nothing for a signed-out visitor, so the public header is unchanged; it re-reads the session on navigation and on the custom event.
- **`TrackingTimeline`** (shared component) — one chronological rail used by the public order tracking page, the catering tracking page, the reservation status page and the account views. The current milestone is highlighted; the rail inherits the app's theme tokens, so light and dark themes both work.
- `frontend/src/types/tracking.ts` types the shared event shape.

---

## 7. Verification

| Check | Result |
|---|---|
| `vendor/bin/phpunit --filter=TrackingNotificationTest` | **Passing.** 8 tests, 42 assertions. |
| Full backend suite (`php -d memory_limit=1024M vendor/bin/phpunit`) | 819 tests, 4,818 assertions, 5 skipped, **7 errors — all `LogicException: GD extension is not installed`** in pre-existing image-upload tests (`AdminMenuItemTest`, `ChatFeatureTest`, `PaymentGatewayManagementTest`, `UserProfileTest`). No Phase 18 test fails. |
| Payment, deposit and production regression groups | **Passing.** 141 tests / 793 assertions for order, reservation, catering, corporate, school and production suites; the payment/deposit group passes apart from the same GD image-upload error. |
| `npx tsc -b` (frontend) | **Passing.** 0 errors. |
| `npm run lint` (frontend) | **0 errors**; 104 pre-existing warnings, none in the Phase 18 files. |
| `/account/notifications` route in the running app | **Renders.** Route resolves with no 404 and no console errors; signed out it shows the account gate. |
| `/track-order` in the running app | **Renders.** Search form and heading render; no console errors. |
| Signed-in notification centre (list, mark-read, preferences) | **Not automatically verified** — the preview browser has no customer session, and the sandbox database has no orders or customers to sign in as. The API behaviour behind it is covered by the feature tests above. |
| Real e-mail / SMS delivery | **Not verified.** No mail or SMS credentials are configured in the sandbox; delivery attempts are recorded as `skipped`/`failed` rather than claimed as sent. |

Test coverage in `TrackingNotificationTest`:

1. Public order tracking returns the timeline and the next step.
2. An order status change records a notification for the linked customer.
3. A guest order notification is recorded without appearing in any account inbox.
4. The notification centre lists unread records and marks them read.
5. Notification preferences are saved per customer.
6. Organisation notifications are visible only to that organisation's representatives.
7. A received payment records a receipt notification for the linked customer, and a replay records nothing new.
8. A kitchen stage transition records a production notification for the order's customer, once.

Pre-existing, unrelated failures in the full backend suite (image-upload tests requiring the GD extension) are unchanged by this phase and were not part of this verification.

---

## 8. Deliberate limits

- The tracking layer is read-only. No timeline entry, notification or delivery row can change an order, document, payment, reservation or production record.
- In-app notification is always on. The customer can switch off e-mail and SMS only.
- No new permission was invented: organisation history reuses the existing organisation `view` permission, and every customer route is scoped to the authenticated customer.
- No notification is sent to a guest's account inbox; guest communication history is retained on the record only.

---

## 9. Status

**Implemented and verified for the API and rendering paths listed in §7; owner acceptance outstanding.** The signed-in notification centre and real e-mail/SMS delivery remain to be confirmed by the owner in an environment with a customer account and configured transports.
