# PR #62 Readiness Remediation and Customer Invoice Payment Integration

Date: 2026-12-07
Branch: `invoice-payment-integration`
Working tree at start: clean
Working tree at end: modified (implementation, tests and this report) — not committed by the agent

Status labels used throughout:

- **Implemented** — code exists in this branch.
- **Automated-test verified** — covered by a test that was run in this session.
- **MySQL verified** — the test ran against a disposable MySQL 8.4 database.
- **Browser verified** — driven in the running preview and observed.
- **Not verified** — not established; the reason is stated.

---

## 1. Current repository branch and HEAD

- Branch: `invoice-payment-integration`.
- HEAD at the start of this work: `aac1f97` — *Merge pull request #62 from sgilberts/verify-reservation-interface*.
- `git log main..HEAD` was empty, so the branch started from the approved baseline that already contains PR #62.
- Working tree at start: clean.
- No reset, clean, rebase, amend, squash or force-push was performed. No branch was switched or merged.

## 2. PR #62 status and latest head

- PR #62 (*Implement reservation invoicing, customer profile management, and portal enhancements*) is **MERGED** (merged 2026-12-07T06:08:51Z, base `main`, head `verify-reservation-interface`).
- Its last commits before merge included `9c0f6e0` (finalise remediation report) and `76da5bd` (update remediation report).
- This work is an additive continuation on top of the merged baseline. **PR #62 was not merged, deployed or modified by this session.**

## 3. Outstanding readiness recommendations addressed

| Item | Outcome |
|---|---|
| Protected database impact | Investigated from existing evidence only; no connection, query, migration or write to a protected database (§4). |
| Shared preview isolation | Inspected through non-destructive configuration reads; the preview uses its own containerised MySQL (§5). Live financial transactions were not initiated (§11, §19). |
| Venue capacity configuration | Confirmed unset; the exact missing setting and its consequence are documented (§6). No value invented. |
| Reservation regression | Full backend suite run, including reservation, invoice, allocation and deposit suites (§16). |

## 4. Protected database impact investigation (evidence only)

Protected databases named by the owner: `special_delicacies_db` and `erm_db`.

**No access was made to either database during this work.** No connection, query, schema inspection, migration, seed, reset or write was performed against them.

What the available evidence establishes:

- The previous remediation report (`docs/PUBLIC-CUSTOMER-RESERVATION-AND-INTEGRATION-REMEDIATION-REPORT.md`, §13.2) already states that no access to `special_delicacies_db` was made *during that review*, that `erm_db` was never accessed, and that historical impact **remains unverified**. That finding is unchanged by this work.
- The Base44 environment compose file (`docker-compose.base44.yml`) defines its own `mysql:8.4` service with `MYSQL_DATABASE: special_delicacies_db`, and every application service uses `DB_HOST=mysql`. Inside the sandbox, `mysql` resolves to that container on the Compose network, backed by the `mysql-data` named volume. In this sandbox the name therefore denotes a **disposable local container**, not the owner's protected server. No repository configuration points at an external database host.
- The same name is what the previous report treated as evidence of a protected-database connection. That interpretation conflated a database **name** with a database **instance**; the name is reused by the local container and does not, by itself, show access to the owner's protected instance.
- No report, log or record in the repository states that data was changed in a protected database, and none states that a cleanup of a protected database was performed. The previous report only states that records created in its own isolated environment were deleted.

What remains unverified:

- Whether any environment that existed **before** this Base44 compose setup connected to the owner's protected `special_delicacies_db` or `erm_db`.
- Whether any historical write or cleanup occurred there.

This is reported as **unverified**, not ruled out. `tests/TestCase.php` already refuses to run destructive tests against `special_delicacies_db`; `erm_db` was added to that explicit protected list in this change (§12).

## 5. Shared preview isolation assessment

- The preview stack runs five services: `mysql` (container-local MySQL 8.4), `api`, `queue`, `reverb` and `web` (Vite dev server on host port 3000).
- `DB_HOST=mysql`, `DB_DATABASE=special_delicacies_db`, `DB_CONNECTION=mysql` inside the `api` container resolve to the Compose MySQL service and its named volume. There is no external database host in the configuration.
- Conclusion: the preview is **isolated from the owner's protected databases** by construction (a separate container and volume). It is not a production environment.
- Because it is still a shared development database for the app, **no live financial transaction was initiated** in it. Online gateway acceptance was not attempted (no gateway is configured — see §19). The cash scenario was exercised end to end in the isolated preview, with all created records removed afterwards (§11, §17).

## 6. Venue capacity finding

- The public whole-venue flow reads `reservation_venue_capacity` through `ReservationSettings::venueCapacity()`, which returns `0` when unset. Submission is disabled while the capacity is `0`.
- In this environment the setting is **unset** (`reservation_venue_capacity = null`, `reservation_venue_enabled = null`).
- Consequence: whole-venue reservations cannot be submitted from the public page, and the venue admin detail surface cannot be exercised for a real venue booking.
- Required owner configuration (no value invented):
  - `reservation_venue_capacity` — a positive integer, edited in Admin → Reservations → Venue settings.
  - `reservation_venue_enabled` — `true`.
- Capacity rules themselves are covered by existing tests (`ReservationMultiAreaAndVenueTest`), which set the capacity explicitly; those tests pass.

## 7. Invoice "Pay Invoice" customer interface

**Implemented** and **Browser verified**.

- The existing customer invoice page (`/account/documents/invoice/{id}`) now renders a **Payment** panel and a prominent **Pay Invoice** button when the invoice is issued, not voided, has an outstanding balance, is not a reservation invoice, and the signed-in customer is allowed to see its financials.
- The panel shows invoice total, amount paid, outstanding balance, payment state, any cash request awaiting confirmation, and the payment option dialog.
- Draft, voided, cancelled and reservation-linked invoices expose no payment action; draft invoices already return 404 to the customer.
- The invoice detail payload now includes `invoice_payment` (summary, receipts and pending cash) from the backend; the browser never computes a payable amount.

Browser evidence (isolated preview): the issued invoice displayed the **Pay Invoice** button; opening it showed the **Pay online / Pay cash** options with the exact outstanding amount; choosing cash recorded a request and the page then showed *“Cash payment awaiting confirmation”* with **Amount paid GHS 0.00**.

## 8. Online gateway payment implementation

**Implemented** and **Automated-test verified** (provider HTTP faked). **Not live-verified** — no gateway is configured in this environment and no live transaction was made.

- `CustomerInvoicePaymentService` creates a `PaymentTransaction` with `payment_purpose = invoice`, the invoice link, the payer, the server-calculated amount and the provider, then starts hosted checkout through the existing `GatewayPaymentService`.
- The existing provider integrations (Paystack, Hubtel, Korapay) are reused; no new gateway, credential or verification path was introduced. `GatewayPaymentService` gained an invoice-generic `initializeInvoiceCharge` (the reservation method delegates to it) and `verifyInvoiceCharge` (the reservation method delegates to it).
- Verification asks the provider for the authoritative charge state and requires the **exact reference, `GHS` currency and amount** created by this application. A redirect parameter or a frontend success message never credits the invoice.
- Webhook handling now resolves receipts for both reservation invoices and general invoices (`payment_purpose` in `reservation_invoice`, `invoice`), and dispatches to the owning service. Duplicate callbacks and repeated return requests are idempotent.

## 9. Cash payment implementation

**Implemented**, **Automated-test verified** and **Browser verified**.

- Customer selects **Pay cash**: the backend creates a pending `PaymentTransaction` (`payment_method = cash`, `payment_purpose = invoice`) linked to the invoice and the authenticated payer. Nothing is received; the invoice is not settled.
- The customer sees explicit wording that a cash payment is not received until an authorised staff member confirms actual receipt, and a second pending cash request for the same invoice is rejected.
- Staff with the existing `financials.payments.confirm_cash` permission see a **Cash payments awaiting receipt** queue and a **Confirm Cash Received** action on the invoice. Confirmation:
  1. validates the invoice and the pending request;
  2. rejects a duplicate confirmation;
  3. records `confirmed_by` and `received_at`/`verified_at`;
  4. writes the canonical successful cash receipt (no fake gateway transaction);
  5. allocates it through the existing `PaymentAllocationService`;
  6. recalculates the balance and updates the derived payment state;
  7. emits the financial event after commit;
  8. refreshes the admin and customer views.
- Backend authorization is mandatory: the route requires a staff account and the permission. A customer token receives 403; staff without the permission receive 403.

## 10. Deposit, partial and full payment behaviour

- The invoice balance is always derived from the canonical allocation ledger (`PaymentAllocationService::balance`), including active allocations and applied customer credit.
- Partial payments: **Automated-test verified** (GHS 400 of GHS 1,000 → `partially_paid`, outstanding GHS 600).
- Full payments: **Automated-test verified** (GHS 1,000 → `fully_paid`, outstanding GHS 0.00) and **Browser verified** for the cash path.
- Pending, failed and cancelled receipts never count as received: **Automated-test verified**.
- Overpayment is rejected from the server-calculated outstanding balance: **Automated-test verified**.
- **Missing deposit rule (documented, not invented):** general issued invoices carry no `minimum_payment_amount`. The application defines a minimum confirmation payment only for reservation invoices (which keep their dedicated flow). No minimum deposit percentage or fixed deposit amount was invented for general invoices; the existing architecture therefore permits a partial payment of any amount up to the outstanding balance. The payment schedule (`CommercialDocumentPaymentSchedule`) describes planned instalments but is not a minimum.
- **Status model:** the commercial document `status` remains on its existing lifecycle (draft → issued → cancelled/voided). Settlement is exposed as a derived `payment_state` (`unpaid` / `partially_paid` / `fully_paid`) and shown as “Fully Paid”. This avoids introducing a duplicate invoice status system, as required.

## 11. Automatic admin invoice status updates

**Implemented**, **Automated-test verified** and **Browser verified**.

- The admin commercial-documents page shows the outstanding amount in the register and, for the selected invoice, a **Payments** panel with: invoice amount, amount received, outstanding, payment state, latest payment reference, method, verification status, payment date, and the receipt history (including the confirming staff member for cash).
- Verified deposits and partial payments update the received and outstanding figures and the derived state; a full payment shows **Fully Paid** with **Outstanding GHS 0.00**.
- A verified payment needs no manual admin approval to appear as paid; the figures come from the allocation ledger.

## 12. Real-time events and notification behaviour

**Implemented**; **event emission automated-test verified**; **staff real-time browser demonstrated**; **customer live push not verified**.

- After a receipt commits, `FinancialPaymentUpdated` is dispatched (existing `ShouldBroadcastNow` event) on the existing private `financials` channel. Its payload was extended additively with `commercial_document_id`, `document_number` and `payment_purpose`; order consumers are unaffected.
- The admin page subscribes to `financials` via a new `useFinancialsRealTime` hook and refreshes the register, the open invoice detail and the cash queue without a page reload.
- **Demonstration:** with the admin invoice view open on an invoice showing *Unpaid / Awaiting cash receipt*, a second staff “device” (an API call carrying the staff token) confirmed the cash. The open page changed to *Fully Paid / Amount received GHS 400.00 / Outstanding GHS 0.00* **without navigation or reload**. This proves the broadcast path; the second actor was an API call rather than a second browser window.
- **Fallback:** the customer invoice page re-reads the invoice every 20 seconds **only while a cash request is pending**, and immediately after returning from hosted checkout (server verification). No unconditional polling was added.
- **Customer live push (added in the follow-up commit):** the customer's own private `customer.account.{id}` channel now carries a resource-name signal and the client re-reads only that dataset. Channel authorisation and signal emission are **automated-test verified** (see §21); a live two-browser customer push was **not** demonstrated.
- Notifications use the existing in-app notification architecture only: a customer notification (in-app, e-mail/SMS disabled for this event) and a staff notification for `financials.view`. No external e-mail or SMS is sent for invoice payments.
- Duplicate events are prevented: a repeated verification/return does not announce twice, and notification dedupe keys prevent duplicate in-app records.

## 13. API endpoints

Customer (Sanctum customer account, full verification):

- `POST /api/v1/customer/invoices/{invoice}/payment` — start hosted online checkout.
- `GET /api/v1/customer/invoices/{invoice}/payment/verify?reference=…` — server-side provider verification.
- `POST /api/v1/customer/invoices/{invoice}/cash-payment` — record a pending cash request.

Administration (Sanctum staff account):

- `GET /api/v1/admin/invoice-payments/invoices/{invoice}` — summary, receipts and pending cash (`commercial_documents.view` or `financials.view`).
- `GET /api/v1/admin/invoice-payments/pending-cash` — cash awaiting confirmation (`financials.payments.confirm_cash`).
- `POST /api/v1/admin/invoice-payments/{payment}/confirm-cash` — confirm cash received (`financials.payments.confirm_cash`).

`docs/API-DOCUMENTATION.md` was updated with these endpoints.

## 14. Files created and modified

Created:

- `backend/app/Services/CustomerInvoicePaymentService.php`
- `backend/app/Http/Controllers/Api/V1/CustomerInvoicePaymentController.php`
- `backend/app/Http/Controllers/Api/V1/Admin/InvoicePaymentController.php`
- `backend/tests/Feature/CustomerInvoicePaymentTest.php`
- `frontend/src/components/customer/InvoicePaymentPanel.tsx`
- `frontend/src/components/admin/finance/InvoicePaymentPanel.tsx`
- `frontend/src/hooks/useFinancialsRealTime.ts`
- `docs/PR-62-READINESS-AND-INVOICE-PAYMENT-IMPLEMENTATION-REPORT.md` (this file)

Modified:

- `backend/app/Services/PaymentAllocationService.php` — `allocateSystem` accepts the general invoice purpose in addition to the reservation-invoice purpose (still order-receipt-free and verified-only).
- `backend/app/Services/GatewayPaymentService.php` — invoice-generic initiation/verification, purpose-aware settlement/failure, and webhook resolution for both invoice purposes.
- `backend/app/Events/FinancialPaymentUpdated.php` — additive invoice fields in the broadcast payload.
- `backend/app/Http/Controllers/Api/V1/CustomerCommercialDocumentController.php` — invoice `show` includes `invoice_payment`.
- `backend/app/Http/Controllers/Api/V1/Admin/CommercialDocumentController.php` — admin invoice `show` includes `invoice_payment`.
- `backend/routes/api.php` — the six endpoints above.
- `backend/tests/TestCase.php` — `erm_db` added to the explicit protected-database list.
- `frontend/src/pages/customer/CustomerDocumentDetailPage.tsx` — payment panel, return-from-gateway verification, pending-cash polling fallback.
- `frontend/src/pages/admin/AdminCommercialDocumentsPage.tsx` — outstanding in the register, payment panel, cash queue, confirmation action, real-time subscription.
- `docs/API-DOCUMENTATION.md` — new endpoint section.

## 15. Migrations created

**None.** The existing schema already carries everything used: `payment_transactions.commercial_document_id`, `payment_purpose`, `payment_method`, `confirmed_by`, `verified_at`, `received_at`; `commercial_documents` invoice fields; and the payment allocation tables. No duplicate ledger, table or status system was introduced.

## 16. Backend and frontend test results

Backend (in-memory SQLite, the suite's default isolated target):

- Full suite at the latest head: **1,325 tests, 8,014 assertions, 8 skipped, 0 failures.**
- New `CustomerInvoicePaymentTest`: **17 tests, 87 assertions, 0 failures.**
- Focused financial regression run (reservation invoice workflow, payment allocation, commercial documents/promotion/schedule, payment gateway management, customer online deposit, cross-stage invariants, reservation deposit, admin reservation detail, pickup/delivery payment, catering payment, reservation authorization, customer identity, phase-16 commercial workflow): **129 tests, 937 assertions, 0 failures.**

MySQL:

- Engine: **MySQL 8.4.13** (container `mysql:8.4`). This is the version actually used; 8.4.11 was not used and is not claimed.
- Disposable database `special_delicacies_mysql_test`, created for the run and guarded by `tests/TestCase.php`.
- Focused run (new invoice payment test plus reservation invoice, payment allocation, commercial documents, customer online deposit and reservation deposit suites): **72 tests, 450 assertions, 0 failures.**

Frontend:

- Lint (`oxlint`): **0 errors**, 177 warnings (pre-existing React hook warnings).
- Production build (`tsc -b` + Vite build + postbuild): **successful**.
- `npm run test:realtime`: **10 tests pass**.
- `npm run verify:spa` against the dev server: every registered route answered with the SPA document; the only failures were the three “missing asset must 404” checks, which the Vite dev server answers with the SPA fallback. That is a dev-server behaviour, not a route-registration regression, and is not claimed as passing.

## 17. Browser acceptance evidence

Driven in the isolated preview (own MySQL container); all created records were deleted afterwards.

- **Scenario C — cash (Browser verified):**
  1. Customer opened the issued invoice and clicked **Pay Invoice**.
  2. Selected **Pay cash** and requested the full outstanding amount.
  3. The invoice stayed **Unpaid**, **Amount paid GHS 0.00**, with *“Cash payment awaiting confirmation”*.
  4. Admin saw the request in **Cash payments awaiting receipt** and in the invoice panel.
  5. Staff clicked **Confirm Cash Received**.
  6. The invoice updated to **Fully Paid**, **Amount received GHS 500.00**, **Outstanding GHS 0.00**, with the receipt recorded as *Cash · Succeeded · confirmed by Restaurant Super Admin*.
- **Real-time (Browser verified for the admin page):** a second staff device confirmed a cash receipt through the API while the admin invoice view was open; the open page updated to **Fully Paid** with no navigation or reload.
- **Scenario A (online deposit) / Scenario B (full online):** **not performed in the browser** — no gateway is configured in this environment and no live financial transaction was initiated. Their logic is covered by automated tests (initiation, verified partial, verified full, pending, failed, forged/mismatched amount, wrong currency, duplicate callback, repeated return, overpayment).
- **Scenario D (security):** **Automated-test verified** — another customer’s invoice returns 404; an amount above outstanding is rejected; a mismatched/forged charge and a wrong-currency charge never credit the invoice; a customer cannot confirm cash (403); staff without the permission cannot confirm cash (403); duplicate cash confirmation is rejected.

## 18. MySQL version used

**8.4.13**, from the Compose `mysql:8.4` image, in the disposable `special_delicacies_mysql_test` database. The default SQLite run was also executed. No protected database was used.

## 19. Known limitations

- **Online gateway is not configured** in this environment (0 `payment_gateways` rows). The online checkout path is automated-test verified with a faked provider, but not live-verified; a live charge was deliberately not attempted.
- **Customer live push is implemented but only automated-test verified.** The per-customer `customer.account.{id}` channel is authorised and emits on invoice, payment, profile, address, reservation and notification changes; a real second-browser push was not demonstrated. The customer page still verifies on return from checkout and polls every 20 seconds only while a cash request is pending, as a fallback.
- **Real-time demonstration used an API call as the second actor**, not a second browser window.
- **No deposit minimum exists for general invoices**; partial payments of any amount up to the outstanding balance are allowed. This is documented rather than invented.
- **A cash request confirmed after a later partial payment can be rejected** if its amount then exceeds the outstanding balance; the customer must re-request the reduced amount.
- **`verify:spa` asset-404 checks fail against the dev server** (SPA fallback answers them); the production preview server is where that check is meaningful.
- Historical protected-database impact remains **unverified** (§4).

## 20. Unresolved owner decisions

1. **Venue capacity** — set `reservation_venue_capacity` (positive integer) and `reservation_venue_enabled` (true) to enable whole-venue reservations.
2. **Deposit policy for general invoices** — decide whether a minimum deposit or confirmation amount should apply to non-reservation invoices. None was invented.
3. **Cash collection policy** — confirm which staff roles should hold `financials.payments.confirm_cash` for invoice cash collection.
4. **Payment gateway configuration** — provide provider credentials (for example Paystack) before online invoice payment can be used in production.
5. **Protected database history** — the owner must confirm whether any pre-Base44 environment ever connected to the protected `special_delicacies_db` / `erm_db`, because this cannot be established from repository evidence alone.

## 21. Customer account bootstrap, cache and live synchronisation

**Implemented** and **automated-test verified**; a two-browser live push was **not** demonstrated.

The customer portal previously re-requested the same records on every page visit, so moving between documents, payments and reservations re-read the account each time. A session-scoped account cache now bootstraps once and each screen reads from it.

- **One bootstrap per session.** `frontend/src/lib/customerAccountCore.ts` holds a store (`customerAccount`) with the datasets `profile`, `addresses`, `orders`, `reservations`, `quotations`, `invoices`, `payments`, `deposits`, `credit`, `loyalty` and `notifications`. `CustomerAccountProvider` (`frontend/src/app/providers/`) restores the session identity and calls `bootstrap()` once on mount; `useCustomerDataset` gives each screen a cached read plus an `ensure(key, force)` refresh. A repeated request for the same dataset while it is in flight is deduplicated, so two screens mounting together make one API call.
- **Progressive, verification-gated loading.** `bootstrap()` loads the identity datasets first and then the rest, so a page paints on the profile without waiting for financial history. `VERIFIED_ONLY_DATASETS` (`quotations`, `invoices`, `payments`, `deposits`, `credit`) are only requested when the profile reports both `email_verified_at` and `phone_verified_at`; an unverified account reports the verification gate without spending the request, and the gated datasets are loaded once the account becomes verified. This mirrors the existing server-side verification gate rather than bypassing it.
- **Live synchronisation.** The API broadcasts `CustomerAccountUpdated` on the private `customer.account.{customerId}` channel with only a `resource` name and an optional record id — no figures, provider details or identity. `routes/channels.php` authorises it for that signed-in, active customer and nobody else (a staff member and an anonymous request are both refused). `CustomerAccountBroadcaster` is the single entry point: profile, address, reservation, invoice/payment, deposit, credit, loyalty and notification changes announce the dataset they touched, and the announcement is deferred until the surrounding transaction commits, with a broadcast failure reported instead of breaking the business transaction.
- **Client subscription.** `frontend/src/lib/customerEcho.ts` runs a second realtime client authenticated with the *customer* bearer token, because the staff client always sends the staff token and a browser can hold both sessions. On a signal the provider re-reads only the named dataset (`applyRealtime`), so an invoice payment updates the customer's invoice list without a reload.
- **Sign-out** resets the store and disconnects the customer socket.

Test evidence:

- `backend/tests/Feature/CustomerAccountRealtimeTest.php` — **10 tests, 17 assertions**: own-channel authorisation, staff refused, inactive customer refused, unauthenticated refused, payload carries only a resource name and id, invoice and cash-request signals, profile and address signals, and no signal before the transaction commits.
- `frontend/tests/customer-account-cache.test.mjs` — **11 tests** (`npm run test:account`): deduplication, cache-hit navigation, verification gating, and loading the gated datasets when the account becomes verified.
- `npm run test:realtime` — **10 tests** still pass (realtime configuration resolution, including the customer socket host order).
