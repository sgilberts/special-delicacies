# Admin, Customer Portal, Dashboard and Public Website Enhancements — Implementation Report

Package: ENH-1 (continuation)
Date: 2026-12-03
Branch: `full-stack-enhancements`

## 1. Starting branch and commit

| Item | Value |
|---|---|
| Branch | `full-stack-enhancements` |
| HEAD at start | `7d6959f76d` — "Fix dish category ID field mismatch in admin menu edit" |
| Working tree | clean (no tracked modifications, no untracked files) |
| Unfinished Git operation | none (no `MERGE_HEAD`, `rebase-merge`, `CHERRY_PICK_HEAD`) |
| Protected databases | ServBay `special_delicacies_db`, `erm_db` — **not accessed** |

## 2. Final branch and commit

| Item | Value |
|---|---|
| Branch | `full-stack-enhancements` (unchanged; nothing merged, nothing deployed) |
| Change in this session | one documentation file added (this report). No application source was modified. |
| Commit | created by the platform at the end of the session on the same branch; the report is the only file in it |

The working branch was not reset, cleaned, stashed, rebased or merged. No protected-main edit, no deployment.

## 3. Files created and modified

### This verification session
- `docs/ADMIN-CUSTOMER-PUBLIC-ENHANCEMENTS-IMPLEMENTATION-REPORT.md` (new, this report).

### Previously implemented (unchanged in this session)
Commit `4d2d8a1` "Implement ENH-1 core features and dashboard enhancements" — 29 files:

Backend: `AdminDashboardController`, `AdminWebsiteContentController`, `ChatAdminController`, `MenuItemController`, `PaymentController`, `PublicContentController`, `ChatConversation` model, `routes/api.php`, `tests/Feature/AdminEnhancementsTest.php`.
Docs: `docs/ADMIN-CUSTOMER-PUBLIC-ENHANCEMENTS-DISCOVERY.md`.
Frontend: `components/admin/dashboard/DashboardCharts.tsx`, `components/admin/menu/MenuItemEditModal.tsx`, `components/public/PublicFooter.tsx`, `components/public/RestaurantLocationMap.tsx`, `hooks/useRestaurantContent.ts`, `pages/account/PasswordRecoveryPage.tsx`, `pages/admin/AdminChatPage.tsx`, `pages/admin/AdminContentPage.tsx`, `pages/admin/AdminDashboardPage.tsx`, `pages/admin/AdminMenuItemsPage.tsx`, `pages/admin/AdminTablesPage.tsx`, `pages/customer/CorporateDashboardPage.tsx`, `pages/public/CateringRequestPage.tsx`, `pages/public/ContactPage.tsx`, `pages/public/OrderTrackingPage.tsx`, `pages/public/ReservationsPage.tsx`, `types/api.ts`, `package.json`, `package-lock.json`.

Commit `7d6959f` — 2 files: `pages/admin/AdminMenuItemsPage.tsx`, `types/api.ts`.

## 4. Customer Forgot Password — implementation

The existing recovery architecture is reused unchanged: `PasswordRecoveryController` → `AccountSecurityService`, with hashed single-use challenges (`account_security_challenges`), 10-minute OTP / 60-minute email-link expiry, 5-attempt lockout, 60-second resend cooldown, recipient binding, token revocation after reset, and generic responses that do not reveal whether an account exists.

The customer UI is `frontend/src/pages/account/PasswordRecoveryPage.tsx` at `/account/password/forgot` (request) and `/account/password/reset` (completion). It offers email-link and phone-code channels, shows backend validation feedback, a resend countdown and delivery-unavailable guidance.

## 5. Password recovery API endpoints

| Method | Path | Throttle |
|---|---|---|
| POST | `/api/v1/customers/password/forgot` | 5/min |
| POST | `/api/v1/customers/password/phone/forgot` | 5/min |
| POST | `/api/v1/customers/password/reset` | 10/min |
| POST | `/api/v1/customers/password/phone/reset` | 10/min |
| POST | `/api/v1/auth/password/forgot` (staff) | 5/min |
| POST | `/api/v1/auth/password/phone/forgot` (staff) | 5/min |
| POST | `/api/v1/auth/password/reset` (staff) | 10/min |
| POST | `/api/v1/auth/password/phone/reset` (staff) | 10/min |

Recovery endpoints are unauthenticated by design (a locked-out customer has no session); they return no account data and are rate limited.

## 6. OTP / reset-token verification evidence

Controlled delivery mechanism: the sandbox runs `MAIL_MAILER=log`, and `AccountSecurityService::deliverEmail()` deliberately refuses to "deliver" through the log driver, so no recovery mail is ever produced there. For this verification the sandbox API was temporarily pointed at a local SMTP catcher (Mailpit, container `b44-mailpit`, port 1025/8025) — a test-only runtime setting in the sandbox configuration repository, not an application change. Afterwards `MAIL_MAILER=log` was restored and the catcher removed (see §23).

Synthetic account: `enh.recovery.1796278870@example.test` (disposable container database).

| Step | Request | Result |
|---|---|---|
| Request | `POST /customers/password/forgot {"email": …}` | `202` `{"success":true,"message":"If the account can use this recovery method, instructions will be sent."}` |
| Delivery | captured message | subject "Reset your Special Delicacies password", body link `/account/password/reset?challenge=<48 hex>&token=<64 chars>`, "expires in 60 minutes and can be used once" |
| Challenge row | `account_security_challenges` | purpose `password_recovery`, channel `email`, 59 minutes remaining, `failed_attempts` tracked |
| Wrong token | reset with 64 × `x` | `422` "The password reset link is invalid or expired." (`failed_attempts` 0 → 1) |
| Reused/consumed token | reset after success | `422` "The verification request is invalid or expired." |
| Expired token | expiry back-dated 2 minutes on the synthetic challenge, correct token | `422` "The verification request is invalid or expired." |
| Attempt limit | 5 × wrong token | `failed_attempts` 1,2,3,4,5; challenge consumed on the 5th; the subsequent **correct** token → `422` |
| Resend cooldown | second `forgot` within 60 s | `202` (same generic body) and **no** second message was produced |
| Enumeration | `forgot` for a non-existent address | `202`, byte-identical body to the known-account response |
| Malformed email | `forgot {"email":"not-an-email"}` | `422` validation (the browser also blocks it natively: `validity.typeMismatch = true`) |
| Rate limit | repeated `forgot` calls | `429 Too Many Attempts` |

Security events recorded for the account: `password_recovery_requested`, `password_recovery_token_rejected`, `password_recovery_completed`.

## 7. Successful password reset and login evidence

Driven through the browser from the real emailed link (desktop, 1440 px):

1. `/account/password/reset?challenge=…&token=…` renders "Choose a new password" with the token field populated from the link.
2. Mismatched confirmation → `422`, UI shows "The password field confirmation does not match."
3. Correct confirmation with a 10+ character password → `200`, UI shows "Password reset successfully. Sign in with your new password."
4. Sign-in with the **old** password → `422` "Invalid credentials. Check your email or telephone number and password."; the page stays on `/account/login`.
5. Sign-in with the **new** password → `200`; the app navigates to `/account` and renders "Welcome, ENH Recovery Test".
6. Session invalidation: the Bearer token issued at registration returns `401 Unauthenticated` on `GET /api/v1/customer/profile` after the reset, and its `personal_access_tokens` row no longer exists (`tokens()->delete()` ran inside the reset transaction).

Network evidence from the browser: `POST /customers/password/reset` → 422 (mismatch), → 200 (success); `POST /customers/login` → 422 (old password), → 200 (new password). No console errors.

## 8. Public Order Tracking — implementation

`frontend/src/pages/public/OrderTrackingPage.tsx` at `/track-order` consumes the flat projection from `GET /api/v1/orders/track/{orderNumber}` (`PaymentController::track`): order number, type, status, totals, item lines, timeline, next step, table/delivery-zone context. It looks up only a reference the visitor submits (or `?order=` in the URL); the earlier hardcoded example reference and its false "not found" on mount are gone. The payload contains no internal id, customer name, contact details, address or staff identity.

## 9. Order reference / token lookup evidence

Two synthetic orders were created through the public `POST /api/v1/orders` path (pickup, cash — no gateway, no payment initiated):

| Order | Reference | Type | Lines | Total | Final status |
|---|---|---|---|---|---|
| 1 | `SD-20261203-0AB2077872E57CCF` | pickup | 2 × ENH Tracking Test Dish | GH₵ 50.00 | completed |
| 2 | `SD-20261203-57D51617A0DCB643` | pickup | 1 × ENH Tracking Test Dish | GH₵ 25.00 | cancelled |

- Canonical identifier: `order_number`, matched case-insensitively after trimming (`UPPER(order_number) = UPPER(TRIM(input))`). Internal `id` is never used for lookup.
- Order numbers carry a random 16-hex suffix, so a reference cannot be guessed sequentially.
- Status updates were applied through the admin endpoint `PATCH /api/v1/admin/orders/{id}/status` (confirmed → preparing → ready → completed for order 1; cancelled for order 2) and reflected on the tracking page through its normal lookup.

## 10. Positive and negative tracking test results

| Case | Expected | Observed |
|---|---|---|
| Exact reference | 200 + order | 200, correct order, timeline, items, total |
| Lower-case + surrounding whitespace | 200 | 200 |
| URL-encoded reference | 200 | 200 |
| Unknown reference | not found | 404 `{"success":false,"message":"Order number not found."}` |
| Internal database id (`5`) | not found | 404 |
| Malformed / injection-shaped reference (encoded) | not found | 404 (no trace, no echo) |
| Path-traversal shaped reference | not found | 404 |
| Another guest's order reference | only that order | 200, only order 2's data; order 1's number not present |
| Cancelled order | cancelled state | "CANCELLED" badge, 2 timeline steps, "Next: This order was cancelled." |
| Completed order | completed state | "COMPLETED" badge, 5 timeline steps, "Next: This order is complete." |

Sensitive-data check on the 200 payload: no customer name, phone, email, address, staff identity or internal id. It does expose the order's own totals and a payment summary (`method`, `status`, gateway name, payment reference) — see §25.

## 11. Menu Management verification

Automated (`AdminEnhancementsTest`, re-run this session): `menu item with historical order reference cannot be deleted` ✓, `unreferenced menu item can be deleted` ✓. The delete guard and the deactivation policy are intact. The admin edit flow was browser-verified in the previous session; it was not re-driven in the browser in this session (the browser work here was limited to the two outstanding workflows).

## 12. Dining Table and QR verification

Not re-driven in the browser this session. The relevant backend suites are part of the full regression run (§18): `Phase5TableManagementTest`, `TableQrTest`, `Phase6DineInOrderTest`. Table CRUD, safe delete and QR token resolution/regeneration behaviour are unchanged by this session.

## 13. Dashboard charts and real-data source verification

Automated (`AdminEnhancementsTest`): `dashboard analytics uses recorded orders and hides revenue without permission` ✓ — the series come from server-side aggregation of recorded orders, and financial figures are withheld without `financials.view`. Charts were previously browser-verified; not re-driven this session.

## 14. Website Content Management verification

Automated (`AdminEnhancementsTest`): `cms contact and location fields reach the public payload` ✓.

## 15. Google Maps configuration

The CMS location fields (latitude, longitude, map URL, description, directions) reach the public payload (same automated test as §14). The keyless `output=embed` map renders from those values; previously browser-verified, not re-driven this session.

## 16. Admin Live Chat verification

Automated (`AdminEnhancementsTest`): `chat list includes latest message without a messages array` ✓ — the index payload no longer requires a `messages` array, which was the blank-page crash.

## 17. Corporate Meals verification

No code change in this session. `CorporateMealOrderTest` and the corporate approval/delivery/quotation suites are part of the full regression run (§18).

## 18. Backend test results

Targeted re-run of the enhancement-package suites:

```
php artisan test --filter="AdminEnhancementsTest|TrackingNotificationTest|MenuManagementSecurityTest|Stage4bCreditAndSecurityTest"
→ Tests: 33 passed (194 assertions), 0 failed
```

Full suite (`php artisan test`, in-memory SQLite per `phpunit.xml`):

```
php artisan test
→ Tests: 1156 passed, 7 skipped (7096 assertions), 0 failed — 463.65s
```

The 7 skipped tests are the pre-existing MySQL concurrency suites (`StockConcurrencyTest`, `ReservationConcurrencyTest`) that gate themselves behind `BASE44_MYSQL_CONCURRENCY=1` / "disposable MySQL test database"; they are not part of this package and were not forced on.

Suites covering this package inside that run include `AdminEnhancementsTest`, `Stage4bCreditAndSecurityTest`, `TrackingNotificationTest`, `MenuManagementSecurityTest`, `Phase5TableManagementTest`, `TableQrTest`, `Phase6DineInOrderTest` and the corporate meal suites — all passing.

## 19. Frontend test results

```
node --experimental-strip-types --test tests/rbac-access.test.mjs          → pass 12, fail 0
node --experimental-strip-types --test tests/customer-management.test.mjs → pass 19, fail 0
node --experimental-strip-types --test tests/notification-filters.test.mjs→ pass 11, fail 0
node --experimental-strip-types --test tests/reporting.test.mjs           → pass 14, fail 0
```

No test was removed or weakened.

## 20. TypeScript, lint and build results

```
npx tsc -b            → exit 0, no diagnostics
npm run lint (oxlint) → 152 warnings, 0 errors (250 files)
npm run build         → tsc -b + vite build OK ("✓ built in 982ms"); postbuild wrote the SPA fallback .htaccess
```

The 152 lint warnings are pre-existing (React Compiler "set-state-in-effect" style advisories) and unchanged by this package.

`npm run verify:spa` reports 6 failures when served by `vite preview`/the dev server: it expects a missing asset (`/assets/missing-verify-404.js`, `.css`, `/img/missing-verify-404.png`) to answer 404, but the Vite server answers every unknown path with the SPA document. That is host-configuration behaviour (the generated `.htaccess`/static host excludes existing files), not an application regression; it is pre-existing and outside this package's scope. Deep links to `/track-order` and `/account/password/forgot` were verified directly in the browser.

## 21. Browser verification across desktop, tablet and mobile

Verified in the running app (Chromium-based preview, light and dark):

| Page | Desktop (~1440 px) | Tablet (768 px) | Mobile (~375 px) |
|---|---|---|---|
| `/account/password/forgot` | renders, submits, cooldown | renders, no overflow (768/768) | renders, no overflow (375/375) |
| `/account/password/reset` | renders from link, mismatch error, success | — | — |
| `/track-order` | empty state, not-found, ready, completed | rendered order, no overflow | rendered order, no overflow (375/375) |

- No horizontal overflow at any width (`scrollWidth === clientWidth` at 375, 768 and desktop).
- No console errors on either page.
- No full-page reload during normal recovery or tracking navigation (`performance.getEntriesByType('navigation').length` stayed 1 across all in-page steps).
- Keyboard accessibility: native form controls, visible labels, `role="alert"` / `role="status"` announcements; validation is HTML5 + server-side.
- Loading states: "Sending…" / "Updating…" / "Checking..." with disabled submit.
- Not covered: real assistive-technology testing, non-Chromium browsers, physical devices.

## 22. Light, Dark and System theme verification

Themes were switched with the app's own toggle (`data-testid="theme-toggle"`) and read back from `document.documentElement`:

| Page | Light | Dark | System |
|---|---|---|---|
| Forgot / reset password | captured; cream background, dark ink | captured; `data-resolved-theme="dark"` | `data-theme="system"` resolves to the OS preference (observed resolving to dark and to light) |
| Order tracking | captured; `rgb(250, 247, 242)` background | captured; background `rgb(20, 17, 15)`, heading ink `rgb(245, 239, 230)` | same mechanism |

Both pages remain readable and free of overflow in all three modes.

## 23. Test data cleanup evidence

All synthetic rows were created in the disposable sandbox MySQL container and removed by explicit id after verification:

| Table | Removed | Remaining after cleanup |
|---|---|---|
| `customers` | 3 (`enh.recovery…`, `enh.expiry…`, `enh.attempts…`) | 0 |
| `orders` | 2 (ids 5, 6) | 0 |
| `order_items` | 2 | 0 |
| `order_status_histories` | 7 | 0 |
| `payment_transactions` | 2 (cash placeholders) | 0 |
| `production_jobs` | 1 | 0 |
| `menu_items` | 1 (`ENH Tracking Test Dish`) | 0 |
| `menu_categories` | 1 (`ENH Tracking Test Category`) | 0 |
| `account_security_challenges` | 3 | 0 |
| `account_security_events` | 10 | 0 |
| `personal_access_tokens` (customers) | 3 | 0 |
| `personal_access_tokens` (staff, created by this session) | 1 | 13 pre-existing rows untouched |
| `customer_audit_logs` / `customer_category_assignments` | 3 / 3 | 0 |

Deletes were id-scoped inside one transaction; no `TRUNCATE`, no wildcard delete, no data volume was dropped. Pre-existing records (4 users, staff tokens, settings) were left intact.

The test mail catcher container was removed, `MAIL_MAILER` was restored to `log`, the API service was recreated, and `GET /api/v1/health` and `http://localhost:3000/` both answer `200`.

## 24. Database safety confirmation

- All database work ran inside the sandbox container `app-db-1` (MySQL 8.4). Verified identity: `SELECT @@hostname, DATABASE()` → host `d8482b9357b7`, database `special_delicacies_db` **inside that container**, internal port 3306, credentials from the sandbox compose file.
- The ServBay instance `special_delicacies_db` (host machine) and `erm_db` were never contacted; no host-level MySQL client was used.
- Backend tests run on in-memory SQLite (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`) and cannot touch either database.
- No payment transaction, webhook or live provider call was made. Orders were pickup/cash only.

## 25. Remaining defects and limitations

1. **Delivery is not configured in the sandbox (blocked by missing configuration).** `MAIL_MAILER=log` and an empty `SMS_PROVIDER` mean the application refuses to send recovery messages rather than faking success. Real recovery therefore needs SMTP credentials (and Arkesel credentials for phone codes). This session used a local SMTP catcher as the controlled test mechanism and then restored the original setting. Classified: **blocked by missing configuration** for real delivery; the mechanics themselves are verified.
2. **`APP_DEBUG=true` in the sandbox** makes `429`/`500` responses include stack traces. This is a development-only setting; production must run with `APP_DEBUG=false` so error responses stay opaque. Not changed here (environment configuration, outside this package).
3. **Angle-bracket reference in the browser.** A reference containing `' OR 1=1 -- <script>x</script>` produced a client-side network failure (`status: null`) and the page's generic "We could not reach order tracking just now" message. The same encoded reference returns a clean `404` through the API and through the preview proxy. No internal detail is disclosed; a minor UX observation, not a security finding.
4. **`verify:spa` failures under Vite.** Six assertions expect missing static assets to answer 404; the Vite dev/preview server answers them with the SPA document. Pre-existing, host-dependent, unrelated to this package.
5. **Lint warnings.** 152 oxlint warnings (0 errors), pre-existing.
6. **Public tracking exposes the order's own payment summary** (method, status, gateway name, payment reference) and totals to anyone holding a valid reference. References are random, not sequential, and no customer contact data, address or internal id is exposed. Recorded as an owner decision point, not a defect.
7. **Not verified:** real SMTP/SMS delivery, live phone-OTP recovery (SMS provider unset), non-Chromium browsers, physical devices, screen-reader testing. Menu/table/QR/CMS/map/chat/corporate screens were covered by automated tests this session but not re-driven in the browser.

## 26. Git preservation and scope confirmation

- No reset, clean, stash, rebase, amend or force-push. No merge to main. No deployment.
- The only change in this session is this report; no business logic or architecture was altered, and no previously verified feature was re-implemented.
- Branch `full-stack-enhancements` remains the working branch; the platform committed and pushed the report on it.

---

## Verification status summary

| Area | Implemented | Automated test | API verified | Browser verified | MySQL verified | Not verified / blocked |
|---|---|---|---|---|---|---|
| Forgot password — request | yes | yes | yes (202, generic) | yes | yes | — |
| Forgot password — token/OTP checks | yes | yes | yes (422 ×4, lockout, expiry, cooldown) | yes (mismatch, success) | yes | — |
| Password reset → login | yes | yes | yes | yes (old fails, new succeeds, old token 401) | yes | — |
| Real email/SMS delivery | existing | yes (array mailer) | — | — | — | **blocked: no SMTP/SMS provider configured** |
| Order tracking — positive | yes | yes | yes | yes (ready, completed) | yes | — |
| Order tracking — negative | yes | yes | yes (404 ×5 cases) | yes (not-found, internal id, malformed) | yes | — |
| Menu management | yes | yes | yes (previous) | previous session | yes | — |
| Tables / QR | yes | full suite | previous | previous session | yes | — |
| Dashboard analytics | yes | yes | yes | previous session | yes | — |
| CMS + Google Maps | yes | yes | yes | previous session | yes | — |
| Admin live chat | yes | yes | yes | previous session | yes | — |
| Corporate meals | yes | full suite | previous | previous session | yes | — |
| Frontend tests / TS / lint / build | — | yes | — | — | — | `verify:spa` host-dependent failures |

## Final classification

**CONDITIONALLY READY FOR OWNER REVIEW**

Both outstanding workflows pass end to end (forgot-password request → delivered token → reset → new-password sign-in → old password rejected → old session revoked; and public tracking of real synthetic orders including status change, cancelled and completed states, with correct not-found behaviour for unknown, internal-id, malformed and other-guest references). Relevant regression tests, TypeScript, lint and the production build pass, and all synthetic data has been removed.

The clearly identified, non-blocking limitations are: real SMTP/SMS delivery is not configured in this environment (verified with a controlled local SMTP catcher, then restored), the sandbox runs with `APP_DEBUG=true`, the `verify:spa` asset-404 expectations depend on a real static host, and 152 pre-existing lint warnings.

This is not a formal acceptance, no merge and no deployment. The project owner's decision is required.
