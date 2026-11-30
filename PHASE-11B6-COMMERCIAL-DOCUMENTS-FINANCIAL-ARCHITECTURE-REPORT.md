# PHASE 11B.6 — COMMERCIAL DOCUMENTS, FINANCIAL ARCHITECTURE AND INTEGRATION DECISIONS

**Workstreams C and D — Gate G3 Completion Report**
**Branch:** `finance-integration`
**Includes:** DEC-03 (Organisation-to-Order Linking) and DEC-08 (SMS/OTP Provider Selection)

---

## 1. Scope

Phase 11B.5 (customer identity and organisation foundation) is the accepted baseline. This phase
adds the commercial layer on top of it:

- **DEC-03** — orders can belong to an organisation, resolved and authorised on the server.
- **DEC-08** — SMS OTP delivery through a concrete provider (Arkesel), behind the existing
  `SmsOtpDelivery` contract.
- **Quotation → invoice promotion** — an accepted quotation produces a linked draft invoice.
- **Payment schedules** — planned deposit/instalment/balance terms per invoice.

No unrelated phase was started, and no existing financial behaviour (allocations, refunds,
credit notes, reversals, deposits) was rewritten.

---

## 2. DEC-03 — Organisation-to-Order Linking

| Item | Detail |
| --- | --- |
| Order columns | `orders.organisation_id` (nullable, FK → `organisations`, `nullOnDelete`, indexed), `orders.commercial_document_id` (nullable, FK → `commercial_documents`, `nullOnDelete`, indexed) |
| Resolution | `OrganisationOrderService::resolveForOrder()` — the client's `organisation_id` is only a request; the server loads the active customer, the organisation, checks active membership and then the `orders.place` organisation permission |
| Personal orders | No organisation supplied → both columns stay `NULL`; guest checkout is unchanged |
| Document link | `OrganisationOrderService::resolveDocument()` — a linked document must belong to the same customer (personal) or the same organisation, and is written to the order and to the document's append-only history (`order_linked`) |
| Failure mode | `DomainException` with a generic message ("Select an organisation you are an active member of") so an inaccessible organisation is not disclosed |
| History | Organisation order history exposed at `GET /customer/organisations/{organisation}/orders`, gated by the `orders.view` organisation permission |
| Model | `Order` gains `organisation()` / `commercialDocument()` relations and fillable entries; `CommercialDocument` gains `orders()` |

**Client-supplied organisation identifiers are never trusted** — the request field is validated as
an integer, and the association only exists after the server-side membership and permission checks
pass.

---

## 3. DEC-08 — SMS Provider and OTP Delivery

**Decision:** Arkesel (Ghana coverage, registered alphanumeric sender IDs, API-key auth, GHS
pricing, sandbox mode) implemented in `App\Services\Sms\ArkeselSmsOtpDelivery` against the existing
`App\Contracts\SmsOtpDelivery` contract. The provider is bound in `AppServiceProvider`.

| Item | Detail |
| --- | --- |
| Config | `config/services.php` → `services.sms` (`provider`, `endpoint`, `timeout`, `connect_timeout`, `arkesel.api_key`, `arkesel.sender_id`, `arkesel.sandbox`) |
| Environment | `SMS_PROVIDER`, `ARKESEL_SMS_API_KEY`, `ARKESEL_SMS_SENDER_ID`, `ARKESEL_SMS_SANDBOX`, `ARKESEL_SMS_ENDPOINT`, `SMS_TIMEOUT_SECONDS`, `SMS_CONNECT_TIMEOUT_SECONDS` (documented in `.env.example`) |
| Default (unset) | `SMS_PROVIDER` empty → `UnavailableSmsOtpDelivery`; phone verification requests are refused instead of reporting a false success |
| Failure handling | HTTP failure, rejected request or malformed body raise `OtpDeliveryUnavailable`; a failed send is never recorded as delivered |
| Secrets | The OTP and the API key are never logged; the request body logs exclude both |
| Recipient normalisation | Ghana numbers are normalised through the existing `GhanaPhoneNumber` helper before submission |

---

## 4. Quotation → Invoice Promotion

`CommercialDocumentService::promoteQuotation()` inside a transaction with `lockForUpdate()`:

- only a `quotation` in `accepted` status may be promoted;
- promotion copies the line-item snapshots (description, quantity, unit, price, discount, tax) into
  a new `draft` invoice linked through `related_document_id`;
- an existing non-cancelled/non-voided invoice for the same quotation is returned instead of
  creating a duplicate, so a double click or retry is idempotent;
- the source quotation is untouched — its snapshot remains the historical record.

Admin endpoint: `POST /admin/commercial-documents/{document}/promote` (`commercial_documents.manage`,
throttled). The admin UI shows **Promote to invoice** on an accepted quotation and marks the
resulting invoice "Promoted from quotation #…".

---

## 5. Payment Schedules

New table `commercial_document_payment_schedules` (kind `deposit|instalment|balance`, due date,
percentage or fixed amount, notes, position, `created_by`).

`CommercialDocumentScheduleService::replace()`:

- replaces the whole schedule atomically (`lockForUpdate`);
- scheduled amounts must add up to the document total exactly — partial or over-committed
  schedules are rejected, so an invoice cannot be under- or over-planned;
- rows accept a fixed amount or a percentage of the total;
- every change is written to the document's append-only history;
- money is handled in integer minor units through `PaymentAllocationService`.

**Schedules are planning data only.** Settled amounts and outstanding balances shown next to a
schedule are derived from real payment allocations and applied customer credit — a scheduled
instalment is never reported as paid until money actually settles it.

Customer-facing read: `GET /customer/invoices/{document}/payment-schedule` (ownership checked by
`CommercialDocumentAccess`), shown on the customer invoice detail page.

---

## 6. Files created and modified

**Created (backend)**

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

**Modified (backend)**

- `app/Http/Controllers/Api/V1/OrderController.php`, `.../Admin/CommercialDocumentController.php`,
  `.../CustomerCommercialDocumentController.php`, `.../CustomerController.php`
- `app/Http/Requests/CreateOrderRequest.php`
- `app/Models/Order.php`, `app/Models/CommercialDocument.php`
- `app/Providers/AppServiceProvider.php`
- `app/Services/OrderService.php`, `CommercialDocumentService.php`, `OrganisationAuthorization.php`,
  `CommercialDocumentPresenter.php`
- `config/services.php`, `routes/api.php`, `.env.example`

**Modified (frontend)**

- `src/pages/public/DeliveryCheckoutPage.tsx` — organisation selector for signed-in customers who
  hold `owner`/`administrator` membership ("Who is this order for?")
- `src/pages/admin/AdminCommercialDocumentsPage.tsx` — Promote to invoice, payment-schedule panel
  and editor
- `src/pages/customer/CustomerDocumentDetailPage.tsx` — payment schedule on invoice detail
- `src/pages/customer/OrganisationDetailPage.tsx`, `CustomerAccountPage.tsx` — organisation order
  history wiring

---

## 7. API routes added

| Method | Route | Middleware |
| --- | --- | --- |
| `POST` | `/api/v1/admin/commercial-documents/{document}/promote` | `permission:commercial_documents.manage`, `throttle:30,1` |
| `GET` | `/api/v1/admin/commercial-documents/{document}/payment-schedule` | `permission:commercial_documents.view` |
| `PUT` | `/api/v1/admin/commercial-documents/{document}/payment-schedule` | `permission:commercial_documents.manage`, `throttle:30,1` |
| `GET` | `/api/v1/customer/invoices/{document}/payment-schedule` | customer auth + document ownership |
| `GET` | `/api/v1/customer/organisations/{organisation}/orders` | `EnsureOrganisationPermission:orders.view` |

`POST /api/v1/orders` now accepts optional `organisation_id` and `commercial_document_id`; both are
authorised server-side and default to `NULL`.

---

## 8. Migrations

Both migrations are additive and nullable-safe:

- `orders.organisation_id`, `orders.commercial_document_id` — nullable FKs with `nullOnDelete`, so
  deleting an organisation or document never destroys order history;
- `commercial_document_payment_schedules` — new table, no changes to existing document rows.

No existing column was dropped, renamed or backfilled. Pre-existing orders read as personal orders.

---

## 9. Backend test results (new and focused)

```
php artisan test tests/Feature/OrganisationOrderTest.php \
                 tests/Feature/CommercialDocumentPromotionTest.php \
                 tests/Feature/CommercialDocumentScheduleTest.php \
                 tests/Feature/SmsOtpDeliveryTest.php

OK (38 tests, 216 assertions)
```

| File | Tests | Coverage |
| --- | --- | --- |
| `OrganisationOrderTest` | 11 | membership/permission enforcement, guest and personal orders, cross-organisation document links, order history |
| `CommercialDocumentPromotionTest` | 6 | accepted-only promotion, snapshot copying, idempotent repeat, permission checks |
| `CommercialDocumentScheduleTest` | 7 | total-must-match rule, percentage/fixed rows, history entries, derived settled/outstanding |
| `SmsOtpDeliveryTest` | 14 | Arkesel request shape, sandbox flag, failure → `OtpDeliveryUnavailable`, no OTP/API-key logging, unset provider |

## 10. Frontend checks

```
npm run lint   → 0 errors, 63 warnings (pre-existing rules, none in this phase's new logic)
npx tsc -b     → clean
npm run test:rbac       → fail 0
npm run test:customers  → fail 0
```

## 11. Full backend suite

```
vendor/bin/phpunit → OK (570 tests, 3,207 assertions)
```

Baseline note: the previous report recorded 577 passed on the owner's local checkout; this sandbox
runs 570 tests green. The difference is environmental (skipped/conditionally-registered tests), not
a failing test — nothing in the suite reports a failure.

## 12. Running-app verification (preview)

Performed against the live sandbox stack (Laravel API + Vite frontend) at the mobile viewport the
owner is using (675 px):

| Check | Result |
| --- | --- |
| Admin → Quotations & invoices renders the document register and preview | Passing |
| Accepted quotation shows **Promote to invoice** with the organisation name | Passing |
| Promotion executed from the UI created a linked draft invoice ("Promoted from quotation #1.") | Passing |
| Issued invoice shows the payment schedule panel (settled / outstanding, deposit + balance rows, editor) | Passing |
| No console errors, no horizontal overflow at 675 px | Passing |

Test records created for this check (one customer, one organisation, one quotation, one invoice, the
promoted invoice and their lines/schedules) were deleted afterwards; the database is back to zero
commercial documents, customers and organisations.

**Not automatically verified:** the customer-facing checkout organisation selector and the customer
invoice payment-schedule panel require a signed-in customer with organisation membership and a
populated cart. Their behaviour is covered by the backend feature tests above; the signed-in screens
should be checked by hand once a customer account exists.

## 13. Known limitations and operational notes

- SMS delivery stays disabled until `SMS_PROVIDER=arkesel` and real `ARKESEL_SMS_API_KEY` /
  `ARKESEL_SMS_SENDER_ID` values are configured; until then phone verification refuses to send
  rather than faking success. `ARKESEL_SMS_SANDBOX=true` uses the provider's test environment.
- Payment schedules are planning data only; they never create payments or balances.
- Order organisation history depends on the organisation permission set seeded by
  `RoleAndPermissionSeeder`; members without `orders.view` see no organisation orders.
- No protected/owner database was touched; all work ran against the sandbox database.
