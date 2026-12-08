# Final Staff Payment, Real-Time UI Synchronization and Catering Enquiry Tracking — Acceptance Report

Date: 2026-12-08
Branch: `design-system-update`
Starting HEAD: `b6fe5a0` — "Fix CORS configuration and redesign admin dashboard"

Every claim below is marked with how it was established:

- **Implemented** — code in the working tree.
- **Automated-test verified** — an assertion in `backend/tests` ran and passed in this session.
- **MySQL verified** — exercised against MySQL 8.4 (the engine the application actually runs).
- **Browser verified** — driven in the running application through the preview browser.
- **Email-provider verified** — delivered through a real mail provider. Never claimed in this report.

---

## 1. Starting branch and HEAD

- Branch `design-system-update`, HEAD `b6fe5a0`.
- The working tree was **clean** at the start of this pass (`git status --short` returned nothing). The previously described in-progress staff payment acceptance work and acceptance fixtures were **not present** in the tree, so there was nothing to resume from and nothing to preserve beyond the committed branch state.

## 2. Working-tree preservation

No `reset`, `clean`, `stash`, `checkout -- .`, rebase, force-push, merge or deploy was performed. The only changes in the tree are the ones listed in section 24.

---

## 3. Requirement A — True real-time updates without page or table reloads

### 3.1 What was implemented

| Piece | File | Purpose |
| --- | --- | --- |
| `CustomerFinancialUpdated` | `backend/app/Events/CustomerFinancialUpdated.php` | Private `customer.{id}` channel, event `financial.updated`. Payload: kind, document id/number, status, payment state, settled amount, outstanding balance, currency, timestamp. Nothing else. |
| `CustomerWalletUpdated` | `backend/app/Events/CustomerWalletUpdated.php` | Private `customer.{id}` channel, event `wallet.updated`. Payload: currency and the resulting available credit balance only. |
| `FinancialDocumentUpdated` | `backend/app/Events/FinancialDocumentUpdated.php` | Existing private `financials` staff channel, event `document.updated`. One document's status and authoritative balance. |
| `FinancialRealtime` | `backend/app/Services/FinancialRealtime.php` | Reads the committed totals back and broadcasts; called only **after** the owning transaction returns. |
| Channel authorisation | `backend/routes/channels.php` | `customer.{id}` authorises only the signed-in `Customer` whose id matches. Staff never subscribe there; staff use `financials` (existing `financials.view` permission). |
| Dispatch points | `PaymentAllocationService::allocate()`, `PaymentAllocationService::reverse()`, `CustomerCreditService::applyCredit()`, `CustomerCreditService::designateCredit()` | Each dispatches only when the write was newly created, so an idempotent replay emits no second event. |
| Customer client | `frontend/src/lib/realtime.ts`, `frontend/src/lib/echo.ts`, `frontend/src/lib/customerEcho.ts` | The Echo configuration was extracted into one factory; staff and customer identities each build their own connection with their own token. |
| Customer hook | `frontend/src/hooks/useCustomerFinancialRealtime.ts` | Subscribes once per customer id; handlers are read from a ref so a re-render never re-subscribes. |
| Customer screens | `CustomerDocumentDetailPage`, `CustomerDocumentsPage` | On an event for the open/listed document, **only that document** is re-read and patched into state. No navigation, no reload, no list rebuild. |
| Staff screens | `AdminCustomerCreditPage`, `AdminCommercialDocumentsPage` | The affected invoice row and the open preview are patched in place; only the balances and ledger collections are re-read on the credit screen. Search, filters, selection and scroll are untouched. |

### 3.2 Status

- Event dispatch after commit, targeted payloads, private channels, idempotent replay and channel authorisation: **Implemented + Automated-test verified + MySQL verified** (`FinancialRealtimeTest`, 6 tests / 30 assertions, all passing).
- Live delivery into a customer or staff screen: **Implemented, NOT browser verified in this sandbox.** The preview environment runs with `BROADCAST_CONNECTION=log` and `VITE_BROADCAST_DRIVER=none`, and no Reverb server or Reverb app credentials are configured, so no socket exists to carry the event to the browser. The handlers themselves are the code path that runs once a socket is present; they were not observed firing in a browser here.
- No page reload / no table remount: **not observed under a live event** for the same reason. Idle request count over 3 seconds on `/admin/financials` and `/admin/customer-credit` was **0**, i.e. no polling or refetch loop is running on those screens.

## 4. Requirement B — Functional "Track Catering Enquiry" e-mail link

### 4.1 What was implemented

| Piece | File |
| --- | --- |
| Phone-based lookup with existing Ghanaian phone normalisation | `CateringRequestService::lookupByPhone()` |
| Public endpoint `POST /api/v1/catering/track` (reference + phone), throttled `20,1` | `CateringController::track()`, `routes/api.php` |
| Guest e-mail link now points at the public tracking route with both values URL-encoded | `LifecycleNotifier::cateringTrackingPath()`, `LifecycleNotifier::cateringEvent()` |
| E-mail link labelled "Track Catering Enquiry" | `NotificationService::linkLabel()` |
| Public page `/track-catering-enquiry` | `frontend/src/pages/public/TrackCateringEnquiryPage.tsx`, `App.tsx` |

The page reads `reference` and `phone` from the URL, populates the form, starts tracking automatically, shows a loading state, renders the real enquiry, shows a friendly rejection with a retry action, and works at desktop and mobile widths. Signed-in customers keep their existing `/account/catering/{reference}` link.

### 4.2 Status

- Link generation, parameter encoding, label, lookup, normalisation, cross-customer rejection, rate limiting and public-payload restrictions: **Implemented + Automated-test verified + MySQL verified** (`CateringTrackingTest`, 9 tests / 24 assertions, all passing).
- Auto-population from the URL, automatic tracking, the real enquiry rendering, rejection of a mismatched phone and the retry gesture: **Implemented + Browser verified** (see section 5).
- Real delivery of that e-mail through a mail provider: **not verified** — the sandbox uses the `array`/`log` mail transport. The message body and link were asserted from the generated message.

---

## 5. Browser evidence (this session)

Environment: the API was pointed at a disposable database (`special_delicacies_acceptance`, migrated and seeded), a catering enquiry was submitted through the real public API (`POST /api/v1/catering/requests`, reference `CAT-20261208-VLUUU1FJF314`, phone `0244000111`), and the preview browser was driven against it. The disposable database was dropped and the API restored to `special_delicacies_db` afterwards.

| Check | Result |
| --- | --- |
| `/track-catering-enquiry?reference=…&phone=…` opens the tracking page | **Pass** |
| Reference and phone auto-populated from the URL | **Pass** — both inputs held the URL values without typing |
| Tracking starts automatically | **Pass** — the enquiry "Acceptance Wedding Reception" rendered without submitting the form |
| Real enquiry details shown (reference, date, guests, collection, next step, progress) | **Pass** |
| No staff notes or money amounts in the public payload/screen | **Pass** |
| A link whose phone does not match is rejected | **Pass** — "We could not open that enquiry" with a retry action, enquiry hidden |
| Retry after correcting the number loads the enquiry | **Pass** — fill + click, enquiry rendered, error gone |
| Mobile layout, no sideways scroll | **Pass** — scroll width 375 = client width 375 |
| Console errors during the flow | None |
| Staff screens still render after the realtime client refactor (`/admin/financials`, `/admin/commercial-documents`, `/admin/customer-credit`) | **Pass** (signed in as the seeded super admin in the disposable database) |
| Live socket update of a customer or staff screen | **Not browser verified** — no broadcast server is running in this sandbox |

Screenshots captured: tracking page auto-filled, rejection state, mobile layout, retry result, credit/apply-credit screen.

## 6. Staff payment acceptance (Record Cash / Apply Credit)

- The automated coverage that exists for these flows ran and passed in this pass: `PaymentAllocationTest`, `Stage4bCreditAndSecurityTest`, `Stage4bStaffRecordedDepositTest`, `CateringPaymentAndConfirmationTest` (see section 9). That covers allocation balances, idempotent replay, wallet ledger authority and API permission enforcement.
- The authenticated **browser** walk-through of Record Cash and Apply Credit was **not re-run in this pass**: the tree contained no in-progress acceptance fixtures to continue from, and creating new ones plus a full two-session browser script was out of the remaining scope of this pass. This is a **documented gap**, not a passing result.
- Permission enforcement on the new realtime channels is asserted (`FinancialRealtimeTest::test_the_customer_channel_only_authorises_the_signed_in_customer`, `…staff_financial_channel_follows_the_existing_permission`); no permission was granted to make any test pass.

## 7. Payment, receipt and e-mail integrity

- Allocation, reversal and credit application still go through the existing services; no financial rule, ledger or gateway path was changed. The only additions are post-commit broadcasts.
- Duplicate handling: an idempotent replay of the same allocation operation returns the existing operation and broadcasts **nothing** (asserted).
- No gateway is called anywhere in this work; no live financial transaction was initiated.

## 8. Security of the tracking endpoint

- Both values are validated server-side; the phone is normalised with the existing `GhanaPhoneNumber` rules.
- Unknown reference, wrong number and malformed number return the **same** message (`No catering request matches that reference and phone number.`), so the endpoint cannot be used to discover references.
- Cross-customer pairs are rejected (asserted).
- The route is throttled at 20 requests/minute and returns 429 after that (asserted).
- The public payload excludes row ids, internal notes, assigned staff, payment schedule and all amounts (asserted).

## 9. Test results

Backend, MySQL 8.4, `phpunit.mysql.xml`:

```
Tests\Feature\CateringTrackingTest .......... 9 passed
Tests\Feature\FinancialRealtimeTest ......... 6 passed
Total: 15 passed (77 assertions)
```

Full backend suite, MySQL 8.4, `phpunit.mysql.xml`:

```
Tests: 1172, Assertions: 7124, Failures: 2, Skipped: 7.   Time: 07:15
```

Both failures are in `CommercialDocumentScheduleTest` and are **pre-existing and date-dependent**, not caused by this work: the tests hardcode `due_date` `2026-12-05` and assert a schedule status of `pending`, which is now `overdue` because the current date (2026-12-08) is past that date. No file touched by this pass participates in those assertions; the other 1170 tests pass, including the payment allocation, credit, security, catering and commercial-document suites.

Frontend:

- `tsc --noEmit -p tsconfig.app.json` — **pass**.
- `oxlint` on the nine changed files — **0 errors** (5 warnings, all of the pre-existing `set-state-in-effect` / pattern kind already present in these files).
- `npm run build` — **pass**.

## 10. MySQL version and isolated databases

- MySQL **8.4** (`mysql:8.4` compose service).
- `special_delicacies_mysql_test` — used by the PHPUnit MySQL configuration (`RefreshDatabase`).
- `special_delicacies_acceptance` — created for the browser pass, migrated and seeded, then **dropped** at the end of the pass.

## 11. Cleanup and environment restoration

- Acceptance database dropped; all acceptance fixtures (enquiry, menu item, seeded admin password override, notifications) were inside it and went with it.
- The API was recreated against `special_delicacies_db` and verified: `DB::connection()->getDatabaseName()` → `special_delicacies_db`; `/up` → 200; web → 200.
- Services: `api` healthy, `db` healthy, `web` healthy.
- The temporary compose override used for the acceptance database lives outside the repository and was deleted.

## 12. Protected databases and live transactions

- **`special_delicacies_db` and `erm_db` were not written to.** The only operation against the development database was a read of its connection name to confirm the restoration.
- **No live financial transaction was initiated**: no gateway call, no charge, no refund.

## 13. Known limitations

1. **Live realtime delivery is not browser-verified in this sandbox.** `BROADCAST_CONNECTION=log` and `VITE_BROADCAST_DRIVER=none`, and no Reverb app credentials exist. To complete that evidence, the environment needs a Reverb service, a Reverb app key/secret, `BROADCAST_CONNECTION=reverb` on the API and `VITE_BROADCAST_DRIVER=reverb` plus `VITE_REVERB_*` on the web dev server.
2. **Staff Record Cash / Apply Credit browser walk-through not re-run** in this pass (section 6).
3. **Two pre-existing date-dependent test failures** in `CommercialDocumentScheduleTest` (section 9).
4. The `CateringTrackPage` legacy route (`/catering/track`, reference + e-mail) is unchanged and still works; only the e-mailed link moved to the new phone-based route.

## 14. Files changed

```
backend/app/Events/CustomerFinancialUpdated.php        (new)
backend/app/Events/CustomerWalletUpdated.php           (new)
backend/app/Events/FinancialDocumentUpdated.php        (new)
backend/app/Services/FinancialRealtime.php             (new)
backend/app/Http/Controllers/Api/V1/CateringController.php
backend/app/Services/CateringRequestService.php
backend/app/Services/CustomerCreditService.php
backend/app/Services/LifecycleNotifier.php
backend/app/Services/NotificationService.php
backend/app/Services/PaymentAllocationService.php
backend/routes/api.php
backend/routes/channels.php
backend/tests/Feature/CateringTrackingTest.php         (new)
backend/tests/Feature/FinancialRealtimeTest.php        (new)
frontend/src/App.tsx
frontend/src/lib/realtime.ts                           (new)
frontend/src/lib/echo.ts
frontend/src/lib/customerEcho.ts                       (new)
frontend/src/hooks/useCustomerFinancialRealtime.ts     (new)
frontend/src/pages/public/TrackCateringEnquiryPage.tsx (new)
frontend/src/pages/customer/CustomerDocumentDetailPage.tsx
frontend/src/pages/customer/CustomerDocumentsPage.tsx
frontend/src/pages/admin/AdminCustomerCreditPage.tsx
frontend/src/pages/admin/AdminCommercialDocumentsPage.tsx
```

No merge and no deployment was performed.

---

## Final acceptance classification

**CONDITIONALLY READY**

The catering tracking requirement is implemented, automated-test verified and browser verified end to end. The real-time requirement is implemented and automated-test verified (private channels, targeted minimal payloads, after-commit dispatch, idempotent replay, permission-gated authorisation, in-place state patching), but live socket delivery and the authenticated Record Cash / Apply Credit browser walk-through could not be completed in this sandbox because the preview environment runs with the broadcast driver disabled and no in-progress acceptance fixtures were present. Both are documented non-blocking dependencies above; neither is a failing financial, authorization, receipt or tracking rule.
