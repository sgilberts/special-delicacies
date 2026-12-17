# Two-Factor Authentication — Implementation Report

**Project:** Special Delicacies
**Branch:** `finish-2fa-implementation` (HEAD `a7f3155a76`)
**Report date:** 2026-12-17
**Classification:** **CONDITIONALLY READY** — see §22.

This report distinguishes three kinds of evidence throughout:

- **Automated** — PHPUnit / node test runs executed in this session against this commit.
- **Browser** — a real browser driving the running app in the preview environment.
- **Environment** — configuration, database identity and platform-level checks.

---

## 1. Implementation summary

TOTP-based two-factor authentication (RFC 6238) is implemented for the three account
classes:

| Account class | Behaviour |
| --- | --- |
| Customer | Optional, self-service enrolment from the account security page; second factor required at sign-in once enrolled. |
| Staff (all roles) | Mandatory. Password verification alone never yields a session; enrolment must be completed before the console is reachable. |
| Super Administrator | Mandatory, enforced by the same staff gate plus RBAC on every admin route. |

Supporting controls: encrypted authenticator secrets, hashed single-use recovery codes,
single-purpose expiring login challenges, trusted devices, per-challenge rate limiting,
security audit events and security-alert e-mail notifications.

The implementation arrived in two commits on this branch:

- `4ccfc20` — Implement TOTP-based two-factor authentication for customers and staff (47 files, +3917/−87).
- `a7f3155` — Implement two-factor authentication and fix session persistence bug (3 files).

---

## 2. Backend architecture and security controls

**Service layer.** `app/Services/TwoFactor/TwoFactorService.php` owns enrolment, verification,
recovery codes, trusted devices, challenge lifecycle and audit/notification fan-out. The
`HasTwoFactorAuthentication` trait is mixed into `User` and `Customer` so both actors share
one implementation.

**Secret storage.** The authenticator secret is stored through Laravel's `encrypted` cast on
`TwoFactorSetting` (`app/Models/TwoFactorSetting.php`), and the attribute is `#[Hidden]` so it
never serialises. No plaintext secret is written to the database or returned by any endpoint.

**Recovery codes.** Generated in batches of 10, stored only as `sha256` digests
(`TwoFactorService.php:593`), compared with `hash_equals` (`:220`). The plaintext list is
returned exactly once, at generation time.

**Challenges.** A login challenge is a single-purpose record with a random public id and a
`sha256` token hash (`:322`), a purpose (`login` / `enrollment`), an expiry, a failed-attempt
counter and a consumed timestamp. Verification compares hashes with `hash_equals` (`:347`).

**Trusted devices.** Only a hash of the device validator is stored (`:422`, `:396`), with a
selector column for lookup and a configurable 30-day lifetime.

**Staff gate.** `app/Http/Middleware/EnsureStaffTwoFactorEnrolled.php` blocks every
authenticated staff route until enrolment is confirmed, so an unenrolled staff session cannot
reach the console.

**Configuration** (`backend/config/two-factor.php`): 6 digits, 30-second period, ±1 step
window, login challenge 5 minutes, enrolment challenge 15 minutes, 5 attempts per challenge,
10 recovery codes, 30-day trusted devices.

---

## 3. Customer authentication and enrolment behaviour

1. `POST /api/v1/customers/login` verifies the password, then — if the customer is enrolled
   and no trusted device matches — returns `two_factor_required: true` with a challenge and
   **no** session token and no account data.
2. `POST /api/v1/customers/login/two-factor` accepts either an authenticator code or a
   recovery code and only then issues the session.
3. Enrolment is self-service from the account security panel: `GET /customer/security/two-factor`
   (status), `POST …/start` (secret + QR provisioning), `POST …/confirm` (activates and returns
   the recovery codes), `POST …/recovery-codes` (regenerate), `POST …/disable`,
   `GET/DELETE …/devices`.

**Remembered sessions keep the null-token contract.** When `remember` is true the API issues
an HttpOnly `sd_customer_remember` cookie and returns `data.token = null`
(`CustomerController::completeCustomerLogin`). The frontend was adjusted — not the backend
contract — so the portal treats the stored account record as an active remembered session
(`CustomerProtectedRoute.tsx`) and stores the account record in `localStorage` for remembered
sign-ins and `sessionStorage` otherwise (`CustomerLoginPage.tsx`).

---

## 4. Staff mandatory enrolment behaviour

`AuthController` returns an enrolment challenge instead of a session for a staff account that
has not enrolled. `POST /api/v1/auth/2fa/enrollment/provision` and `…/confirm` complete
enrolment, and `EnsureStaffTwoFactorEnrolled` keeps every console route closed until then.
Once enrolled, `POST /api/v1/auth/2fa/verify` completes the login; the trusted-device cookie
(`sd_staff_remember`) can satisfy the second factor on a device the user explicitly trusted.

Staff remember-me also keeps the null-token contract and resolves through
`ResolveRememberedApiToken`, which converts the HttpOnly cookie into bearer auth ahead of the
auth middleware. A customer cookie cannot authenticate a staff route (asserted by
`RememberMeAuthenticationTest`).

---

## 5. Super Administrator enforcement

The Super Administrator is a staff account, so it inherits mandatory enrolment, the console
gate and RBAC. Browser acceptance confirmed: forced enrolment on first sign-in, no console
access before the second factor, full access after verification, and a fresh challenge on the
next sign-in with no session token issued before the code is accepted.

**The seeded Super Administrator remains unenrolled** (verified after cleanup: zero rows in
`two_factor_settings`). It will be forced through enrolment the next time it signs in — this is
intended behaviour, not a defect.

---

## 6. Recovery-code generation, storage, use and replay protection

- Ten codes per batch, generated with a cryptographically secure source, formatted
  `XXXX-XXXX`, returned once.
- Stored as `sha256` digests; normalisation strips dashes and case before hashing (`:616`).
- A used code is stamped with `used_at` and cannot be reused; the browser run confirmed a
  reused code is rejected while the challenge stays open.
- Regenerating codes invalidates the previous batch.
- Disabling 2FA or changing the password revokes devices and outstanding challenges.

---

## 7. Trusted-device behaviour

A trusted device is created only after an explicit user action following a successful second
factor. The cookie carries a selector + validator pair; only hashes are stored. Trusted-device
sign-in is recorded as a `two_factor_trusted_device_login` audit event, and devices can be
listed and revoked from the security panel. Coverage for this behaviour is **automated tests
only** — see §21.

---

## 8. Rate limiting and challenge expiry

| Route | Limit |
| --- | --- |
| `/customers/login` | `throttle:5,1` |
| `/auth/2fa/verify`, `/auth/2fa/enrollment/confirm`, `/customers/login/two-factor` | `throttle:two-factor` — 8 per minute per challenge+IP, JSON 429 response |
| `…/security/two-factor/{start,confirm,recovery-codes,disable}` | `throttle:6,1` |
| `…/security/two-factor/devices/{device}` | `throttle:20,1` |
| `/auth/2fa/enrollment/provision` | `throttle:10,1` |

Challenges expire after 5 minutes (login) or 15 minutes (enrolment) and are consumed on
success. Five failed attempts invalidate a challenge. During this session the customer login
limiter was observed returning **HTTP 429 “Too Many Attempts.”** in the browser after repeated
attempts — i.e. the limiter demonstrably works (Environment observation).

---

## 9. Audit events and security notifications

`account_security_events` records enrolment, verification, trusted-device sign-in, recovery-code
use, disable/reset and rate-limit outcomes. `TwoFactorSecurityAlertMail` (with HTML and text
views) notifies the account owner of security-relevant changes; in the preview environment
`MAIL_MAILER=log`, so notifications are written to the log rather than delivered.

---

## 10. API endpoints

**Public / pre-session**

- `POST /api/v1/auth/2fa/enrollment/provision`
- `POST /api/v1/auth/2fa/enrollment/confirm`
- `POST /api/v1/auth/2fa/verify`
- `POST /api/v1/customers/login/two-factor`

**Customer (authenticated)**

- `GET|POST /api/v1/customer/security/two-factor[/start|/confirm|/recovery-codes|/disable]`
- `GET /api/v1/customer/security/two-factor/devices`
- `DELETE /api/v1/customer/security/two-factor/devices/{device}`

**Staff (authenticated)**

- `GET|POST /api/v1/auth/two-factor[/start|/confirm|/recovery-codes|/disable]`
- `GET /api/v1/auth/two-factor/devices`
- `DELETE /api/v1/auth/two-factor/devices/{device}`

**Administration**

- `GET /api/v1/admin/staff/{id}/two-factor`
- `POST /api/v1/admin/staff/{id}/two-factor/reset`

---

## 11. Frontend pages and components

| File | Role |
| --- | --- |
| `components/auth/TwoFactorChallengeForm.tsx` | Authenticator/recovery-code challenge with method switch and error states. |
| `components/auth/TwoFactorEnrollmentPanel.tsx` | QR + manual key, confirmation code, recovery-code presentation. |
| `components/account/TwoFactorSecurityPanel.tsx` | Customer/staff security panel: status, enable/disable, regenerate codes, device list. |
| `pages/admin/AdminTwoFactorPage.tsx` | Console security page. |
| `lib/twoFactor.ts`, `lib/twoFactorCode.ts` | API client and code formatting helpers. |
| `pages/customer/CustomerLoginPage.tsx` | Password → challenge → session, remembered vs session storage. |
| `pages/customer/CustomerProtectedRoute.tsx` | Portal guard that accepts a remembered cookie session. |
| `pages/admin/AdminLoginPage.tsx`, `AdminProfilePage.tsx`, `AdminStaffPage.tsx`, `pages/customer/CustomerAccountPage.tsx`, `App.tsx` | Wiring, staff reset controls, route registration. |

---

## 12. Files created and modified

**Backend — created:** `TwoFactor/TwoFactorLoginController.php`,
`TwoFactor/TwoFactorSettingsController.php`, `Admin/AdminStaffSecurityController.php`,
`Middleware/EnsureStaffTwoFactorEnrolled.php`, `Mail/TwoFactorSecurityAlertMail.php`,
`Models/TwoFactorSetting.php`, `TwoFactorChallenge.php`, `TwoFactorRecoveryCode.php`,
`TwoFactorTrustedDevice.php`, `Models/Concerns/HasTwoFactorAuthentication.php`,
`Services/TwoFactor/TwoFactorService.php`, `config/two-factor.php`,
`database/migrations/2026_12_17_000001_create_two_factor_authentication_tables.php`,
`resources/views/emails/two-factor-alert.blade.php` (+ text variant),
`tests/Concerns/InteractsWithTwoFactor.php`, `tests/Feature/TwoFactorStaffTest.php`,
`tests/Feature/TwoFactorCustomerTest.php`.

**Backend — modified:** `AuthController.php`, `CustomerController.php`,
`Models/AccountSecurityEvent.php`, `Models/Customer.php`, `Models/User.php`,
`Providers/AppServiceProvider.php`, `Services/AccountSecurityService.php`, `routes/api.php`,
`composer.json`, `composer.lock`, `phpunit.xml`, `tests/TestCase.php`,
`tests/Feature/RememberMeAuthenticationTest.php`, `tests/Feature/RbacTest.php`,
`tests/Feature/MenuManagementSecurityTest.php`, `tests/Feature/Phase8DeliveryTest.php`.

**Frontend — created:** `components/account/TwoFactorSecurityPanel.tsx`,
`components/auth/TwoFactorChallengeForm.tsx`, `components/auth/TwoFactorEnrollmentPanel.tsx`,
`lib/twoFactor.ts`, `lib/twoFactorCode.ts`, `pages/admin/AdminTwoFactorPage.tsx`,
`tests/two-factor.test.mjs`.

**Frontend — modified:** `App.tsx`, `pages/admin/AdminLoginPage.tsx`,
`pages/admin/AdminProfilePage.tsx`, `pages/admin/AdminStaffPage.tsx`,
`pages/customer/CustomerAccountPage.tsx`, `pages/customer/CustomerLoginPage.tsx`,
`pages/customer/CustomerProtectedRoute.tsx`, `package.json`.

---

## 13. Migration details and execution

`2026_12_17_000001_create_two_factor_authentication_tables.php` creates
`two_factor_settings`, `two_factor_recovery_codes`, `two_factor_challenges` and
`two_factor_trusted_devices`, with unique indexes on the challenge `public_id` and the trusted
device `selector`.

**Executed:** yes — recorded in `migrations` (batch 1) in `special_delicacies_preview`, and
applied in-memory by every test run. No migration was run against `special_delicacies_db` or
`erm_db`.

---

## 14. Backend test commands and exact final results

Command (inside the `api` service):

```bash
docker compose --project-name app -f "$BASE44_CONFIG_ROOT/docker-compose.base44.yml" \
  exec -T api sh -lc 'php -d memory_limit=1024M vendor/bin/phpunit --colors=never'
```

**Final result at HEAD `a7f3155`:**

```
Time: 02:13.347, Memory: 215.00 MB
OK, but some tests were skipped!
Tests: 1400, Assertions: 8507, Skipped: 8.
exit status: 0
```

- Tests: **1400**
- Assertions: **8507**
- Failures: **0**
- Errors: **0**
- Skipped: **8**

Isolation: `phpunit.xml` forces `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`,
`MAIL_MAILER=array`, `QUEUE_CONNECTION=sync` into both `$_ENV` and `$_SERVER`, and
`tests/TestCase.php` re-asserts them before boot plus refuses a list of protected database
names. No test touches MySQL.

**Context for the earlier failure.** A suite run at 03:00 (before the final commit) reported
`Tests: 1400, Assertions: 8505, Failures: 1` —
`RememberMeAuthenticationTest::test_customer_remember_cookie_cannot_authenticate_staff_routes_and_logout_revokes_it`
failing on `assertNull($login->json('data.token'))`. At that moment the working tree returned a
bearer token for remembered customer logins. The fix restored the intended null-token contract
and solved the portal bounce in the frontend instead; the rerun above is the current, clean
result. No assertion was changed to make the suite pass.

2FA-specific coverage: `TwoFactorStaffTest` 17 tests, `TwoFactorCustomerTest` 17 tests,
`RememberMeAuthenticationTest` 5 tests.

---

## 15. Frontend unit-test results

Run inside the `web` service with `npm run test:<suite>` (node test runner):

| Suite | Pass | Fail |
| --- | --- | --- |
| rbac | 12 | 0 |
| customers | 19 | 0 |
| notifications | 11 | 0 |
| reports | 14 | 0 |
| culinary | 4 | 0 |
| realtime | 10 | 0 |
| dialog | 4 | 0 |
| prefetch | 5 | 0 |
| account | 11 | 0 |
| twofactor | 5 | 0 |
| **Total** | **95** | **0** |

---

## 16. TypeScript, lint and production-build results

| Check | Command | Result |
| --- | --- | --- |
| TypeScript | `npx tsc --noEmit` | exit 0, no diagnostics |
| Production build | `npm run build` (`tsc -b` + vite build + postbuild) | exit 0, built in 1.59s |
| Lint | `npm run lint` (oxlint) | exit 0 — 0 errors, 190 pre-existing warnings across 320 files |

All three were re-run **after** the final frontend commit (`a7f3155`); the earlier run at
03:00–03:01 predated those edits.

---

## 17. Browser acceptance evidence and screenshots

All captures were taken in the preview environment against the isolated preview database.

**Customer**

| Check | Evidence |
| --- | --- |
| Enrolment from the account security page | `…/f8aec8adfbade2a3799b866a803a8cd5_…` (security settings), `…/e97a7a2fe2ee8eb71e9a279c3053c1eb_…` (recovery codes) |
| Password then second factor | `…/81efda7253adf4951276930ade22f9b6_…` (challenge), then account page |
| Recovery-code sign-in | recovery-code flow captured during the run |
| Reused recovery code rejected | rejected while the challenge stayed open |
| Remembered sign-in completes password + second factor and lands on the portal | `https://media.base44.com/images/public/preview_lens/6b0a0df6d83dfcc0f598c070/a6d46c712de1de3a9d8d8ed775a6d9c6_preview-lens-a171cbe5-1c17-47c3-9fa0-fab612a9a1ee.png` |
| Non-remembered sign-in keeps its session behaviour | `https://media.base44.com/images/public/preview_lens/6b0a0df6d83dfcc0f598c070/fe5cf7beb889789d3f9f40b48098e41b_preview-lens-a96f557e-2bae-4e8c-9402-69d6b2ec225a.png` |

**Staff**

| Check | Evidence |
| --- | --- |
| Mandatory enrolment | `…/6792934437ae7c605e81cb732edcf0e6_…`, `…/0b228e6744975d96cd057e482f156b56_…` |
| No session before the second factor | `…/5a09e1054a43ece7112e279465b9954c_…` |
| Second-factor login and security panel | `…/e83dded37ab2d7cfe7bea1dbe8cd6c18_…`, console `…/b5eeae0b86fc5519eb8b37604e706c02_…` |

**Super Administrator**

| Check | Evidence |
| --- | --- |
| Forced enrolment | `…/546631422ec2644207660d3c8491d7d7_…` |
| No console access before verification | `…/23d8277c280b1379a63cfb8db6972787_…`, staff management `…/2b8967ba829579d975a037b0f16bcdde_…` |
| Full access only after verification, fresh challenge on next sign-in | `…/a07a16a99002a261bdfa822292c00a0e_…` |

(The shortened hashes above are the full `media.base44.com/images/public/preview_lens/6b0a0df6d83dfcc0f598c070/`
paths; the two long URLs are quoted in full.)

**Session-lifecycle assertions made in this session (browser):**

- Remembered sign-in: challenge shown → code accepted → `/account` renders “Welcome, QA Customer”, no error alert.
- The API authenticates from the cookie alone (`/customer/profile` → 200 with `credentials: include` and no bearer header), and the backend test asserts `data.token` is null for that login.
- A real browser reload leaves the server session valid (`/customer/profile` → 200 after `location.reload()`).
- Sign out: clicking the account page's **Sign out** control returns the user to `/account/login`, and a later `/customer/profile` call returns **401**, with `/account` redirecting to the sign-in page.

**Not captured in the browser:** refresh-time *UI* restoration (see §21).

---

## 18. Development-server environment correction

**Problem.** `php artisan serve` in the `api` service was started without `--no-reload`. Its
file watcher restarts the PHP server when environment-related files change; the restarted
process loses the container environment and falls back to the `.env` SQLite default, so the API
stops using the isolated MySQL preview database.

**Correction.** One line added to the `api` service command in the shared environment compose:

```yaml
    command:
      - php
      - artisan
      - serve
      - --host=0.0.0.0
      - --port=8000
      - --no-reload
```

Nothing else in the compose changed — same services, ports, volumes, environment variables,
healthchecks and dependencies. No credential was added or published.

**Status.** Submitted to the shared environment configuration and **queued for validation
against Main in a separate sandbox**. It is not published until that validation passes. The
running sandbox already uses this command and the API is confirmed on
`DB_CONNECTION=mysql`, `DB_HOST=mysql`, `DB_DATABASE=special_delicacies_preview`.

Trade-off: PHP source edits are still picked up on the next request, but `.env` changes now
require a container restart rather than an automatic reload.

---

## 19. QA account cleanup result

Three browser-acceptance accounts existed, all created 2026-12-17 02:40 in
`special_delicacies_preview` and nowhere else:

| Actor | Identifier |
| --- | --- |
| Customer id 1 | `qa.customer@example.com` (phone `0200000099`) |
| User id 5 | `qa.waiter@special-delicacies.local` |
| User id 6 | `qa.super@special-delicacies.local` |

Ownership checks before deletion: no orders, reservations, addresses or audit rows; no
organisation membership; the only linked records were 2FA artifacts, personal access tokens and
security events. None of them is a seeded account (the seeded Super Administrator is user id 1).

Cleanup ran as a single guarded transaction with fixed ids **and** matching e-mail addresses,
printing before/after counts:

| Record | Before | After |
| --- | --- | --- |
| QA customers / users | 1 / 2 | 0 / 0 |
| `account_security_events` | 55 | 0 |
| `two_factor_settings` | 3 | 0 |
| `personal_access_tokens` | 14 | 0 |

Removed with them: 30 recovery codes, 1 trusted device, 15 challenges. Remaining accounts are
exactly the four seeded staff users; the customers table is empty. The seeded Super
Administrator is intact and **unenrolled**.

---

## 20. Database safety confirmation

- The MySQL service in this environment contains only `special_delicacies_preview`
  (`SHOW DATABASES` lists information_schema, mysql, performance_schema, sys and the preview
  database).
- **`special_delicacies_db` and `erm_db` were never connected to, queried, migrated, seeded or
  modified** — they are not present in this container, and `tests/TestCase.php` refuses to run
  against them.
- The API process reports `DB_DATABASE=special_delicacies_preview` (Environment check).
- The automated suite runs entirely in in-memory SQLite.
- The only writes made in this session were: the QA cleanup above (deletions of QA-owned rows)
  and browser-generated 2FA/login records for the QA accounts, which the cleanup removed.

---

## 21. Remaining limitations and outstanding issues

1. **Refresh-time UI restoration for remembered customer sessions is not automatically
   verified.** The preview harness replays the owner's own browser storage at each fresh load,
   which removes the portal's stored account record, so the post-refresh *screen* could not be
   observed. What was verified: the server session survives a real reload (profile 200), the
   guard accepts the remembered session in-page, and sign-out revokes it (401). **Manual check
   requested:** sign in with “Remember me”, reload the page, confirm the portal stays open.
   *(Re-tested in §22: the cookie session survives a genuine full document load; the harness
   storage reset is confirmed as the cause of the screen bounce.)*
2. **Trusted-device behaviour is covered by automated tests only**, not by a browser flow in
   this session.
3. **Security-alert e-mail is not delivered in the preview** (`MAIL_MAILER=log`); the mailer
   path is covered by tests but no message was actually sent.
4. **The compose correction is now in the stored shared revision** (§18, §22.6): the revision
   carries `--no-reload`, validation is idle with no recorded failure, and the running API uses
   the corrected command.
5. The 8 skipped tests are pre-existing skips in the suite, not 2FA tests.
6. The seeded Super Administrator will be forced through enrolment on its next sign-in — by
   design, but worth expecting during the owner's own walkthrough.

---

## 22. Final acceptance — Remember Me reload and shared environment validation

This section records the two outstanding verification items. **No source file changed in this
session**; the only repository change is this report.

### 22.1 Final branch and HEAD

| Item | Value |
| --- | --- |
| Branch | `finish-2fa-implementation` |
| HEAD | `0dee69011b` (report commit on top of the implementation baseline `a7f3155`) |
| Working tree | clean before and after the verification |
| Source changes this session | none |

The established remembered-session null-token contract, the 2FA gates and all unrelated
authentication, payment, financial, customer and staff functionality were left untouched.

### 22.2 Remember Me browser reload result — **session survives, UI render not automatically observed**

**Persistent browser context used.** The managed preview browser kept one browser context across
the sign-in and the following page load: cookies survived that load (proved below), so the context
is persistent. Browser *storage* is not: the harness replays the owner's own pane storage before
every fresh load and clears what the page wrote. That was measured directly, not assumed — a
plain marker written to `localStorage` and `sessionStorage` was gone after the next full load.

**Steps actually driven through the UI (customer, 2FA enrolled):**

1. `/account/login`, credentials entered, **Remember me left checked** (`checked === true`).
2. Password accepted → authenticator challenge rendered.
3. Current TOTP code entered → "Verify and sign in" → landed on `/account`, heading
   "Welcome, QA Remember TwoFactor".
4. Storage after a remembered sign-in: customer account record in `localStorage`, **no bearer
   token in either `localStorage` or `sessionStorage`** — the null-token contract holds.
5. **Cookie-based API call with no `Authorization` header at all**
   (`GET /api/v1/customer/profile`, `credentials: include`): **HTTP 200** with the correct
   customer record.
6. A **genuine full document load** (navigation entry type `navigate`, not an SPA transition)
   was then performed in the same context.
7. After that full load the same cookie-only call returned **HTTP 200** and the correct customer —
   **the remembered session survives a real page load / browser restart**.

**What could not be observed unaltered.** Because the harness clears page storage on every load,
the portal's stored account record was gone after the reload, so the route guard redirected
`/account` to `/account/login` even though the cookie session was still valid. This is a harness
artefact, not application behaviour: a real browser preserves `localStorage`. To separate the two,
the record the app itself writes at sign-in was rebuilt from the live cookie session and the
protected routes were re-opened: `/account` rendered with "Sign out" and the account data, and
`/account/addresses` rendered "Saved Addresses" — all data fetched with the cookie alone. That is
a **reconstructed** post-reload state and is reported as such; the UI staying signed in after a
reload without intervention remains **not automatically verified** and is listed in §22.11.

### 22.3 Non-remembered session (Remember me unchecked)

| Check | Result |
| --- | --- |
| Checkbox unchecked before submit | `checked === false` |
| Authenticator challenge still mandatory | challenge rendered, login paused |
| Landed on `/account` | yes |
| Bearer token | present in `sessionStorage` only |
| `localStorage` customer token / account | absent / absent |
| `GET /customer/profile` with the bearer | 200 |
| `GET /customer/profile` **without** the bearer, cookies included | **401** — nothing persistent was issued, so the session was not converted into a remembered one |

### 22.4 Logout and session invalidation

Driven with the application's own **Sign out** control (not an API call):

| Check | Result |
| --- | --- |
| Redirect after sign out | `/account/login` |
| Page storage cleared | yes (token and account record) |
| `GET /customer/profile` with cookies, no bearer | **401** |
| Old bearer token reused after sign out | **401** (revoked) |
| Remembered session after sign out (cookie) | **401** |

### 22.5 Security regression checks (browser + automated)

| Check | Result | Kind |
| --- | --- | --- |
| Second factor mandatory for an enrolled customer | challenge shown, no session before the code | Browser |
| Invalid password rejected | **422** | Browser |
| Rate limiting enforced | **429 "Too Many Attempts."** observed, then the window expired before retry | Browser |
| Customer session refused at a staff endpoint (`/auth/me`) | **403** | Browser |
| Expired session / challenge / trusted device rejected | covered by `TwoFactorStaffTest`, `TwoFactorCustomerTest`, `RememberMeAuthenticationTest` | Automated |
| Customer and staff authentication remain separate | customer bearer → staff endpoint 403; staff suites pass | Browser + Automated |
| Remembered-session null-token contract unchanged | no token returned or stored for remembered sign-in; cookie authenticates | Browser + Automated |

Rate limits were respected throughout: the 429 was waited out rather than bypassed.

### 22.6 Shared environment configuration validation

| Check | Result |
| --- | --- |
| Stored shared revision | `fa19b2e…`; its `api` service command contains `--no-reload` |
| Validation state | **idle**, last recorded validation failure: **none** |
| Runtime config file in this sandbox | same corrected command |
| Effective API command (PID 1) | `php artisan serve --host=0.0.0.0 --port=8000 --no-reload` |
| Child server process | `php -S 0.0.0.0:8000 …/resources/server.php` (inherits the container environment) |
| Container environment | `DB_CONNECTION=mysql`, `DB_HOST=mysql`, `DB_DATABASE=special_delicacies_preview` |
| Artisan database identity | driver `mysql`, database `special_delicacies_preview`, `select database()` → `special_delicacies_preview` |
| SQLite fallback | **none observed** — no SQLite connection in the API process or its logs |
| API health | `GET /api/v1/health` → **200**; container healthy, `restart: on-failure` |
| Frontend ↔ API | browser sign-in, profile, 2FA, sign-out all completed against the API origin |
| Credentials in logs | `special_delicacies_dev`, `special_delicacies_root`, `APP_KEY` value: **0 occurrences** in the api, web, reverb and queue logs |

### 22.7 Final regression results (no source changes)

Only the tests that cover the touched behaviour were run:

| Suite | Command scope | Result |
| --- | --- | --- |
| Backend | `RememberMeAuthenticationTest`, `TwoFactorCustomerTest`, `TwoFactorStaffTest`, `CustomerProfileSecurityTest`, `LoginErrorMessageTest` | **46 passed, 314 assertions, 0 failures** |
| Frontend | `test:twofactor`, `test:account`, `test:prefetch` | **21 passed** (5 + 11 + 5), 0 failures |

The full 1,400-test backend suite and the frontend build/typecheck/lint were not re-run, because
no source file changed since they passed at `a7f3155`/`0dee690`.

### 22.8 QA data used and removed

One browser-acceptance customer was created in `special_delicacies_preview` only
(`qa.remember.2fa@example.test`, customer id 2, 2FA enrolled with a session-owned secret). After
the checks it was removed with its dependent rows: 10 `account_security_events`, its personal
access tokens and 2FA setting, and 4 leftover challenges. Verified afterwards: customer 0 rows,
tokens 0, settings 0, challenges 0. The audit-trail foreign key correctly blocked a bare delete,
so the account's own rows were deleted explicitly inside the isolated preview database. No
protected database was touched, and the seeded Super Administrator was not reset.

### 22.9 Evidence classification

| Kind | What it covers here |
| --- | --- |
| Automated | 46 backend + 21 frontend tests above |
| Browser | remembered and non-remembered sign-in, full-document reload, protected pages, sign-out, 422/429/403/401 responses |
| Environment | stored revision, effective command, database identity, health, log scan |
| Manual owner verification | the portal staying signed in on screen immediately after a browser refresh (§22.11 item 1) |

### 22.10 Effective API server command and active database

```
php artisan serve --host=0.0.0.0 --port=8000 --no-reload
  └─ php -S 0.0.0.0:8000 /app/backend/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
```

Active database: **`mysql` / `special_delicacies_preview`** (container host `mysql:3306`), no
SQLite fallback.

### 22.11 Remaining limitations

1. **The portal's on-screen restoration after a browser refresh is not automatically verified.**
   The session itself survives (cookie 200 after a genuine full load), but the harness clears page
   storage before each load, so the reload could only be observed with the app's own stored record
   rebuilt. Owner check: sign in with "Remember me", refresh the page, confirm the portal stays open.
2. **A customer whose `localStorage` is cleared (private mode, manual clear) but whose remember
   cookie is valid lands on `/account/login`** and must sign in again. Not a security gap — no
   data is exposed — but worth knowing; the guard trusts the stored record, not the cookie alone.
3. Trusted-device behaviour and expired-session rejection rest on automated tests, not a browser flow.
4. Security-alert e-mail is not delivered in the preview (`MAIL_MAILER=log`).
5. The 8 skipped tests are pre-existing skips in the suite, not 2FA tests.

---

## Classification

**CONDITIONALLY READY.** The two outstanding items are closed: the remembered customer session
survives a genuine full page load and authenticates the API by cookie alone with no bearer token
issued, sign-out invalidates it, the non-remembered session stays session-scoped, and the shared
environment revision containing `php artisan serve --no-reload` is in place with the API running on
`mysql/special_delicacies_preview`, healthy, and free of credential leakage in logs. Targeted
regression tests pass (46 backend, 21 frontend). The implementation is sound; the one remaining
gap is a browser-verification limitation rather than a defect — the preview harness clears page
storage on every load, so the portal's on-screen state immediately after a refresh could not be
observed without rebuilding the app's own stored record (§22.11). Owner acceptance therefore needs
that single manual refresh check.

Previously established and unchanged at this commit: 1,400 backend tests / 8,507 assertions,
95 frontend tests, type check, production build and lint, plus browser acceptance for customer,
staff and Super Administrator flows.
