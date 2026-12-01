# PHASE 16 — QUOTATIONS, INVOICING AND ADVANCED PAYMENTS
## COMPLETION REPORT (P16.1 – P16.9)

**Date:** 2026-11-30 (follow-up verification 2026-12-01)
**Branch:** `financial-workflow-integration`
**Design:** `docs/PHASE-16-QUOTATIONS-INVOICING-AND-ADVANCED-PAYMENTS-DESIGN.md`
**Phase 17:** not started.

Every status below is one of: **implemented and verified**, **implemented but not tested**, **tested with provider fakes**, **tested against real sandbox services**, **not verified**, **blocked by owner decision**. Nothing is reported as verified unless a command or capture in this session showed it.

**Follow-up, 2026-12-01.** The two technical items this report listed as open are closed. The MySQL 8.4 suite now runs in a single process with the Phase 15 concurrency test included (749 tests, 0 failures) after that test was changed to rebuild its disposable schema on teardown (§21). Dark-theme rendering of both new surfaces was captured in the running app, which exposed and fixed a contrast defect on the selected receipts row (§23). No commercial-document, payment or allocation behaviour changed.

---

## 1. Repository and implementation baseline

| Item | Value |
|---|---|
| Backend | Laravel 13.43.0 on PHP 8.4.28 |
| Database (runtime) | MySQL 8.4 |
| Frontend | React 19 + TypeScript + Tailwind 4 (Vite) |
| Baseline commit | `2e8b97b` — merge of PR #29 (`finalize-reservation-policy`) |
| Phase 15 permission fix (PR #29) | **Present.** `RoleAndPermissionSeeder` keeps `reservations.*` permissions, and `ReservationAuthorizationTest` covers it. Preserved unchanged. |
| Migrations | 74 existing; **0 added in Phase 16** |

The repository's own setup (external environment Git: `docker-compose.base44.yml`, `Dockerfile.backend`, `SETUP-NOTES.md`, `environment.json`) was reused as-is. No environment or service change was required: Phase 16 adds no service, dependency, secret or migration.

---

## 2. Existing commercial-document architecture findings

Confirmed as described in the design (§1): `commercial_documents` + `commercial_document_lines` + `commercial_document_histories` + `commercial_document_payment_schedules`; document numbering `QT-/INV-<YYYY>-<8-digit id>`; integer minor-unit totals computed server-side in `CommercialDocumentService::replaceLinesAndTotals()`; `draft → issued → accepted/declined/expired/cancelled` for quotations and `draft → issued → voided` for invoices; issue-time immutable snapshot in history; quote→invoice promotion that copies line snapshots and returns the existing invoice on replay.

One defect found and fixed: `CommercialDocument::promotedInvoice()` used `HasOne` without importing it, so the relation raised a class-not-found error when used.

---

## 3. Existing payment and allocation architecture findings

Confirmed: `payment_transactions` (single payer, `payment_purpose`), `payment_allocations`, `payment_allocation_operations` (unique `operation_reference` for idempotency), `payment_allocation_reversals`. `PaymentAllocationService` owns every balance: `invoiceOutstandingMinor()` = total − active allocations − applied credit; `allocate()` refuses over-allocation, cross-payer, cross-currency and duplicate document lines; `reverse()` writes a compensating row. Payment state (`unpaid` / `partially_paid` / `fully_paid`) is always derived.

No change was made to this layer.

---

## 4. Existing deposit and customer-credit integration findings

Confirmed: `payment_receipt_intents` (deposit/advance classification), `staff_deposit_records`, append-only `customer_credit_ledger_entries` (`designation`, `application`, `reversal`). `DepositReceiptService` is the single completion path for standalone receipts; `CustomerCreditService` validates payer, currency, balance and operation reference. No change was made.

---

## 5. Existing refund and credit-note integration findings

Confirmed: `refund_requests`/`refund_events` lifecycle with provider idempotency keys and derived `refundableMinor()`; credit notes as `commercial_documents` of type `credit_note`; `credit_reversal_requests` as compensating ledger entries. No change was made.

---

## 6. Files created and modified

**Created**

| File | Purpose |
|---|---|
| `docs/PHASE-16-QUOTATIONS-INVOICING-AND-ADVANCED-PAYMENTS-DESIGN.md` | P16.1 discovery and design |
| `docs/PHASE-16-QUOTATIONS-INVOICING-AND-ADVANCED-PAYMENTS-COMPLETION-REPORT.md` | This report |
| `backend/app/Services/CommercialDocumentNotifier.php` | Customer delivery of issued documents through the existing mail configuration |
| `backend/app/Services/CustomerPaymentHistoryService.php` | Read model for verified payments and receipts |
| `backend/app/Http/Controllers/Api/V1/CustomerPaymentController.php` | `GET /customer/payments`, `GET /customer/payments/{id}/receipt` |
| `backend/tests/Feature/Phase16CommercialWorkflowTest.php` | 9 tests / 63 assertions |
| `frontend/src/pages/customer/CustomerPaymentsPage.tsx` | Customer payments and receipts page |

**Modified**

| File | Change |
|---|---|
| `backend/app/Services/CommercialDocumentScheduleService.php` | Rounding-remainder absorption for percentage milestones; audited amendment (`payment_schedule_amended` + previous rows + optional reason) |
| `backend/app/Services/CommercialDocumentService.php` | Injects the notifier; notifies the customer once when a document is issued |
| `backend/app/Services/CommercialDocumentAccess.php` | Extracted `organisationIdsFor($customer, $permission)` so documents and payments share one rule |
| `backend/app/Services/ReservationPresenter.php` | Derived deposit + balance `payment_schedule` inside the existing `financials` block |
| `backend/app/Models/CommercialDocument.php` | Missing `HasOne` import |
| `backend/app/Http/Controllers/Api/V1/Admin/CommercialDocumentController.php` | Accepts and validates an optional amendment `reason` |
| `backend/routes/api.php` | Two customer receipt routes |
| `frontend/src/App.tsx` | `/account/payments` route |
| `frontend/src/pages/customer/CustomerAccountPage.tsx` | "Payments & receipts" link |
| `frontend/src/pages/customer/CustomerPaymentsPage.tsx` | Selected-payment highlight moved from an inline accent style to a border class (see §23) |
| `backend/tests/Feature/ReservationConcurrencyTest.php` | Rebuilds the disposable schema after every case so committed fixtures cannot leak into later tests (see §21) |
| `frontend/src/pages/admin/AdminCommercialDocumentsPage.tsx` | Amendment reason prompt, "Amend schedule" label, remainder help text |
| `docs/IMPLEMENTATION-LOG.md` | Phase 16 entry |

---

## 7. Migrations created and their purpose

**None.** Every gap was closed by extending existing services and presenters over existing tables. No column, table, enum or index was added, so nothing could be applied to a protected database.

---

## 8. Shared quotation implementation

Unchanged by design: creation, draft editing, issue (with expiry guard), customer accept/decline (with automatic expiry), cancellation, immutable issue snapshot and quote→invoice promotion all remain the single Stage 3 path shared by manual, catering, corporate, school and reservation quotations.

Added: the customer is notified once when a quotation is issued (§13).

Status: **implemented and verified** by the existing suites (`CommercialDocumentsTest`, `CommercialDocumentPromotionTest`, `CateringQuotationTest`, `CorporateQuotationTest`, `SchoolOrderCommercialAndProductionTest`) plus the new notification test.

---

## 9. Shared invoice implementation

Unchanged lifecycle and integrity rules. Verified by the same suites plus `PaymentAllocationTest`, `Stage4cCreditNoteTest` and the new Phase 16 tests: line snapshots, totals, partial payment, outstanding balance, void guard against active allocations, credit-note interaction and cross-customer restrictions.

Presentation: the customer invoice page keeps its print/PDF-via-browser output with restaurant branding, line items, totals, amount paid and outstanding balance. No PDF library was introduced.

Status: **implemented and verified**.

---

## 10. Payment schedule implementation

`CommercialDocumentScheduleService` extended in two ways:

1. **Rounding remainder (§7.3).** Percentage milestones are still resolved server-side in minor units. When the last milestone is percentage-based, it now absorbs the rounding difference, but only when that difference is at most one minor unit per percentage row. Percentages that genuinely overshoot (e.g. 30/30/50) are still rejected, and fixed-amount schedules must still add up exactly.
2. **Auditable amendment (§7.5).** A change to a document that already carries a schedule records `payment_schedule_amended` with the previous rows and an optional reason, instead of a generic update. Paid amounts are never rewritten because they are derived from allocations and applied credit. The Phase 12 rule that a catering invoice is scheduled *after* issue is preserved — schedules remain configurable on an issued invoice, but the change is now explicitly an amendment.

Status: **implemented and verified** (tests: remainder absorbed 333.33 + 333.33 + 333.34 = 1000.00; overshoot rejected; amendment history with previous rows and reason; no payment record created).

---

## 11. Reservation deposit integration

Deposit policy values were **not** touched: the 0.00% category defaults and the per-reservation snapshot, staff override and applied-percentage behaviour all remain exactly as Phase 15 left them.

What was added is a derived, read-only two-milestone schedule inside the existing `financials` block of the reservation payload: `deposit` (when a deposit is required, carrying the reservation's own percentage) followed by `balance`, with paid amounts applied deposit-first and statuses `paid` / `partially_paid` / `pending`. A 0% reservation reports a single balance milestone and no invented percentage. No due dates are set, because no payment-deadline policy has been approved. No schedule rows are written for reservations.

Status: **implemented and verified** (20% reservation → deposit 200.00 paid + balance 800.00 pending; 0% reservation → single balance 500.00 pending, zero schedule rows).

---

## 12. Catering, corporate and school integrations

- **Catering (Phase 12):** unchanged. The accepted-quotation requirement, invoice issuance, deposit row driving the confirmation amount, payment verification and allocation all remain. The schedule service change is backward compatible (`CateringQuotationService::schedule()` still works after issue).
- **Corporate (Phase 13):** unchanged. Organisation ownership, weekly periods, per-delivery-occurrence delivery charges, approval policy and `payment_state` derivation are untouched.
- **School (Phase 14):** unchanged. School account ownership, meal groups, dietary records, weekly menus, quotations/invoices and approval rules are untouched; dietary data is not exposed in any document output.

Status: **implemented and verified** by the existing suites (`CateringPaymentAndConfirmationTest`, `CateringQuotationTest`, `CateringFulfilmentTest`, `Corporate*`, `School*`) — all passing on both engines.

---

## 13. Payment gateway verification results

Paystack, Hubtel and Kora verification code is unchanged. No live gateway call was made and no live transaction was initiated. Gateway behaviour is covered only by **provider fakes** in the existing suites (`Stage4bCustomerOnlineDepositTest`, `PaymentAllocationTest`, `CateringPaymentAndConfirmationTest`, `ReservationDepositTest`), which pass.

**Not verified:** real sandbox/provider verification against live gateway credentials.

---

## 14. Payment allocation and customer-credit results

Unchanged and re-verified: over-allocation, cross-payer, cross-currency, duplicate-line and unverified-transaction rejection; reversal; credit designation and application with insufficient-credit and duplicate-application rejection. The new receipt surface reads allocations and designations but never writes them.

Status: **implemented and verified**.

---

## 15. Receipt and document-delivery implementation

**Receipts (new).** `CustomerPaymentHistoryService` + `CustomerPaymentController` expose `GET /customer/payments` (search, provider and date filters, pagination) and `GET /customer/payments/{id}/receipt`. Only receipts that are `payment_purpose = 'invoice'`, `succeeded`, verified **and** received, and not an order payment, are visible. Each receipt carries its own `RCPT-<transaction_reference>`, amount, currency, provider, method, allocated and credit amounts, the invoices it settled with their current outstanding balance, and a print/save-as-PDF control. No receipt row is stored and no provider reference or staff audit data is exposed.

**Notifications (new).** `CommercialDocumentNotifier` sends a plain-text message through the application's existing mail configuration when a quotation or invoice is issued — never for a draft, never twice for the same issue, never including internal notes, and never blocking or rolling back the issue when delivery fails.

Status:
- Receipt API and page: **implemented and verified** (feature tests + live browser check).
- Document notification: **implemented and verified** as *handed to the mail transport* (array transport in tests: 0 messages for a draft, 1 for the issue, still 1 after a refused second issue; recipient asserted).
- **Not delivered through a real provider.** The sandbox and the test harness run `MAIL_MAILER=log`/`array`, so no real customer email was sent.
- Payment-schedule reminders, outstanding-balance notices and SMS delivery are **not implemented** — they need an owner-approved deadline/reminder policy and an approved SMS provider (P16-DEC-03).

---

## 16. Customer portal changes

New `/account/payments` page (linked from the account page): verified payment list with search, an expandable receipt with the print/save control, the invoices each payment settled and their remaining balance. Existing quotation/invoice pages (view, print, accept/decline, payment schedule) are unchanged.

Access: individual documents and payments are scoped to the customer's own `customer_id`; organisation payments require an active membership **and** the organisation `financials.view` permission. Another customer's receipt answers 404, exactly like a missing one.

Status: **implemented and verified** in tests and in the running app at mobile and desktop widths.

---

## 17. Staff and admin workspace changes

The existing commercial-documents workspace keeps its register, draft editor, issue/void/promote actions and schedule editor. Changed here: the schedule editor now labels the action **"Amend schedule"** once an issued document already carries a schedule, asks for a reason, and states that paid amounts come from verified payments rather than the plan.

Status: **implemented and verified** — the panel rendered the milestone rows ("Deposit · 30% · Due 2026-12-07 — GHS 150.00 · Paid", "Balance · Due 2026-12-30 — GHS 350.00 · Partially Paid"), the settled/outstanding summary and the amendment label at mobile and desktop.
**Not automatically verified:** the amendment save gesture itself, because it opens a browser `window.prompt` for the reason (the same pattern the existing void action uses) and the automation cannot answer a native dialog. The amendment path is covered by the backend test.

---

## 18. Permissions and authorization tests

No new permission was introduced. Verified in `Phase16CommercialWorkflowTest`:

| Case | Result |
|---|---|
| Schedule management requires `commercial_documents.manage` | Existing test still passes (403 for a view-only role) |
| Schedule change on a voided document | 409 (existing test still passes) |
| Customer reads own receipt | 200 |
| Another customer reads the receipt | 404, and their list is empty |
| Organisation member without `financials.view` | Empty list, 404 on the receipt |
| Same member after `financials.view` is granted | Sees the organisation receipt |
| Pending/unverified receipt requested as a receipt | 404 |
| Issue notification requires a real issue transition | Second issue attempt 409, no second notification |

Status: **implemented and verified** (backend enforcement; the frontend only hides controls).

---

## 19. Backend test results

- SQLite (in-memory, forced by the harness): **749 tests, 4319 assertions, 0 failures, 5 skipped** — the 5 skips are the MySQL-only concurrency cases.
- New Phase 16 file: **9 tests, 63 assertions, all passing**.
- Command: `vendor/bin/phpunit` inside the `api` service.

---

## 20. Frontend test and production-build results

- `npm run build` (`tsc -b` + Vite build + postbuild): **passes**.
- `npm run lint` (oxlint): **0 errors**, 90 warnings — all pre-existing React Compiler advisories in untouched files; the new page produces none.
- `npm run test:rbac`: 12 pass / 0 fail. `npm run test:customers`: 19 pass / 0 fail.

---

## 21. MySQL version and concurrency results

Engine: **MySQL 8.4** (`mysql:8.4` service), disposable database `special_delicacies_mysql_test` (guarded as an approved `_test` database by `Tests\TestCase`).

- Full suite on MySQL, single process, concurrency test included: **749 tests, 4331 assertions, 0 errors, 0 failures** (`vendor/bin/phpunit -c phpunit.mysql.xml`, 8m16s).
- `ReservationConcurrencyTest` alone on MySQL: **5 tests, 12 assertions, passing**.

The first full MySQL run of this phase reproduced 24 errors + 10 failures. Cause (reproduced, not guessed): `ReservationConcurrencyTest` must commit rows so its forked processes can see them, and those committed rows leaked into later test classes in the same process, producing duplicate-key errors and inflated counts in the Stage 4B deposit suites. Fixed at the source in that test: it now rebuilds the disposable schema in `tearDown()` as well as in `setUp()`, so a committed fixture cannot outlive its own case. After the change the whole suite runs in one process with no exclusions and no failures.

Phase 16 itself adds no locking path: schedule writes reuse the existing `lockForUpdate()` document lock, and receipts are read-only.

---

## 22. Browser verification across desktop, tablet and mobile

Driven in the live preview against the running compose stack, signed in through the app's own forms with a temporary preview account (since deleted):

| Surface | Mobile (675 px) | Desktop | Notes |
|---|---|---|---|
| Customer payments list | Rendered, no sideways scroll, receipt row with reference/date/provider/amount/status | Same content in the two-column layout | No console errors |
| Customer receipt panel | Reference, invoice, `GHS 200.00 outstanding`, verified status, print control | Same | No console errors |
| Staff schedule panel | Milestones, statuses, settled/outstanding summary, "Amend schedule", remainder help text | Same | No console errors |

Tablet was not captured separately; the pages are fluid between the mobile and desktop captures and reported no horizontal overflow at either width.

---

## 23. Light, Dark and System theme verification

- **Light / System (resolved to light):** verified in the captures above; both new surfaces use only the shared `--color-*` tokens.
- **Dark:** verified in the running app by driving the application's own theme control until `document.documentElement.dataset.theme === "dark"` (asserted) and capturing both new surfaces. The customer receipt panel renders on `--color-surface` `#29211c` with `--color-text` `#f5eee5` and an accent heading `#d58c63`; the staff payment-schedule panel renders the two milestones ("Deposit · 30% · Due 2026-12-07 — GHS 150.00 · Paid", "Balance · Due 2026-12-30 — GHS 350.00 · Partially Paid"), the settled/outstanding summary and the "Amend schedule" action with a readable heading colour `rgb(245, 238, 229)`. No hard-coded colour exists outside the print stylesheet, which intentionally forces black-on-white for printing.

**Defect found and fixed during this check.** The selected payment row on the receipts page was rendering as a light card in dark mode. Cause: `index.css` raises any button whose inline `style` attribute mentions the accent token (`button[style*="var(--color-accent)"]`) to a filled accent surface with `!important`. The row used an inline `borderColor: var(--color-accent)` for its selected state, so it was caught by that rule, while its secondary text kept the dark-theme `--color-text-secondary` (`#c5b5a8`) — light grey on light peach. The selected state is now a border class (`border-[var(--color-accent)]`) instead of an inline style, which the rule no longer matches. Verified afterwards: the row keeps `background-color: rgb(41, 33, 28)` with `color: rgb(245, 238, 229)` and secondary text `rgb(197, 181, 168)`. `npm run build` still passes.

---

## 24. Regression results for Stages 1–4C and Phases 12–15

All existing suites were run unchanged and none was weakened or removed:

- SQLite: 749 tests / 4319 assertions, 0 failures.
- MySQL 8.4: 749 tests / 4331 assertions, 0 failures, single process, no exclusions (see §21).
- Frontend unit suites and the production build pass.

Covered areas include Stage 3 commercial documents, Stage 4A allocation, Stage 4B credit/deposits, Stage 4C refunds/credit notes/reversals, Phase 12 catering, Phase 13 corporate, Phase 14 school, Phase 15 reservations.

---

## 25. Database safety confirmation

- No migration was created, so no schema change was applied anywhere.
- The protected databases (`special_delicacies_db`, `special_delicacies`, `special_delicacies_stage4a_test`, `special_delicacies_stage4a_acceptance_test`, `special_delicacies_stage4b_test`, `special_delicacies_preview_test`) were never migrated, reset, seeded or truncated. The harness guard refused nothing because nothing attempted them.
- Automated tests ran on in-memory SQLite and on the disposable `special_delicacies_mysql_test` database.
- Live browser checks used temporary records in the sandbox development database (`special_delicacies`): one customer, one invoice with two schedule rows, one verified payment and its allocation. All of them, plus the API token used for a direct endpoint check, were deleted afterwards; the database is back to 0 customers / 0 documents / 0 payments / 0 schedules.

---

## 26. Remaining business decisions

| ID | Decision | Current state |
|---|---|---|
| P16-DEC-01 | Reservation deposit percentages per category | 0.00% preserved exactly; not changed |
| P16-DEC-02 | Catering deposit percentage / default schedule | Per-request custom terms kept; no default invented |
| P16-DEC-03 | Payment due-date, reminder and outstanding-balance notice policy | Not implemented; milestones may carry a staff-entered date only |
| P16-DEC-04 | Late-payment or penalty policy | Not implemented |
| P16-DEC-05 | Cancellation / forfeiture of reservation deposits | Not implemented; Stage 4C refunds only |
| P16-DEC-06 | Automatic emailing of documents on issue | Implemented behind the existing mail configuration (log transport here); owner to confirm production delivery and wording |
| P16-DEC-07 | Whether a schedule amendment must carry a mandatory reason | Reason optional but always recorded |

---

## 27. Known defects and limitations

1. **Schedule amendment gesture not automated** — the reason prompt is a native dialog (§17); the amendment path itself is covered by the backend test.
2. **No real email delivery** — notifications reach the mail transport only; no real customer was emailed.
3. **No SMS** — no approved provider is configured; nothing was faked.
4. **No automatic reminders, penalty or forfeiture logic** — deliberately absent pending owner policy.
5. **No multi-document automatic allocation** — the existing manual allocation across eligible documents is preserved; no automatic cross-document rule was added.
6. **Same inline-accent pattern in older admin surfaces.** The `index.css` rule described in §23 also catches pre-existing buttons that put `var(--color-accent)` in an inline style (for example the document register rows on the staff documents page). They are outside this phase's scope and were not changed; the Phase 16 receipts row was fixed because it is a new surface.
7. Pre-existing, unrelated: the public `/content` polling loop still runs on pages that fetch site content.

Two defects reported in the first version of this report are now closed: the MySQL full-suite isolation failure (§21) and the unverified dark-theme rendering, which also surfaced and fixed the receipts-row contrast defect (§23).

---

## 28. Phase 17 confirmation

Phase 17 (Production Planning and Fulfilment) was **not started**. No production-planning, fulfilment, reporting or reconciliation screen was added. The existing Stage 4D design documents remain untouched.

---

## 29. Routing fix — direct URL access, deep-linking and refresh (2026-12-01)

### 29.1 Root cause

The 404 was produced by the **web server**, not by Laravel, React Router, an authentication guard or a missing route definition.

The frontend is served as a static site from `frontend/dist`. A static server resolves a request path to a file, so `/admin/customers` and `/catering` had no file to serve and the site answered **404 with the server's own error body** (`text/html`, 154 bytes, no `<div id="root">`) before React ever ran. The same routes rendered correctly when reached through an in-app link, which is why the defect only appeared on a direct visit, a bookmark, a new tab or a refresh.

Two things combined to hide it:

1. **No SPA fallback on the frontend site.** ServBay serves the frontend through Nginx, and the site had no `try_files … /index.html` rule.
2. **`frontend/scripts/postbuild.js` compensated with a hardcoded route list.** It copied `index.html` into `dist/<route>/index.html` for 44 fixed paths and wrote an Apache-only `.htaccess` that Nginx ignores. Any route missing from that list — and every parameterized route — had no fallback at all. `/admin/customers`, `/catering`, `/account/payments`, `/account/documents`, `/account/reservations`, `/reservations`, `/admin/refunds`, `/admin/credit-notes`, `/admin/credit-reversals`, `/admin/weekly-menus`, `/admin/schools`, `/admin/school-orders`, `/admin/corporate-orders`, `/admin/catering`, `/admin/reservations` and roughly twenty-five others were never generated. The list had already needed patching twice for the same reason (Phase 5 → `admin/tables`, `admin/qr-codes`; Phase 6 → the same plus `table`), which is what a route list duplicated by hand always does.

A third, independent defect: the router's catch-all was `<Route path="*" element={<Navigate to="/" replace />} />`, so an unknown URL silently rendered the homepage instead of a not-found state.

Reproduced on the unmodified build, served by a stock Nginx with no rewrite rules:

| Request | Response |
|---|---|
| `GET /` | 200, SPA document |
| `GET /admin` | 301 → `/admin/` → 200 (the generated directory) |
| `GET /admin/customers` | **404**, 154-byte Nginx error body |
| `GET /catering` | **404** |
| `GET /invoices`, `/quotations`, `/account/payments`, `/reservations` | **404** |

### 29.2 Configuration and code changed

| File | Change |
|---|---|
| `frontend/deploy/nginx/spa-fallback.conf` | **New.** The Nginx rules for the frontend site: static assets served from disk with a genuine 404 when missing, everything else served `index.html` in place via `try_files $uri $uri/ /index.html` — no redirect, so the URL, query string and fragment are preserved. |
| `frontend/scripts/postbuild.js` | **Rewritten.** The hardcoded route-directory copy and the duplicate `404.html` are gone; the build now writes one correct Apache `.htaccess` (real files as-is, missing assets 404, every other path rewritten to `index.html`) and fails loudly if `dist/index.html` is absent. |
| `frontend/src/pages/public/NotFoundPage.tsx` | **New.** The application's own not-found state: the requested path, a 404 heading, and links home and to the menu. |
| `frontend/src/App.tsx` | The `*` catch-all renders `NotFoundPage` instead of redirecting to `/`; the now-unused `Navigate` import was dropped. No other route, guard or lazy import was touched. |
| `docs/INSTALLATION-GUIDE.md` | New §6.4 documenting the required web-server rule for Nginx and Apache. |

No dependency was added or changed, and no backend, migration, model, service or controller was touched.

### 29.3 How the fallback separates the three kinds of request

- **Frontend routes** — any path with no matching file is answered with `index.html` (200) and React Router resolves it. Nested and parameterized paths (`/reservations/:reference`, `/account/schools/:organisationId/orders/:reference`, `/table/:token`, `/delivery/confirmation/:orderNumber`) go through the same rule and the browser never sees a different URL.
- **Static assets** — a path with a file extension is served from disk and answered with a real 404 when absent, so a missing bundle returns `404` instead of HTML the browser would try to execute as JavaScript.
- **API requests** — untouched. The API keeps its own host (`api.special-delicacies.local` → `backend/public` with its own `.htaccess` and front controller). Nothing was added to the frontend site that could swallow `/api/*`, and no Laravel catch-all route was created.

### 29.4 Route inventory tested

The inventory was read from `frontend/src/App.tsx` and every registered path was requested directly: **85 paths** covering the public site (`/`, `/about`, `/menu`, `/gallery`, `/contact`, `/catering`, `/catering/track`, `/reservations`, `/reservations/:reference`), the delivery and payment flows (`/delivery`, `/delivery/checkout`, `/delivery/confirmation/:orderNumber`, `/payment/result`, `/track-order`), the customer portal (login, register, password recovery, account, organisations, addresses, deposits, documents, payments, document detail, reservations, catering, and the corporate and school portals with all their nested and parameterized children), the staff shell (`/admin` plus all its children, including `/admin/customers`, `/admin/commercial-documents`, `/admin/financials`, `/admin/payment-allocations`, `/admin/customer-credit`, `/admin/refunds`, `/admin/credit-notes`, `/admin/credit-reversals`, `/admin/reservations`, `/admin/catering`, `/admin/catering/production`, `/admin/schools`, `/admin/school-orders`, `/admin/school-orders/production`, `/admin/weekly-menus`, `/admin/corporate-orders`), the admin sign-in and password routes, and `/table` with a 64-character token.

**Result: 85 / 85 returned `200` with `text/html` and the SPA document (`<div id="root">`), 0 failures**, against the production build served by Nginx with the new configuration.

Also checked: `/admin/customers?page=2&q=ama` and `/account/schools/7/orders/SCO-1?tab=items` (query string preserved); real assets (`/assets/index-*.js`, `/assets/index-*.css`, `/favicon.svg`, `/icons.svg`) → 200 with the correct content type; missing assets (`/assets/missing-abc123.js`, `/assets/missing-abc123.css`, `/img/missing.png`) → **404 with no SPA document in the body**.

### 29.5 Development verification

Vite's dev server already answered every path with the SPA document, so the routing defect was never visible there; it was reproduced against the built output instead (§29.1). In the running development app:

- `/catering` rendered the catering request page at its own URL.
- `/definitely-not-a-route-xyz` rendered the new not-found page, kept the URL (no redirect to `/`), set the document title to `Page not found | Special Delicacies`, and displayed the requested path.
- `/admin/customers` and `/admin/commercial-documents` redirected to `/admin/login` through the existing `ProtectedRoute` guard — an application-level sign-in screen, not an infrastructure 404.
- `/account/documents` redirected to `/account/login` through the existing `CustomerProtectedRoute` guard.
- Back and forward across `/menu` → `/catering` restored the correct route and page each time; `/track-order?order=SD-123&phone=0244000000` kept its query string and rendered the tracking page.
- No console errors were logged in any of these navigations.

### 29.6 Production-build verification

`npm run build` (`tsc -b` + Vite + the rewritten postbuild) passed. The build output was served by Nginx using the `location` blocks from `frontend/deploy/nginx/spa-fallback.conf` (only `listen` and `root` adjusted for the test container), and the full 85-route sweep, the asset checks and the missing-asset checks above were run against it. The generated `dist/.htaccess` was reviewed and carries the same three rules for Apache.

### 29.7 Authentication and permission behaviour

Protected routes keep their guards: a signed-out browser requesting `/admin/customers`, `/admin/commercial-documents`, `/admin/financials` or `/account/payments` directly is sent to the matching sign-in screen by `ProtectedRoute` / `CustomerProtectedRoute`, and a staff account without the required permission still gets the existing `403 — Access denied` panel. The fallback changes only which document the server hands back; it does not bypass, weaken or reorder a guard. Signed-in and insufficient-permission checks were **not** re-driven in this pass (no test account was signed in); they remain covered by the RBAC suite (`test:rbac`, 12/12) and the existing route-protection tests.

### 29.8 Regression checks

- `npm run build` — pass (`tsc -b` + Vite + postbuild).
- `npm run lint` (oxlint) — 0 errors, 90 pre-existing warnings.
- `npm run test:rbac` — 12/12 pass; `npm run test:customers` — 19/19 pass.
- Laravel API untouched: `/api/v1/health` → `200 application/json`; an unknown API route → `404 application/json` with `Accept: application/json` (unchanged Laravel behaviour).
- Backend code, migrations, seeders, financial services and the Phase 16 document, payment and receipt flows were not modified; the MySQL isolation fix (§21) and the dark-theme receipt fix (§23) are intact.

### 29.9 Remaining limitations

1. **The Nginx rule has to be applied to the ServBay site once.** The file lives in the repository, but ServBay's virtual-host configuration lives outside it; until §6.4 of the installation guide is followed, the frontend site keeps answering 404 for deep links. The Apache `.htaccess` covers an Apache-served site only when overrides are allowed.
2. **`/quotations` and `/invoices` are not registered routes.** They appeared among the reported examples, but the router serves those screens at `/admin/commercial-documents`, `/admin/financials`, `/account/documents` and `/account/payments`. Those two URLs now render the application's not-found page instead of an infrastructure 404; turning them into aliases would be a new route decision, not a routing fix, so it was not done.
3. **Fragments were not exercised in an automated check.** A fragment is never sent to the server, so the fallback cannot affect it.
4. **The production-served build was verified at HTTP level.** The 85-route sweep ran against the Nginx-served build; the in-browser rendering checks ran against the development server, which serves the same source and the same router.

### 29.10 Second verification pass — router-derived inventory and production-served browser checks (2026-12-01)

This pass re-checked the §29 fix on the current branch (`fix-routing-404`, based on the Phase 16 merge `afe961c`) without changing routing behaviour, the fallback rules or any Phase 16 code. Nothing in §29.1–§29.9 was reverted: the MySQL isolation fix (§21) and the dark-theme receipt fix (§23) are untouched.

**The inventory is now derived from the router.** §29.4 used a hand-written list of 85 paths. `frontend/scripts/verify-spa-routes.mjs` (new, `npm run verify:spa`) reads `frontend/src/App.tsx`, walks the nested `<Route>` tree, skips the `*` catch-all and substitutes a sample segment for every `:param`. The inventory can therefore never drift from the router the way the old `postbuild.js` route list did. It registers **84 concrete URLs**:

`/`, `/about`, `/menu`, `/gallery`, `/contact`, `/catering`, `/catering/track`, `/reservations`, `/reservations/:reference`, `/delivery`, `/delivery/checkout`, `/delivery/confirmation/:orderNumber`, `/payment/result`, `/track-order`, `/table`, `/table/:token`, `/account/login`, `/account/register`, `/account`, `/account/password/forgot`, `/account/password/reset`, `/account/organisations`, `/account/organisations/:organisationId`, `/account/addresses`, `/account/deposits`, `/account/documents`, `/account/documents/:documentType/:documentId`, `/account/payments`, `/account/reservations`, `/account/reservations/:reference`, `/account/catering`, `/account/catering/:reference`, `/account/corporate`, `/account/corporate/:organisationId/menu`, `/account/corporate/:organisationId/orders`, `/account/corporate/:organisationId/orders/new`, `/account/corporate/:organisationId/orders/:reference`, `/account/schools`, `/account/schools/:organisationId`, `/account/schools/:organisationId/students`, `/account/schools/:organisationId/menus`, `/account/schools/:organisationId/orders`, `/account/schools/:organisationId/orders/new`, `/account/schools/:organisationId/orders/:reference`, `/admin`, `/admin/login`, `/admin/password/forgot`, `/admin/password/reset`, `/admin/menu-overview`, `/admin/categories`, `/admin/items`, `/admin/tables`, `/admin/seating-areas`, `/admin/reservations`, `/admin/qr-codes`, `/admin/waiter`, `/admin/kitchen`, `/admin/reverb`, `/admin/delivery`, `/admin/delivery-zones`, `/admin/staff`, `/admin/roles`, `/admin/orders`, `/admin/settings`, `/admin/content`, `/admin/audit-logs`, `/admin/profile`, `/admin/financials`, `/admin/payment-allocations`, `/admin/customer-credit`, `/admin/commercial-documents`, `/admin/catering`, `/admin/catering/production`, `/admin/weekly-menus`, `/admin/corporate-orders`, `/admin/schools`, `/admin/school-orders`, `/admin/school-orders/production`, `/admin/refunds`, `/admin/credit-notes`, `/admin/credit-reversals`, `/admin/customers`, `/admin/chat`, `/admin/chat/settings`.

**Root cause reproduced again, on the unmodified build.** The same `dist/` served by a stock Nginx with no rewrite rule answered `/` → `200`, and `/admin/customers`, `/catering`, `/menu`, `/track-order` → **404 with Nginx's own 154-byte `text/html` error body** and no `<div id="root">`. The responsible layer is the web server, before React, Laravel or any guard runs.

**Production build served by Nginx with the fallback.**

| Check | Result |
|---|---|
| `npm run build` (`tsc -b` + Vite + postbuild) | pass |
| `npm run verify:spa` against `dist/` served with `frontend/deploy/nginx/spa-fallback.conf` | **84 / 84 → `200`, `text/html`, body contains `<div id="root">`; 0 failures** |
| Assets referenced by `dist/index.html` (`/assets/*.js`, `/assets/*.css`, `/favicon.svg`, `/icons.svg`) | `200` with the correct content type |
| `/assets/missing-verify-404.js`, `/assets/missing-verify-404.css`, `/img/missing-verify-404.png` | **`404`, no SPA document in the body** |
| `/api/v1/health` on the API host | `200 application/json` |
| unknown API route with `Accept: application/json` | `404 application/json` (Laravel unchanged) |

**Production build in the browser** (the built `dist/`, not the dev server):

| Check | Result |
|---|---|
| Direct load of `/catering` | catering request page rendered at `/catering` |
| Direct load of `/admin/customers` signed out | the app's own sign-in screen at `/admin/login` — a guard redirect, not an infrastructure 404 |
| Sign in as the seeded super-admin, then `/admin/customers` | Customers page rendered (heading, toolbar, empty-state table) |
| Nested admin routes: `/admin`, `/admin/financials`, `/admin/commercial-documents`, `/admin/catering`, `/admin/refunds`, `/admin/credit-notes`, `/admin/credit-reversals`, `/admin/weekly-menus`, `/admin/schools`, `/admin/school-orders`, `/admin/corporate-orders`, `/admin/payment-allocations`, `/admin/customer-credit`, `/admin/staff`, `/admin/roles`, `/admin/settings` | all rendered; none answered 404 and none was wrongly denied for a super-admin |
| Parameterized `/reservations/SD-RES-000123` | reservation status page rendered at that URL |
| Unknown `/definitely-not-a-page` | the application's not-found page, URL preserved, no redirect to `/` |
| Themes on `/admin/customers` | System → Light → Dark; body background `rgb(250, 247, 242)` → `rgb(25, 21, 18)` |
| Console | no errors |

**Development server (Vite).** Direct access to `/catering`, `/menu`, `/admin/customers`, `/admin/commercial-documents`, `/admin/financials` and `/reservations/SD-RES-9` all rendered at their own URLs; `/admin/customers` signed out redirected to `/admin/login` through `ProtectedRoute`; `/definitely-not-a-page` rendered the not-found page; no console errors. Vite provides its own SPA fallback, so the dev server never reproduced the defect — the built output is what proves the fix.

The staff session token lives in `sessionStorage` by design, so a **refresh** in the same tab keeps the session while a brand-new tab starts signed out. Refresh and direct-URL behaviour were therefore exercised in the same tab, and the signed-out state was exercised separately.

**Files added in this pass**

| File | Change |
|---|---|
| `frontend/scripts/verify-spa-routes.mjs` | **New.** Derives every registered route from `src/App.tsx` and asserts the SPA document, asset loading, genuine asset 404s and API separation against any running build. |
| `frontend/package.json` | `verify:spa` script. No dependency added or changed. |
| `docs/INSTALLATION-GUIDE.md` | §6.4 now includes the `npm run verify:spa` check against the ServBay site. |

**Still not registered routes:** `/admin/organisations`, `/quotations` and `/invoices`. The router serves those screens at `/account/organisations`, `/admin/commercial-documents`, `/admin/financials`, `/account/documents` and `/account/payments`. Those three URLs render the application's not-found page instead of an infrastructure 404; adding aliases would be a new route decision, not a routing fix.

**Remaining limitation (unchanged from §29.9):** the Nginx rule has to be applied once to the ServBay frontend site. The repository carries the rule and now also the command that proves it, but ServBay's virtual-host configuration lives outside the repository. `npm run verify:spa` with `SPA_BASE_URL=https://special-delicacies.local` reports the current 87-route result against the real site once the rule is in place (§29.11).

### 29.11 Re-verification after the Phase 17 routes (2026-12-01)

The router gained three staff workspaces after §29.4–§29.10 were written: `/admin/production`, `/admin/production/packaging` and `/admin/production/dispatch`. No routing configuration changed for them, and none was needed — the fallback rule answers every path the site holds no file for, and `verify:spa` derives its inventory from `src/App.tsx`, so the new routes were picked up automatically.

Re-check performed against HEAD:

| Step | Result |
|---|---|
| `npm run build` in `frontend/` (`tsc -b` + Vite + postbuild) | passed; `dist/.htaccess` rewritten |
| `frontend/dist` served by a stock `nginx:alpine` with the two `location` blocks from `frontend/deploy/nginx/spa-fallback.conf` (only `listen` and `root` adjusted) | served |
| `npm run verify:spa` (`SPA_BASE_URL` = the Nginx container, `SPA_API_BASE_URL` = the running Laravel API) | **87 / 87 registered routes → 200 `text/html` with the SPA document, 0 failures** |
| Document assets (`/assets/index-*.js`, `/assets/index-*.css`, `/favicon.svg`, `/icons.svg`) | 200 with the correct content type |
| Missing assets (`/assets/missing-verify-404.js`, `.css`, `/img/missing-verify-404.png`) | 404, and no SPA document in the body |
| API separation (`/api/v1/health` 200 JSON, an unknown `/api/v1/*` path 404 JSON) | passed |

The inventory grows with the router — 84 when the script was added, 85 in the hand-written sweep of §29.4, 87 now — so the forward-looking figures below use the current count.

One correction to §29.10: `docs/INSTALLATION-GUIDE.md` §6.4 offered `npm run preview` (Vite's preview server) as an alternative target for `verify:spa`. It is not suitable — measured on this build, `vite preview` answered `/assets/missing-abc123.js` and `/img/missing.png` with `200 text/html` (the SPA document), so the script's missing-asset assertions fail against a correct build. The guide now points the check at a server that applies the Nginx rules, and says why the preview server cannot be used.

---

## Final acceptance classification

**READY FOR OWNER ACCEPTANCE — no open technical defect in this phase**

The core Phase 16 workflows are implemented on the existing architecture and verified: staged payment milestones with server-side rounding, auditable schedule amendments, customer receipts and payment history with organisation permission scoping, issue notifications through the existing mail path, and a derived deposit/balance schedule for reservations that changes no policy value. The full backend suite passes in a single process on SQLite (749 tests) and on MySQL 8.4 (749 tests), the frontend builds and its tests pass, and both changed surfaces were checked in the running app in light and dark.

The direct-URL routing defect reported after this phase is fixed and documented in §29: the cause was the frontend site's missing SPA fallback, not React Router. Every one of the routes registered in the router — 87 at the time of the re-verification in §29.11, re-derived from `App.tsx` rather than from a hand-written list (§29.10) — was requested directly against the production build served by Nginx and answered 200 with the SPA document, missing assets still return a genuine 404, the Laravel API is untouched, and unknown paths now render the application's own not-found page. Applying the Nginx rule from `frontend/deploy/nginx/spa-fallback.conf` to the ServBay site is the one remaining step, and it is a deployment action, not a code change.

What still needs the owner is policy and production configuration, not implementation:
- seven owner decisions remain open (§26), including every deposit, deadline, reminder and penalty policy;
- real customer email and SMS delivery need the production mail configuration and an approved SMS provider (§15, P16-DEC-06);
- payment-schedule reminders, late-payment handling and deposit forfeiture stay unimplemented until those decisions exist.

**Phase 16 is not marked accepted.** The project owner decides.
