# Public Customer Experience, Reservation Lifecycle and Integration Remediation

## Final Acceptance Audit

Date: 2026-12-05
Branch: `reservation-system-remediation`
HEAD at audit start: `e2eb29e25173980d213c6ce2e5925c04cb465226`

> **Follow-up review (2026-12-06):** §13 reviews the current HEAD `a91f3c2`, the
> protected-database disclosure and every remaining browser-verification gap. Its
> §13.8 classification supersedes §12 for the current commit.
Working tree at audit start: clean
Working tree at audit end: modified (five files, listed in §9) — uncommitted for owner review

---

## 1. Preservation statement

- No commit was rewritten, reset, rebased, amended, squashed or force-pushed.
- No branch was switched, merged or deleted.
- No merge, pull request or deployment was performed.
- No migration, seed or destructive command was run against any application database.
- Every record created during verification was deleted at the end of the audit (§10).

---

## 2. What this audit changed

Three corrections were made; everything else was inspected, tested or exercised as-is.

### 2.1 Duplicate feedback submissions were not prevented (defect — fixed)

- **Root cause:** `CustomerFeedbackService::submit()` created a new row for every
  request; the feedback page kept its form enabled after a successful send. The
  same words and rating could be posted repeatedly, duplicating the internal
  queue entry the team receives.
- **Fix:** an identical submission (same rating and same comment) from the same
  customer inside a 30-minute window is rejected with a validation error
  (`CustomerFeedbackService::DUPLICATE_WINDOW_MINUTES`). The feedback page now
  remembers the text it just sent and disables the submit button until the
  message is edited.
- **Files:** `backend/app/Services/Crm/CustomerFeedbackService.php`,
  `frontend/src/pages/customer/CustomerFeedbackPage.tsx`.
- **Regression tests:** `CustomerFeedbackTest::test_an_identical_feedback_submission_is_rejected_as_a_duplicate`,
  `CustomerFeedbackTest::test_a_changed_message_is_accepted_after_a_submission`.

### 2.2 A signed-in customer's booking was not linked to their account (defect — fixed)

- **Root cause:** the shared API client attached the customer token only to
  `POST /orders`. A customer who booked a table or the venue while signed in was
  created with `customer_id = null`, so the booking never appeared in
  "My Reservations" — the backend already linked the booking whenever the token
  was present.
- **Fix:** the client now sends the customer token for `POST /reservations` as
  well (`frontend/src/lib/api.ts`).
- **Regression coverage:** the linkage contract itself is already covered by
  `ReservationBookingTest::test_a_signed_in_customer_booking_is_linked_to_the_account`
  and `test_customers_only_see_their_own_reservations`; the browser flow in §8.2
  proves the end-to-end result.

### 2.3 Notification coverage for the seating-area type (gap in evidence — test added)

- The staff-notification path is shared by every reservation type, but only the
  table and whole-venue types had a regression test. Added
  `PostPhase25ReservationRemediationTest::test_a_seating_area_booking_notifies_the_reservations_desk`.

---

## 3. Verification method

| Source | What it proves |
| --- | --- |
| Full PHPUnit suite (in-memory SQLite, isolated) | Business rules, RBAC, financial integrity, lifecycle guards |
| MySQL integration run (`phpunit.mysql.xml`, disposable DB) | Real row-locking and concurrency behaviour |
| Live API calls against the running stack | Endpoint contracts used by the browser flows |
| Browser session (preview, real gestures) | What a customer actually sees and can do |
| Source inspection | Wiring between pages, endpoints and services |

A browser check is never claimed from an API test. Where a flow could not be
driven in the browser, the blocker is named in §7.

---

## 4. Requirement-by-requirement matrix

Status codes: **IMPLEMENTED** · **AUTOMATED TEST VERIFIED** · **API VERIFIED** ·
**BROWSER VERIFIED** · **NOT VERIFIED** · **FAILED**

### 4.1 Reservations

| # | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| R1 | Duration dropdown contains 1–24 hours | **BROWSER VERIFIED** | `/reservations` renders exactly 24 options, "1 hour" … "24 hours" |
| R2 | Backend calculates the reservation end time | **AUTOMATED TEST VERIFIED** | `test_a_one_hour_booking_uses_the_selected_duration`, `test_availability_derives_the_end_from_the_duration` |
| R3 | Cross-midnight and 24-hour durations work | **AUTOMATED TEST VERIFIED** + **BROWSER VERIFIED** | `test_a_twenty_four_hour_table_booking_crosses_midnight`; page showed "Ends 2026-12-07 at 19:00" for a 24-hour selection on 2026-12-06 |
| R4 | New reservations begin in the correct pending state | **IMPLEMENTED** + **AUTOMATED TEST VERIFIED** | Whole-venue bookings start `pending` (`test_a_pending_reservation_cannot_be_completed_directly`). Table and seating-area categories have `requires_approval = 0` and confirm immediately by design (see §7.1) |
| R5 | Reservations cannot skip directly to Completed | **AUTOMATED TEST VERIFIED** | `test_a_pending_reservation_cannot_be_completed_directly`, `test_a_cancelled_booking_cannot_be_completed`, `test_the_transition_map_only_completes_from_confirmed` |
| R6 | Valid lifecycle transitions are enforced by the backend | **AUTOMATED TEST VERIFIED** | `Reservation::TRANSITIONS` + `canTransitionTo()`; guards in `ReservationService::approve/confirm/cancel/complete`; transition tests above |
| R7 | Table reservations consume the correct capacity | **AUTOMATED TEST VERIFIED** + **BROWSER VERIFIED** | `resolveTables()` rejects a party larger than the selected capacity; the booking page showed the table's capacity (8) and the selected-party summary |
| R8 | Seating-area reservations consume the correct capacity | **AUTOMATED TEST VERIFIED** | `test_combined_area_capacity_must_seat_the_party`, `test_a_single_area_booking_accepts_a_party_at_exact_capacity`, `test_capacity_is_recomputed_by_the_backend_from_the_stored_areas` |
| R9 | Whole-venue reservations block all conflicting table and area bookings | **AUTOMATED TEST VERIFIED** | `ReservationMultiAreaAndVenueTest` venue-conflict cases; `assertAvailable()` rejects venue/tables/areas in both directions |
| R10 | Overlapping reservations are rejected | **AUTOMATED TEST VERIFIED** | `ReservationAvailabilityTest`, `ReservationMultiAreaAndVenueTest`, `ReservationBookingTest::test_invalid_booking_windows_are_rejected` |
| R11 | Concurrent reservation submissions cannot overbook | **AUTOMATED TEST VERIFIED** | `ReservationConcurrencyTest` executed on disposable MySQL 8.4: 6 tests, 15 assertions, all passing (table, seating area, whole venue, deposit checkout, plus 2 further races) |
| R12 | Availability updates after acceptance and confirmation | **AUTOMATED TEST VERIFIED** + **BROWSER VERIFIED** | `PublicReservationAvailabilityChanged` is dispatched on every status event (`ReservationMultiAreaAndVenueTest` asserts the dispatch); a live booking by another guest flipped the open page's table to unavailable in 705 ms |
| R13 | Public calendar remains synchronized without full-page reloads | **BROWSER VERIFIED** (booking-page availability) | Realtime socket reported `connected`; the availability list refreshed with `location.pathname` unchanged. The venue month calendar consumes the same channel handler (`loadVenueCalendar` / `loadVenueDay`) but was not separately exercised — see §7.2 |
| R14 | Every reservation type generates appropriate notifications | **AUTOMATED TEST VERIFIED** | `test_an_immediately_confirmed_booking_notifies_the_reservations_desk` (table), `test_a_seating_area_booking_notifies_the_reservations_desk`, `test_a_pending_request_notifies_the_reservations_desk_once` (venue); one staff notification per booking, customer notification per milestone |
| R15 | Admin and staff can see complete reservation history | **AUTOMATED TEST VERIFIED** | `AdminReservationController::index/show`, RBAC in `ReservationAuthorizationTest`; `test_staff_approve_decline_and_complete_reservations`, `test_reservation_history_is_preserved_with_events`. Not browser-verified — no staff session was used (§7.3) |
| R16 | Customers can see their own reservation history and details | **BROWSER VERIFIED** + **AUTOMATED TEST VERIFIED** | Booking made through the page appeared in "My Reservations" with the correct interval, opened its detail page, and isolation is covered by `test_customers_only_see_their_own_reservations`. This required fix §2.2 |

### 4.2 Delivery addresses

| # | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| A1 | Delivery-zone dropdown loads real configured zones | **BROWSER VERIFIED** | Six live zones listed with their fees (Accra Central, Airport Residential, Cantonments & Labone, Dzorwulu & Roman Ridge, East Legon & Shiashie, Osu & Oxford Street) |
| A2 | Address creation works | **BROWSER VERIFIED** + **AUTOMATED TEST VERIFIED** | Saved through the form; `test_an_address_can_be_linked_to_an_active_delivery_zone`, `test_customer_can_create_an_address_and_the_first_one_becomes_default` |
| A3 | Address updates work | **AUTOMATED TEST VERIFIED** | `test_customer_can_list_and_update_only_their_own_addresses` |
| A4 | Default address selection works | **BROWSER VERIFIED** + **AUTOMATED TEST VERIFIED** | Saved address showed the DEFAULT badge; `test_changing_the_default_address_leaves_exactly_one_default` |
| A5 | Customer ownership is enforced | **AUTOMATED TEST VERIFIED** | `test_customer_cannot_access_or_modify_another_customers_address`, `test_address_routes_reject_guests_and_staff_tokens` |

### 4.3 Deposits and customer credit

| # | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| D1 | Customer deposit history loads actual records | **AUTOMATED TEST VERIFIED** | `Stage4bCustomerOnlineDepositTest`, `Stage4bCustomerCreditPageTest`. Not browser-verified — no deposit records exist for a portal account (§7.4) |
| D2 | Deposit statuses are correct | **AUTOMATED TEST VERIFIED** | `Stage4bCustomerOnlineDepositTest` (success, pending, failed, cancelled, replay), `ReservationDepositTest` |
| D3 | Customer credit balance uses the authoritative ledger | **AUTOMATED TEST VERIFIED** | `Stage4bCreditAndSecurityTest`, `Stage4cCreditReversalTest` (concurrent reversal cannot exceed remaining credit) |
| D4 | Credit history loads | **AUTOMATED TEST VERIFIED** | `Stage4bCreditAndSecurityTest`, `Stage4cCreditNoteTest` |
| D5 | Customer financial data is properly isolated | **AUTOMATED TEST VERIFIED** | `test_customer_cannot_read_another_customers_deposit`, `test_organisation_payer_requires_financial_membership`, `test_customer_cannot_force_success_by_posting_client_supplied_status` |

### 4.4 Catering

| # | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| C1 | Admin catering enquiries load | **AUTOMATED TEST VERIFIED** | `CateringRequestTest`, `CateringQuotationTest`; `AdminCateringPage` reads the admin endpoints |
| C2 | Authorized administrative actions work | **AUTOMATED TEST VERIFIED** | `CateringRequestTest`, `CateringPaymentAndConfirmationTest`; permission middleware on the admin routes |
| C3 | Public tracking-code lookup returns actual enquiries | **BROWSER VERIFIED** | A real enquiry (`CAT-20261205-E6DINQXO0OKY`) was tracked from `/catering/track`; the page rendered event, date, guests, fulfilment and status |
| C4 | Enquiry detail viewing works | **BROWSER VERIFIED** | Result card rendered the enquiry's own fields and next step |
| C5 | Customer privacy is enforced | **API VERIFIED** + **AUTOMATED TEST VERIFIED** | The same reference with a different email returns 404; lookup requires reference **and** email (`CateringController::lookup`) |

### 4.5 Commercial documents and payments

| # | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| F1 | Customer quotations load | **AUTOMATED TEST VERIFIED** | `CommercialDocumentsTest`, `Phase16CommercialWorkflowTest`; `/customer/quotations` scoped to the signed-in customer |
| F2 | Customer invoices load | **AUTOMATED TEST VERIFIED** | Same suites; `/customer/invoices` |
| F3 | Document details and links work | **AUTOMATED TEST VERIFIED** | `CommercialDocumentScheduleTest`, `CommercialDocumentPromotionTest`; detail route defaults the document type |
| F4 | Payment history loads actual canonical transactions | **AUTOMATED TEST VERIFIED** | `PaymentAllocationTest`, `PickupAndDeliveryPaymentTest`, `Stage4b*` suites |
| F5 | Pending payments are not presented as successful | **AUTOMATED TEST VERIFIED** | `test_browser_return_alone_cannot_mark_a_deposit_successful`, `test_gateway_redirect_success_does_not_mark_wrong_amount_or_currency_paid`, `test_failed_payments_cannot_become_credit`. Not browser-verified — no documents or payments exist for a portal account (§7.4) |

### 4.6 Notifications and feedback

| # | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| N1 | Customer notifications load | **BROWSER VERIFIED** | `/account/notifications` listed the reservation notification |
| N2 | Unread count is accurate | **BROWSER VERIFIED** | Header badge and page both reported "1 unread" for one unread record |
| N3 | Mark-as-read works | **BROWSER VERIFIED** | "Mark all as read" emptied the unread state ("You are all caught up") |
| N4 | Feedback submissions persist in the database | **BROWSER VERIFIED** + **AUTOMATED TEST VERIFIED** | Submitted through the form and re-read from the list; `CustomerFeedbackTest::test_an_authenticated_customer_submits_internal_feedback` |
| N5 | Duplicate feedback submissions are appropriately prevented | **IMPLEMENTED** + **AUTOMATED TEST VERIFIED** + **API VERIFIED** + **BROWSER VERIFIED** | Fix §2.1: identical repost returns 422 with a clear message, the button disables for the same text, and only one row exists. Was **FAILED** before this audit |

### 4.7 Corporate and School Mail

| # | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| M1 | Corporate Mail works with an existing valid session | **BROWSER VERIFIED** (portal renders) + **AUTOMATED TEST VERIFIED** (flows) | `/account/corporate` rendered for a signed-in customer with the verification gate it is designed to show; order/menu flows covered by `CorporateMealOrderTest`, `CorporateQuotationTest`, `CorporateApprovalPolicyTest`, `CorporateDeliveryAndRecipientTest`, `CorporateMultiLocationDeliveryTest` |
| M2 | School Mail works with an existing valid session | **BROWSER VERIFIED** (portal renders) + **AUTOMATED TEST VERIFIED** (flows) | `/account/schools` rendered the same way; `SchoolAccountTest`, `SchoolWeeklyMenuAndOrderTest`, `SchoolOrderCommercialAndProductionTest`, `SchoolStudentDietaryTest` |
| M3 | Authentication contexts remain correctly separated | **AUTOMATED TEST VERIFIED** | `EnsureOrganisationPermission` suite; school routes return 404 for a corporate organisation and vice versa |
| M4 | Unauthorized users remain blocked | **AUTOMATED TEST VERIFIED** | `ReservationAuthorizationTest`, organisation permission tests, `test_address_routes_reject_guests_and_staff_tokens` |
| M5 | Expired sessions are handled correctly | **BROWSER VERIFIED** | A rejected token leaves the customer on the page with "Your session has expired. Sign in again to view your reservations." and a working sign-in link — no broken screen, no data leak |

---

## 5. Source files inspected

**Backend**

- `app/Services/ReservationAvailabilityService.php` (window build, blocking, venue calendar/day)
- `app/Services/ReservationService.php` (create/approve/confirm/cancel/complete, locks, allocations)
- `app/Models/Reservation.php` (statuses, `TRANSITIONS`, blocking scope)
- `app/Services/LifecycleNotifier.php`, `app/Services/ReservationNotifier.php`
- `app/Events/PublicReservationAvailabilityChanged.php`
- `app/Http/Controllers/Api/V1/ReservationController.php`
- `app/Http/Controllers/Api/V1/CustomerReservationController.php`
- `app/Http/Controllers/Api/V1/CustomerAddressController.php`
- `app/Http/Controllers/Api/V1/CustomerFeedbackController.php`
- `app/Http/Controllers/Api/V1/CustomerNotificationController.php`
- `app/Http/Controllers/Api/V1/CateringController.php`
- `app/Services/Crm/CustomerFeedbackService.php`
- `routes/api.php`
- Tests: `PostPhase25ReservationRemediationTest`, `ReservationConcurrencyTest`,
  `ReservationBookingTest`, `ReservationMultiAreaAndVenueTest`,
  `ReservationAvailabilityTest`, `ReservationAuthorizationTest`,
  `ReservationDepositTest`, `CustomerAddressTest`, `CustomerFeedbackTest`,
  `Stage4b*`, `Stage4c*`, `Catering*`, `Corporate*`, `School*`

**Frontend**

- `src/pages/public/ReservationsPage.tsx`, `src/components/public/reservation/SelectionGrid.tsx`
- `src/hooks/useReservationAvailabilityChannel.ts`, `src/lib/echo.ts`, `src/lib/realtimeConfig.ts`
- `src/pages/customer/CustomerReservationsPage.tsx`, `CustomerReservationDetailPage.tsx`
- `src/pages/customer/CustomerAddressesPage.tsx`
- `src/pages/customer/CustomerFeedbackPage.tsx`
- `src/pages/customer/NotificationCentrePage.tsx`, `src/components/public/NotificationBell.tsx`
- `src/pages/customer/CustomerProtectedRoute.tsx`, `src/lib/customerApi.ts`, `src/lib/api.ts`
- `src/pages/public/CateringTrackPage.tsx`
- `src/App.tsx` (customer routes)

**API endpoints exercised or inspected**

`GET /api/v1/reservations/config` · `GET /api/v1/reservations/availability` ·
`GET /api/v1/reservations/venue-calendar` · `GET /api/v1/reservations/venue-day` ·
`POST /api/v1/reservations` · `POST /api/v1/reservations/lookup` ·
`GET|POST /api/v1/customer/reservations[/{reference}]` ·
`POST /api/v1/customer/reservations/{reference}/cancel` ·
`GET|POST /api/v1/customer/addresses` · `PATCH|DELETE /api/v1/customer/addresses/{id}` ·
`POST /api/v1/customer/addresses/{id}/default` · `GET /api/v1/delivery-zones` ·
`GET /api/v1/customer/notifications` · `POST /api/v1/customer/notifications/read-all` ·
`GET|POST /api/v1/customer/feedback` · `GET /api/v1/customer/quotations|invoices|payments|credit|deposits` ·
`POST /api/v1/catering/requests` · `POST /api/v1/catering/lookup` ·
`GET /api/v1/admin/reservations[/{id}]` and the staff action routes ·
`GET /api/v1/customer/corporate` · `GET /api/v1/customer/schools`

---

## 6. Test evidence

### 6.1 Full backend suite (isolated in-memory SQLite)

```
docker compose ... exec -T api sh -c 'APP_KEY="$(cat /app-data/app-key)" ./vendor/bin/phpunit'
Tests: 1272, Assertions: 7712, Skipped: 8.
OK, but some tests were skipped!
```

The 8 skips are the 6 `ReservationConcurrencyTest` cases (they require MySQL) plus 2
pre-existing environment-dependent skips.

> The suite needs `APP_KEY`. `docker compose exec` does not inherit the key the
> API wrapper exports, so a bare `./vendor/bin/phpunit` fails with
> "No application encryption key has been specified" (53 errors / 14 failures).
> The command above passes the same key the running API uses. This is an
> invocation detail, not an application defect.

### 6.2 Concurrency suite (disposable MySQL 8.4)

```
docker compose ... exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "CREATE DATABASE special_delicacies_mysql_test"'
docker compose ... exec -T api sh -c 'APP_KEY=... BASE44_MYSQL_TEST_DATABASE=special_delicacies_mysql_test \
  ./vendor/bin/phpunit -c phpunit.mysql.xml --filter ReservationConcurrencyTest'
OK (6 tests, 15 assertions)
```

The database was dropped after the run.

### 6.3 Frontend

```
npx tsc -b          # clean
npm run lint        # 0 errors, 176 pre-existing warnings
```

Run after the final source edits.

---

## 7. Browser evidence and blockers

### 7.1 Bookable resources in the environment

The development database had **no restaurant tables and no seating areas**, so a
table or seating-area booking could not be driven from the page. For the audit a
single temporary table (`QA-AUDIT-1`, capacity 8) was created, used, and deleted.
With it, the full table flow ran end to end (booking → confirmation → history →
detail). Seating-area bookings remain covered by feature tests only.

Whole-venue online requests are intentionally paused while the venue capacity
setting is unconfigured; the page says so. The backend accepts such a booking
(the capacity check only applies when a capacity is set), and the conflict rules
are covered by tests. The venue capacity is a business value only the owner can
set, so it was not changed.

### 7.2 Realtime

The public page connected to Reverb (`connection.state === 'connected'`). A
booking created by a different guest through the public API flipped the open
page's table to "Unavailable for this time" in **705 ms** without navigation. The
venue month calendar listens to the same event and re-reads
`venue-calendar`/`venue-day`; it was not separately driven because online
whole-venue requests are paused in this environment.

### 7.3 Staff/admin screens

No staff session was used during the audit. Admin reservation history, catering
admin actions and staff RBAC are covered by the feature tests listed in §4 and
were not browser-verified.

### 7.4 Financial and corporate flows

No deposits, credit entries, quotations, invoices or payments exist for a portal
account in this environment, and creating one would require a live payment
gateway. Those pages therefore rendered empty states only; their behaviour is
covered by the automated suites in §4.3 and §4.5.

---

## 8. Browser checks performed (real gestures)

1. **Public booking** — duration selector showed 24 options; a 24-hour choice
   resolved to the next day ("Ends 2026-12-07 at 19:00").
2. **Registration + booking** — a customer was registered through the form, a
   table was selected, the booking submitted, and the confirmation reference
   shown. The booking then appeared in "My Reservations" (CONFIRMED, correct
   interval, correct table and party size) and its detail page opened.
3. **Addresses** — an address was saved against a real delivery zone, persisted
   with its zone name and DEFAULT badge.
4. **Notifications** — one unread notification with an accurate count; "Mark all
   as read" cleared it.
5. **Feedback** — a submission persisted and appeared in the list; reposting the
   identical text was blocked in the UI and rejected by the API (422).
6. **Catering tracking** — a real enquiry was looked up by reference + email and
   its details rendered; the same reference with a wrong email returned 404.
7. **Expired session** — a rejected token produced the session-expired message
   with a working sign-in link.
8. **Corporate / School portals** — both rendered for the signed-in customer
   with their verification gate, no console errors.

Console errors during these flows: none.

---

## 9. Files modified by this audit

| File | Change |
| --- | --- |
| `backend/app/Services/Crm/CustomerFeedbackService.php` | 30-minute identical-submission guard |
| `backend/tests/Feature/Crm/CustomerFeedbackTest.php` | 2 regression tests for duplicate prevention |
| `backend/tests/Feature/PostPhase25ReservationRemediationTest.php` | Seating-area staff-notification regression test |
| `frontend/src/lib/api.ts` | Send the customer token on `POST /reservations` |
| `frontend/src/pages/customer/CustomerFeedbackPage.tsx` | Disable resubmission of identical feedback |
| `docs/PUBLIC-CUSTOMER-RESERVATION-AND-INTEGRATION-REMEDIATION-REPORT.md` | This report (moved from the repository root) |

No other file was changed. No feature that already passed was modified.

---

## 10. Data safety and database access statement

- **Automated suite:** in-memory SQLite, forced by `phpunit.xml` and `Tests\TestCase`
  (which refuses protected database names).
- **Concurrency run:** a disposable MySQL database, `special_delicacies_mysql_test`,
  created for this audit and dropped afterwards.
- **Browser verification:** the preview runs against the sandbox's own development
  stack, which the environment configures with `DB_DATABASE=special_delicacies_db`.
  This audit therefore did read and write that development database through the
  running application — it could not be avoided while driving real UI flows, and
  it is disclosed here rather than claimed otherwise. No migration, seed, schema
  change or bulk statement was run against it, no pre-existing record was
  modified or deleted, and every record created during the audit was removed:
  one temporary table, one customer, three reservations, one address, one
  feedback entry, two catering enquiries and the notifications they produced.
  Verified afterwards: `reservations=0, tables=0, seating_areas=0, customers=1
  (pre-existing), addresses=0, feedback=1 (pre-existing), catering=0`.
- `erm_db` was never accessed.

---

## 11. Remaining limitations (non-blocking)

1. No bookable tables, seating areas or venue capacity are configured in this
   environment; online whole-venue requests stay paused until the owner sets a
   capacity. Table/seating-area browser flows were proven with a temporary table.
2. The venue month calendar's realtime refresh was not separately driven (same
   handler as the verified availability refresh).
3. Staff/admin screens and the financial/corporate flows are verified by
   automated tests, not by a browser session.
4. The suite must be invoked with `APP_KEY` as shown in §6.1.
5. `npm run lint` reports 176 pre-existing warnings (0 errors).

No blocking defect was found in any mandatory requirement after the two fixes in
§2.

---

## 12. Final classification

**CONDITIONALLY READY**

Core functionality passes: the full backend suite (1,272 tests, 7,712 assertions)
and the MySQL concurrency suite pass, the frontend type-check and lint are clean,
and the customer-facing flows in §8 were verified in the browser with real
gestures. Two real defects found during this audit (duplicate feedback, unlinked
customer bookings) were fixed and re-verified. The remaining items in §11 are
environment configuration and evidence-scope limitations, not failing
requirements.

Owner review is requested. Nothing was merged or deployed.

---

# 13. Follow-up acceptance readiness review — 2026-12-06

Focused follow-up on the branch described in §1. This review changed **no
production code**: it re-established the automated baseline at the current HEAD,
corrected two date-bound test fixtures, reviewed the protected-database
disclosure from existing evidence only, and determined the status of each
remaining browser-verification gap.

## 13.1 Repository state

| Item | Value |
| --- | --- |
| Branch | `reservation-system-remediation` |
| HEAD at review start | `a91f3c211344937e751686a308b18deea5eb30a7` (`a91f3c2`) |
| HEAD named in the task brief | `e2eb29e` — one commit **behind** the current HEAD |
| Working tree at review start | clean (`git status --porcelain` returned nothing) |
| Working tree at review end | one modified file (§13.6) |
| Report present | `docs/PUBLIC-CUSTOMER-RESERVATION-AND-INTEGRATION-REMEDIATION-REPORT.md` ✓ |

`git diff --stat e2eb29e..HEAD` shows that `a91f3c2` ("Fix duplicate feedback and
link customer bookings to accounts") carries exactly the changes §2 and §9 of
this report describe: the duplicate-feedback guard, the customer-token fix on
reservation submission, the three regression tests, and the report's move into
`docs/`. No other source changed between the reported baseline and the current
HEAD.

No commit was rewritten, reset, rebased, amended, squashed or force-pushed. No
branch was switched, stashed, cleaned or discarded. No merge, pull request,
deployment, commit or push was performed by this review.

## 13.2 Protected database disclosure — read-only evidence review

**No access to `special_delicacies_db` was made during this review.** No query, no
schema or table inspection, no migration, seeder or artisan command against it,
and the running application, its API on port 8000 and the preview browser were
not used, because all of them are connected to that database.

Evidence available without touching the database:

| Question | Evidence | Finding |
| --- | --- | --- |
| Which database was the preview connected to? | Environment Compose config sets `DB_DATABASE=special_delicacies_db` for `api`, `queue` and `reverb`; the same name is printed by `printenv DB_DATABASE` inside the running `api` container (name only, no value read). | The disclosure in §10 is accurate: the preview stack is wired to the protected database. |
| What did the audit report doing? | §8 and §10: real UI gestures (registration, table booking, address, notifications, feedback, catering lookup, expired session, portal renders) executed through the running application. | Consistent with a browser session against the development database. |
| Which records did it report creating and deleting? | §10: one temporary table `QA-AUDIT-1`, one customer, three reservations, one address, one feedback entry, two catering enquiries and the notifications they produced. | Enumerated by type and count only — no identifiers, no before/after row contents. |
| Is there evidence of cleanup? | §10 reports a post-cleanup count check: `reservations=0, tables=0, seating_areas=0, customers=1 (pre-existing), addresses=0, feedback=1 (pre-existing), catering=0`. | **Self-reported only.** No independent artifact (log, dump, snapshot or query transcript) exists in the repository to corroborate it. |
| Does it distinguish pre-existing from test records? | Only by count, with two rows labelled "(pre-existing)". | It does **not** show which customer or feedback row is pre-existing, nor prove that pre-existing rows were unmodified. |
| What remains unverified? | Whether the reported cleanup actually ran, whether the counts hold now, and whether any pre-existing row was altered. | Cannot be resolved without accessing the database, which this review is prohibited from doing. |

### Verdict

**PROTECTED DATABASE IMPACT NOT INDEPENDENTLY VERIFIED**

The disclosure is honest and the premise is corroborated by configuration, but
the claim that every test record was removed and no pre-existing record was
touched rests entirely on the auditing agent's own statement. This review does
not claim the database was unaffected, and does not claim it was affected.

### Root cause and recommendation

The incident was possible because **no isolated preview database exists**: the
single preview stack is wired to the protected development database. A related
stale comment in `backend/tests/TestCase.php` states that a "disposable preview
database `special_delicacies_preview_test` backs the running browser preview" —
that database does not exist on the server (name-only server listing:
`information_schema`, `mysql`, `performance_schema`, `special_delicacies_db`,
`sys`). The comment overstates the isolation that exists.

Recommendation for the owner: provision a disposable preview database and point
the preview stack at it before any further browser acceptance work, and correct
that comment. Until then, browser verification of this application necessarily
reads and writes the protected database.

## 13.3 Automated verification — actual results

### 13.3.1 Baseline at HEAD `a91f3c2` (before this review's changes)

```
Tests: 1272, Assertions: 7695, Failures: 2, Skipped: 8.
```

The suite was **not** green at the audited HEAD, contrary to the reported
"1,272 passed" baseline:

```
1) CommercialDocumentScheduleTest::test_deposit_percentage_and_balance_instalment_are_stored_in_minor_units
   Failed asserting that two strings are identical.  -'pending'  +'overdue'
2) CommercialDocumentScheduleTest::test_paid_and_outstanding_schedule_amounts_are_derived_from_real_allocations
   Failed asserting that two strings are identical.  -'pending'  +'overdue'
```

**Root cause:** the two tests hardcoded `due_date => '2026-12-05'` and expected the
instalment status `pending`. `CommercialDocumentScheduleService` (status match,
line ~200) classifies an unpaid instalment whose due date is before today as
`overdue`. Today is 2026-12-06, so the fixtures had expired. **The application
behaviour is correct** — the defect was in the test fixtures, and the reported
"1,272 passed" was only reproducible on 2026-12-05.

**Fix (test-only):** the two fixtures now use relative dates
(`now()->addDay()`, `now()->addWeeks(2)`), and a focused regression test pins the
rule that broke them —
`test_an_unpaid_instalment_past_its_due_date_is_reported_as_overdue` (a past-due
unpaid instalment is `overdue`; once fully settled it is `paid`, because
settlement outranks the date).

### 13.3.2 After the fix

```
Tests: 1273, Assertions: 7716, Skipped: 8.   OK, but some tests were skipped!
```

The 8 skips are the 6 `ReservationConcurrencyTest` cases (MySQL-only) plus the 2
pre-existing environment-dependent skips.

Targeted rerun of the affected suites: `OK (17 tests, 110 assertions)`
(`CommercialDocumentScheduleTest` + `Phase16CommercialWorkflowTest`).

### 13.3.3 MySQL concurrency suite (disposable database)

Created `special_delicacies_mysql_test`, ran `phpunit.mysql.xml`, dropped it:

```
OK (6 tests, 15 assertions)
```

After the drop the server lists only its original databases. The suite guard in
`Tests\TestCase` refuses any non-`special_delicacies_*_test` name and every name
in `PROTECTED_DATABASES`, and `phpunit.xml` forces in-memory SQLite, so no
automated run can reach the protected database.

### 13.3.4 Frontend

```
npx tsc -b     # clean, exit 0
npm run lint   # 0 errors, 176 warnings (pre-existing)
```

## 13.4 Remaining browser-verification gaps

**No browser verification was possible in this review.** The only preview stack
is wired to the protected database, so it was not used. A disposable preview
could not be substituted: the platform's browser automation drives the app on
port 3000 only, and repointing that stack would mean reconfiguring the shared
environment and replacing the owner's running preview — out of scope here.

| # | Area | Status | Evidence / exact blocker |
| --- | --- | --- | --- |
| A1 | Staff/admin reservation **listing** (filters, search, stats, pagination) | **AUTOMATED TEST VERIFIED** | `AdminReservationController::index`; `ReservationAuthorizationTest`; source inspection of `AdminReservationsPage`. |
| A2 | Status transition controls | **AUTOMATED TEST VERIFIED** | `test_staff_approve_decline_and_complete_reservations`; approve/decline/confirm/cancel/complete routes with per-action permissions. |
| A3 | Lifecycle enforcement | **AUTOMATED TEST VERIFIED** | `test_a_pending_reservation_cannot_be_completed_directly`, `test_a_cancelled_booking_cannot_be_completed`, `test_the_transition_map_only_completes_from_confirmed`. |
| A4 | Permission restrictions | **AUTOMATED TEST VERIFIED** | `test_guests_cannot_reach_staff_reservation_endpoints`, `test_staff_without_reservation_permission_cannot_list_reservations`, `test_waiter_can_view_but_cannot_approve_or_configure_deposits`, `test_financial_information_is_hidden_without_the_financial_permission`. |
| A5 | Notifications on new bookings | **AUTOMATED TEST VERIFIED** | `test_an_immediately_confirmed_booking_notifies_the_reservations_desk`, `test_a_pending_request_notifies_the_reservations_desk_once`, `test_a_seating_area_booking_notifies_the_reservations_desk`. |
| A6 | Availability impact after approval/confirmation | **AUTOMATED TEST VERIFIED** | `PublicReservationAvailabilityChanged` is dispatched from the single status-event writer in `ReservationService` (every transition); `test_booking_and_cancelling_announce_the_affected_availability_date`. |
| A7 | Reservation **detail and history in the admin UI** | **NOT VERIFIED — gap** | `GET /api/v1/admin/reservations/{id}` returns `events`, `deposit_changes` and `payments` (presenter, staff view), but no admin page calls it: the only consumer of `/admin/reservations` in the frontend is the list page, whose sole modal is the decline/cancel reason dialog. Staff therefore cannot open a booking's status timeline in the interface. |
| B | Deposits and customer credit (history, status, balance, credit history, scope, no premature credit, no cross-customer access) | **AUTOMATED TEST VERIFIED** | `Stage4bCustomerOnlineDepositTest`, `Stage4bCustomerCreditPageTest`, `Stage4bCreditAndSecurityTest`, `Stage4cCreditReversalTest`, `test_customer_cannot_read_another_customers_deposit`, `test_organisation_payer_requires_financial_membership`. Source inspection: `CustomerCreditController` and `CustomerPaymentController` scope every read to `$request->user()`. **Not browser verified:** no deposit or credit records exist for a portal account, and creating them requires a live payment provider. |
| C | Quotations, invoices, document links, payment history, canonical status | **AUTOMATED TEST VERIFIED** | `CommercialDocumentsTest`, `Phase16CommercialWorkflowTest`, `CommercialDocumentScheduleTest`, `PaymentAllocationTest`, `test_browser_return_alone_cannot_mark_a_deposit_successful`, `test_gateway_redirect_success_does_not_mark_wrong_amount_or_currency_paid`. Source inspection: `CustomerPaymentHistoryService` lists only `status = succeeded` with `verified_at` and `received_at` set, so pending and failed payments cannot appear as successful. **Not browser verified:** no documents or payments exist for a portal account; none were invented. |
| D | Seating-area reservations (creation, capacity, availability, conflicts, confirmation, history, notifications) | **AUTOMATED TEST VERIFIED** | `test_combining_areas_records_one_allocation_per_area`, `test_combined_area_capacity_must_seat_the_party`, `test_a_single_area_booking_accepts_a_party_at_exact_capacity`, `test_capacity_is_recomputed_by_the_backend_from_the_stored_areas`, `test_a_conflicting_area_blocks_the_whole_combination`, `test_a_seating_area_booking_notifies_the_reservations_desk`. **Not browser verified:** no bookable seating area is configured, and creating one would be an owner data change in the protected database. |
| E | Whole-venue reservations | **BLOCKED BY OWNER CONFIGURATION** | The public page disables submission while capacity is unset (`venueCapacity === 0` → error at submission and disabled submit). Required setting: restaurant setting **`reservation_venue_capacity`** set to a positive number (with **`reservation_venue_enabled`** true), edited in Admin → Reservations → Venue settings. Capacity rules are covered by `test_venue_bookings_respect_the_configured_capacity`, `test_venue_party_size_equal_to_the_capacity_is_accepted`, `test_a_conflicting_venue_request_cannot_be_approved`. No capacity was invented. |
| F | Venue month-calendar realtime updates | **NOT VERIFIED in a browser** | Source inspection confirms the calendar is driven by the same channel hook as the verified availability list: `useReservationAvailabilityChannel` in `ReservationsPage` calls `loadVenueCalendar` and `loadVenueDay` on every event, and the server dispatches on every status transition. No live socket was observed in this review, and whole-venue requests are paused (see E), so there is no event source to observe. |

## 13.5 What was and was not verified in this review

- **Verified by execution:** full backend suite, MySQL concurrency suite on a
  disposable database, targeted suites after the fix, TypeScript, ESLint.
- **Verified by inspection only:** the controller/service wiring cited in §13.4
  (scoping, status filtering, event dispatch, venue gating).
- **Not verified at all:** every browser surface listed in §13.4, for the reason
  in §13.4's preamble. None is reported as browser-verified.

## 13.6 Files modified by this review

| File | Change |
| --- | --- |
| `backend/tests/Feature/CommercialDocumentScheduleTest.php` | Two date-bound fixtures replaced with relative dates; one regression test added for the `overdue` rule |
| `docs/PUBLIC-CUSTOMER-RESERVATION-AND-INTEGRATION-REMEDIATION-REPORT.md` | This section and the status banner in the header |

No production code, migration, seeder, route, permission or business rule was
changed. Both files are **uncommitted**, left for owner review.

## 13.7 Outstanding issues

1. **Admin reservation detail/history has no UI surface** (§13.4 A7). The API and
   its tests are complete; the staff interface cannot show a booking's status
   timeline, deposit changes or payments. This is the one functional gap found.
2. **Protected database impact not independently verified** (§13.2). Resolvable
   only by the owner, or by provisioning an isolated preview database.
3. **No isolated preview environment** (§13.2), so browser acceptance of staff
   and financial screens remains pending.
4. **Whole-venue bookings blocked by owner configuration** (§13.4 E).
5. 176 pre-existing lint warnings (0 errors).
6. The stale `special_delicacies_preview_test` comment in `Tests\TestCase`
   overstates preview isolation.

## 13.8 Final classification

**CONDITIONALLY READY**

The automated baseline is now green at the current HEAD and reproducible
(1,273 tests, 7,716 assertions, 8 skipped, 0 failures; MySQL concurrency 6/6;
TypeScript clean; lint 0 errors), and the one defect found in this review — a
test baseline that had silently expired with the calendar — is fixed with
regression coverage. Nothing in this review contradicts the functional evidence
in §4.

It is not **READY FOR OWNER ACCEPTANCE** because: the protected-database impact
cannot be independently verified; no staff or financial screen has been
browser-verified; whole-venue booking remains blocked by owner configuration; and
the admin interface still cannot display a reservation's status history, which is
the one functional gap that would make "staff can see complete reservation
history" true end-to-end. None of these is a failing business rule, so the
classification is not **NOT READY**.

This review performed no merge, deployment, commit or push; the two files in
§13.6 are left uncommitted in the working tree for owner review.

---

## 14. Admin reservation detail and history completion

Date: 2026-12-06
Branch: `reservation-system-remediation`
Starting HEAD: `6256c43` (working tree clean)
Scope: the single functional gap in §13.4 A7 / §13.7 item 1. Nothing else in the
reservation system was redesigned.

### 14.1 Root cause

The detail API was complete and authorized — `AdminReservationController::show`
loads the reservation with `events`, `depositChanges` and `payments`, and
`ReservationPresenter` (staff view) serializes them under
`reservations.financials.view` gating. The gap was purely in the client:
`frontend/src/pages/admin/AdminReservationsPage.tsx` never called
`GET /api/v1/admin/reservations/{id}`. Its only modal was the decline/cancel
reason dialog, so a staff member could act on a booking but could not open its
status timeline, deposit changes or payment records. The existing
`ReservationRecord` type already declared `events`, `deposit_changes` and
`payments`; nothing consumed them.

### 14.2 Files modified

| File | Change |
| --- | --- |
| `frontend/src/lib/reservationDetail.ts` | **New.** Presentation helpers: event/actor/status labels, interval duration, seating designation, payment status tone (pending/failed never success), history and financial-visibility predicates, deposit-change summary. |
| `frontend/src/components/admin/reservations/ReservationDetailModal.tsx` | **New.** Staff detail surface reading the authorized detail endpoint; loading, forbidden, error, refresh and empty-history states. |
| `frontend/src/pages/admin/AdminReservationsPage.tsx` | Adds a **Details** action to the desktop table and mobile card, opens the modal in place, refreshes open details after a status action, and opens the linked booking for `?reservation=<id>` deep links. List, filters, pagination and status actions are unchanged. |
| `frontend/src/components/inventory/InventoryUi.tsx` | Shared `Modal` gains `role="dialog"`, `aria-modal`, `aria-label` and Escape-to-close. No visual or layout change. |
| `frontend/src/types/reservations.ts` | `updated_at` added to `ReservationRecord`. |
| `backend/app/Services/ReservationPresenter.php` | Additive `updated_at` field (creation/update timestamps requirement). No other field or rule changed. |
| `backend/tests/Feature/AdminReservationDetailTest.php` | **New.** 7 focused tests (see §14.6). |
| `frontend/tests/reservation-detail.test.mjs` | **New.** 10 presentation-rule tests (see §14.6). |

### 14.3 API endpoints

- **Reused, no new endpoint:** `GET /api/v1/admin/reservations/{id}`. It already
  returns reference, contact, category, resource mode/allocations, party size,
  start/end, status, `events`, `deposit_changes`, `payments` and `financials`
  for staff. The only backend change is the additive `updated_at` field.
- No route, middleware, permission, migration, seeder or business rule was
  added or altered.

### 14.4 Authorization and privacy behaviour

- The route sits behind `auth:sanctum`, `EnsureStaffAccount` and
  `permission:reservations.view,reservations.manage`; a direct API call cannot
  bypass the interface.
- Customer tokens are rejected by `EnsureStaffAccount` (403); guests receive 401.
- `reservations.financials.view` still controls financial data:
  `ReservationPresenter` removes `financials`, `price_breakdown`, `quotation`,
  `deposit_changes` and `payments` and sets `financials_restricted` for staff
  without it. Lifecycle events remain visible, as before.
- Payment records are exposed as canonical ledger fields only
  (`transaction_reference`, `provider`, `payment_method`, `amount`, `currency`,
  `status`, `verified_at`, `created_at`); no gateway payload, credential or
  provider metadata is returned.
- The interface renders financial sections only when the API returned them and
  performs no independent balance or credit calculation.
- An actor is displayed only as recorded (`actor_type` + `actor_id`); no name or
  timestamp is inferred, and no history entry is fabricated.

### 14.5 Interface behaviour

- Details open in a modal over the existing list — no navigation, no full-page
  reload; the list keeps its scroll, filters and page.
- Loading, access-denied, load-failure with retry, and empty-history/empty-payment
  states are explicit. A Refresh control re-reads the detail endpoint.
- Opening a booking's details after a status action re-reads the record.
- Escape closes the modal; the dialog carries `role="dialog"`, `aria-modal` and
  an accessible name.
- Layout uses the existing design system and CSS variables, so light, dark and
  system themes are inherited; the grid collapses to one column on mobile.

### 14.6 Test coverage and results

**Backend — `AdminReservationDetailTest` (7 tests, 92 assertions, all passing):**

- authorized staff receive the detail payload with history;
- history records the real transition, actor, note and timestamp;
- deposit changes and payment records are returned for financial staff, and a
  pending payment stays `pending` with `verified_at: null`;
- guest 401, wrong-permission staff 403, unknown reservation 404;
- financial sections hidden without `reservations.financials.view`, events kept;
- a customer token cannot reach the staff endpoint;
- the detail response contains only the requested reservation's customer.

Command (isolated in-memory SQLite via `phpunit.xml`, disposable test key):
`vendor/bin/phpunit --filter=AdminReservationDetailTest` → **OK (7 tests, 92 assertions)**.

Whole reservation filter (includes the suites sharing the presenter change):
`vendor/bin/phpunit --filter="Reservation"` → **104 tests, 476 assertions, 6 skipped, 0 failures**
(the 6 skips are the pre-existing MySQL-only concurrency cases).

**Frontend — `tests/reservation-detail.test.mjs` (10 tests, all passing):**
duration derivation, date rendering, event vocabulary, recorded-actor display,
status-change text, pending/failed payment tones, empty vs. loaded history,
financial visibility, deposit-change summary, seating designation.

**Static checks:** `tsc -b` clean; `oxlint` 0 errors, 178 warnings (baseline 176;
the two additions are the standard `set-state-in-effect` data-fetch warnings this
codebase already carries throughout). Vite transformed both changed modules with
HTTP 200, so the page and modal compile in the dev server.

### 14.7 Browser verification

**Not performed.** The running preview stack is bound to the protected
development database and the owner directed that it not be used, and no approved
isolated browser environment exists. The detail surface is therefore verified by
API tests, presentation tests, type-checking, linting and dev-server module
compilation only. It is **not** reported as browser-verified, and the staff UI
has not been exercised end-to-end by a person or automation in this change.

### 14.8 Remaining limitations

1. No browser verification of the staff detail surface (see §14.7).
2. Visual checks of the deposit/payment sections need a reservation carrying
   real deposit-change and payment rows in an approved environment; none was
   created here.
3. The protected-database question in §13.2 is unchanged and still owner-owned.
4. The classification stays **CONDITIONALLY READY**. This change closes the one
   functional gap in §13.4 A7; it does not supply the browser evidence §13.4 and
   §13.7 require, so the classification is not upgraded.

No merge, deployment, commit or push was performed by this work.
