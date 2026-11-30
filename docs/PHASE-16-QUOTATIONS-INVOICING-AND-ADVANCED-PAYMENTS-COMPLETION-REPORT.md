# PHASE 16 — QUOTATIONS, INVOICING AND ADVANCED PAYMENTS
## COMPLETION REPORT (P16.1 – P16.9)

**Date:** 2026-11-30
**Branch:** `financial-workflow-integration`
**Design:** `docs/PHASE-16-QUOTATIONS-INVOICING-AND-ADVANCED-PAYMENTS-DESIGN.md`
**Phase 17:** not started.

Every status below is one of: **implemented and verified**, **implemented but not tested**, **tested with provider fakes**, **tested against real sandbox services**, **not verified**, **blocked by owner decision**. Nothing is reported as verified unless a command or capture in this session showed it.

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

- Full suite on MySQL with the Phase 15 concurrency test included: 24 errors + 10 failures.
- Full suite on MySQL **excluding** `ReservationConcurrencyTest`: **744 tests, 4319 assertions, all passing**.
- `ReservationConcurrencyTest` alone on MySQL: **5 tests, 12 assertions, passing**.

Cause of the discrepancy (diagnosed, not guessed): `ReservationConcurrencyTest` must commit rows so its forked processes can see them, and those committed rows (e.g. `reservation_categories.code = 'table'`) leak into later tests in the same process, producing duplicate-key errors and inflated counts. This is a **pre-existing isolation characteristic of the opt-in MySQL run in a Phase 15 test**, not a Phase 16 regression — the failing set is exactly the tests that require a clean slate, and they pass in isolation. It was left unchanged because Phase 16 must not modify unrelated modules; it is listed as a known defect (§27).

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
- **Dark:** the header theme control was driven and the document root switched to `data-theme="dark"` (asserted), but the dark-mode capture of the receipt did not complete before the verification call timed out (a subsequent attempt hit the app's login throttle). **Dark-mode rendering of the new surfaces is therefore not visually verified.** No hard-coded colour was added outside the print stylesheet, which intentionally forces black-on-white for printing.

---

## 24. Regression results for Stages 1–4C and Phases 12–15

All existing suites were run unchanged and none was weakened or removed:

- SQLite: 749 tests / 4319 assertions, 0 failures.
- MySQL 8.4: 744 tests / 4319 assertions, 0 failures (with the Phase 15 concurrency test run separately, see §21).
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

1. **MySQL full-suite isolation (pre-existing, Phase 15 test).** `ReservationConcurrencyTest` commits rows that leak into later tests, producing 24 errors + 10 failures in a single-process MySQL run. Excluding it, the suite is clean; the test itself passes in isolation. Not fixed, to avoid touching an unrelated module.
2. **Dark theme rendering not visually verified** for the new surfaces (§23).
3. **Schedule amendment gesture not automated** — the reason prompt is a native dialog (§17).
4. **No real email delivery** — notifications reach the mail transport only; no real customer was emailed.
5. **No SMS** — no approved provider is configured; nothing was faked.
6. **No automatic reminders, penalty or forfeiture logic** — deliberately absent pending owner policy.
7. **No multi-document automatic allocation** — the existing manual allocation across eligible documents is preserved; no automatic cross-document rule was added.
8. Pre-existing, unrelated: the public `/content` polling loop still runs on pages that fetch site content.

---

## 28. Phase 17 confirmation

Phase 17 (Production Planning and Fulfilment) was **not started**. No production-planning, fulfilment, reporting or reconciliation screen was added. The existing Stage 4D design documents remain untouched.

---

## Final acceptance classification

**CONDITIONALLY READY**

The core Phase 16 workflows are implemented on the existing architecture and verified: staged payment milestones with server-side rounding, auditable schedule amendments, customer receipts and payment history with organisation permission scoping, issue notifications through the existing mail path, and a derived deposit/balance schedule for reservations that changes no policy value. The full backend suite passes on SQLite (749 tests) and on MySQL 8.4 (744 tests, plus the concurrency suite separately), the frontend builds and its tests pass, and both changed surfaces were checked in the running app.

The classification is not READY FOR OWNER ACCEPTANCE because:
- seven owner decisions remain open (§26), including every deposit, deadline, reminder and penalty policy;
- dark-theme rendering of the new surfaces is not visually verified;
- the MySQL full-suite run still carries a pre-existing isolation defect from a Phase 15 concurrency test.

**Phase 16 is not marked accepted.** The project owner decides.
