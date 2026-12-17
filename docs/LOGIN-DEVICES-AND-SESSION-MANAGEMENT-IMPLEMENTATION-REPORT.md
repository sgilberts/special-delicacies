# Login Devices, Session Management and Security Intelligence — Implementation Report

**Branch:** `login-devices-integration`
**Commits:** `ae179db` (backend foundation) · `ccb735e` (customer, staff and administrative interfaces)
**Status:** Implemented and tested; documentation added in this change.

---

## 1. What was delivered

### Backend (Laravel)

| Area | Delivered |
| --- | --- |
| Schema | Six additive tables — `account_devices`, `account_login_sessions`, `account_login_events`, `account_security_alerts`, `account_blocked_devices`, `account_security_confirmations` — plus nine `security.*` permissions granted to Super Admin only. No existing table altered, no secret stored. |
| Services | `DeviceRecognitionService`, `ClientDescriptor`, `AccountSessionService`, `LoginRiskAssessmentService`, `GeolocationService`, `SecurityAlertService`, `SecurityNotificationService`, `SecurityConfirmationService`, `DeviceBlockingService`, `AccountReauthenticationService`, `SecurityAuditService`, `SecurityPresenter`, `SecurityBroadcaster`. |
| Instrumentation | Staff password sign-in, staff 2FA verification, customer sign-in and passkey sign-in all record a login event and start a tracked session. `TrackAccountSessionActivity` marks last activity. Instrumentation failures never reject a valid sign-in. |
| Endpoints | Customer `/security/*`, staff `/auth/security/*`, public `/security/confirmations/*`, permission-gated `/admin/security/*` (see the API reference). |
| Notifications | `AccountSecurityMail` with six templates (new device, action required, device blocked, device unblocked, login confirmed, login reported), queued and idempotent per login event, verified address only. |
| Real-time | `AccountSecurityUpdated` on private `customer.security.{id}` / `staff.security.{id}` channels, queued after commit. |
| Retention | `security:prune-login-data` applies the documented policy. |
| Configuration | `config/login-security.php` — thresholds, weights, geolocation providers, notification de-duplication, confirmation lifetime, retention. |

### Frontend (React + TypeScript)

| Surface | Delivered |
| --- | --- |
| `/account/security` | Customer "Login & security" page: summary cards and four tabs (Active sessions, Devices, Login history, Alerts), rename, sign out one/others/all, block and unblock with password (+ second factor) confirmation, per-device history, "was this you?" prompt. |
| `/admin/profile/security` | The same panel scoped to the signed-in staff member, linked from the staff profile. |
| `/admin/security` | Five permission-gated tabs — Login activity, Security alerts, Active sessions, Devices, Device blocks — with deep-linkable `?tab=`, masked-IP notice, alert review notes and administrative session revocation. |
| `/security/login-confirmation/:publicId` | Public "was this you?" page with masked account, device, location and risk level, Confirm/Report actions; the token is stripped from the address bar after use. |
| Wiring | Routes, customer account link, staff profile entry, admin navigation entry, permission helper and route preloading. |

## 2. Verification performed

| Check | Command / method | Result |
| --- | --- | --- |
| Security feature tests | `php artisan test tests/Feature/Security` (in the API container) | **49 passed**, 293 assertions, 8 test classes |
| Full backend suite | `php -d memory_limit=1G vendor/bin/phpunit` | **1520 tests, 9252 assertions, 8 skipped, 0 failures** |
| Frontend lint | `npm run lint` | **0 errors**, 200 warnings (all pre-existing style warnings across 340 files) |
| Frontend tests | `test:rbac`, `test:customers`, `test:twofactor`, `test:passkeys`, `test:prefetch`, `test:account`, `test:dialog`, `test:realtime` | **72 tests passed** (12/19/5/6/5/11/4/10), 0 failures |
| Customer security page (browser) | Signed in as a temporary customer against the local API, then `/account/security` | **Passed**: summary rendered (0 recognised devices, 2 active sessions, 0 blocked, 3 open alerts, last sign-in), four tabs present, Active-sessions tab listed "Chrome on Linux — THIS DEVICE", no horizontal overflow at mobile width |
| Staff sign-in gate (browser) | `/admin/login` with a temporary super-admin account | **Passed**: credentials accepted and the app routed to the mandatory authenticator enrollment step (`/admin/2fa`) |
| Staff self-service page (browser) | `/admin/profile/security` | **Not automatically verified** — every staff account must enroll an authenticator before the console, which the automated browser cannot complete; the seeded staff credentials are not available to me |
| Administrative monitoring (browser) | `/admin/security` | **Not automatically verified** — same enrollment gate |
| Confirmation page (browser) | `/security/login-confirmation/:publicId` | **Not automatically verified** — needs a live single-use token from a security email |

Notes on the browser checks:

- The preview scaffold serves the frontend over HTTPS and answers `/api/v1` itself, so the page was pointed at the
  local Laravel API through the app's own **deployment settings** screen (`Save and test` reported "The frontend
  can reach the API"). The API had to be addressed through its public HTTPS host because a page served over HTTPS
  cannot call `http://localhost:8000`.
- The temporary customer and staff accounts used for these checks were deleted afterwards, together with their
  devices, sessions, login events, alerts and audit rows. The development database is back to its prior counts
  (7 devices, 7 sessions, 7 login events, 11 alerts, 1 customer, 4 staff).

`php artisan test` (the wrapper) aborts on a **pre-existing** chat image-attachment test with the image's 128 MB
`php.ini` memory limit; `vendor/bin/phpunit` with `-d memory_limit=1G` runs the whole suite to completion. This is
an environment limit, not a failure introduced by this feature.

## 3. Behaviour worth knowing

- **Re-authentication is enforced server-side.** Blocking a device, unblocking it and "sign out everywhere" all
  require the password and, when enabled, a current second factor. The UI collects them; the API refuses the
  request without them.
- **Revocation wins over the browser.** Ending a session deletes its Sanctum token, so the revoked device's next
  request returns `401` even though it still holds the token locally.
- **Instrumentation never blocks a sign-in.** A geolocation, mail or broadcast failure is recorded (on the alert,
  in the log) and the sign-in completes.
- **Raw IPs are masked** unless the viewer holds `security.login_activity.view_sensitive`; the interface states
  which mode it is in.
- **Alerts are advisory.** They describe detected risk from approximate network data; they are not proof of
  compromise, and no alert path can lock an account out.

## 4. Known limitations and follow-ups

| Item | Detail |
| --- | --- |
| Real-time delivery | No broadcaster runs in this environment (`BROADCAST_CONNECTION=log`). The event and channels are implemented; a running Reverb/Pusher server plus `VITE_` credentials are needed for live push. Until then the panels refresh on open, on focus and on demand. |
| Geolocation | `GEOLOCATION_PROVIDER=none` by default, so locations read "Location unavailable". Enable `local` or an owner-controlled `http` endpoint to populate them. |
| Native clients | `native_clients` is empty; an application must send an approved `X-Client-Id` to be classified as native. |
| Staff/admin browser coverage | The signed-in staff self-service page, the five administrative tabs and the public confirmation page still need a manual pass with a real staff account (and a real confirmation email) because of the mandatory authenticator enrollment gate. |
| Administrative device block/unblock | Permissions and endpoints exist; the admin interface does not yet expose a block action. |
| Scheduled pruning | `security:prune-login-data` must be scheduled by the deployment (the project's scheduler does not register it yet). |
