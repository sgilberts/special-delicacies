# Biometric Authentication and Passkey Implementation Report

**Project:** Special Delicacies
**Feature:** FIDO2 / WebAuthn passkey authentication (fingerprint, face, Windows Hello, platform and external authenticators)
**Backend:** Laravel 13 · PHP 8.4 · MySQL 8.4.11 (production), in-memory SQLite (automated tests)
**Frontend:** React 19 + TypeScript + Tailwind CSS v4
**Status:** Implemented, automated-test verified and browser-checked. **Not deployed. No real biometric hardware was used.**

---

## 1. Baseline and preservation

| Item | Value |
| --- | --- |
| Feature branch | `passwordless-biometric-auth` |
| Baseline HEAD | `3d22db5` — merge of PR #76 (`finish-2fa-implementation`) |
| 2FA commits preserved | `a7f3155` (2FA implementation), `0dee690` (2FA report) |
| Working tree before the change | Clean |

The existing authentication architecture is untouched: Sanctum bearer tokens with the
HttpOnly "remember me" cookie, the customer/staff guard separation, mandatory staff TOTP
enrollment, recovery codes, trusted devices, the account-security event stream, the
security-notification mail, RBAC and the null-token contract for remembered sessions.
No password policy, payment or financial code was modified, and no destructive Git
operation was used.

### Dependencies added

| Package | Version | Why |
| --- | --- | --- |
| `web-auth/webauthn-lib` | `^5.3` (resolved 5.3.19) | Maintained reference WebAuthn/FIDO2 implementation. Provides attestation and assertion validation, CBOR/COSE handling and the ceremony step chain. |

Compatible with PHP 8.4, Laravel 13, MySQL 8.4 and SQLite. No custom cryptography was
written: all signature, challenge, origin, RP-ID, user-presence and user-verification
checks are delegated to the library.

---

## 2. Architecture

```
Browser (React)                     Laravel (API v1)
─────────────────                   ─────────────────────────────────────────────
passkeys.ts                         PasskeyLoginController / PasskeySettingsController
  navigator.credentials.create/get        │
        │  options (challenge, rp, user)   ▼
        │  ◄──────────────────────  PasskeyService (challenges, credentials, audit)
        │  assertion / attestation         │
        └───────────────────────────────►  WebAuthnService
                                             ├─ CeremonyStepManagerFactory (allowed origins)
                                             ├─ AuthenticatorAttestationResponseValidator
                                             └─ AuthenticatorAssertionResponseValidator
                                           Session services (ApiTokenSession, existing guards)
```

### 2.1 Data model (additive migration only)

`database/migrations/2026_12_17_000002_create_webauthn_passkey_tables.php`

**`webauthn_credentials`** — one row per registered credential:

| Column | Purpose |
| --- | --- |
| `public_id` | Opaque id used by the API (the raw credential id is never exposed) |
| `guard` | `staff` or `customer` — a credential can never be presented on the other surface |
| `authenticatable_type`, `authenticatable_id` | Polymorphic owner (one account only) |
| `credential_id` | Base64url raw credential id, globally **unique** |
| `user_handle` | Stable, random per-account WebAuthn user handle |
| `credential_record` | Serialised `CredentialRecord`: public key (COSE), AAGUID, trust path, transports |
| `attestation_type`, `aaguid` | Authenticator metadata where the authenticator reports it |
| `backup_eligible`, `backup_status` | Synced / device-bound metadata from the BE and BS flags |
| `signature_counter` | Last observed counter (zero is normal for synced passkeys) |
| `label` | User-defined device name |
| `last_used_at`, `revoked_at`, `revoked_reason` | Lifecycle |

Indexes: unique `credential_id`, `(guard, authenticatable_type, authenticatable_id)`,
`user_handle`, `revoked_at`.

**`webauthn_challenges`** — pending ceremonies only:

`public_id`, `token_hash` (SHA-256 of an opaque 64-char token), `guard`, `purpose`
(`registration` / `authentication`), owner (nullable for discoverable sign-in),
`options` (the serialised ceremony options, including the 32-byte random challenge),
`user_handle`, `failed_attempts`, `expires_at`, `consumed_at`, request metadata.

**`users.passkey_user_handle` / `customers.passkey_user_handle`** — nullable, unique,
generated on first use from 32 cryptographically random bytes. It is never derived from
the account id, e-mail address or phone number.

### 2.2 What is never stored

Private keys, fingerprint templates, facial templates, biometric images, device PINs and
any raw biometric data. Those never leave the authenticator. Recovery codes and TOTP
secrets keep their existing encrypted/hashed storage.

---

## 3. Registration sequence (enrollment)

1. The account must already be authenticated; the account is read from the session, never from the request body.
2. Re-authentication: the account password **and**, when the account has one, the existing second factor (authenticator code or recovery code).
3. Server creates 32 random bytes as the challenge and stores the creation options (single use, 5-minute lifetime).
4. `navigator.credentials.create` runs with `userVerification: "required"` and `residentKey: "required"` (a discoverable passkey), `attestation: "none"`, ES256 and RS256.
5. The device verifies the user locally (fingerprint, face, Windows Hello, device screen lock) and returns the attestation.
6. Server verifies challenge, origin, RP ID, user presence, user verification, attestation statement and the credential public key.
7. The credential's user handle must equal the signed-in account's handle.
8. Duplicate credential ids are rejected; the credential is stored against the session account, the challenge is consumed, the security event is recorded and the owner is notified.

## 4. Authentication sequence (passwordless sign-in)

1. `POST /auth/passkeys/authentication/options` issues a single-use challenge. Without an identifier the ceremony is discoverable (`allowCredentials: []`), so no e-mail or phone is typed. With an identifier the ceremony is bound to that account.
2. `navigator.credentials.get` runs with `userVerification: "required"`.
3. `POST /auth/passkeys/authentication/verify` looks the credential up by its raw id, checks the guard, the account, the revocation state and the bound user handle, then verifies the signature against the stored public key.
4. Only after verification is the existing session service used:
   - customer → `CustomerController::completeCustomerLogin`
   - staff → `AuthController::completeStaffLogin`
5. `remember` keeps the existing contract: an HttpOnly `sd_customer_remember` / `sd_staff_remember` cookie and a `null` token in the body; otherwise a short-lived bearer token is returned.

---

## 5. Authentication assurance per method

| Method | Factors | Session issued when |
| --- | --- | --- |
| Customer password | Knowledge | Immediately, unless the customer enrolled TOTP |
| Customer password + TOTP | Knowledge + possession | After the code |
| Customer passkey (UV required) | Possession + local user verification | Immediately, unless the customer enrolled TOTP and the policy flag is off |
| Staff password + TOTP | Knowledge + possession | After the code (mandatory enrollment) |
| Staff passkey + TOTP | Possession + local verification + possession | After the code (default policy) |
| Staff passkey only | Possession + local verification | Only when `WEBAUTHN_STAFF_PASSKEY_SATISFIES_MFA=true` **and** the account already has a confirmed authenticator |

## 6. Customer / staff policy and MFA integration

Mandatory staff TOTP enrollment is **preserved**. A staff account without a confirmed
authenticator is routed to enrollment after a passkey sign-in and never receives a full
session. Super Administrators follow exactly the same rule (test-covered).

The passkey's user verification is recognised as the second factor **only** through an
explicit backend policy:

| Variable | Default | Meaning |
| --- | --- | --- |
| `WEBAUTHN_STAFF_PASSKEY_SATISFIES_MFA` | `false` | Staff passkey + UV satisfies the second factor |
| `WEBAUTHN_CUSTOMER_PASSKEY_SATISFIES_MFA` | `false` | A customer's TOTP step is skipped after a passkey |

Both default to `false`, so no existing protection is weakened. Registering a passkey
never disables TOTP, never removes recovery codes and never changes a password policy.
TOTP and recovery codes remain a complete fallback login.

## 7. Recovery and lost-device handling

- Sign in with another registered passkey.
- Sign in with the password and the existing TOTP / recovery code.
- Revoke a lost passkey from any signed-in device; revocation is immediate on the backend.
- If every passkey is lost, the existing password + TOTP/recovery-code recovery path remains; no new recovery channel was introduced.
- Administrative staff security reset (`/admin/staff/{id}/two-factor/reset`) is unchanged and does not touch passkeys.

## 8. Security controls

Validated on every ceremony: challenge value, expiry, single-use status, purpose, guard,
expected origin (exact match), relying-party ID, credential id, public-key signature,
user handle, credential/account ownership, user presence, user verification, authenticator
data, client data, signature counter and credential/account status.

Rejected by design: replayed challenges, expired challenges, credential substitution,
cross-account and cross-guard use, cross-origin use, forged client data, duplicate
registration, revoked credentials, deactivated accounts and credentials presented without
UV.

Synced passkeys are supported: the counter check is skipped when both stored and reported
counters are zero, so a legitimate multi-device passkey is not treated as a cloned key.
No attestation is demanded, so ordinary platform authenticators are not excluded.

Rate limiting: `throttle:passkey` (10/min per challenge + IP) for the public ceremony
endpoints, plus the existing per-route throttles on management endpoints.

Audit events (existing `account_security_events` stream, `channel = webauthn`):
`webauthn_registration_challenge_started`, `webauthn_credential_registered`,
`webauthn_registration_failed`, `webauthn_authentication_challenge_started`,
`webauthn_authentication_succeeded`, `webauthn_authentication_failed`,
`webauthn_credential_revoked`, `webauthn_credentials_revoked_all`,
`webauthn_credential_renamed`, `webauthn_reauthentication_succeeded`,
`webauthn_reauthentication_failed`, `webauthn_credential_ownership_mismatch`,
`webauthn_unknown_credential_rejected`, `webauthn_revoked_credential_rejected`,
`webauthn_duplicate_credential_rejected`, `webauthn_passkey_satisfied_mfa`.
No credential material, challenge, code or secret is written to the audit stream.

Notifications use the existing mail infrastructure (`PasskeySecurityAlertMail`) for
`passkey_registered`, `passkey_revoked` and `passkeys_revoked_all`.

---

## 9. API endpoints

### Public

| Method | Path | Purpose |
| --- | --- | --- |
| POST | `/api/v1/auth/passkeys/authentication/options` | Issue an authentication challenge (`account_type`, optional `identifier`) |
| POST | `/api/v1/auth/passkeys/authentication/verify` | Verify the assertion and issue the session (or the pending 2FA/enrollment step) |

### Customer (session required)

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/v1/customer/security/passkeys` | List passkeys, recent passkey activity, re-auth requirement |
| POST | `/api/v1/customer/security/passkeys/options` | Start registration (password + code when enrolled) |
| POST | `/api/v1/customer/security/passkeys` | Verify the attestation and store the credential |
| PATCH | `/api/v1/customer/security/passkeys/{publicId}` | Rename |
| DELETE | `/api/v1/customer/security/passkeys/{publicId}` | Revoke one (password + code when enrolled) |
| DELETE | `/api/v1/customer/security/passkeys` | Revoke all (password + code when enrolled) |

### Staff (session required)

The same operations under `/api/v1/auth/passkeys` (plus `/options`). Reachable while a
staff account's TOTP enrollment is incomplete so it can still inspect or remove its own
passkeys.

---

## 10. Frontend

- `src/lib/passkeys.ts` — base64url ↔ ArrayBuffer conversion, `navigator.credentials.create`/`get` wrappers, API bases, event labels and plain-language error mapping.
- `src/components/auth/PasskeyLoginButton.tsx` — "Sign in with Passkey" on the customer and staff login pages; shows the native prompt, routes a pending second factor to the existing TOTP step, and explains unavailability when WebAuthn is missing.
- `src/components/account/PasskeySecurityPanel.tsx` — "Biometric Login & Passkeys" on the customer account page and the staff profile page: explanation, device list (label, added, last used, synced/device-bound, status), rename, remove, remove-all, and recent passkey activity.
- No fake fingerprint animation, no camera access, no fingerprint API, no device fingerprinting. A credential is described as "Passkey" unless the authenticator reports backup metadata.

Layout was checked at desktop and mobile widths with no horizontal overflow, in the
existing Light theme (Dark/System use the same design tokens).

---

## 11. Automated tests

Run inside the container (`php artisan test`), in-memory SQLite:

| Suite | Tests | Assertions | Result |
| --- | --- | --- | --- |
| `PasskeyRegistrationTest` | 15 | 71 | Pass |
| `PasskeyAuthenticationTest` | 23 | 151 | Pass |
| `PasskeyManagementTest` | 11 | 71 | Pass |
| Authentication/2FA regression (`TwoFactorStaffTest`, `TwoFactorCustomerTest`, `RememberMeAuthenticationTest`, `CustomerProfileSecurityTest`, `LoginErrorMessageTest`) | 46 | 314 | Pass |
| Full backend suite (`vendor/bin/phpunit`) | 1449 | 8800 | Pass (8 skipped, 0 failures) |

The passkey suites were run four additional times to confirm the randomly generated
ES256 test keys are handled correctly. In this container the suite needs
`php -d memory_limit=1024M vendor/bin/phpunit`: the default 128 MB limit is exhausted by
the pre-existing chat attachment tests, independently of this feature.

The passkey tests use `tests/Support/SoftwareAuthenticator.php`, a software authenticator
that produces **real** ES256 attestations and assertions: a genuine P-256 key, real CBOR
authenticator data, real client data and a real signature. The backend's cryptographic
verification is therefore exercised, not mocked. It does not represent a physical sensor.

Covered: authenticated customer/staff registration, unauthenticated rejection, password
and second-factor re-authentication, expired and reused challenges, wrong origin, wrong
RP ID, invalid attestation, duplicate credential, cross-account and cross-guard
registration, body-supplied account ids, valid customer/staff login, unknown credential,
invalid signature, revoked credential, deactivated account, wrong user handle, user
verification and user presence enforcement, super-administrator enforcement, discoverable
sign-in, synced passkey with a zero counter, remembered sign-in, no session before
verification, logout, multiple passkeys, rename, single and bulk revocation, ownership
isolation, audit events, notifications and TOTP preservation.

Frontend: `npm run build` (TypeScript + Vite production build) passes; `npm run lint`
reports 0 errors (the new panel carries the same `set-state-in-effect` advisory as the
existing two-factor panel).

## 12. Browser acceptance

| Check | Result |
| --- | --- |
| Customer login shows "Sign in with Passkey" and reaches the native WebAuthn prompt | Browser-checked (automated Chromium, no authenticator attached) |
| Staff login shows "Sign in with Passkey" | Browser-checked |
| Customer signs in with password, opens the account security page, sees the passkey panel | Browser-checked |
| Enrollment form ("Add a passkey", device name, password, explanation) renders | Browser-checked |
| Desktop and mobile layouts, no horizontal overflow | Browser-checked |
| Staff passkey panel on the staff profile page | **Not visually verified** — it uses the same component and API shape as the customer panel, which was verified; the staff page needs a signed-in staff session with TOTP |
| Complete a ceremony with a real platform authenticator | **Not performed** — no fingerprint, Face ID, Windows Hello or security-key hardware was available |

The automated browser has the WebAuthn API but no authenticator, so it reaches the
system prompt and cannot complete it. This is reported as *browser simulated*, never as
hardware acceptance.

## 13. HTTPS and origin requirements

WebAuthn requires a secure context. The preview is served over HTTPS, and the relying-party
ID and allowed origins derive from `APP_URL` / `FRONTEND_URL`, so the preview host works
without hardcoding. Production must serve the application over HTTPS on the exact origin
that is configured; wildcards are never accepted, and each legitimate origin must be
listed explicitly in `WEBAUTHN_ALLOWED_ORIGINS`.

## 14. Local development (ServBay)

```dotenv
# backend/.env — defaults are derived from APP_URL/FRONTEND_URL
WEBAUTHN_RP_ID=special-delicacies.local
WEBAUTHN_ALLOWED_ORIGINS=https://special-delicacies.local
WEBAUTHN_CHALLENGE_MINUTES=5
WEBAUTHN_STAFF_PASSKEY_SATISFIES_MFA=false
WEBAUTHN_CUSTOMER_PASSKEY_SATISFIES_MFA=false
```

Then `php artisan migrate` (additive migration only). A passkey registered on
`localhost` or a local HTTPS domain is bound to that domain; passkeys created for a
different host will not be offered.

## 15. Production prerequisites (not performed)

1. Serve the app over HTTPS on the production domain.
2. Set `WEBAUTHN_RP_ID` to the registrable domain and list every allowed origin.
3. Run `php artisan migrate` against the production database during a maintenance window (additive only).
4. Decide the MFA policy flags with the owner before enabling either one.
5. No passkey was created on production; no deployment or merge was performed.

## 16. Known limitations

- Real biometric hardware (Android fingerprint, iPhone Face ID/Touch ID, Windows Hello, external security keys) was **not** tested.
- The automated browser cannot complete a WebAuthn ceremony; the login button was verified up to the native prompt.
- Passkey synchronization behaviour depends on the user's platform or password manager; the application records the reported BE/BS metadata but cannot verify where a synced credential lives.
- The application cannot tell which biometric method was used, and never claims one.
- Users without a discoverable-capable device can use the identifier fallback or their password.
- A user who loses every passkey relies on the existing password + TOTP/recovery-code recovery path; there is no passkey-specific recovery channel.
- Re-authentication for enrollment/revocation requires the current authenticator code, so a code already used to sign in cannot be reused within the same 30-second window (existing TOTP replay protection).
