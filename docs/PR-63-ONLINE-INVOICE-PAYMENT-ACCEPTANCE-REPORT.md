# PR #63 Online Invoice Payment Acceptance

**Branch:** `invoice-payment-acceptance`
**HEAD at acceptance:** `ca43eb4` — *Fix invoice payment receipt logic and refetch loop*
**PR #63:** merged into this branch at `c15d6e8` (*Merge pull request #63 from sgilberts/invoice-payment-integration*)
**Date:** 2026-12-07
**Environment:** Base44 sandbox, `docker-compose.base44.yml`, MySQL 8.4, Laravel 12 / PHP 8.4, React 19 + Vite

## 1. Scope

This report closes the acceptance items left open after PR #63:

- Customer invoice payment (deposit, partial and full) through the existing payment architecture.
- Server-side gateway verification and automatic invoice status updates.
- Real-time customer account refresh after a payment.
- Real-time admin invoice refresh after a payment.
- Payment history synchronisation.
- Cross-customer isolation.
- Environment restoration and cleanup.

No new feature work was added in this acceptance pass. The code changes already committed on this branch were:

| Commit | Change |
| --- | --- |
| `ca43eb4` | Invoice receipts no longer classified as deposits; deposit and gateway guards hardened; regression tests added; customer invoice detail refetch loop fixed with stable refs. |
| `422e45f` | Customer account cache, private customer channel and live synchronisation. |
| `5c3ca8d` | Customer invoice payment service, controllers, admin panel and payment UI. |

## 2. Automated verification

### Backend

```
docker compose ... exec backend ./vendor/bin/phpunit \
  tests/Feature/CustomerInvoicePaymentTest.php \
  tests/Feature/CustomerAccountRealtimeTest.php \
  tests/Feature/PaymentAllocationTest.php \
  tests/Feature/Stage4bCustomerOnlineDepositTest.php \
  tests/Feature/ReservationDepositTest.php

OK (72 tests, 387 assertions)
```

Coverage that matters for this acceptance:

- Deposit, partial and full invoice payments; balances recalculated from the allocation ledger.
- A draft invoice is not payable; a payment cannot exceed the outstanding balance.
- Forged or mismatched charges, wrong currency, duplicate signed callbacks and replayed references are never credited.
- A cash request stays pending until authorised staff confirm it; a customer cannot confirm their own cash payment.
- The invoice minimum is enforced as the deposit amount.
- Invoice receipts are not treated as reservation deposits (the `ca43eb4` regression).
- A verified payment emits `FinancialPaymentUpdated` after commit.
- Customer payment history lists a verified payment once.
- Own-channel realtime authorisation: the private `customer.account.{id}` channel refuses staff, inactive and anonymous requests.

### Frontend

| Check | Result |
| --- | --- |
| `npm run lint` (oxlint) | 0 errors (177 pre-existing warnings) |
| `npm run build` (`tsc -b` + Vite build + postbuild) | Passed, `dist/` written |
| `npm run test:account` | 11/11 passed |
| `npm run test:realtime` | 10/10 passed |

## 3. Browser acceptance

Run against the default development database with throwaway fixtures (one issued invoice of GHS 500.00, two customers). The fixtures were deleted at the end of the pass.

### 3.1 Customer — live invoice update

1. Signed in through the customer login form.
2. Opened the issued invoice: `GHS 500.00` invoice amount, `GHS 0.00` paid, `GHS 500.00` outstanding, **Pay Invoice** present.
3. Opened **Pay Invoice**, chose **Pay cash**, entered `200`, submitted **Request cash payment**.
4. Page showed *Cash payment awaiting confirmation* for `GHS 200.00`; the invoice still read unpaid.
5. Staff confirmation was sent on a second authenticated session (the app's own `POST /api/v1/admin/invoice-payments/{payment}/confirm-cash`, status `200`).
6. **Without a reload or navigation**, the open page updated to `GHS 200.00` paid and `GHS 300.00` outstanding, state *partially paid*; the payments section listed the cash receipt.
7. Console errors during the flow: 0.

### 3.2 Admin — live invoice refresh

1. Signed in to the staff console.
2. Opened **Quotations & Invoices** and selected the invoice: `GHS 300.00` outstanding, `GHS 200.00` received, with the pending cash request shown.
3. Staff confirmation of a `GHS 120.00` cash request was sent through the console's own API (status `200`).
4. **Without a reload**, the open register refreshed to `GHS 180.00` outstanding and `GHS 320.00` received.
5. Console errors during the flow: 0.

The second session in both checks was the application's own authenticated API with a separate staff/customer token, not a second browser window. Two concurrent browser windows were not demonstrated.

### 3.3 Cross-customer isolation

With a second customer's token:

| Request | Result |
| --- | --- |
| `GET /api/v1/customer/invoices/{another customer's invoice}` | `404` |
| `POST /api/v1/customer/invoices/{another customer's invoice}/cash-payment` | `404` |
| `GET /api/v1/customer/invoices` (own list) | `200` |

## 4. Gateway verification

Server-side verification is covered by the automated suite above: amount, currency and reference mismatches are rejected, duplicate callbacks credit once, a browser return alone cannot settle an invoice, and a reference cannot be replayed against another invoice.

A **live provider checkout was not run** because no payment-gateway sandbox credentials are configured in this environment. The online option is therefore exercised only through the automated verification paths; it remains blocked for real use until credentials are supplied (see §6).

## 5. Environment restoration and cleanup

- `backend`, `queue` and `reverb` had been left pointing at the isolated acceptance database from the earlier run; they were recreated on the default `special_delicacies_db` and the migration/seed service re-ran successfully.
- Reverb's earlier startup failure (`sd_pr63_acceptance.cache` missing) was an artefact of that isolated database, not an application defect; Reverb starts cleanly on the default database and broadcasts reach the browser (verified in §3).
- Acceptance databases `sd_pr63_acceptance` and `special_delicacies_pr63_test` were dropped.
- All acceptance fixtures (invoice, lines, schedules, history, payment transactions, allocations, allocation operations, notifications, both test customers) were deleted; the tables now hold 0 rows for those records.
- The test browser sessions were signed out.

## 6. Known limitations and owner decisions

1. **Live gateway checkout** — provide provider credentials (for example Paystack) before online invoice payment can be used in production. Until then the online option cannot be exercised end to end outside the automated tests.
2. **Two real browser windows** — the live checks used the app's own second authenticated session. A side-by-side two-browser demonstration was not performed.
3. **Deposit policy for general invoices** — no minimum is invented; partial payments up to the outstanding balance are allowed unless the invoice carries a minimum.
4. **Cash collection roles** — confirm which staff roles should hold `financials.payments.confirm_cash`.

## 7. Verdict

| Item | Status |
| --- | --- |
| Deposit / partial / full invoice payment logic | Passing (automated) |
| Server-side gateway verification and duplicate/replay rejection | Passing (automated) |
| Automatic invoice status updates | Passing (automated + browser) |
| Real-time customer account update | Passing (browser) |
| Real-time admin invoice update | Passing (browser) |
| Payment history synchronisation | Passing (automated) |
| Cross-customer isolation | Passing (automated + live API) |
| Live provider checkout | Not run — no sandbox credentials |
| Lint / build / frontend unit tests | Passing |
