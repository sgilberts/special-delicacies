# Phase 12 — Event Catering and Bulk Orders: Implementation Report

Date: 2026-11-30
Scope: Phase 12 only. Phase 13 (recurring corporate meal programmes), Phase 14 (school meal
management) and Phase 15 (table/venue reservations) were not started.

This report is evidence for the owner's review. Phase 12 is not declared formally accepted.

---

## 1. Summary of implemented functionality

- Guest, registered-customer and organisation catering / bulk-order requests with server-side
  validation, non-sequential references and a one-time guest access token.
- Secure guest follow-up by reference + contact email, and an account-claim flow that converts a
  guest request into a normal customer account without forcing registration up front.
- Staff request management: review, clarification, decline, internal notes, assignment, customer
  linking and an append-only request history.
- Catering quotations built on the existing commercial document system, with server pricing,
  immutable issued snapshots and revision history.
- Customer / authorised organisation approval and decline, with obsolete or expired versions
  rejected.
- Invoice promotion and issuance, then configurable deposits and payment schedules through the
  existing schedule service (fixed, percentage, full payment, multiple milestones, due dates).
- Confirmation gated on an accepted quotation, an issued invoice and a settled, verified required
  payment (derived from real payment allocations and applied credit).
- Confirmed catering orders as ordinary `orders` rows, with a catering production/fulfilment
  detail row covering planning, preparation, quality check, packing, dispatch, delivery,
  collection and completion.
- Staff production board, fulfilment actions and an operational summary with verified settled
  amounts.
- Customer tracking page and account catering pages showing request status, quotation, schedule,
  outstanding amounts and fulfilment progress.
- Nine narrowly scoped `catering.*` staff permissions.

## 2. Existing architecture reused

- Customer identity/verification (`Customer`, Sanctum customer guard, `EnsureCustomerAccount`,
  `EnsureCustomerFullyVerified`).
- Organisation membership/permissions (`OrganisationAuthorization`, `OrganisationOrderService`,
  `EnsureOrganisationPermission`; `orders.place` / `orders.view` / `documents.accept`).
- Menu and pricing (`MenuCategory`, `MenuItem`, `GET /api/v1/menu`).
- Commercial documents (`CommercialDocumentService`, `CommercialDocumentPresenter`,
  `CommercialDocumentAccess`, promotion, history snapshots, schedule service).
- Payments (`PaymentTransaction`, `PaymentAllocationService`, `DepositService`, existing gateway
  services — no new provider, no new ledger).
- Orders (`Order`, `OrderItem`, `OrderStatusHistory`, `Order::VALID_TRANSITIONS`).
- Delivery zones and fees (`DeliveryZone`, existing `delivery_fee`).
- RBAC (`permission:` middleware, additive permission migration), audit (`AuditService`).
- Universal design system (Tailwind tokens, light/dark/system theme provider).

## 3. Files created and modified

### Created — backend

- `database/migrations/2026_11_30_100001_create_catering_requests_tables.php`
- `database/migrations/2026_11_30_100002_add_catering_links_to_documents_and_orders.php`
- `database/migrations/2026_11_30_100003_create_catering_order_details_table.php`
- `database/migrations/2026_11_30_100004_add_catering_permissions.php`
- `app/Models/CateringRequest.php`, `CateringRequestItem.php`, `CateringRequestEvent.php`,
  `CateringOrderDetail.php`
- `app/Services/CateringRequestService.php`, `CateringQuotationService.php`,
  `CateringOrderService.php`, `CateringFulfilmentService.php`, `CateringPresenter.php`
- `app/Http/Controllers/Api/V1/CateringController.php` (public intake/lookup/claim)
- `app/Http/Controllers/Api/V1/CustomerCateringController.php`
- `app/Http/Controllers/Api/V1/Admin/CateringController.php`
- `tests/Feature/CateringRequestTest.php`, `CateringQuotationTest.php`,
  `CateringPaymentAndConfirmationTest.php`, `CateringFulfilmentTest.php`,
  `tests/Feature/Concerns/CreatesCateringFixtures.php`
- `docs/PHASE-12-EVENT-CATERING-AND-BULK-ORDERS-DESIGN.md` (this phase's design record)
- `docs/PHASE-12-EVENT-CATERING-AND-BULK-ORDERS-IMPLEMENTATION-REPORT.md` (this report)

### Modified — backend

- `app/Models/Order.php` — `catering_request_id` added to fillable (column added additively).
- `routes/api.php` — public, customer and admin catering routes.

### Created — frontend

- `src/pages/public/CateringRequestPage.tsx`
- `src/pages/public/CateringTrackPage.tsx`
- `src/pages/customer/CustomerCateringPage.tsx`
- `src/pages/customer/CustomerCateringDetailPage.tsx`
- `src/pages/admin/AdminCateringPage.tsx`
- `src/pages/admin/AdminCateringProductionPage.tsx`

### Modified — frontend

- `src/App.tsx` — catering routes (public, customer, admin).
- `src/components/public/PublicHeader.tsx` — Catering nav link.
- `src/pages/customer/CustomerAccountPage.tsx` — Catering account shortcut.
- `src/components/admin/AdminLayout.tsx` — Catering Requests / Catering Production nav.

## 4. Database migrations and schema changes

All additive; no existing table dropped or rewritten; existing rows keep NULL catering links.

| Migration | Purpose |
| --- | --- |
| `2026_11_30_100001_create_catering_requests_tables` | `catering_requests` (reference, token hash, type, lifecycle, event/venue/contact fields, links, timestamps), `catering_request_items` (line snapshots), `catering_request_events` (append-only history). Indexed by status/event date, customer, organisation. |
| `2026_11_30_100002_add_catering_links_to_documents_and_orders` | Nullable `commercial_documents.catering_request_id` + `catering_revision`; nullable `orders.catering_request_id`; FK constraints for `catering_requests.quotation_id/invoice_id/order_id`. |
| `2026_11_30_100003_create_catering_order_details_table` | One row per confirmed catering order: stage, assignee, prep/dispatch notes, quality/packing/dispatch/delivery/collection/completion timestamps, cancellation reason. |
| `2026_11_30_100004_add_catering_permissions` | Nine `catering.*` permissions; granted to admin/super-admin, plus production/fulfilment to kitchen staff and fulfilment to delivery staff. |

Applied successfully on the sandbox MySQL 8.4 database (migration output: all four DONE).

## 5. Catering request workflow

- `POST /api/v1/catering/requests` accepts guest, signed-in customer and organisation requests.
  Organisation associations are resolved server-side through `OrganisationOrderService`
  (`orders.place` required); a client-supplied organisation id is never trusted.
- Validation: required contact details, event date (respecting `catering_min_lead_days`),
  quantity > 0, existing menu item, item availability, delivery zone for delivery, delivery
  address, supported fulfilment method.
- Prices are never taken from the request body: the menu item's current price is snapshotted.
- Duplicate submission protection through an optional `idempotency_key` (unique index).
- References are non-sequential (`CAT-YYYYMMDD-XXXXXXXXXXXX`); a 48-character access token is
  returned once and only its SHA-256 hash is stored.
- Staff actions: review, clarification request, decline, cancel (before preparation), internal
  notes, staff assignment, customer linking. Each records a `catering_request_events` row and an
  admin audit entry.
- Internal notes are excluded from customer and public payloads (tested).

## 6. Quotation and revision workflow

- Quotations are ordinary `quotation` documents created through `CommercialDocumentService`, linked
  by `catering_request_id` and numbered with `catering_revision`.
- Lines come from the request snapshot or staff overrides; catalogue prices always win on the
  server. Delivery adds a line priced from the selected zone's existing `delivery_fee`; collection
  adds none.
- A draft is edited in place. Issuing freezes amounts in the document history snapshot. Revising an
  issued quotation cancels the superseded document (audited) and creates the next revision. An
  accepted quotation cannot be revised.
- Customer approval uses the existing `customerTransition` path; on acceptance the request moves to
  `awaiting_payment`. Staff then promote/issue the invoice (`promoteQuotation` + `issue`) and
  configure the schedule.

## 7. Customer and organisation approval behaviour

- Personal requests: only the owning customer can read/approve (access resolved by `customer_id`).
- Organisation requests: `documents.accept` is required; a manager (documents.view only) is refused
  and the owner can approve (tested). Cross-organisation access returns 404 (tested).
- Approval records the quotation id/revision, timestamp and optional comment in the request history.
- Duplicate approval is rejected (tested). Expired quotations are marked `expired` and rejected;
  expiry is committed even though the approval is refused (tested). Superseded (cancelled)
  quotations cannot be approved (tested).

## 8. Deposit and payment-schedule implementation

- Uses `CommercialDocumentScheduleService` on the catering invoice. Supported: fixed amount deposit,
  percentage deposit, full payment (single balance row), partial instalments, multiple milestones,
  due dates.
- No universal deposit percentage is imposed. A schedule must sum exactly to the invoice total, so a
  deposit can never exceed the outstanding amount (tested: 1300 against 1200 → 409).
- Money: database `decimal(14,2)`; arithmetic in integer minor units via
  `PaymentAllocationService::toMinorUnits/formatMinorUnits`. Currency GHS. This matches the
  established financial approach in this application (the "integer minor-unit" rule is applied in
  computation, not by changing the accepted column types).

## 9. Payment verification evidence

- Confirmation readiness is derived from `PaymentAllocationService::invoiceOutstandingMinor`
  (verified allocations minus reversals plus applied credit). Nothing is written to the schedule or
  invoice when money arrives.
- Tests prove:
  - a verified, allocated receipt settles the deposit and unlocks confirmation;
  - a `pending` payment cannot be allocated;
  - a `succeeded` but unallocated payment (a forged/unsupported browser success) does not change the
    settled amount or unlock confirmation;
  - a `failed` payment cannot be allocated;
  - a 300 allocation against a 500 deposit leaves the request unready.
- No live gateway transaction was initiated. Provider webhook/idempotency behaviour was not
  re-tested here because Phase 12 did not modify `PaymentController`, `GatewayPaymentService` or the
  webhook routes; the existing Stage 4 suites remain green (see §15).

## 10. Order confirmation rules

`CateringOrderService::confirm` requires, inside a transaction with row locks:

1. request status `awaiting_payment`;
2. quotation status `accepted`;
3. invoice exists and is `issued`;
4. settled amount ≥ the required confirmation amount (first scheduled deposit/milestone, else the
   full total);
5. no existing linked order.

It then creates one `orders` row (type `delivery` or `pickup`, totals from the invoice, snapshot
order items), an `OrderStatusHistory` entry, a `catering_order_details` row at
`production_planning`, and moves the request to `confirmed`. Repeated confirmation returns 409.

## 11. Production planning and fulfilment

- `GET /api/v1/admin/catering/production` lists confirmed/in-progress catering orders with event,
  customer/organisation, date, service time, guests, items and instructions, fulfilment method,
  stage, assignee and allowed next stages.
- Staff can save internal preparation/dispatch notes and assign an active staff member.
- Stage map: `production_planning → scheduled_for_preparation → preparing → quality_check → packed →
  ready_for_collection | ready_for_dispatch → dispatched → delivered | collected → completed`;
  cancellation only before preparation.
- Each stage is validated against the map, mirrored into the existing order status where a legal
  transition exists, and recorded. Invalid transitions return 409 (tested).
- Ingredient-level stock validation is unavailable in this application; feasibility is a staff
  decision recorded on the request. No stock availability is claimed.

## 12. Delivery and collection integration

- Delivery reuses the selected `DeliveryZone` and its existing `delivery_fee` as a quotation line;
  the confirmed order stores the zone and venue address. Dispatch/delivery stages are delivery-only.
- Collection charges no delivery fee, creates no delivery job, and uses the collection stages;
  a collection order cannot be dispatched (tested).
- No new delivery pricing, distance calculation, service area or transport charge was invented.

## 13. Customer tracking and notifications

- Public: `/catering/track` looks up by reference + email and shows status, items, quotation,
  schedule and fulfilment progress, with an account-claim form for approval.
- Signed-in: `/account/catering` and `/account/catering/{reference}` show the same plus approve /
  decline actions and a link to the existing deposit page for payment.
- Notifications are in-app status and history only. Existing mail/SMS infrastructure was not wired
  to catering events and no new provider was introduced. Email/SMS status updates remain an owner
  decision.

## 14. RBAC and authorization tests

- Routes use `permission:catering.*` with the existing middleware; every admin action is gated.
- Tested: staff without `catering.fulfilment.manage` receives 403 when advancing a stage; a manager
  without organisation `documents.accept` receives 404 on approval; another customer and another
  organisation's representative receive 404.
- No permission was granted to make a test pass; grants follow the permission migration.

## 15. Backend test results

- Catering suites: `php artisan test --filter=Catering` → **38 tests, 190 assertions, exit 0**
  (PHPUnit reports warnings only; the warning is the environment's `file_get_contents(.env)` notice,
  which also appears on untouched existing suites).
- Full backend suite: `php artisan test` → **exit 0, 3,424 assertions, no failures** (607 warnings of
  the same environmental kind). Run with the sandbox `APP_KEY` exported from
  `/var/lib/base44/app.key`, because `docker compose exec` does not inherit the entrypoint's export.

## 16. Frontend test and build results

- `npm run build` (tsc + Vite + postbuild) → **success**, catering pages emitted as lazy chunks.
- `npm run lint` (oxlint) → **0 errors, 67 warnings**. The warnings are the repository's existing
  `react(set-state-in-effect)` pattern, present across existing pages.

## 17. MySQL test results and limitations

- The additive migrations were applied successfully to the sandbox MySQL 8.4 database.
- The automated suite runs on in-memory SQLite (the established fast strategy). A MySQL concurrency
  run was **not** performed: no disposable `special_delicacies_*_test` MySQL database was available,
  and `Tests\TestCase` correctly refuses protected/non-disposable databases. SQLite results are not
  presented as MySQL financial-concurrency proof.

## 18. Regression results

The full existing suite (customer identity, organisations, commercial documents, schedules,
allocations, credit, refunds, credit notes, orders, delivery, RBAC, audit, public content) passed
with no failures after the Phase 12 changes.

## 19. Responsive and theme verification

- Public catering request page verified in the live preview: form renders, menu loads, quantity
  stepper updates the estimate (25 × GH₵120 = GH₵3000.00), submission returns a reference, and the
  secure reference + email lookup shows the request with its item and history.
- Mobile viewport (390px class): no horizontal overflow (`scrollWidth - clientWidth = 0`), stacked
  layout and bottom navigation intact.
- Dark mode applied through the app's own theme control and captured; the page uses the shared
  `--color-*` tokens in both modes.
- Customer and admin catering screens are behind sign-in; the preview was signed out, so they are
  **not automatically verified** visually. Their APIs are covered by the feature tests.

## 20. Known defects and limitations

- Customer and admin catering screens were not visually verified while signed in (no session).
- No MySQL concurrency test was run (see §17).
- No email/SMS notification on catering status changes.
- `catering_min_lead_days` defaults to `0` and is not exposed in the admin settings UI yet.
- Cancellation is limited to the planning stages because the existing order transition rules do not
  allow cancelling an order once preparation has started.

## 21. Missing business rules or owner decisions

| # | Decision | Current behaviour |
| --- | --- | --- |
| 1 | Minimum catering lead time | Configurable setting `catering_min_lead_days`, default `0`; owner should set the real policy. |
| 2 | Guest quotation approval | Requires claiming a customer account so contact/identity verification is real. Confirm if an email-link approval is preferred. |
| 3 | Maximum guests / quantities | Only non-negative sanity bounds; no operational maxima invented. |
| 4 | Ingredient stock validation | Not available; feasibility is a staff decision. |
| 5 | Catering email/SMS notifications | In-app only; existing providers untouched. |

## 22. Protected database confirmation

The protected application database `special_delicacies_db` was not accessed, migrated, reset,
truncated or seeded by this work. Automated tests ran on in-memory SQLite; the sandbox MySQL
database received only the additive Phase 12 migrations. Verification data created in the sandbox
preview (one catering request, one temporary menu category and two items) was deleted afterwards;
the sandbox now has zero catering requests and an empty menu, as before.

## 23. Stage boundary confirmation

Phase 13, Phase 14 and Phase 15 were not started. No recurring meal programme, school meal
management, table/venue reservation, new payment provider, new ledger or parallel quotation/invoice
system was introduced.

---

## Requirement classification

| Requirement | Status |
| --- | --- |
| 4. Guest / customer / organisation request creation, references, secure follow-up | IMPLEMENTED AND VERIFIED (API tests; public UI flow verified) |
| 4. Guest identity verification before financial exposure | IMPLEMENTED AND VERIFIED (claim flow + fully-verified gate; tests) |
| 5. Event/bulk request form and server validation | IMPLEMENTED AND VERIFIED (tests; public UI verified) |
| 5. Authoritative server pricing / availability | IMPLEMENTED AND VERIFIED (tests) |
| 6. Staff request management, notes, assignment, clarification, decline, history | IMPLEMENTED AND VERIFIED (API tests; admin UI not visually verified) |
| 7. Quotation creation, snapshots, revisions | IMPLEMENTED AND VERIFIED (tests) |
| 7.2 Customer/organisation approval and decline | IMPLEMENTED AND VERIFIED (tests; customer UI not visually verified) |
| 8. Configurable deposits / schedules / multiple milestones | IMPLEMENTED AND VERIFIED (tests) |
| 8.1 Payment initiation and verification | PARTIALLY IMPLEMENTED — settlement is derived from the existing verified allocation path; no new initiation flow was added. Verified by allocation tests; no live gateway run. |
| 8.2 Order confirmation rule | IMPLEMENTED AND VERIFIED (tests) |
| 9. Catering lifecycle mapped to existing orders | IMPLEMENTED AND VERIFIED (tests) |
| 10. Production planning board | IMPLEMENTED AND VERIFIED (API tests; admin UI not visually verified) |
| 11. Delivery and collection integration | IMPLEMENTED AND VERIFIED (tests for fee, dispatch, collection) |
| 12. Customer tracking | IMPLEMENTED AND VERIFIED (public tracking UI verified; signed-in pages not visually verified) |
| 12. Notifications | IMPLEMENTED BUT NOT VERIFIED — in-app only; email/SMS not wired |
| 13. Administration and reporting summary | IMPLEMENTED AND VERIFIED (API test); verified-revenue uses allocations + credit only |
| 14. RBAC and security | IMPLEMENTED AND VERIFIED (tests) |
| 15. Additive migrations | IMPLEMENTED AND VERIFIED (MySQL 8.4 sandbox migration; SQLite suite) |
| 16. Design system, responsive, theme | IMPLEMENTED AND VERIFIED for the public pages (mobile + dark captured); customer/admin pages use the same tokens but were not visually verified |
| 17. Tests | IMPLEMENTED — 38 catering tests pass; full regression suite passes |
| 18–20. Design and report documents | IMPLEMENTED |
| 21. MySQL concurrency proof | BLOCKED — no disposable MySQL test database available |
| 22. Protected database untouched | CONFIRMED |
| 23. Phases 13–15 | CONFIRMED NOT STARTED |
