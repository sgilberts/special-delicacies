# Two-Factor Authentication — Implementation Report

**Project:** Special Delicacies
**Branch:** `finish-2fa-implementation` (HEAD `a7f3155a76`)
**Report date:** 2026-12-17
**Classification:** **CONDITIONALLY READY** — see §21.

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
2. **Trusted-device behaviour is covered by automated tests only**, not by a browser flow in
   this session.
3. **Security-alert e-mail is not delivered in the preview** (`MAIL_MAILER=log`); the mailer
   path is covered by tests but no message was actually sent.
4. **The compose correction is pending environment validation** (§18); until it publishes, a
   fresh environment build would start the API without `--no-reload`.
5. The 8 skipped tests are pre-existing skips in the suite, not 2FA tests.
6. The seeded Super Administrator will be forced through enrolment on its next sign-in — by
   design, but worth expecting during the owner's own walkthrough.

---

## Classification

**CONDITIONALLY READY.** The full backend suite (1400 tests, 8507 assertions), the frontend
type check, production build, lint and 95 unit tests all pass at this commit, and browser
acceptance covers customer, staff and Super Administrator flows with captures. The blocking-free
caveats are documented above: the refresh-time UI check needs a manual pass, trusted-device
behaviour rests on automated tests, and the compose correction awaits environment validation.
No known defect remains in the implemented flows.
