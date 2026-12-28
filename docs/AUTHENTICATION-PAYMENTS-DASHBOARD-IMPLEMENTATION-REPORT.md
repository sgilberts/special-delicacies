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

## Files modified

- `backend/app/Http/Controllers/Api/V1/Admin/AdminNotificationController.php`
- `backend/app/Http/Controllers/Api/V1/Admin/AdminStaffController.php`
- `backend/app/Http/Controllers/Api/V1/AuthController.php`
- `backend/app/Http/Controllers/Api/V1/CustomerController.php`
- `backend/app/Http/Controllers/Api/V1/PasswordRecoveryController.php`
- `backend/app/Models/CommercialDocument.php`
- `backend/app/Models/Reservation.php`
- `backend/app/Models/StaffNotification.php`
- `backend/app/Services/AccountSecurityService.php`
- `backend/app/Services/CateringPresenter.php`
- `backend/app/Services/CustomerCreditService.php`
- `backend/app/Services/CustomerInvoicePaymentService.php`
- `backend/app/Services/CustomerManagementService.php`
- `backend/app/Services/PaymentAllocationService.php`
- `backend/app/Services/RefundService.php`
- `backend/app/Services/ReservationInvoiceService.php`
- `backend/app/Services/ReservationPaymentService.php`
- `backend/app/Services/ReservationPresenter.php`
- `backend/app/Services/StaffNotificationService.php`
- `backend/routes/api.php`
- `backend/routes/channels.php`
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
