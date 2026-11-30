# PHASE 11B.6 — COMMERCIAL DOCUMENTS, FINANCIAL ARCHITECTURE AND INTEGRATION DECISIONS

**Workstreams C and D — Gate G3 Completion Report**
**Branch:** `finance-integration` (merged to `main` as PR #16)
**Includes:** DEC-03 (Organisation-to-Order Linking) and DEC-08 (SMS/OTP Provider Selection)

---

## 1. Scope and authorization

Phase 11B.5 (customer identity and organisation foundation, Workstreams A and B) is the accepted
baseline. This phase implements Workstreams C and D for Gate G3:

- DEC-03 — organisation-to-order linking;
- DEC-08 — SMS provider and OTP delivery;
- quotation → invoice promotion;
- configurable payment schedules and deposit terms.

Nothing outside that scope was started, and no existing financial behaviour (payment allocations,
refunds, credit notes, credit reversals, deposits, reporting) was rewritten.

## 2. Executive summary

| Deliverable | State |
| --- | --- |
| Orders linked to organisations, authorised server-side (DEC-03) | Implemented, tested, verified in the running app |
| Organisation order history for members with `orders.view` | Implemented, tested, verified in the running app |
| SMS OTP delivery through Arkesel (DEC-08) | Implemented, tested; disabled until credentials are supplied |
| Accepted quotation → linked draft invoice | Implemented, tested, verified in the running app |
| Invoice payment schedules (deposit / instalment / balance) | Implemented, tested, verified in the running app |
| Additive migrations for the above | Created, run in the sandbox only |
| Backend suite | 570 tests, 3,207 assertions, all green |

## 3. DEC-03 — order schema

| Item | Detail |
| --- | --- |
| Column | `orders.organisation_id` — nullable, FK → `organisations`, `nullOnDelete`, indexed |
| Column | `orders.commercial_document_id` — nullable, FK → `commercial_documents`, `nullOnDelete`, indexed |
| Model | `Order` gains `organisation()` and `commercialDocument()` relations and fillable entries; `CommercialDocument` gains `orders()` |
| Backfill | None required — pre-existing orders read as personal orders (`NULL`/`NULL`) |
| Deletion behaviour | Deleting an organisation or document never destroys order history; the reference simply clears |

## 4. DEC-03 — server-side resolution and authorization

`App\Services\OrganisationOrderService` is the single place an organisation association is decided.

| Rule | Implementation |
| --- | --- |
| Client input is a request, never a fact | `CreateOrderRequest` accepts an optional integer `organisation_id`; the association only exists after server checks |
| Membership required | `resolveForOrder()` loads the active customer and the organisation, then requires an active membership through `OrganisationAuthorization` |
| Permission required | `orders.place` (owner, administrator) |
| Guest / personal orders | No `organisation_id` → both columns `NULL`; guest checkout unchanged |
| No disclosure | Failure raises `DomainException` ("Select an organisation you are an active member of") so an inaccessible organisation cannot be probed |
| Document link | `resolveDocument()` requires the document to belong to the same customer (personal) or the same organisation, and writes an append-only `order_linked` entry to the document's history |
| Order history | `GET /customer/organisations/{organisation}/orders`, gated by the `orders.view` organisation permission (owner, administrator, manager) |

Organisation permissions are unchanged in shape: `OrganisationAuthorization` maps roles to the
existing permission strings, and DEC-03 only added `orders.view` / `orders.place` to that map.

## 5. DEC-03 — customer-facing surfaces

- Delivery checkout shows a **"Who is this order for?"** selector only for a signed-in customer who
  holds `owner` or `administrator` membership; the default is "Myself (personal order)".
- The customer account order list shows an organisation badge next to each order number
  (`order.organisation.name`, falling back to "Personal").
- The organisation detail page shows an **Organisation orders** history for members whose role can
  read it.

## 6. DEC-08 — provider decision

**Selected provider: Arkesel.**

| Criterion | Arkesel |
| --- | --- |
| Ghana coverage and local sender IDs | Yes — registered alphanumeric sender ID (max 11 characters) |
| Authentication | API key header |
| Sandbox | Yes (`sandbox` flag) |
| Pricing transparency | Per-message GHS pricing in the provider dashboard |
| Integration shape | Simple JSON POST, no SDK dependency |

Alternatives considered were rejected for this phase: Twilio/Hubtel add foreign-currency billing or a
second account surface without a coverage benefit for Ghana; leaving the provider abstract with no
implementation would keep phone verification permanently unusable.

## 7. DEC-08 — implementation

`App\Services\Sms\ArkeselSmsOtpDelivery` implements the existing `App\Contracts\SmsOtpDelivery`
contract and is bound in `AppServiceProvider`.

| Concern | Behaviour |
| --- | --- |
| Recipient | Normalised through `GhanaPhoneNumber` before submission |
| Request | JSON POST to `ARKESEL_SMS_ENDPOINT` with the `api-key` header, sender id, message and recipient |
| Timeouts | Connect and total timeouts configurable (`SMS_CONNECT_TIMEOUT_SECONDS`, `SMS_TIMEOUT_SECONDS`) |
| Failure | HTTP error, transport error, rejected request or malformed body raise `OtpDeliveryUnavailable` |
| False success | A failed send can never be recorded as a delivered verification code |
| Secrets in logs | Neither the OTP nor the API key is written to logs; the request body is logged without them |
| Unset provider | `SMS_PROVIDER` empty → the existing `UnavailableSmsOtpDelivery`, which refuses to send |

## 8. DEC-08 — configuration and enablement

| Variable | Purpose | Default |
| --- | --- | --- |
| `SMS_PROVIDER` | `arkesel` enables delivery; empty/unset disables it | empty |
| `ARKESEL_SMS_API_KEY` | Provider API key (app secret) | — |
| `ARKESEL_SMS_SENDER_ID` | Registered sender id, max 11 characters | — |
| `ARKESEL_SMS_SANDBOX` | Use the provider's test environment | `false` |
| `ARKESEL_SMS_ENDPOINT` | Send endpoint | `https://sms.arkesel.com/api/v2/sms/send` |
| `SMS_TIMEOUT_SECONDS` / `SMS_CONNECT_TIMEOUT_SECONDS` | HTTP timeouts | `10` / `5` |

Documented in `backend/.env.example` and `backend/config/services.php`. The API key and sender id are
supplied as app secrets, never committed.

## 9. Quotation → invoice promotion

`CommercialDocumentService::promoteQuotation()`, inside a transaction with `lockForUpdate()`:

- only a `quotation` in `accepted` status can be promoted;
- line-item snapshots (description, detail, quantity, unit, unit price, discount, tax) are copied
  into a new `draft` invoice linked through `related_document_id`;
- an existing non-cancelled/non-voided invoice for the same quotation is returned instead of
  creating a duplicate, so a retry or double click is idempotent;
- the source quotation is untouched — its snapshot remains the historical record;
- the invoice carries the quotation's customer **and** organisation, so the organisation's
  financial access rules apply to the invoice as well.

## 10. Payment schedules — data model

New table `commercial_document_payment_schedules`:

| Column | Detail |
| --- | --- |
| `commercial_document_id` | FK → `commercial_documents`, cascade on delete |
| `position` | Display order |
| `kind` | `deposit`, `instalment`, `balance` (model constants and a `KINDS` allow-list) |
| `due_date` | Nullable date |
| `percentage` | Nullable, decimal(8,4) |
| `amount` | Decimal(12,2) |
| `notes`, `created_by` | Free text and the creating staff user |

## 11. Payment schedules — service rules

`CommercialDocumentScheduleService::replace()`:

- replaces the whole schedule atomically (`lockForUpdate`) so a document never has a half-applied
  schedule;
- scheduled amounts must add up to the document total **exactly** — under- or over-committed
  schedules are rejected;
- each row accepts a fixed amount or a percentage of the total;
- documents in `cancelled`, `voided`, `declined` or `expired` status, credit notes, and documents
  with a non-positive total cannot carry a schedule;
- every change is written to the document's append-only history;
- money is handled in integer minor units through `PaymentAllocationService`.

## 12. Payment schedules — planning data, not money

A schedule row is a plan. `summary()` reports:

| Figure | Source |
| --- | --- |
| `scheduled_total` | Sum of schedule rows |
| `settled_amount` | Real payment allocations plus applied customer credit |
| `outstanding_balance` | Document total minus settled amount |
| Row `status` / `outstanding_amount` | Derived from the same allocations, never stored on the schedule row |

A scheduled instalment is therefore never reported as paid until money actually settles it.

## 13. API routes added or changed

| Method | Route | Middleware |
| --- | --- | --- |
| `POST` | `/api/v1/admin/commercial-documents/{document}/promote` | `permission:commercial_documents.manage`, `throttle:30,1` |
| `GET` | `/api/v1/admin/commercial-documents/{document}/payment-schedule` | `permission:commercial_documents.view` |
| `PUT` | `/api/v1/admin/commercial-documents/{document}/payment-schedule` | `permission:commercial_documents.manage`, `throttle:30,1` |
| `GET` | `/api/v1/customer/invoices/{document}/payment-schedule` | customer auth, full verification, ownership |
| `GET` | `/api/v1/customer/organisations/{organisation}/orders` | `EnsureOrganisationPermission:orders.view` |

`POST /api/v1/orders` accepts optional `organisation_id` and `commercial_document_id`; both are
authorised server-side and default to `NULL`.

## 14. Backend files created

- `app/Services/OrganisationOrderService.php`
- `app/Services/CommercialDocumentScheduleService.php`
- `app/Services/Sms/ArkeselSmsOtpDelivery.php`
- `app/Models/CommercialDocumentPaymentSchedule.php`
- `database/migrations/2026_11_30_000003_add_organisation_and_commercial_document_to_orders_table.php`
- `database/migrations/2026_11_30_000004_create_commercial_document_payment_schedules_table.php`
- `tests/Feature/OrganisationOrderTest.php`
- `tests/Feature/CommercialDocumentPromotionTest.php`
- `tests/Feature/CommercialDocumentScheduleTest.php`
- `tests/Feature/SmsOtpDeliveryTest.php`

## 15. Backend files modified

- Controllers: `OrderController`, `Admin/CommercialDocumentController`,
  `CustomerCommercialDocumentController`, `CustomerController`
- Request: `CreateOrderRequest`
- Models: `Order`, `CommercialDocument`
- Provider: `AppServiceProvider` (SMS binding)
- Services: `OrderService`, `CommercialDocumentService`, `OrganisationAuthorization`,
  `CommercialDocumentPresenter`
- Config/routes: `config/services.php`, `routes/api.php`, `.env.example`

## 16. Frontend changes

| File | Change |
| --- | --- |
| `pages/public/DeliveryCheckoutPage.tsx` | Organisation selector for eligible customers, `organisation_id` sent with the order |
| `pages/admin/AdminCommercialDocumentsPage.tsx` | Promote to invoice, payment-schedule panel and editor |
| `pages/customer/CustomerDocumentDetailPage.tsx` | Payment schedule section on invoice detail |
| `pages/customer/CustomerAccountPage.tsx` | Organisation badge on each order |
| `pages/customer/OrganisationDetailPage.tsx` | Organisation orders history |

No shared component, design token or unrelated page was restyled.

## 17. Migrations created (and execution disclosure)

| Migration | Effect |
| --- | --- |
| `2026_11_30_000003_add_organisation_and_commercial_document_to_orders_table.php` | Adds two nullable, indexed FKs to `orders` |
| `2026_11_30_000004_create_commercial_document_payment_schedules_table.php` | Creates the schedule table |

Both are additive: no column dropped, renamed or backfilled, and no existing row is rewritten.

**Execution disclosure:** these migrations were executed only against the Base44 sandbox MySQL
database (development data) so the running app could be verified. No owner, staging or production
database has run them. Deploying requires the normal `php artisan migrate` step; rollback is the
standard `php artisan migrate:rollback` for these two files (the FK columns are nullable, so
rollback loses no order data).

## 18. Backend test results (new and focused)

```
php artisan test tests/Feature/OrganisationOrderTest.php \
                 tests/Feature/CommercialDocumentPromotionTest.php \
                 tests/Feature/CommercialDocumentScheduleTest.php \
                 tests/Feature/SmsOtpDeliveryTest.php

OK (38 tests, 216 assertions)
```

| File | Tests | Coverage |
| --- | --- | --- |
| `OrganisationOrderTest` | 11 | membership and permission enforcement, guest and personal orders, cross-organisation document links, organisation order history |
| `CommercialDocumentPromotionTest` | 6 | accepted-only promotion, snapshot copying, idempotent repeat, permission checks |
| `CommercialDocumentScheduleTest` | 7 | total-must-match rule, percentage and fixed rows, history entries, derived settled/outstanding figures |
| `SmsOtpDeliveryTest` | 14 | request shape, sandbox flag, failure → `OtpDeliveryUnavailable`, no OTP/API-key logging, unset provider |

## 19. Frontend checks

```
npm run lint            → 0 errors, 63 warnings (pre-existing rules; none in this phase's logic)
npx tsc -b              → clean
npm run test:rbac       → fail 0
npm run test:customers  → fail 0
```

## 20. Full backend suite

```
vendor/bin/phpunit → OK (570 tests, 3,207 assertions)
```

Run inside the sandbox `api` container with the GD-enabled image; no skipped or risky tests were
reported, and no test was excluded by the PHPUnit configuration.

## 21. Test-baseline reconciliation (577 / 532 / 570)

The three numbers refer to different checkouts, and the accounting closes exactly:

| Figure | Where it comes from | Relationship |
| --- | --- | --- |
| 532 | Pre-Phase-11B.6 test count of this branch | Baseline before this phase |
| +38 | Tests added by this phase (11 + 6 + 7 + 14) | New feature files |
| **570** | **Observed now** (`vendor/bin/phpunit`, and `grep -c "public function test_"` over `tests/`) | 532 + 38 = 570 ✔ |
| 577 | Recorded in the Phase 11B.5 report as the owner's local checkout baseline | 45 above 532; those 45 tests are not present in this branch's test tree, so 577 cannot be reproduced here |

The suite is internally consistent: the number of test methods in the checkout equals the number
PHPUnit executes (570), so nothing is silently skipped. The 577 figure should be treated as an
owner-local measurement of a checkout that carries additional (uncommitted or differently branched)
tests; it does not indicate a missing or failing test in this branch.

## 22. Running-app verification — admin commercial documents

Live sandbox (Laravel API + Vite SPA), mobile viewport (675 px), signed in with the seeded dev admin:

| Check | Result |
| --- | --- |
| Document register and preview render | Passing |
| Accepted quotation shows **Promote to invoice** with the organisation name | Passing |
| Promotion from the UI created a linked draft invoice ("promoted to invoice INV-2026-00000004", "Promoted from quotation #3.") | Passing |
| Issued invoice shows the payment schedule panel with settled/outstanding and its rows | Passing |
| No console errors, no horizontal overflow | Passing |

![Admin invoice payment schedule panel](https://media.base44.com/images/public/preview_lens/6b092caabbb442b5bcd0974b/10c15307ca3bfe5089f1b6c1e3720bb6_preview-lens-ed66d0c5-39d8-408a-8e6a-5692a1cfe15c.png)
![Invoice promoted from an accepted quotation](https://media.base44.com/images/public/preview_lens/6b092caabbb442b5bcd0974b/b4efa825b365ef9d023c785d875e43d3_preview-lens-6737bc59-f13e-4a6b-8a46-018cb85e40c2.png)

## 23. Running-app verification — checkout organisation selector

Signed in as a customer with an active `owner` membership, added a dish, and completed a pickup
order through the real checkout form:

| Check | Result |
| --- | --- |
| Selector appears only for the signed-in organisation member ("Who is this order for?") | Passing |
| Options list "Myself (personal order)" and the organisation | Passing |
| Helper text confirms "This order will be placed for Preview Verify Foods Ltd." | Passing |
| Order placed; confirmation page shows the order number | Passing |
| Persisted order row has `organisation_id` set, `customer_id` set, `commercial_document_id` NULL | Passing (database read) |

![Checkout with organisation selected](https://media.base44.com/images/public/preview_lens/6b092caabbb442b5bcd0974b/6d6798e297a37b042dffa3d285fb090e_preview-lens-8ce2c1c6-62d9-4ef9-80c6-40b733bb784f.png)
![Order confirmation](https://media.base44.com/images/public/preview_lens/6b092caabbb442b5bcd0974b/1843997e9326a76f42335e33553b6d4f_preview-lens-6fd81ecb-221a-4130-b4fa-d74a72940c47.png)

## 24. Running-app verification — customer order badge and organisation history

| Check | Result |
| --- | --- |
| Account order list shows the order with the "Preview Verify Foods Ltd" badge | Passing |
| Organisation detail page shows the **Organisation orders** section containing that order | Passing |

![Customer account order badge](https://media.base44.com/images/public/preview_lens/6b092caabbb442b5bcd0974b/9f19dc165a8ea05b32bf9a285424552d_preview-lens-7b264080-5414-438c-b1cc-2bf6aa5680cb.png)
![Organisation order history](https://media.base44.com/images/public/preview_lens/6b092caabbb442b5bcd0974b/ee7ccd2de57ea828fca064be11500dfe_preview-lens-69613d49-c316-4bbe-88a6-08cf5da13af8.png)

## 25. Running-app verification — customer invoice payment schedule

| Check | Result |
| --- | --- |
| Invoices tab lists the issued invoice; opening it renders the document | Passing |
| Payment schedule card shows Scheduled / Settled / Outstanding and the planning-only note | Passing |
| Deposit 25 % (GHS 300.00) and Balance 75 % (GHS 900.00) rows with due dates and "pending" status | Passing |

One behaviour worth recording: an **organisation** invoice returns 404 on
`/customer/invoices/{id}/payment-schedule` for an owner whose membership lacks the organisation's
`financials.view` permission. That is the intended gate (`canViewFinancials`), not a defect — the
organisation invoice itself still renders, only its schedule and financial figures are withheld.

![Customer invoice payment schedule](https://media.base44.com/images/public/preview_lens/6b092caabbb442b5bcd0974b/24afa52c8049be3330085410bf0821c9_preview-lens-89d646ab-4483-4434-a56b-7e15d46e9648.png)

## 26. Protected databases and no live transactions

- **Protected databases:** untouched. All work, migrations and verification ran against the sandbox
  MySQL database (`special_delicacies_db` inside the compose stack). No owner, staging or production
  connection string was used.
- **Test isolation:** `backend/phpunit.xml` forces `DB_CONNECTION=sqlite` / `DB_DATABASE=:memory:`
  with `force="true"`, so the suite cannot point at the development database even if the shell
  exports different values.
- **No live money movement:** no payment gateway call was made. Verification used a cash **pickup**
  order, which creates a pending cash payment record and no gateway transaction; Paystack was never
  contacted.
- **No live SMS:** `SMS_PROVIDER` is unset in the environment, so no message was sent to Arkesel and
  no OTP was delivered; SMS behaviour is covered by tests with a faked HTTP client.
- **Test data cleanup:** every record created for verification was deleted afterwards — 1 pickup
  order with its items, status history and cash payment record; 4 commercial documents (two invoices,
  an accepted quotation and the invoice promoted from it) with their lines, schedules and histories;
  2 organisations with their owner memberships; 2 customers; 1 menu category and 2 menu items. The
  database is back to 0 orders, 0 commercial documents, 0 customers, 0 organisations, 0 menu items
  and 0 payment transactions.

## 27. Known limitations and deferred items

- SMS delivery stays disabled until real Arkesel credentials are supplied; until then phone
  verification refuses to send rather than reporting a false success.
- Payment schedules are planning data only; they never create payments, allocations or balances.
- Organisation invoice financials require the organisation `financials.view` permission, which an
  owner can grant per member; without it the customer sees the invoice but not its schedule.
- Promotion produces a `draft` invoice; issuing it remains a separate, permissioned step.

## 28. Environment and deployment notes

- The sandbox backend image needs **GD** (`--with-freetype --with-jpeg`): `ChatService` re-encodes
  chat image attachments with `imagecreatefrom*` / `imagejpeg`, and `ChatFeatureTest` fails without
  it. The environment's `Dockerfile.backend` now installs GD and the environment notes record why.
- The environment change is published through the Base44 environment repository (compose,
  Dockerfile, defaults, notes); no source file was changed for sandbox setup.
- Deploying this phase to a real environment needs: `composer install`, `php artisan migrate`, a
  cache/config rebuild if the app caches routes, and (optionally) the Arkesel credentials above.

## 29. No unrelated phase started — handover checklist

| Item | State |
| --- | --- |
| Workstreams C and D only | Confirmed — no other phase touched |
| DEC-03 implemented (not deferred) | Confirmed |
| DEC-08 implemented (not deferred) | Confirmed |
| Existing financial services unchanged in behaviour | Confirmed — no allocation, refund, credit or deposit logic rewritten |
| Migrations additive | Confirmed |
| Backend suite green | 570 tests, 3,207 assertions |
| Frontend lint / typecheck / node tests | 0 errors, clean, 0 failures |
| Running-app verification of all four surfaces | Done (sections 22–25) |
| Test data cleaned up | Done (section 26) |
| Remaining owner action | Supply Arkesel credentials when SMS delivery should go live |
