# Login Devices, Session Management and Security Intelligence — Design

**Status:** Implemented (backend foundation, customer/staff self-service and administrative monitoring).
**Scope:** device recognition, account login sessions, login history, risk classification, security alerts,
"was this you?" confirmation links, account-scoped device blocking and permission-gated security monitoring.
**Out of scope:** password, TOTP, recovery-code and passkey mechanics (Phases 11B/2FA/passkey work), payments,
and any change to the approved authentication policy.

---

## 1. Principles

| Principle | What it means here |
| --- | --- |
| Device recognition is a signal, never a credential | A recognised device never replaces a password, TOTP code, passkey or recovery code. It only contributes risk information. |
| Nothing new can reject a sign-in | Instrumentation, geolocation and notifications fail soft: an error is recorded and the valid sign-in still completes. The approved authentication policy remains the only authority. |
| Revocation is authoritative | Signing a device out deletes the Sanctum token on the backend, so the next request with that session is rejected regardless of what the browser still holds. |
| Account-scoped, never global | Devices, sessions, alerts and blocks belong to one account. A block never becomes a hardware blacklist and never erases history. |
| No browser fingerprinting | The only identifier is a random 32-byte value in an HttpOnly cookie, stored as a SHA-256 hash. No canvas, fonts, audio, keystroke or hardware signal is read. |
| Honest interfaces | When the location, device or IP is unknown or masked, the interface says so instead of inventing precision. |
| Least privilege for staff | Security monitoring is nine granular permissions granted to Super Admin only. Ordinary administrators are not promoted by the seeder or by a re-seed. |

## 2. Data model

Migration `2026_12_17_000003_create_account_device_and_login_security_tables.php` adds six additive tables.
No existing table is altered and no secret (password, TOTP secret, recovery code, passkey key) is stored.

| Table | Purpose | Notable columns |
| --- | --- | --- |
| `account_devices` | One physical client per account it has signed in from | `device_key` (SHA-256 hash, unique per account), `label`, `device_category`, `os_family`/`browser_family`, `client_type`, `app_name`, `first_seen_at`, `last_seen_at`, `recognized_at`, `revoked_at`, `revoke_reason` |
| `account_login_sessions` | One authentication session: account ↔ device ↔ Sanctum token | `public_id`, `personal_access_token_id` (unique), `auth_method`, `mfa_satisfied`, `remember_me`, `passkey_used`, `authenticated_at`, `last_activity_at`, `expires_at`, geo columns, `risk_level`, `risk_signals`, `revoked_at`, `revoke_reason`, `revoked_by_user_id` |
| `account_login_events` | Every login attempt, successful or not | `result`, `failure_reason`, `auth_method`, device/OS/browser snapshot, `ip_address`, geo columns, `is_new_device`, `risk_level`, `risk_signals`, `confirmation_status`, `confirmed_at`, `confirmation_method`, `occurred_at` |
| `account_security_alerts` | One alert per login event and type | `type`, `risk_level`, `title`, `message`, `status` (`open`/`acknowledged`/`reviewed`), `notified_at`, `notification_error`, `reviewed_at`, `reviewed_by_user_id`, `review_notes` |
| `account_blocked_devices` | Account-scoped device block | `reason`, `blocked_by_type`, `blocked_by_user_id`, `blocked_at`, `unblocked_at`, `unblocked_by_user_id`, `unblock_reason` |
| `account_security_confirmations` | Single-use "was this you?" action tokens | `public_id`, `token_hash` (SHA-256), `purpose`, `expires_at`, `used_at`, `action`, `ip_address` |

Indexes follow the read paths: account + recency for devices and events, account + revocation for sessions,
alert status per account, active blocks per device, confirmation expiry.

Migration `2026_12_17_000004_add_security_monitoring_permissions.php` seeds the nine permissions and grants them
to `super-admin` only. `RoleAndPermissionSeeder` deliberately excludes every `security.` slug from the default
administrator grant, so re-seeding never widens access silently.

## 3. Device recognition

`DeviceRecognitionService` issues a random 32-byte identifier, sets it in an HttpOnly cookie
(`SECURITY_DEVICE_COOKIE`, default `sd_device`, 365 days) and persists only its SHA-256 hash in
`account_devices.device_key`. The identifier is scoped per account: the same browser signing in to a customer
and a staff account produces two device records. A cleared cookie produces a new, unrecognised device, which
must still pass the full authentication and risk policy.

`ClientDescriptor` classifies the client from the User-Agent it actually presents, and treats a native
application as such only when it sends an approved identifier in `X-Client-Id` that appears in
`login-security.native_clients`. An unrecognised or reduced User-Agent is reported as `unknown`.

## 4. Sessions and revocation

`AccountSessionService` starts a session at sign-in (`AuthController`, `TwoFactorLoginController`,
`PasskeyLoginController`), links it to the issued Sanctum token, records the accompanying login event and marks
the session's last activity on each authenticated request (`TrackAccountSessionActivity` middleware).

Revocation paths:

| Action | Endpoint | Effect |
| --- | --- | --- |
| Sign out one device | `DELETE /security/sessions/{id}` | Deletes that session's Sanctum token; clears the remember cookie when the current session is the one ended |
| Sign out all other devices | `POST /security/sessions/revoke-others` | Ends every session except the caller's exact token, including legacy sessions that predate tracking |
| Sign out everywhere | `POST /security/sessions/revoke-all` | Ends every session for the account, including the caller's, and clears the remember cookie |
| Administrative revocation | `DELETE /admin/security/sessions/{id}` | Permission-gated staff action, recorded as `login_session_revoked_by_staff` |
| Block a device | `POST /security/devices/{id}/block` | Blocks the device for that account and ends its active sessions |

Every revocation is written to the existing account security event stream (`SecurityAuditService` →
`account_security_events`), so one account's history stays complete across 2FA, passkeys and login security.

## 5. Risk classification

`LoginRiskAssessmentService` adds weighted signals and maps the total to a classification. Scores are capped at
100 and the first threshold reached wins. Weights and thresholds live in `config/login-security.php`.

| Signal | Weight |
| --- | --- |
| New device | 25 |
| New browser | 10 |
| New operating system | 10 |
| New country | 30 |
| Impossible travel | 45 |
| Significant distance | 25 |
| VPN/proxy indication | 15 |
| Recent failed attempts (5 in 15 minutes) | 20 |
| Blocked device attempt | 60 |
| New passkey (registered within 24 hours) | 10 |

| Classification | Score |
| --- | --- |
| `low` | 0 |
| `medium` | 30 |
| `high` | 60 |
| `critical` | 85 |

Impossible travel requires both distance and elapsed time (`SECURITY_IMPOSSIBLE_TRAVEL_KMH`, default 900 km/h;
at least one minute apart); a significant distance alone is 500 km. A mobile network that changes IP location
inside one country is not treated as a compromise, and a large distance never locks an account out — it raises
the classification, the alert and the notification, and the authentication policy still decides the session.

## 6. Alerts and notifications

`SecurityAlertService` raises one alert per login event and type (unique index), and de-duplicates alerts that
have no login event (a device block, for example) within the configured window. From `SECURITY_ALERT_LEVEL`
(default `medium`) upwards, `SecurityNotificationService` queues `AccountSecurityMail` to the account's own
**verified** address only.

Templates: `new-device`, `account-action-required`, `device-blocked`, `device-unblocked`, `login-confirmed`,
`login-reported`. A mail outage is recorded on the alert (`notification_error`) and never blocks the sign-in.
Notifications are idempotent per login event and de-duplicated for `SECURITY_NOTIFY_DEDUPE_MINUTES` (default 60).

## 7. "Was this you?" confirmation links

`SecurityConfirmationService` issues a single-use token bound to one account and one login event. Only the
SHA-256 hash is stored, the link expires after `SECURITY_CONFIRMATION_EXPIRE_MINUTES` (default 60), and redeeming
it **never** creates an authenticated session. The public page shows the masked account address, the device,
the approximate location and the risk classification; confirming records `confirmation_method = email_link`,
reporting revokes the session and raises an alert for the security team.

## 8. Device blocking

`DeviceBlockingService` blocks one device for one account. Blocking and unblocking both require
`AccountReauthenticationService`: the account password and, when a second factor is enabled, a current
authenticator or recovery code. The check runs on the backend, so a request that skips the form is refused with
a validation error. A block ends the device's active sessions; lifting a block asks for the full sign-in details
again on the next attempt.

## 9. Administrative monitoring

Nine permissions, all granted to Super Admin only:

| Permission | Capability |
| --- | --- |
| `security.login_activity.view` | Read account login activity and login history |
| `security.login_activity.view_sensitive` | Read unmasked IP addresses and full device detail |
| `security.active_sessions.view` | Read account holders' active sessions |
| `security.sessions.revoke` | Terminate another account holder's session |
| `security.devices.view` | Read recognised login devices |
| `security.alerts.view` | Read security alerts |
| `security.alerts.manage` | Review alerts and record an investigation note |
| `security.devices.block` | Block an account device under the support procedure |
| `security.devices.unblock` | Lift an account device block |

Every endpoint carries its own permission middleware. `SecurityPresenter` masks raw IP addresses for every
ordinary viewer, including the account holder; the raw address is only returned when the controller passes
`sensitive = true`, which it gates on `security.login_activity.view_sensitive`. The admin interface states
which mode it is in, so a masked address is never mistaken for the real one.

## 10. Privacy and retention

- **No fingerprinting.** Only the random cookie identifier is used; no browser or hardware fingerprinting.
- **Geolocation is off by default.** `GEOLOCATION_PROVIDER=none` means no third party ever receives a visitor's
  IP address and the interface reports that the location is unavailable. `local` (self-hosted dataset) and
  `http` (an endpoint the project owner controls) are opt-in; `fixture` exists for tests only.
- **Best effort only.** Every geolocation failure returns `null` and never blocks a sign-in. Results are cached
  per address.
- **Retention.** `security:prune-login-data` applies the documented policy: login events older than
  `SECURITY_LOGIN_EVENT_RETENTION_DAYS` (default 365) are deleted except those referenced by an open or
  acknowledged alert (kept as incident evidence); raw IP text older than `SECURITY_RAW_IP_RETENTION_DAYS`
  (default 90) is cleared from events and sessions while country/city stay; used or expired confirmation tokens
  are deleted after 30 days.

## 11. Real-time signals

`SecurityBroadcaster` announces "this account's login security changed" through `AccountSecurityUpdated`, queued
after the surrounding transaction commits. Customers and staff are told on separate private channels
(`customer.security.{customerId}`, `staff.security.{userId}`), authorised in `routes/channels.php`, so a customer
record is never announced on a staff channel. A broadcast failure is reported, never allowed to break the
security action it describes. With `BROADCAST_CONNECTION=log` (the sandbox default) the signal is logged and the
interfaces fall back to polling/refresh.

## 12. Configuration reference

| Key | Default | Purpose |
| --- | --- | --- |
| `SECURITY_DEVICE_COOKIE` | `sd_device` | Recognition cookie name |
| `SECURITY_DEVICE_COOKIE_DAYS` | `365` | Recognition cookie lifetime |
| `GEOLOCATION_PROVIDER` | `none` | `none`, `local`, `http` or `fixture` |
| `GEOLOCATION_ENDPOINT` / `GEOLOCATION_API_KEY` / `GEOLOCATION_LOCAL_FILE` | — | Provider settings, no credential ships with the code |
| `GEOLOCATION_TIMEOUT_SECONDS` / `GEOLOCATION_CACHE_MINUTES` | `2` / `1440` | Lookup timeout and cache |
| `SECURITY_IMPOSSIBLE_TRAVEL_KMH` | `900` | Implied speed above which two logins cannot be one traveller |
| `SECURITY_SIGNIFICANT_DISTANCE_KM` | `500` | Distance that contributes a signal |
| `SECURITY_ALERT_LEVEL` | `medium` | Classification from which an alert and email are raised |
| `SECURITY_NOTIFY_QUEUE` / `SECURITY_NOTIFY_DEDUPE_MINUTES` | `true` / `60` | Notification delivery and de-duplication |
| `SECURITY_CONFIRMATION_EXPIRE_MINUTES` | `60` | Confirmation link lifetime |
| `SECURITY_LOGIN_EVENT_RETENTION_DAYS` / `SECURITY_RAW_IP_RETENTION_DAYS` | `365` / `90` | Retention policy |

## 13. Interface surfaces

| Route | Audience | Content |
| --- | --- | --- |
| `/account/security` | Customer | Summary (recognised devices, active sessions, blocked devices, open alerts, last sign-in) and four tabs: Active sessions, Devices, Login history, Alerts |
| `/admin/profile/security` | Staff (self-service) | The same panel for the signed-in staff member; every request is scoped to that account |
| `/admin/security` | Permission-gated staff | Five tabs: Login activity, Security alerts, Active sessions, Devices, Device blocks. A tab is rendered only when the viewer holds its permission; the API enforces the same permission again |
| `/security/login-confirmation/:publicId` | Public | The "was this you?" page: masked account, device, approximate location, risk level, Confirm / Report actions |

## 14. Known limitations

- **No broadcaster is configured in the sandbox.** `BROADCAST_CONNECTION=log`; real-time delivery needs a
  running Reverb/Pusher server and `VITE_` broadcast credentials.
- **Geolocation is disabled by default**, so locations read "unavailable" until a provider is configured.
- **No native client ships with the app.** `native_clients` is empty until an application identifier is added.
- **No administrative block control is exposed.** The `security.devices.block` / `security.devices.unblock`
  permissions exist for the approved support procedure, but neither an admin endpoint nor a control ships yet, so
  blocking is self-service only.
- **Confirmation emails need a mail transport.** With `MAIL_MAILER=log` the message is written to the log rather
  than delivered.
