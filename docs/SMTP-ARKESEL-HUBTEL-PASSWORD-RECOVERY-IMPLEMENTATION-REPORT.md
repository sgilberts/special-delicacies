# SMTP, Arkesel, Hubtel and Password Recovery — Implementation Report

**Project:** Special Delicacies
**Date:** 2026-12-03
**Branch:** `full-stack-enhancements`
**Baseline commit:** `07acdb0965` — *Add implementation report for password and tracking enhancements*
**Status:** Implementation complete and automatically tested. Live provider delivery is **NOT VERIFIED** — no real SMTP, Arkesel or Hubtel credentials exist in this environment.

---

## 1. Repository branch and baseline

| Item | Value |
|---|---|
| Branch | `full-stack-enhancements` |
| Baseline commit | `07acdb0` |
| Backend | Laravel 13.43.0 |
| Frontend | React + TypeScript + Tailwind CSS |
| Database (sandbox) | MySQL 8.4 via Compose |
| Protected owner database | `special_delicacies_db` on the owner's ServBay host — **not accessed** |

The existing authentication, OTP, RBAC and settings architecture was inspected first and reused. No replacement authentication system was created.

---

## 2. Files created and modified

### Created

| File | Purpose |
|---|---|
| `backend/database/migrations/2026_12_12_000001_create_communication_deliveries_table.php` | Additive delivery log table and nullable `otp_hash` on security challenges |
| `backend/app/Models/CommunicationDelivery.php` | Delivery log model (no OTP, no full recipient) |
| `backend/app/Services/Communication/CommunicationSettings.php` | Administrator settings, channel policy, SMTP application, adapter factory, masked summary |
| `backend/app/Services/Communication/CommunicationDeliveryLogger.php` | Records delivery attempts with a recipient hash |
| `backend/app/Services/Sms/ConfiguredSmsOtpDelivery.php` | Resolves the SMS adapter at send time from settings, then environment |
| `backend/app/Services/Sms/HubtelSmsOtpDelivery.php` | Official Hubtel Business SMS adapter |
| `backend/app/Contracts/ReportsProviderReference.php` | Optional capability exposing the provider message reference |
| `backend/app/Http/Controllers/Api/V1/Admin/AdminCommunicationSettingsController.php` | Admin settings, test email, test SMS, masked delivery log |
| `backend/app/Http/Middleware/ApplyCommunicationSettings.php` | Applies saved SMTP configuration per request |
| `frontend/src/components/admin/CommunicationSettingsManagement.tsx` | Admin delivery settings UI and delivery log |
| `backend/tests/Feature/CommunicationSettingsTest.php` | 16 automated tests for settings, modes, Hubtel, security |
| `docs/SMTP-ARKESEL-HUBTEL-PASSWORD-RECOVERY-IMPLEMENTATION-REPORT.md` | This report |

### Modified

| File | Change |
|---|---|
| `backend/app/Models/RestaurantSetting.php` | Secret-key list; transparent encryption at rest and decryption |
| `backend/app/Models/AccountSecurityChallenge.php` | `otp_hash` fillable |
| `backend/app/Services/AccountSecurityService.php` | Channel policy, single-OTP multi-channel delivery, SMS/email logging, email-code reset, previous-challenge invalidation |
| `backend/app/Services/Sms/ArkeselSmsOtpDelivery.php` | Exposes provider message reference |
| `backend/app/Mail/PasswordRecoveryMail.php` | Carries reset link, OTP code, expiry and request reference |
| `backend/resources/views/emails/password-recovery.blade.php` | Branded recovery email with OTP, purpose, expiry, security warning |
| `backend/app/Http/Controllers/Api/V1/PasswordRecoveryController.php` | Email-code reset endpoints; shared validation |
| `backend/app/Providers/AppServiceProvider.php` | SMS contract bound to the configured adapter; recovery rate limiter |
| `backend/bootstrap/app.php` | Applies communication settings on every API request |
| `backend/config/services.php` | Hubtel SMS configuration block |
| `backend/routes/api.php` | Four admin communication routes; two email-code reset routes; recovery throttle |
| `backend/.env.example` | Documented Hubtel environment variables |
| `backend/tests/Feature/SmsOtpDeliveryTest.php` | Binding assertions updated for the configured adapter |
| `frontend/src/pages/admin/AdminSettingsPage.tsx` | Mounts the delivery settings component |
| `frontend/src/pages/account/PasswordRecoveryPage.tsx` | “I already have a recovery code” step; reference + code reset |

---

## 3. SMTP implementation details

- SMTP settings are stored in the existing `restaurant_settings` table, group `communication`.
- `CommunicationSettings::applyMailConfiguration()` maps saved values onto Laravel's `mail.default`, `mail.mailers.smtp.*`, `mail.from.*` and the transport `scheme` (`ssl` → `smtps`, `tls`/`none` → `smtp` with STARTTLS negotiated by Symfony).
- The `ApplyCommunicationSettings` middleware applies the configuration at the start of each API request, so a saved change takes effect without a restart. It is wrapped in `try/catch` so an unavailable settings table never breaks a request.
- The SMTP password is encrypted at rest and never returned by the API.
- `AccountSecurityService::deliverEmail()` still refuses a `log` or `array` transport outside tests, so an unconfigured mailer can never be reported as a successful delivery.
- The recovery email is branded and contains the OTP, its purpose, the expiry, the request reference, a security warning and “ignore this message if you did not request it”. It contains no account details.

---

## 4. Arkesel implementation details

- Adapter: `App\Services\Sms\ArkeselSmsOtpDelivery` (existing, strengthened).
- Endpoint: `POST https://sms.arkesel.com/api/v2/sms/send`, `api-key` header, JSON `{sender, message, recipients[], sandbox?}`.
- Configurable API key, sender ID and sandbox flag; Ghana numbers normalised to `233…`.
- Success requires HTTP 2xx **and** `status: "success"`; anything else raises `OtpDeliveryUnavailable`.
- Connect/read timeouts are configurable (`SMS_CONNECT_TIMEOUT_SECONDS`, `SMS_TIMEOUT_SECONDS`).
- The provider message reference (`data.0.id`) is recorded in the delivery log.
- No OTP or API key is written to logs.

---

## 5. Hubtel implementation details

- Adapter: `App\Services\Sms\HubtelSmsOtpDelivery` (new).
- Official API: `POST https://sms.hubtel.com/v1/messages/send`, HTTP Basic auth (`Client ID : Client Secret`), JSON `{From, To, Content}` — confirmed against the current Hubtel developer documentation.
- Configurable client ID, client secret and approved sender ID; Ghana numbers normalised without the leading `+`.
- Success requires HTTP 2xx, `status: 0` and a non-empty `messageId`; anything else raises `OtpDeliveryUnavailable`.
- The `messageId` is recorded as the provider reference.
- Timeouts, provider rejection and network errors are all handled without fabricating success.
- Credentials are never exposed to the frontend.

---

## 6. Admin communication settings UI

The existing **Admin → Settings** page now includes a **Password recovery delivery** section:

- Recovery channel policy: delivery mode, preferred SMS provider, OTP expiry.
- Email (SMTP): enable toggle, host, port, encryption, username, password, sender address, sender name, “Send test email”.
- Arkesel: enable toggle, API key, approved sender ID, sandbox toggle, “Test Arkesel”.
- Hubtel: enable toggle, client ID, client secret, approved sender ID, “Test Hubtel”.
- “Save delivery settings”.
- “Recent delivery attempts” table: channel, provider, purpose, masked recipient reference, status, failure category, provider reference.

Secret inputs are always empty; a configured secret shows only a “(configured)” label and “Leave blank to keep current”.

---

## 7. Password recovery channel configuration

| Mode | Behaviour |
|---|---|
| `email` | Email only; never SMS |
| `sms` | SMS only through the preferred provider; never email |
| `both` | One OTP delivered to both eligible contacts; outcomes recorded separately |
| `auto` | Uses only a **verified** contact method; email preferred, otherwise verified phone; no eligible channel means no delivery |

- If the configured mode requires a disabled or unconfigured channel, no delivery is attempted and a `password_recovery_channel_unavailable` security event is recorded. The public response stays generic.
- When no administrator settings have been saved yet, the previous behaviour is preserved: only the channel the customer used to request recovery is attempted. This keeps existing deployments and all prior tests working.
- In `both` mode one six-digit code is generated and delivered to both channels; the email also carries the reset link.

---

## 8. OTP lifecycle and security controls

| Control | Implementation |
|---|---|
| Generation | `random_int(100000, 999999)`; link token `Str::random(64)` |
| Storage | Hashed (`Hash::make`); OTP never stored in plaintext |
| Expiry | Configurable 1–60 minutes (default 15); enforced by `assertChallenge` |
| Single use | `consumed_at` set on success; replay rejected |
| Attempt limit | 5 failed attempts per challenge |
| Resend cooldown | 60 seconds per account, purpose and channel |
| Previous codes | Invalidated when a new recovery challenge is created |
| Rate limiting | `password-recovery` limiter: 5/min per identifier + IP; reset routes 10/min |
| Enumeration | Generic `202` response for known and unknown accounts |
| Session invalidation | `$account->tokens()->delete()` on reset |
| Audit | `account_security_events` records requests, rejections and completions |
| Response hygiene | No OTP, challenge ID or token returned to the browser |

Password rules are unchanged (minimum 10 characters, confirmed). Email/phone verification requirements are unchanged.

---

## 9. Credential storage and masking

- Secrets (`smtp_password`, `arkesel_api_key`, `hubtel_client_id`, `hubtel_client_secret`) are encrypted with Laravel `Crypt` before storage in `restaurant_settings`.
- The API returns only `*_configured` booleans — never a secret value.
- A blank secret on update keeps the stored value; a non-empty value replaces it.
- Audit entries pass through `AuditService`, which redacts keys containing `password`, `secret` or `api_key`.
- Logs contain provider names, HTTP status, message IDs and exception classes — never credentials or OTPs.

---

## 10. Environment variables required

Existing: `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, `SMS_PROVIDER`, `ARKESEL_SMS_API_KEY`, `ARKESEL_SMS_SENDER_ID`, `ARKESEL_SMS_SANDBOX`, `ARKESEL_SMS_ENDPOINT`, `SMS_TIMEOUT_SECONDS`, `SMS_CONNECT_TIMEOUT_SECONDS`.

Added: `HUBTEL_SMS_CLIENT_ID`, `HUBTEL_SMS_CLIENT_SECRET`, `HUBTEL_SMS_SENDER_ID`, `HUBTEL_SMS_ENDPOINT`.

Administrator settings saved in the application take precedence over these variables. No credential was added to any file.

---

## 11. Migration files

`backend/database/migrations/2026_12_12_000001_create_communication_deliveries_table.php`

- Creates `communication_deliveries` (channel, provider, purpose, recipient hash, status, failure category, provider reference, meta, created_at).
- Adds nullable `otp_hash` to `account_security_challenges`.
- Additive only; `down()` reverses both.

It was applied to the sandbox Compose database only. It has **not** been applied to the owner's protected database.

---

## 12. API endpoints added or modified

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/admin/communication-settings` | `settings.view` or `settings.manage` |
| PUT | `/api/v1/admin/communication-settings` | `settings.manage` |
| POST | `/api/v1/admin/communication-settings/test-email` | `settings.manage` |
| POST | `/api/v1/admin/communication-settings/test-sms` | `settings.manage` |
| POST | `/api/v1/customers/password/email-code/reset` | public, throttled |
| POST | `/api/v1/auth/password/email-code/reset` | public, throttled |

Modified: the four `password/*/forgot` routes now use the `password-recovery` limiter. The existing email-link reset and phone-code reset endpoints are unchanged.

---

## 13. Permissions added or modified

No new permission was introduced. The feature reuses `settings.view` and `settings.manage`; writes and test actions require `settings.manage`. Unauthorised staff receive `403` (automatically tested).

---

## 14. Automated test results

```
CommunicationSettingsTest ................ 16 passed (82 assertions)
Focused security regression run .......... 67 passed (382 assertions)
Full backend suite ....................... 1173 passed, 7 skipped, 0 failed (7177 assertions)
```

Coverage includes: credential masking and encryption at rest, blank-secret replacement, unauthorised access, SMTP unconfigured reporting, Hubtel request shape, rejection and timeout, email-only / SMS-only / both / auto modes, partial delivery failure, one code across both channels, email-code reset, reuse rejection, disabled-channel configuration error, test-SMS validation, and the absence of OTP/recipient data in the delivery log. `tsc -b` passes; `oxlint` reports 0 errors (2 pre-existing `set-state-in-effect` warnings shared with the existing settings page).

Automated tests use `Http::fake()` and `Mail::fake()`; they never send live messages.

---

## 15. Provider sandbox results

**NOT VERIFIED.** No Arkesel or Hubtel sandbox credentials were available. Adapter behaviour was verified against simulated provider responses only. No live sandbox request was made.

---

## 16. Actual SMTP delivery evidence

**NOT VERIFIED.** The sandbox runs `MAIL_MAILER=log`. No SMTP account was provided, so no real email was sent and no mailbox receipt exists. The test-email control correctly reported “Email delivery is not configured” instead of claiming success.

---

## 17. Actual Arkesel delivery evidence

**NOT VERIFIED.** No Arkesel API key or approved sender ID was provided. No live SMS was sent.

---

## 18. Actual Hubtel delivery evidence

**NOT VERIFIED.** No Hubtel Client ID/Secret or approved sender ID was provided. No live SMS was sent.

---

## 19. End-to-end password recovery evidence

Automated end-to-end (fake providers): request → OTP generation → email/SMS delivery → code verification → password reset → new password login → old password rejected → session tokens invalidated → code reuse rejected. All assertions passed in `CommunicationSettingsTest`.

Live end-to-end delivery to a real inbox or handset: **NOT VERIFIED** (no provider credentials).

---

## 20. Browser verification results

| Check | Result |
|---|---|
| Customer recovery page renders at mobile width | Passed |
| “I already have a recovery code” opens reference + six-digit code + new password | Passed |
| No console errors on the recovery flow | Passed |
| Admin settings page opens as a signed-in super administrator | Passed |
| Delivery policy, SMTP, Arkesel, Hubtel and delivery-log sections render | Passed |
| Save delivery settings persists and shows the success notice | Passed |
| Test-email control reports an unconfigured mailer instead of success | Passed |
| Secret inputs render empty; only “(configured)” labels are shown | Passed (visual) |
| Console errors on the admin page | 0 |

Screenshots were captured for the recovery code step, the delivery policy/SMTP section, the SMS providers section and the save/test result. The temporary settings saved during the browser check were deleted afterwards, restoring the previous state.

---

## 21. Known limitations and provider dependencies

- Real delivery depends on the owner supplying SMTP, Arkesel and/or Hubtel credentials and an approved sender ID.
- SMTP and SMS “accepted” means the provider accepted the request; it is not proof of inbox or handset delivery. Only providers with delivery receipts can confirm handset delivery.
- Arkesel sandbox mode and Hubtel’s test environment must be enabled explicitly by the owner for safe live testing.
- The existing seeded development administrator (`super-admin@special-delicacies.local`) was used only for browser verification; no production account was touched.
- Recovery settings are stored in the database, so queue workers started before a settings change may keep the previous mail configuration until restarted. Recovery mail is sent synchronously today.

---

## 22. Protected database confirmation

The owner’s protected `special_delicacies_db` on ServBay was **not** accessed. Only the isolated Compose MySQL instance used by this sandbox was migrated, and only the additive migration above was applied. No table was truncated, reset or reseeded, and no financial record was modified. Automated tests ran against in-memory SQLite (`phpunit.xml`).

---

## 23. Secrets confirmation

No API key, SMTP password, client secret, token or OTP value was committed, written to a report, or returned to the browser. The only credential-like values in the repository are empty placeholders in `.env.example` and the development seed passwords already present in the Compose configuration.

---

## 24. Merge and deployment confirmation

No merge, deploy or pull-request merge occurred. The work remains on the `full-stack-enhancements` branch for owner review.

---

## Integration classification

| Integration | Classification |
|---|---|
| SMTP adapter and settings | **IMPLEMENTED** · **AUTOMATED TEST VERIFIED** · live delivery **NOT VERIFIED** |
| Arkesel adapter and settings | **IMPLEMENTED** · **AUTOMATED TEST VERIFIED** · provider acceptance **NOT VERIFIED** · real delivery **NOT VERIFIED** |
| Hubtel adapter and settings | **IMPLEMENTED** · **AUTOMATED TEST VERIFIED** · provider acceptance **NOT VERIFIED** · real delivery **NOT VERIFIED** |
| Recovery channel policy | **IMPLEMENTED** · **AUTOMATED TEST VERIFIED** |
| OTP lifecycle and security controls | **IMPLEMENTED** · **AUTOMATED TEST VERIFIED** |
| Credential encryption and masking | **IMPLEMENTED** · **AUTOMATED TEST VERIFIED** |
| Admin UI and delivery monitoring | **IMPLEMENTED** · **BROWSER VERIFIED** |
| End-to-end recovery with live providers | **NOT VERIFIED** (requires owner credentials) |
