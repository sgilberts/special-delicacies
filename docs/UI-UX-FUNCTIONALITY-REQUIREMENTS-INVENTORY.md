# UI/UX Functionality Requirements Inventory

**Purpose.** This inventory records what the approved project documentation says every module
must do, so the redesigned frontend can be traced against it. It was built by reading the
`docs/` folder (index, operating guides, phase designs/implementation reports, acceptance
reports, owner-decision registers, permission matrices) before any code was inspected.

**Authority order used** (highest first):

1. Approved owner decisions — `STAGE-4C-OWNER-DECISION-REGISTER.md`,
   `STAGE-4D-OWNER-DECISION-REGISTER.md`, `PHASE-20-OWNER-DECISIONS.md`,
   `PHASE-22-OWNER-DECISIONS.md`, `PHASE-24-OWNER-DECISIONS.md`,
   `PHASE-25-OWNER-DECISIONS.md`, `PHASE-26-OWNER-DECISIONS.md`,
   `PHASE-27-OWNER-DECISIONS.md`, `PHASE-15-RESERVATION-BUSINESS-POLICY-DECISIONS.md`.
2. Accepted phase requirements / acceptance criteria — the `*-TEST-AND-ACCEPTANCE-REPORT.md`,
   `*-IMPLEMENTATION-REPORT.md` and `*-COMPLETION-REPORT.md` files.
3. Approved design/implementation plans — the `*-DESIGN.md` / `*-IMPLEMENTATION-PLAN.md` files.
4. Actual implementation and verified behaviour — `backend/routes/api.php`,
   controllers, Form Requests, policies, and the running application.
5. Historical material — earlier phase documents, used for context only.

`docs/README.md` explicitly states that `PHASE-*.md` files "preserve decisions and implementation
details from their original development phase. Some phase statements predate later updates. Use
the current operating documents and `php artisan route:list --path=api` as the source of truth for
the present system behavior." `docs/ARCHITECTURE.md` is an early document (it still lists Phases
5–11 as "Planned"), so its status table is superseded by the later phase reports and by the
implemented route list.

---

## 1. Public website and storefront

| Phase | Module | Feature | Intended behaviour | User type | Required permissions | Expected frontend interaction | Backend/API dependency | Validation rules | Business constraints | Acceptance criteria | Source documentation |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 3, 9 | Public site | Homepage content | Restaurant name, hero title/subtitle/announcement, about story/mission, opening hours, address come from the database, not from hardcoded copy | Public | none | Page renders saved content; hero carousel uses saved hero gallery items | `GET /api/v1/content` | n/a (read) | Public content is DB-authoritative | Content edits in Admin → Content appear on the public home page after refresh | `FEATURES-AND-OPERATIONS.md` §Saved website content and media; `docs/README.md` |
| 4 | Public site | Menu browsing | Active categories and available items with GH₵ prices from the database | Public | none | Browse categories, open item detail, see price/description/availability | `GET /api/v1/menu` | Only available items orderable | Prices are server-authoritative | Menu shows DB categories/items and prices | `PHASE-4-MENU-MANAGEMENT.md`; `FEATURES-AND-OPERATIONS.md` |
| 3 | Public site | Branding | Saved logo/favicon used by public header/footer and applied to the document icon | Public | none | Logo visible; browser tab icon updated after content load | `GET /api/v1/content`; `POST /api/v1/admin/content/logo`, `/favicon` | JPEG/PNG/JPG/WebP/SVG ≤2 MB (logo); ICO/PNG/SVG ≤1 MB (favicon) | Uploads on Laravel public disk (`/storage/...`) | Logo and favicon appear on home page and ordering pages | `FEATURES-AND-OPERATIONS.md` |
| 3, 9 | Public site | Gallery / Moments & Flavours | Published gallery items, hero selection and captions | Public | none | Browse gallery, open item | `GET /api/v1/content` | n/a | Published items only | Gallery renders saved items | `FEATURES-AND-OPERATIONS.md` |
| 3 | Public site | Contact | Visitor message reaches the restaurant | Public | none | Submit name/email/phone/subject/message | `POST /api/v1/contact` | Required fields, valid email | Throttled | Submission succeeds and is stored | `API-DOCUMENTATION.md` |

## 2. Ordering, QR dine-in and delivery

| Phase | Module | Feature | Intended behaviour | User type | Required permissions | Expected frontend interaction | Backend/API dependency | Validation rules | Business constraints | Acceptance criteria | Source documentation |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 5, 6 | QR dine-in | Table QR resolution | QR printouts point at `/table/?token=<64-char token>`; the frontend resolves the token to the active table | Public | none | Open QR link, see table + area, browse menu | `GET /api/v1/table-lookup/{token}` | Token size 64; revoked/inactive table rejected | Raw token never stored server-side (SHA-256 hash only) | Valid token shows the real table; invalid token shows an error | `FEATURES-AND-OPERATIONS.md` §Table QR ordering; `ARCHITECTURE.md` §8 |
| 6 | QR dine-in | Place dine-in order | Order created with the QR token; backend derives the table, validates items/quantities/prices | Public | none | Add items, submit order, receive order number | `POST /api/v1/orders` (`order_type=dine_in`, `qr_token`, `items[]`) | `qr_token` nullable size 64; `restaurant_table_id` required_if dine_in; `payment_method` in `cash,gateway`; `items.*.menu_item_id` exists | Zero frontend price trust; snapshots frozen | Order appears in kitchen queue and tracking | `CreateOrderRequest.php`; `FEATURES-AND-OPERATIONS.md` |
| 6 | QR dine-in | Online payment option | When a default gateway is enabled the guest may pay online and is redirected to provider checkout | Public | none | Choose "pay online", give email, redirect | `GET /api/v1/payment-options`; `POST /api/v1/orders` returns `payment_checkout_url` | `customer_email` required_if gateway | Order not prepared until payment verified | Redirect occurs; return lands on payment result | `FEATURES-AND-OPERATIONS.md` §Online payments |
| 8 | Delivery | Zone-based checkout | Active delivery zones offered with server-calculated fee | Public | none | Select zone, address, fee inclusion, submit | `GET /api/v1/delivery-zones`; `POST /api/v1/orders` | `delivery_zone_id` required_if delivery; `delivery_address` required; `delivery_fee_payment_method` in `online,cash_on_delivery` | Delivery food order must be paid online (`payment_method=gateway`) | Cash-on-delivery fee option and online food payment both work | `FEATURES-AND-OPERATIONS.md` §Home delivery; `CreateOrderRequest.php` |
| 8, 18 | Delivery | Confirmation and tracking | Customer sees the order number and can track status | Public | none | Confirmation screen, track order by number | `GET /api/v1/orders/track/{orderNumber}` | n/a | Tracking is read-only | Confirmation links to tracking; tracking shows status history | `PAYMENT-RESULT-AND-ORDER-TRACKING.md` |
| 16 | Payments | Payment result | Server verifies the provider reference; success/failure/cancel states are truthful | Public | none | Return from provider, see verified status, retry or track | `GET /api/v1/payments/verify/{reference}` | Throttled | Never report success without verification | Paid, pending, cancelled and unknown states all render | `PAYMENT-RESULT-AND-ORDER-TRACKING.md`; `FEATURES-AND-OPERATIONS.md` |

## 3. Reservations, catering, quotations and invoices

| Phase | Module | Feature | Intended behaviour | User type | Required permissions | Expected frontend interaction | Backend/API dependency | Validation rules | Business constraints | Acceptance criteria | Source documentation |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 15 | Reservations | Public booking | Categories, seating areas and availability drive a hold-based booking | Public | none | Pick category/area/date/party, submit, receive reference | `GET /api/v1/reservations/config`, `/availability`; `POST /api/v1/reservations` | Capacity/policy rules | Holds expire via scheduler | Booking created; status page shows it | `PHASE-15-RESERVATIONS-AND-VENUE-BOOKING-COMPLETION-REPORT.md` |
| 15 | Reservations | Status and cancellation | Reference lookup, deposit initiation, customer cancellation | Public / customer | none / customer session | Look up reference, view detail, cancel | `GET /api/v1/reservations/{reference}`; `POST .../cancel`, `.../deposit` | Cancellation policy | Deposit rules per policy register | Status page reflects state changes | `PHASE-15-RESERVATION-BUSINESS-POLICY-DECISIONS.md` |
| 15 | Reservations | Admin management | Staff manage categories, areas, reservations and statuses | Staff | `reservations.*` | List/filter, change status, edit | `/api/v1/admin/reservations*`, `/seating-areas*`, `/reservation-categories*` | Status transitions | Audit history kept | Admin changes persist and appear in history | `PHASE-15-...-COMPLETION-REPORT.md` |
| 12 | Catering | Public request | Visitor submits an event request; reference returned | Public | none | Fill event form, submit, track | `POST /api/v1/catering/requests`; `GET /api/v1/catering/options`; `POST /api/v1/catering/lookup` | Required event fields | Quotation/approval flow follows | Request stored and trackable | `PHASE-12-EVENT-CATERING-AND-BULK-ORDERS-IMPLEMENTATION-REPORT.md` |
| 12 | Catering | Admin fulfilment | Review, clarify, approve, invoice and produce catering orders | Staff | `catering.*` | Detail drawer, clarify, cancel, production view | `/api/v1/admin/catering*` | Status rules | Invoice linkage | Status transitions recorded | `PHASE-12-VERIFICATION-REPORT.md` |
| 16 | Commercial documents | Quotations and invoices | Issue quotations, convert to invoices, track balances | Staff | `commercial_documents.view/manage` | Create, send, view, download | `/api/v1/admin/commercial-documents*` | Amount/date rules | Financial snapshots | Document lifecycle works end to end | `PHASE-16-QUOTATIONS-INVOICING-AND-ADVANCED-PAYMENTS-COMPLETION-REPORT.md` |
| 16 | Commercial documents | Customer documents | Customers view their quotations/invoices and pay them | Customer | customer session | List, open detail, pay | `/api/v1/customer/commercial-documents*` | Ownership scoping | Read-only for customers | Customer sees only their documents | `PHASE-16-...-COMPLETION-REPORT.md` |

## 4. Customer identity, organisations, deposits and credit

| Phase | Module | Feature | Intended behaviour | User type | Required permissions | Expected frontend interaction | Backend/API dependency | Validation rules | Business constraints | Acceptance criteria | Source documentation |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 11B5 | Identity | Registration and login | Email-or-phone customer login, both-contact verification gate | Customer | none | Register, verify email and phone, log in, log out | `/api/v1/auth/*`, `/auth/verification/*` | Unique email/phone; OTP rules | Verified contacts gate protected features | Login works; unverified users are gated | `STAGE-4B-AUTHENTICATED-BROWSER-ACCEPTANCE-REPORT.md` |
| 11B5 | Identity | Password recovery | Staff and customer reset via email or phone OTP | Public | none | Request reset, submit code and new password | `/api/v1/auth/password/forgot`, `/password/phone/forgot`, `/password/reset`, `/password/phone/reset` | OTP cooldown | No account enumeration | Reset completes for a real account | `STAGE-4B-AUTHENTICATED-BROWSER-ACCEPTANCE-REPORT.md` |
| 11B5 | Organisations | Membership | Organisation representatives see their organisation, members and contracts | Customer | membership role | List organisations, open detail, view contracts | `/api/v1/customer/organisations*` | Membership scoping | Role-scoped access | Members see only their organisation | `PHASE-11B5-CUSTOMER-IDENTITY-ORGANISATION-FOUNDATION-REPORT.md` |
| 4B | Deposits | Customer deposit | Customer initiates a deposit, provider returns, server verifies, credit is posted | Customer | customer session | Start deposit, return page, see history and credit | `/api/v1/customer/deposits*` | Amount > 0 | Server-side verification only | Credit ledger updated only after verification | `STAGE-4B-DEPOSITS-AND-CREDIT-ACCEPTANCE-REPORT.md` |
| 4B | Deposits | Staff deposit | Staff record a pending deposit; independent verification confirms it | Staff | `financials.deposits.*` | Record, verify, view audit | `/api/v1/admin/deposits*` | Independent verifier | Two-person control | Confirmed credit entry with audit trail | `STAGE-4B-DEPOSITS-AND-CREDIT-ACCEPTANCE-REPORT.md` |
| 4B | Credit | Customer credit | Credit balance, history and allocation to invoices | Customer / staff | customer session / `financials.*` | View balance and ledger | `/api/v1/customer/credit`, `/api/v1/admin/customer-credit*` | Ledger invariants | Credit is not cash | Ledger balances reconcile | `STAGE-4B-DEPOSITS-AND-CREDIT-ACCEPTANCE-REPORT.md` |

## 5. Payments, allocation, refunds and financial management

| Phase | Module | Feature | Intended behaviour | User type | Required permissions | Expected frontend interaction | Backend/API dependency | Validation rules | Business constraints | Acceptance criteria | Source documentation |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 16 | Payments | Allocation | A verified receipt's balance is allocated to invoices; invoice balances update | Staff | `financials.allocations.*` | Select receipt, allocate, view history | `/api/v1/admin/payment-allocations*` | Cannot exceed available balance | Immutable allocation history | Invoice balance reduces; history recorded | `PHASE-16-...-COMPLETION-REPORT.md` |
| 4C | Refunds | Refund workflow | Refund request → independent verification → provider refund or manual settlement | Staff | `refunds.*` | Request, verify, view status | `/api/v1/admin/refunds*` | D1–D13 rules | Two-person control; provider capability | Status transitions recorded with audit | `STAGE-4C-IMPLEMENTATION-AND-ACCEPTANCE-REPORT.md` |
| 4C | Credit notes | Credit notes | Issue credit notes linked to refunds/orders per D10 | Staff | `credit_notes.*` | Create, view, apply | `/api/v1/admin/credit-notes*` | Linkage rules | Immutable once issued | Credit note affects customer credit correctly | `STAGE-4C-OWNER-DECISION-REGISTER.md` |
| 4C | Credit reversals | Reversal | Reverse a credit entry with authorization and audit | Staff | `financials.credit.reverse` | Reverse with reason | `/api/v1/admin/credit-reversals*` | Authorization | Audit trail | Reversal recorded, balances corrected | `STAGE-4C-...-ACCEPTANCE-REPORT.md` |
| 4D, 25 | Financial management | Dashboard and reports | Financial position, receivables, payables, categories, cost centres, operational summary using authoritative calculations | Staff | `financials.*` | Dashboards, filters, drill-down, export | `/api/v1/admin/financials*`, `/finance/*`, `/reports/*` | Date basis and inclusion rules | Calculations are backend-authoritative | Figures match metric register; exports work | `STAGE-4D-FINANCIAL-METRICS-REGISTER.md`; `PHASE-25-FINANCIAL-MANAGEMENT-GUIDE.md` |
| 25 | Credit limits | Exposure control | Approved credit ceilings with independent approval | Staff | `financials.credit_limits.*` | Set/approve limits | `/api/v1/admin/finance/customer-credit-limits*` | Approval separation | Prepaid credit stays separate | Limit changes audited | `PHASE-25-CREDIT-LIMITS-AND-APPROVALS-GUIDE.md` |
| 25 | Reconciliation | Reconciliation | Record and reconcile provider settlements against receipts | Staff | `financials.reconciliation.*` | Import/match/except | `/api/v1/admin/finance/reconciliation*` | Match rules | Exceptions surfaced | Reconciled totals agree | `PHASE-25-RECONCILIATION-GUIDE.md` |

## 6. CRM, loyalty and marketing

| Phase | Module | Feature | Intended behaviour | User type | Required permissions | Expected frontend interaction | Backend/API dependency | Validation rules | Business constraints | Acceptance criteria | Source documentation |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 9 | Customers | Customer management | List/search/filter, create, edit, archive/restore, detail with financials | Staff | `customers.view/create/update/archive/restore/view_financials` | Table, filters, detail modal, form modal | `/api/v1/admin/customers*` | Required name/phone; unique contacts | Financial data hidden without `customers.view_financials` | CRUD + archive/restore work; financials gated | `CUSTOMER-MANAGEMENT.md` |
| 20 | CRM | Segments and activity | Segmentation, activity feed, consent state | Staff | `customers.view` | Segment strip, activity timeline | `/api/v1/admin/crm*` | n/a | Consent respected | Segments and activity render | `PHASE-20-API.md` |
| 20 | Loyalty | Earning and redemption | Points earned per approved rules; reversed on confirmed refunds; expiry | Customer / staff | `loyalty.*` | Balance, history, rewards | `/api/v1/customer/loyalty*`, `/admin/loyalty*` | L1–L11 rules | Reward catalogue may be disabled | Ledger consistent with refunds | `PHASE-20-LOYALTY-RULES.md` |
| 20 | Marketing | Vouchers and campaigns | Voucher lifecycle and campaign send with consent | Staff | `marketing.*` | Create/send/view | `/api/v1/admin/vouchers*`, `/admin/marketing*` | V1–V7, M1–M6 | Consent gating | Campaign sends to consented recipients only | `PHASE-20-OWNER-DECISIONS.md` |
| 20 | Marketing | Customer consent | Customer controls marketing consent per channel | Customer | customer session | Toggle channels | `/api/v1/customer/marketing-consent` | Channel rules | Withdrawal honoured | Preference persists | `PHASE-20-API.md` |

## 7. Inventory, procurement, recipes and production

| Phase | Module | Feature | Intended behaviour | User type | Required permissions | Expected frontend interaction | Backend/API dependency | Validation rules | Business constraints | Acceptance criteria | Source documentation |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 21 | Inventory | Stock catalogue | Items, categories, units, locations, batches, movements, counts | Staff | `inventory.view/manage` | CRUD, search, filters, tabs, movements, counts | `/api/v1/admin/inventory/*` | Unit/quantity rules | No negative stock | Catalogue and movements consistent | `PHASE-21-INVENTORY-PROCUREMENT.md` |
| 21 | Inventory | Stock operations | Receive, issue, transfer, adjust with audit | Staff | `inventory.operations.*` | Post movement with reason | `/api/v1/admin/inventory/movements*`, `/transfers*` | Direction/quantity rules | Movement ledger immutable | Balances update; ledger records | `PHASE-21-INVENTORY-PROCUREMENT.md` |
| 21 | Procurement | Requisitions and purchase orders | Requisition → approval → PO → goods receipt → supplier invoice | Staff | `procurement.*` | Create/approve/receive | `/api/v1/admin/procurement/*` | Status transitions | Approval separation | Full procurement chain works | `PHASE-21-INVENTORY-PROCUREMENT.md` |
| 21 | Suppliers | Supplier management | Supplier records, contacts, invoices, totals | Staff | `suppliers.*` | CRUD, detail, invoices | `/api/v1/admin/procurement/suppliers*` | Required fields | n/a | Supplier CRUD and invoices work | `PHASE-21-INVENTORY-PROCUREMENT.md` |
| 22 | Recipes | Recipe versions | Versioned recipes with ingredient quantities and wastage | Staff | `recipes.*` | Create/version/edit lines | `/api/v1/admin/recipes*` | Ingredient references | Versions immutable once used | Versions and lines persist | `PHASE-22-IMPLEMENTATION-PLAN.md` |
| 22 | Production | Requirements and issuing | Ingredient requirements from orders; production issuing to kitchen | Staff | `ingredient_requirements.*`, `production_ingredients.*` | Compute requirements, issue stock | `/api/v1/admin/recipes/ingredient-requirements*`, `/production-ingredient-issues*` | Stock availability | Issuing reduces stock | Requirements and issues reconcile | `PHASE-22-IMPLEMENTATION-PLAN.md` |
| 17 | Production | Production jobs and packaging | Production queue, jobs, packaging/labels | Staff | `production.*`, `production.packaging.*` | Create/advance jobs, print labels | `/api/v1/admin/production*` | Job state machine | Kitchen-led | Jobs progress and labels print | `PHASE-17-PRODUCTION-AND-FULFILMENT-DESIGN.md` |

## 8. Kitchen, delivery fleet and dispatch

| Phase | Module | Feature | Intended behaviour | User type | Required permissions | Expected frontend interaction | Backend/API dependency | Validation rules | Business constraints | Acceptance criteria | Source documentation |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 7, 23 | Kitchen | Kitchen display | Live queue of active tickets; advance preparing → ready | Kitchen staff | `kitchen.view`, `orders.prepare`, `orders.ready` | Real-time queue, status buttons | `/api/v1/admin/kitchen*`, `PATCH /orders/{id}/status` | Status transitions | Broadcast on change | Ticket moves through the queue live | `PHASE-23-KITCHEN-DISPLAY-AND-OPERATIONS-REPORT.md` |
| 7 | Floor | Waiter dashboard | Confirm dine-in/takeaway, mark served | Waiter | `orders.confirm/deliver/complete` | Queue, confirm, complete | `PATCH /api/v1/orders/{id}/status` | Transition rules | Cannot skip states | Orders progress correctly | `PHASE-6-CUSTOMER-DINE-IN-ORDERING.md` |
| 24 | Delivery | Dispatch centre | Assign riders, track milestones, handle exceptions | Staff | `delivery.dispatch.*` | Board, assign, advance | `/api/v1/delivery/orders*` | Assignment rules | One active job per order | Dispatch advances to delivered | `PHASE-24-DISPATCH-OPERATIONS-GUIDE.md` |
| 24 | Delivery | Fleet management | Riders, vehicles, availability | Staff | `fleet.*` | CRUD fleet | `/api/v1/admin/delivery/fleet*` | Required fields | n/a | Fleet CRUD works | `PHASE-24-FLEET-MANAGEMENT-GUIDE.md` |
| 24 | Delivery | Driver workspace | Driver accepts, collects, delivers, reports exceptions | Driver | driver role | Job list, action buttons | `/api/v1/driver/deliveries*` | Job state machine | Only assigned jobs | Driver completes a delivery | `PHASE-24-DRIVER-GUIDE.md` |
| 18 | Tracking | Customer tracking | Public tracking timeline from status history and milestones | Public | none | Track by order number | `GET /api/v1/orders/track/{orderNumber}` | n/a | Read-only | Timeline reflects statuses | `PHASE-18-TRACKING-NOTIFICATIONS-IMPLEMENTATION-REPORT.md` |

## 9. Contracts, recurring meals, schools and corporate accounts

| Phase | Module | Feature | Intended behaviour | User type | Required permissions | Expected frontend interaction | Backend/API dependency | Validation rules | Business constraints | Acceptance criteria | Source documentation |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 26 | Contracts | Service contracts | Draft → approval → activation; pricing and schedule | Staff | `contracts.*` | Create, approve, activate, view | `/api/v1/admin/contracts*` | Contract rules | Approval separation | Contract lifecycle works | `PHASE-26-CONTRACT-MANAGEMENT-GUIDE.md` |
| 26 | Recurring meals | Occurrence generation | Recurring plans generate occurrences; quantities confirmed; handed to orders | Staff | `contracts.recurring.*` | View calendar, confirm quantities, hand off | `/api/v1/admin/contracts/recurring*` | Generation rules | Idempotent generation | Occurrences produce orders | `PHASE-26-RECURRING-MEALS-GUIDE.md` |
| 14, 26 | Schools | School accounts | Students, meal groups, dietary requirements, weekly menus, orders | Customer (school) | school membership role | Manage students/dietary, order meals | `/api/v1/customer/organisations/{org}/school/*` | Dietary rules | Term-scoped | School can order with dietary data | `PHASE-14-SCHOOL-ACCOUNTS-MENUS-AND-DIETARY-MANAGEMENT-DESIGN.md`; `PHASE-26-SCHOOL-MEALS-GUIDE.md` |
| 26 | Corporate | Corporate meals | Weekly menus, corporate orders, billing | Customer (corporate) | organisation role | Browse weekly menu, place orders, view billing | `/api/v1/customer/organisations*`, `/corporate*` | Order cut-offs | Contract pricing | Corporate order placed and billed | `PHASE-26-CORPORATE-MEALS-GUIDE.md` |

## 10. Intelligence, audit, settings and real-time

| Phase | Module | Feature | Intended behaviour | User type | Required permissions | Expected frontend interaction | Backend/API dependency | Validation rules | Business constraints | Acceptance criteria | Source documentation |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 27 | Business intelligence | Forecasts and insights | Sales/production/ingredient forecasts, purchasing suggestions, menu planning, anomalies, assistant | Staff | `intelligence.*` | Dashboard, drill-down, export | `/api/v1/admin/intelligence/*` | Horizon rules | Reliability labels | Forecasts render with reliability and export | `PHASE-27-API.md`; `PHASE-27-FORECASTING-METHODS.md` |
| 9 | Administration | Staff and RBAC | Staff CRUD, role/permission management, protected super-admin | Admin | `staff.*`, `roles.manage` | Directory, forms, role editor | `/api/v1/admin/staff*`, `/admin/roles*` | Role protection | Super Admin intrinsically full; assigned roles undeletable | Staff and roles managed safely | `FEATURES-AND-OPERATIONS.md` §Staff profiles, roles |
| 9 | Administration | Settings and content | Restaurant settings, website content, gallery, logo/favicon | Admin | `settings.manage` | Forms, uploads | `/api/v1/admin/settings*`, `/admin/content*` | Upload limits | Branding drives public site | Settings persist and reach the public site | `FEATURES-AND-OPERATIONS.md` |
| 9 | Administration | Audit logs | Read-only audit history | Admin | `audit.view` | Filter and page | `GET /api/v1/admin/audit-logs` | n/a | Immutable | Log entries render with filters | `PHASE-9-ADMINISTRATION.md` |
| 7, 2 | Real-time | Reverb/Echo | Order, kitchen, delivery and chat events broadcast to subscribed channels | All authenticated | channel authorization | Live updates without polling | Reverb + `/broadcasting/auth` | Private channel auth | No polling replacement | Events arrive on the correct channels | `PHASE-2-CACHING-TRACKING-CHAT.md`; `broadcasting-deployment.md` |
| 2 | Support | Chat | Visitor/customer/staff conversations, attachments, typing, receipts | Public / customer / staff | chat permissions | Widget, inbox, thread | `/api/v1/chat/*`, `/api/v1/admin/chat/*` | Attachment rules | Privacy scoping | Messages and receipts work live | `PHASE-2-CACHING-TRACKING-CHAT.md` |

---

**Notes on scope.** The inventory covers every module present in the repository (verified against
`backend/app/Http/Controllers/Api/V1` and `php artisan route:list --path=api`), not only the modules
prominent in the current navigation. Where two documents disagree, the later owner-decision
register and the implemented route list were treated as authoritative, and the older document is
recorded as historical context.
