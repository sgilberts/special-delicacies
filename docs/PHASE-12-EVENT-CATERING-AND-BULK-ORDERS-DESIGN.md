# Phase 12 — Event Catering and Bulk Orders: Discovery and Technical Design

Status: design produced before implementation (P12.1).
Scope: one-off event catering and one-off bulk food orders only. Phase 13 (recurring
corporate meal programmes), Phase 14 (school meal management) and Phase 15 (table/venue
reservations) are out of scope and are not started.

---

## 1. Existing components inspected and reused

| Concern | Existing implementation | Phase 12 reuse |
| --- | --- | --- |
| Customer identity & verification | `App\Models\Customer`, `CustomerController`, `EnsureCustomerAccount`, `EnsureCustomerFullyVerified`, `AccountVerificationController` | Requests link to the existing `customers` table. Quotation/financial views stay behind `EnsureCustomerFullyVerified`. |
| Organisations | `Organisation`, `OrganisationMembership`, `OrganisationInvitation`, `OrganisationAuthorization`, `EnsureOrganisationPermission` | Organisation requests are authorised through the existing membership model. |
| Addresses | `CustomerAddress`, `CustomerAddressController` | Catering venue/address fields are captured on the request; customer addresses are not duplicated. |
| Menu & pricing | `MenuCategory`, `MenuItem`, `MenuController` (`GET /api/v1/menu`) | The request form selects real, available menu items. Laravel resolves authoritative prices; no frontend price is trusted. |
| Commercial documents | `CommercialDocument`, `CommercialDocumentLine`, `CommercialDocumentHistory`, `CommercialDocumentService`, `CommercialDocumentPresenter`, `CommercialDocumentAccess`, `Admin\CommercialDocumentController`, `CustomerCommercialDocumentController` | Catering quotations are ordinary `quotation` documents linked to a catering request; invoices are produced with the existing `promoteQuotation()`. No second quotation system. |
| Payment schedules | `CommercialDocumentPaymentSchedule`, `CommercialDocumentScheduleService` | Configurable deposits (fixed or percentage), instalments, balance and due dates use the existing schedule service. No universal deposit percentage. |
| Payments & allocations | `PaymentTransaction`, `PaymentAllocationService`, `PaymentTransactionService`, `DepositService`, `GatewayPaymentService` | Verified receipts and allocations remain the only source of "paid". No catering ledger, no duplicate payment rows. |
| Orders | `Order`, `OrderItem`, `OrderStatusHistory`, `OrderService`, `Order::VALID_TRANSITIONS` | A confirmed catering request creates one ordinary `Order` (type `pickup` or `delivery`) with snapshot items. Catering-only stages live in `catering_order_details`. |
| Delivery | `DeliveryZone`, `PublicDeliveryZoneController`, delivery fee columns on `orders` | Catering delivery reuses the selected zone and its existing fee; collection charges nothing and creates no delivery job. |
| RBAC | `Role`, `Permission`, `EnsureUserHasPermission` (`permission:` middleware), `RoleAndPermissionSeeder`, permission migrations | New narrowly scoped `catering.*` permissions, additive migration, enforced on every route. |
| Audit | `AdminAuditLog`, `AuditService`, `CommercialDocumentHistory`, `OrderStatusHistory` | Staff actions are recorded in `catering_request_events` and the admin audit log. |
| Real-time | `OrderTrackingUpdated` and other broadcast events, Reverb config | Catering uses in-app status; order status changes keep the existing order event behaviour. No new broadcaster. |
| Design system | Tailwind v4 tokens (`var(--color-*)`), `ThemeSelector`, light/dark/system provider, `components/ui` | New screens use the existing tokens, typography and responsive patterns only. |

## 2. Existing request/order architecture

- Public checkout: `POST /api/v1/orders` → `OrderService::createOrder()` (authoritative pricing, idempotency, snapshot items).
- Customer accounts: `Customer` is a Sanctum authenticatable; staff are `User`. Middleware separates the two.
- Commercial documents are customer/organisation scoped, with an append-only `commercial_document_histories` trail and an issued-amount snapshot.
- Invoices are paid through verified `PaymentTransaction` receipts that are allocated to the invoice by `PaymentAllocationService`; paid state is always derived, never stored on the invoice or schedule.

## 3. Quotation and invoice integration

- A catering quotation is a `commercial_documents` row of type `quotation`, with a new nullable `catering_request_id` link and `catering_revision` counter.
- Lines are created through `CommercialDocumentService::create()` so server pricing, line snapshots, totals, discounts and taxes follow the accepted rules.
- A delivery charge is an explicit free-text line (unit price from the selected zone's existing `delivery_fee`). Collection has no such line.
- Customer acceptance uses the existing `customerTransition()` path (status `issued` → `accepted`, expired/obsolete versions rejected).
- On acceptance the quotation is promoted with the existing `promoteQuotation()` into a draft invoice (`related_document_id` points back). Staff issue the invoice and configure its payment schedule.
- Revision: an issued quotation is never edited. `revise` cancels the superseded document (status `cancelled`, audited) and creates a new quotation with `catering_revision + 1`. Accepted quotations cannot be revised, so an approved financial commitment is never silently overwritten.

## 4. Payment-schedule integration

- Deposit configuration uses `PUT /api/v1/admin/commercial-documents/{invoice}/payment-schedule` (`CommercialDocumentScheduleService`).
- Supported arrangements: fixed amount deposit, percentage deposit, full payment (single balance row equal to total), partial instalments, multiple milestones with due dates.
- The deposit can never exceed the outstanding document amount: the existing service rejects any schedule whose rows do not sum exactly to the invoice total.
- Money: database `decimal(14,2)` with all arithmetic performed in integer minor units (`PaymentAllocationService::toMinorUnits/formatMinorUnits`), matching the established financial approach. Currency is GHS throughout.

## 5. Customer and organisation access

- Guest: submit without an account. The response returns a non-sequential reference (`CAT-YYYYMMDD-XXXXXXXXXXXX`) and a one-time access token (only its SHA-256 hash is stored). Follow-up requires reference + matching contact email; quotation approval requires claiming a customer account so identity/contact verification is real.
- Registered customer: request stored with `customer_id`; visible only in that customer's account.
- Organisation: `organisation_id` and `submitted_by_customer_id` are resolved from the authenticated customer's active membership; `orders.place` is required to submit and `orders.view` to read, matching the existing organisation order permissions. Cross-organisation access is impossible because scope is derived from membership, never from a client-supplied id.
- Guests can claim a request (`POST /api/v1/catering/requests/{reference}/claim`) with reference + contact email + password; this creates a normal `Customer` (same rules as registration) and links the request.

## 6. Required schema changes (all additive)

1. `2026_11_30_100001_create_catering_requests_tables.php`
   - `catering_requests`: reference (unique), access token hash, request type, lifecycle status, customer/organisation/submitter, event details, fulfilment method + zone, contact details, internal notes, assignment, decline/clarification, links to quotation/invoice/order, lifecycle timestamps.
   - `catering_request_items`: request line snapshots (menu item, description, unit price, quantity, notes, position).
   - `catering_request_events`: append-only request history (actor type/id, action, from/to status, metadata).
2. `2026_11_30_100002_add_catering_links_to_documents_and_orders.php`
   - `commercial_documents.catering_request_id` (nullable FK) + `catering_revision` (default 1).
   - `orders.catering_request_id` (nullable FK).
   - FK constraints for `catering_requests.quotation_id`, `invoice_id`, `order_id`.
3. `2026_11_30_100003_create_catering_order_details_table.php`
   - One row per confirmed catering order: catering stage, assigned staff, internal preparation notes, quality-check/packing/dispatch/delivery timestamps and actors, cancellation reason.
4. `2026_11_30_100004_add_catering_permissions.php`
   - `catering.requests.view`, `catering.requests.manage`, `catering.quotations.manage`, `catering.orders.view`, `catering.orders.confirm`, `catering.production.view`, `catering.production.manage`, `catering.fulfilment.manage`, `catering.reports.view`.

No existing table is dropped or rewritten; existing rows keep NULL catering links.

## 7. Catering lifecycle mapping

Request statuses (stored on `catering_requests.status`):

`received → under_review → (awaiting_clarification) → quotation_preparation → quotation_issued → awaiting_payment → confirmed → in_progress → completed`
with `declined` and `cancelled` as terminal states.

Operational stages (stored on `catering_order_details.stage`, mirrored into the existing order status where a valid transition exists):

| Catering stage | Existing `orders.status` |
| --- | --- |
| production_planning | confirmed |
| scheduled_for_preparation | confirmed |
| preparing | preparing |
| quality_check | preparing |
| packed | ready |
| ready_for_collection / ready_for_dispatch | ready |
| dispatched (delivery) | out_for_delivery |
| delivered | delivered |
| collected | completed |
| completed | completed |
| cancelled | cancelled |

Invalid transitions are rejected by `CateringFulfilmentService`; every transition is authorised, validated and recorded.

## 8. Permissions

Narrow `catering.*` permissions (above). Seeded to `admin`/`super-admin`; production/fulfilment additionally to `kitchen-staff`; fulfilment additionally to `delivery-staff`. No permission is granted merely to make a test pass.

## 9. Production and fulfilment design

- `GET /api/v1/admin/catering/production` returns confirmed orders with event, customer/organisation, date, service time, guest count, item quantities, instructions, fulfilment method, current stage and assignee.
- Staff can set internal preparation notes, assign an existing staff user, and advance stages (quality check, packing, dispatch, delivery, collection, completion, authorised cancellation).
- Ingredient-level stock validation is not available in this application; production feasibility is a staff decision recorded on the request. This limitation is reported.

## 10. Missing business rules / owner decisions

1. **Minimum catering lead time** — no existing setting. Added a configurable `catering_min_lead_days` restaurant setting, default `0` (no invented value). The owner should set the real policy.
2. **Guest quotation approval** — requires claiming a customer account so identity/contact verification is genuine. Confirm if guests must instead approve by email link.
3. **Maximum guests/quantities** — no existing limits. Only non-negative sanity bounds are enforced; the owner should set operational maxima if needed.
4. **Ingredient stock** — no inventory module; stock availability cannot be claimed.
5. **Notification channels** — existing mail/SMS infrastructure is left untouched; catering exposes in-app status and history. No new provider is introduced.

## 11. Test strategy

Feature tests on in-memory SQLite (the established fast suite), with MySQL compatibility limited to the existing optional disposable-database path:

- `CateringRequestTest` — guest/customer/organisation submission, validation, availability, duplicates, secure lookup, cross-customer/organisation denial.
- `CateringQuotationTest` — server pricing, snapshots, revision, approval/decline, expiry, obsolete-version rejection, organisation permission, duplicate approval.
- `CateringPaymentAndConfirmationTest` — fixed/percentage/full schedules, deposit > outstanding rejection, confirmation gating on verified allocation, forged success and duplicate webhook behaviour via the existing payment path.
- `CateringFulfilmentTest` — confirmation, production planning, stage transitions, quality/packing/dispatch/collection/completion, invalid transition, unauthorised staff.

The protected `special_delicacies_db` database is never used by tests; the suite guard refuses protected names.

## 12. Implementation sequence

P12.2 request workflow → P12.3 quotation workflow → P12.4 deposits/payments → P12.5 confirmation/production → P12.6 delivery/collection/tracking → P12.7 admin, reports, tests, responsive verification.
