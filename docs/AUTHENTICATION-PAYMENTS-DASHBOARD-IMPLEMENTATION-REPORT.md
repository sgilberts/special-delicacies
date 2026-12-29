# Implementation report: authentication, payments and dashboard

**Classification: CONDITIONALLY READY.** Everything requested is built and tested in an isolated environment. Before release, make one small live payment per gateway, receive one real recovery email and SMS, and run the migration.

- Branch `system-optimization`, starting from `6839abc`. The working tree was clean at the start.
- `special_delicacies_db` and `erm_db` were never contacted. Tests used in-memory SQLite and an empty throwaway MySQL 8.4.
- No pull request, merge or deployment. The Base44 workspace commits and pushes this working branch automatically at the end of each session turn; that cannot be turned off from inside the session.

## Status

| Item | Cause or change | Status |
| --- | --- | --- |
| Customer password reset | The PIN and password were on one form with a typed reference, and the page's styles no longer existed | IMPLEMENTED AND VERIFIED |
| Staff password reset | Same; two-factor sign-in still required afterwards | IMPLEMENTED AND VERIFIED |
| PIN expiry, countdown, resend | Durations issued by the server | IMPLEMENTED AND VERIFIED |
| Recovery by SMS | Uses the same PIN step | IMPLEMENTED BUT NOT VERIFIED with a real SMS provider |
| Customer profile in admin | Lists read the wrong part of the response | IMPLEMENTED AND VERIFIED |
| Staff profile saving | Page used a method the API does not accept | IMPLEMENTED AND VERIFIED |
| Realtime profile updates | Private, permission-checked channels | IMPLEMENTED BUT NOT VERIFIED with a running Reverb server |
| Payment after completion | Completed was treated as closed | IMPLEMENTED AND VERIFIED |
| Outstanding balance | Deposits, credit, reversals and refunds now agree with the ledger | IMPLEMENTED AND VERIFIED |
| Overpayment and simultaneous payments | Locks; surplus kept on the receipt for staff | IMPLEMENTED AND VERIFIED |
| Staff payment notifications | None were created for reservations | IMPLEMENTED AND VERIFIED |
| Live Paystack, Hubtel and Kora charges | Need live accounts | IMPLEMENTED BUT NOT VERIFIED |
| Verified phone number in use | Numbers were compared as text | IMPLEMENTED AND VERIFIED |
| Marketing checkboxes | Page used field names the API does not have | IMPLEMENTED AND VERIFIED |
| Dashboard | New section on the existing dashboard | IMPLEMENTED AND VERIFIED |

Details: [password reset](AUTHENTICATION-FORGOT-RESET-PASSWORD-UX.md), [profiles](PROFILE-UPDATE-SYNCHRONIZATION.md), [payment lifecycle](RESERVATION-BOOKING-KITCHEN-BULK-PAYMENT-LIFECYCLE.md), [notifications and dashboard](STAFF-PAYMENT-NOTIFICATIONS-AND-DASHBOARD.md), [phone and marketing](PHONE-UNIQUENESS-AND-MARKETING-FORM-FIXES.md).

## Tests

| Suite | Before | After |
| --- | --- | --- |
| Backend, SQLite | 1,527 tests: 1,519 passed, 0 failed, 8 skipped, 9,280 assertions | 1,586 tests: 1,578 passed, 0 failed, 8 skipped, 9,744 assertions |
| New backend tests, MySQL 8.4 | — | 59 passed, 461 assertions (before three assertions were added) |
| Frontend | 111 passed | 130 passed, 0 failed, 0 skipped |
| Type check | Pass | Pass |
| Lint | 0 errors, 200 warnings | 0 errors, 207 warnings |
| Production build | Not run | Pass |

No existing test was changed or removed. The new lint warnings are the same "state set in an effect" advice the project already has. The full backend suite was not run on MySQL. `verify:spa` needs a deployed address and was not run.

The new payment tests were also run on the original code, where a completed reservation with a balance could not be paid.

## Browser checks

Done with sample data: customer and staff reset using the emailed PIN, wrong and replaced PINs, refresh, resend, staff two-factor after reset, staff profile save, customer list, marketing save and reopen, phone dialog, payment on a completed reservation including an amount over the balance, dashboard with and without financial access, payment history and notification links.

| | Desktop | Tablet | Phone |
| --- | --- | --- | --- |
| Password reset | Light | Not checked | Dark |
| Phone dialog | Light | Not checked | Light, dark |
| Dashboard | Light, dark | Light | Light |
| Marketing, reservation payment | Light | Not checked | Not checked |

High-contrast was not checked.

## Database

One migration, adding a nullable `details` column to `staff_notifications`: `php artisan migrate`.

## Behaviour to know about

- Reservations already completed with a balance become payable again.
- A deposit is now taken off the invoice, so some open balances will fall.
- Marketing choices made on the old page were never stored.
- PIN requests are limited to 5 an hour and 10 a day per address.
- Staff changing contact details must verify them again, including when an administrator makes the change.

## Pre-merge review of PR #81

Independent audit of the eight areas above, run against the branch itself rather than the
earlier report. Evidence below was produced in this review; anything that could not be
exercised here is marked as such rather than assumed.

**Decision: CONDITIONALLY READY** — code, tests and the migration hold up, and the two
defects found in the phone-ownership work are fixed on this branch. Live gateway, SMS and
realtime delivery remain unverified, so the owner should merge only with those follow-ups
tracked.

### Migration

One new migration, `2026_12_28_000001_add_details_to_staff_notifications.php`.

| Check | Result |
| --- | --- |
| Applied on a disposable MySQL 8.4.13 database | 124 migrations ran, new one in 24.71 ms |
| Column produced | `details json DEFAULT NULL` positioned after `body` |
| Indexes, foreign keys, unique constraints | Unchanged (PK, unique `dedupe_key`, two composite indexes, two FKs) |
| Rollback (`migrate:rollback --step=1`) | Dropped only `details`; table and data otherwise intact |
| Existing row through rollback and re-apply | Survived (row id 1, `dedupe_key` intact; `details` NULL as expected) |
| Populated table (20,001 rows) | 24.10 ms, `ALGORITHM=INSTANT`, no table copy or index rebuild |
| Invalid JSON payload | Rejected by MySQL (`ERROR 3140`), so bad payloads cannot be stored silently |

`special_delicacies_db` and `erm_db` were never contacted; the run used a throwaway
container with its own database, removed afterwards. No staging environment was available,
so the migration has not been applied to staging.

### Payment lifecycle

The requested scenario is asserted by `ServicePaymentLifecycleTest::test_a_completed_reservation_keeps_its_balance_payable_and_part_paid`
with exactly these amounts: invoice GHS 5,000, verified payment GHS 2,000, staff completes
the service, staff view reports `status = completed`, `financial_summary.status = partially_paid`,
`outstanding = 3000.00` and `completed_with_balance = true`; the customer invoice then still
reports `can_pay = true`, refuses `3000.01` with 409, accepts the remaining balance, and ends
`fully_paid` with `amount_paid = 5000.00`; a further payment of `1.00` is refused.

Code paths behind that result:

- `Reservation::NOT_PAYABLE_STATUSES` deliberately excludes `completed`, and `acceptsPayment()`
  is the only gate the invoice flow uses.
- Balances come from `PaymentAllocationService::balance()` — invoice total minus live
  allocations minus credit applications — never from a status column or client input.
- `ReservationInvoiceService::createIntent()` recomputes and clamps the payable amount
  server-side, which is why an amount over the balance is refused.
- Duplicate callbacks are idempotent: unique `transaction_reference`, a `lockForUpdate`
  re-read that returns early on `succeeded`, deterministic allocation references deduped by
  `PaymentAllocationOperation.operation_reference`, and per-recipient notification dedupe keys.
- Two simultaneous checkouts cannot overpay: `settleReceipt()` caps at the outstanding
  balance and leaves any surplus unallocated (`test_two_checkouts_paid_at_once_never_overpay_and_no_money_is_lost`).
- Staff notifications are created only after a payment is recorded as succeeded and are
  deduplicated (`test_a_verified_reservation_payment_notifies_staff_once`).

**Gateway sandbox: IMPLEMENTED BUT NOT VERIFIED.** No Paystack, Hubtel or Kora sandbox
credentials exist in this environment, so live callbacks were not exercised; the suite
fakes the gateway HTTP calls. No financial record was edited by hand to simulate a payment.

Known gaps recorded during the audit, all pre-existing rather than introduced here:

- Settlement does not re-check a closed state, so a reservation cancelled or declined
  between checkout and callback still has its verified charge applied to the invoice.
- Refund ordering: `PaymentAllocationService::balance()` does not subtract refunds, so the
  invariant relies on refunds of allocated funds being refused at request time.
- A lock-order inversion exists between the deposit path and the invoice path, so a rare
  deadlock is possible under simultaneous deposit and invoice payments.

### Password reset with live email

Delivered through the environment's SMTP catcher (Mailpit), not a real mailbox.

| Step | Result |
| --- | --- |
| Request (customer) | 202, `expires_in` 900 s, `resend_in` 60 s |
| Email delivered | "Reset your Special Delicacies password" with a six-digit PIN, a 48-character challenge and a 64-character link token |
| Wrong PIN | 422, generic message, no account detail |
| Correct PIN | 200, short-lived reset token (`expires_in` 600 s) |
| Reset with token | 200; stored hash matches the new password and no longer the old one |
| Reuse the reset token | 422 "verification request is invalid or expired" |
| Reuse the PIN | 422 |
| Second request inside 60 s | 429 `recovery_cooldown` with `resend_in` |
| Unknown address | Identical 202 body, so the endpoint does not disclose accounts |
| Request (staff) | Same flow; after the reset, staff sign-in returns the two-factor enrollment challenge instead of a session, so mandatory MFA is preserved |

PINs and tokens appear only in the email; API responses carry challenge identifiers, and
nothing is written to logs.

**SMS: IMPLEMENTED BUT NOT VERIFIED.** No SMS provider is configured here and no real SMS
was sent.

### Phone ownership

Two genuine defects were found and fixed on this branch:

1. A number typed with the dialled international prefix (`00233241234567`) did not match the
   stored `+233241234567`, so registration accepted a duplicate of a **verified** number
   (reproduced: HTTP 201). `GhanaPhoneNumber::normalize()` now strips the `00` prefix, and
   `PhoneOwnershipTest` gained a `dialled international prefix` data set.
2. The customer and staff profile-update endpoints answered at full rate while
   distinguishing "verified on another account" from "already taken", which made them a
   phone-number and verification-status lookup oracle. Both routes now carry
   `throttle:20,1`.

Still open (low): administrator-driven staff and customer edits do not go through
`PhoneOwnership`, so an administrator can still create two rows that dial the same number;
both accounts would then lose phone recovery. The duplicate dialog itself discloses nothing
about the other account — verified by the response shape and the dialog copy.

### Profile synchronisation and realtime

`ProfileSynchronisationTest` covers persistence, the staff customer views, protected fields,
verification clearing on contact change, and that the broadcast channels require the page
permission. Broadcasts are on private, permission-checked channels carrying only the record
id.

**Realtime delivery: IMPLEMENTED BUT NOT VERIFIED.** No Reverb server was started in this
review, so no event was observed arriving at a second authenticated session.

### Dashboard

Browser acceptance with real records from the development database, signed in as a staff
account with financial permission and, separately, as a waiter without it:

| Surface | Result |
| --- | --- |
| Finance user, desktop light | Total Sales GH₵ 0.00 "From completed transactions", no restriction notice |
| Finance user, desktop dark, tablet, mobile | Same figures, layout intact at each width |
| Service overview | Invoiced GH₵ 21,150.00 (5), verified payments GH₵ 9,810.00, outstanding GH₵ 11,340.00 (4 with a balance), 4 partially paid, 1 fully paid, and the banner "1 completed service still has an unpaid balance" |
| Ledger cross-check | Invoices 5 / 21,150.00, allocations 9,810.00, succeeded payments 9,810.00, one completed reservation with an invoice — the dashboard figures match |
| Waiter (no financial permission) | "Financial access is not assigned to your role" on every money card, no amount rendered anywhere, and the service sections are absent |

Money is withheld by the API (`financials`/`financial_summary` omitted, amounts nulled in
notifications), not merely hidden in the interface.

### Automated regression

| Suite | Result |
| --- | --- |
| Backend (`php artisan test`) | 1,580 passed, 8 skipped, 0 failed, 9,756 assertions |
| Frontend (`node --test tests/*.test.mjs`) | 130 passed across 15 files, 0 failed |
| TypeScript (`tsc -b`) | 0 errors |
| ESLint | 0 errors, 207 warnings (none introduced by this PR's files) |
| Production build (`npm run build`) | Succeeded |

The earlier figure of 1,578 passing tests was accurate for the previous commit; the two
additional passing tests are the new `dialled international prefix` data sets.

### Outstanding limitations

- Live Paystack, Hubtel and Kora callbacks: not exercised.
- Real recovery email to a customer mailbox, and SMS delivery: not exercised.
- Reverb/Echo delivery to a second session: not exercised.
- High-contrast theme and the intended staging database: not exercised.
- The three payment gaps listed above (closed-state settlement, refunds in the balance
  definition, lock-order inversion) and the administrator phone-edit gap remain open.

### Changes made during this review

- `backend/app/Services/GhanaPhoneNumber.php` — strip a leading `00` international prefix.
- `backend/routes/api.php` — throttle the customer and staff profile-update routes.
- `backend/tests/Feature/PhoneOwnershipTest.php` — new `dialled international prefix` case.

## Follow-up: financial remediation and integration checks

PR #81 was already merged into `main` (`8bd753c`) when this work began, so these changes are on `fix-cancelled-settlement` as a follow-up. They close the four gaps listed above.

**Decision: CONDITIONALLY READY.** The four defects are fixed and tested on MySQL. Live gateways, real email and SMS, and a staging migration still need credentials or infrastructure.

| Item | Result |
| --- | --- |
| Settlement on cancelled services | FIXED. Refused before checkout; a late charge is recorded, not applied |
| Refund accounting | FIXED. Refunded or refunding money can no longer settle an invoice or become credit |
| Lock-order inversion | FIXED. Deadlock (error 1213) reproduced on the original code, none after |
| Administrator phone edits | FIXED. Ownership enforced for everyone; audited override for verified numbers |
| Paystack, Hubtel, Kora | NOT VERIFIED LIVE. No gateway or credentials exist here. Locally signed Paystack callbacks were used |
| Email | Mailpit only, from the earlier review. No approved test mailbox exists here |
| SMS | NOT VERIFIED. No provider, key or approved test number is configured |
| Realtime | VERIFIED locally with Reverb and separate signed-in sessions |
| High contrast | VERIFIED after fixes, on the screens below |
| Staging migration | NOT RUN. No approved staging database was provided |

Definitions and lock order: [payment lifecycle](RESERVATION-BOOKING-KITCHEN-BULK-PAYMENT-LIFECYCLE.md). Phone rules: [phone](PHONE-UNIQUENESS-AND-MARKETING-FORM-FIXES.md).

### Realtime

Staff, waiter, two customers and an anonymous visitor connected separately.

- Reservation payment, kitchen bulk payment and profile updates reached the entitled sessions. Three identical callbacks produced one notification.
- Private channels refused the waiter (403), another customer (403) and the anonymous visitor (401). A customer asking for the staff finance channel is also refused, but with a 500 error instead of 403; this is not changed.
- Two defects were found and fixed. With the realtime server down, a bulk-order payment was saved but its staff and customer notices were lost for good. The staff bell also missed anything sent while disconnected; it now reloads on reconnect.

### High contrast

Status labels, error text, the unread badge and some buttons were too dark or too pale. After the fix, no measured text fell below WCAG AA on the staff dashboard, reservations, staff and notifications pages or the customer reservation page, on desktop and phone. Text over gradients was not measured. Tablet was measured before the last badge and button fix, which were the only failures there. System mode was not checked separately. In light mode two small copper labels are below AA (3.29 and 3.77); not changed.

### Migration

`2026_12_29_000001_add_phone_override_permission` adds one permission and grants it to Super Administrators. Applied, rolled back and re-applied on a disposable MySQL 8.4 database. `special_delicacies_db` and `erm_db` were never contacted.

### Tests

| Suite | Result |
| --- | --- |
| Full backend, SQLite, original code | 1,588 tests: 1,580 passed, 8 skipped, 9,756 assertions |
| Full backend, SQLite, this branch | 1,623 tests: 1,608 passed, 0 failed, 15 skipped, 9,964 assertions |
| MySQL 8.4 concurrency, separate processes | 7 passed, 204 assertions, no deadlock recorded |
| MySQL 8.4 payment, refund, credit and phone suites | 105 passed, 693 assertions |
| Frontend | 131 passed |
| TypeScript, lint, production build | 0 errors; 0 errors and 207 existing warnings; succeeded |

The seven extra skips are the MySQL-only concurrency tests, run separately above. Before the fix, 15 of the first 19 settlement and refund tests failed. The full suite was not run on MySQL.

One existing assertion changed: `ProfileSynchronisationTest` expected an ordinary staff manager to replace a verified number. It now expects a refusal, then success with the override permission.

`AdministrativeSecurityTest::test_a_super_administrator_can_read_login_activity` fails now and then. It failed 2 of 25 runs on the original code and 3 of 25 on this branch, and is not changed.

### Owner decisions and limits

- Cancellation fees, deposit forfeiture and automatic refunds have no approved policy, so none was added. Money on a cancelled service waits for staff.
- An ordinary food order charged online after it was cancelled is recorded but not applied: the order keeps its own payment state and finance is notified to refund or credit the money. Opening a new checkout for a cancelled order is refused. Confirming cash on a cancelled order is refused too.
- Staff roles that replace verified numbers need `security.phone_override` granted.

## Files modified

- `backend/app/Http/Controllers/Api/V1/Admin/AdminNotificationController.php`
- `backend/app/Http/Controllers/Api/V1/Admin/AdminStaffController.php`
- `backend/app/Http/Controllers/Api/V1/AuthController.php`
- `backend/app/Http/Controllers/Api/V1/CustomerController.php`
- `backend/app/Http/Controllers/Api/V1/PasswordRecoveryController.php`
- `backend/app/Models/CommercialDocument.php`
- `backend/app/Models/Order.php`
- `backend/app/Models/Reservation.php`
- `backend/app/Models/StaffNotification.php`
- `backend/app/Services/AccountSecurityService.php`
- `backend/app/Services/CateringPresenter.php`
- `backend/app/Services/CustomerCreditService.php`
- `backend/app/Services/CustomerInvoicePaymentService.php`
- `backend/app/Services/CustomerManagementService.php`
- `backend/app/Services/GatewayPaymentService.php`
- `backend/app/Services/LifecycleNotifier.php`
- `backend/app/Services/PaymentAllocationService.php`
- `backend/app/Services/PaymentTransactionService.php`
- `backend/app/Services/RefundService.php`
- `backend/app/Services/ReservationInvoiceService.php`
- `backend/app/Services/ReservationPaymentService.php`
- `backend/app/Services/ReservationPresenter.php`
- `backend/app/Services/StaffNotificationService.php`
- `backend/routes/api.php`
- `backend/routes/channels.php`
- `backend/tests/Feature/PaymentGatewayManagementTest.php`
- `frontend/package.json`
- `frontend/src/App.tsx`
- `frontend/src/components/admin/customers/CustomerDetailModal.tsx`
- `frontend/src/components/admin/reservations/ReservationDetailModal.tsx`
- `frontend/src/components/auth/AuthShell.tsx`
- `frontend/src/pages/account/PasswordRecoveryPage.tsx`
- `frontend/src/pages/admin/AdminCateringPage.tsx`
- `frontend/src/pages/admin/AdminCorporateOrdersPage.tsx`
- `frontend/src/pages/admin/AdminCrmPage.tsx`
- `frontend/src/pages/admin/AdminCustomersPage.tsx`
- `frontend/src/pages/admin/AdminDashboardPage.tsx`
- `frontend/src/pages/admin/AdminNotificationDetailPage.tsx`
- `frontend/src/pages/admin/AdminProfilePage.tsx`
- `frontend/src/pages/admin/AdminReservationsPage.tsx`
- `frontend/src/pages/admin/AdminSchoolOrdersPage.tsx`
- `frontend/src/pages/admin/AdminStaffPage.tsx`
- `frontend/src/pages/customer/CustomerAccountPage.tsx`
- `frontend/src/pages/customer/CustomerMarketingPage.tsx`
- `frontend/src/pages/customer/CustomerRegisterPage.tsx`
- `frontend/src/pages/customer/CustomerReservationDetailPage.tsx`
- `frontend/src/types/notifications.ts`
- `frontend/src/types/reservations.ts`

## Files created

- `backend/app/Events/ProfileRecordUpdated.php`
- `backend/app/Exceptions/PhoneAlreadyVerified.php`
- `backend/app/Http/Controllers/Api/V1/Admin/ServiceOverviewController.php`
- `backend/app/Services/InvoiceSettlementSync.php`
- `backend/app/Services/PasswordRecoveryLimiter.php`
- `backend/app/Services/PhoneOwnership.php`
- `backend/app/Services/ServiceAccess.php`
- `backend/app/Services/ServiceFinancials.php`
- `backend/app/Services/ServiceOverviewService.php`
- `backend/app/Services/ServicePaymentNotifier.php`
- `backend/database/migrations/2026_12_28_000001_add_details_to_staff_notifications.php`
- `backend/tests/Feature/PasswordRecoveryPinTest.php`
- `backend/tests/Feature/PhoneOwnershipTest.php`
- `backend/tests/Feature/ProfileSynchronisationTest.php`
- `backend/tests/Feature/ServicePaymentLifecycleTest.php`
- `docs/AUTHENTICATION-FORGOT-RESET-PASSWORD-UX.md`
- `docs/AUTHENTICATION-PAYMENTS-DASHBOARD-IMPLEMENTATION-REPORT.md`
- `docs/PHONE-UNIQUENESS-AND-MARKETING-FORM-FIXES.md`
- `docs/PROFILE-UPDATE-SYNCHRONIZATION.md`
- `docs/RESERVATION-BOOKING-KITCHEN-BULK-PAYMENT-LIFECYCLE.md`
- `docs/STAFF-PAYMENT-NOTIFICATIONS-AND-DASHBOARD.md`
- `frontend/src/components/account/PhoneTakenDialog.tsx`
- `frontend/src/components/auth/recovery/NewPasswordStep.tsx`
- `frontend/src/components/auth/recovery/PinInput.tsx`
- `frontend/src/components/auth/recovery/RecoveryAlert.tsx`
- `frontend/src/components/auth/recovery/RequestPinStep.tsx`
- `frontend/src/components/auth/recovery/VerifyPinStep.tsx`
- `frontend/src/components/services/PaymentHistoryDialog.tsx`
- `frontend/src/components/services/PaymentNotificationDetails.tsx`
- `frontend/src/components/services/ServiceFinancialCard.tsx`
- `frontend/src/components/services/ServiceOverview.tsx`
- `frontend/src/components/services/ServiceTable.tsx`
- `frontend/src/hooks/useCountdown.ts`
- `frontend/src/hooks/useProfileRealtime.ts`
- `frontend/src/lib/marketingPreferences.ts`
- `frontend/src/lib/passwordRecovery.ts`
- `frontend/src/lib/profileErrors.ts`
- `frontend/src/lib/serviceFinancials.ts`
- `frontend/src/types/services.ts`
- `frontend/tests/password-recovery.test.mjs`
- `frontend/tests/profile-and-marketing.test.mjs`
- `frontend/tests/service-financials.test.mjs`
