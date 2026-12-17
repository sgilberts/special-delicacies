# Biometric Authentication and Passkey Implementation Report

**Project:** Special Delicacies
**Feature:** FIDO2 / WebAuthn passkey authentication (fingerprint, face, Windows Hello, platform and external authenticators)
**Backend:** Laravel 13 · PHP 8.4 · MySQL 8.4.11 (production), in-memory SQLite (automated tests)
**Frontend:** React 19 + TypeScript + Tailwind CSS v4
**Status:** Implemented, automated-test verified and browser-checked (customer **and** staff, including the Super Administrator). Final acceptance classification in §17: **CONDITIONALLY READY** — hardware biometric acceptance remains outstanding. **Not merged. Not deployed. No real biometric hardware was used.**

> **Remediation pass (§18):** the rename re-authentication defect (F1) is **fixed, enforced in the
> backend and covered by regression tests**; the customer rename flow was re-verified in the
> browser. The final classification after remediation is in §18.20: **CONDITIONALLY READY** —
> genuine biometric hardware acceptance is still outstanding and has not been waived.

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
| Staff passkey panel on the staff profile page | **Verified in a signed-in staff session** (Super Administrator, real password + TOTP) — see §17.2 |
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

---

# 17. Final acceptance — staff and customer browser verification, security review and classification

Run on 2026-12-17 against the running development stack (nginx preview on host port 3000,
Laravel 13 / PHP 8.4.28, MySQL **8.4.13** in the sandbox container, Vite dev server).

## 17.1 Scope, preservation and safety

| Item | Value |
| --- | --- |
| Feature branch | `passwordless-biometric-auth` (actual name, not assumed) |
| HEAD commit | `6250448d289526583902841a48d002f32e8c82d2` (`6250448`) |
| Working tree at the start | Clean — no modified or untracked files |
| Passkey implementation present | Yes — `PasskeyService`, `WebAuthnService`, `PasskeyLoginController`, `PasskeySettingsController`, `WebAuthnCredential`, `WebAuthnChallenge`, `HasPasskeys`, the two tables, `PasskeySecurityPanel`, `PasskeyLoginButton`, `passkeys.ts`, three passkey test suites |
| Repository changes made in this run | **Two test files only** (+46 lines, no product code): two new abuse tests and one extended cross-account test (§17.11) |
| Merge / deployment | **None.** No merge into `main`, no push to a remote, no deployment, no branch switch, no reset, no stash |
| Protected databases | **Not accessed.** `special_delicacies_db` on the developer machine / ServBay and `erm_db` were never connected to. All verification used the sandbox's isolated preview container (`app-db-1`, its own `db-data` volume) |
| Migrations run | **None.** The additive passkey migration was already applied to the sandbox database |

All acceptance fixtures created for this run were removed afterwards: passkey credentials,
WebAuthn challenges, the temporary staff TOTP enrollment (settings, recovery codes, trusted
devices, challenges) and the temporary customer account, together with their tokens and
dependent rows. Baseline confirmed afterwards: `webauthn_credentials` 0, `webauthn_challenges` 0,
`two_factor_settings` 0, `customers` 0, `users` 4. The only residue is 41 rows in the
append-only `account_security_events` audit stream, which by design is never rewritten.

## 17.2 Staff browser acceptance — VERIFIED (except the hardware ceremony)

Signed in through the real staff login form (`/admin/login`) as the seeded
`super-admin@special-delicacies.local`. The account had no confirmed authenticator, so the
application enforced mandatory enrollment before issuing a session — the existing staff MFA
policy was not bypassed by the passkey work. Enrollment was completed against the
application's own `/auth/2fa/enrollment/*` endpoints, after which the staff console and
`/admin/profile` were exercised in that authenticated session.

| Check | Result |
| --- | --- |
| "Biometric Login & Passkeys" section loads on the staff profile | **Pass** — heading and explanation rendered, no console errors |
| Empty state for an account with no registered passkeys | **Pass** — "No passkeys yet…", status badge "Not set up", 0 list items |
| Existing credentials displayed accurately | **Pass** — after a credential was registered: badge "1 registered", label "Acceptance laptop", "Added Dec 17, 2026, 4:22 AM · Last used Not yet", device type line |
| Registration form asks for the existing re-authentication | **Pass** — the form requires Device name + Current password + Authenticator code |
| Native WebAuthn registration ceremony in this browser | **Not verified** — the browser has no platform authenticator; the UI correctly stays in its "Waiting for your device…" state and the ceremony never completes |
| Credential associated with the signed-in staff account | **Pass** — the stored row belongs to the authenticated staff account; the account is read from the session, never from the request body |
| Rename a passkey | **Pass** — "Passkey renamed." and the item retitled in the list and in the activity trail |
| Revoke one passkey | **Pass** — with password + authenticator code: "That passkey can no longer sign in to this account.", item marked REMOVED, badge back to "Not set up", activity "Passkey removed" |
| Revocation without the second factor | The UI blocks submission until the code is present; the **server-side** requirement is covered by `test_staff_revocation_requires_the_existing_second_factor` (passing) |
| Revoke all passkeys | Interface supports it ("Remove all passkeys"); behaviour covered by `test_every_passkey_can_be_revoked_at_once` (passing) |
| Revoked credential can no longer authenticate | **Pass (live HTTP proof)** — registered 201 → revoked 200 → sign-in attempt with the same authenticator key returned **422** with no token |
| One staff member cannot register against another staff account | **Pass** — `test_a_staff_member_cannot_register_a_credential_for_another_staff_account` (passing) |
| Responsive layout | **Pass** — no horizontal overflow at 375 px (`scrollWidth` 375 / `clientWidth` 375), 768 px (768/768) and desktop |

## 17.3 Super Administrator acceptance — VERIFIED

The staff account used for §17.2 **is** the seeded Super Administrator (`super-admin` role).
Its passkey panel, registration requirements, rename and revocation behave exactly as for any
staff account, and its authentication path is not weaker than the staff policy:
`test_a_super_administrator_passkey_login_is_not_weaker_than_the_staff_policy` confirms a
Super Administrator still completes the TOTP step after a passkey assertion (passing).

## 17.4 Customer browser acceptance — panel verified, ceremony not verifiable here

| Check | Result |
| --- | --- |
| Authenticated customer opens the passkey section | **Pass** — signed in through the real `/account/login` form, then `/account` |
| Empty state / status | **Pass** — "No passkeys yet…", badge "Not set up", 0 items |
| Registration form | **Pass** — asks only for Device name + Current password (no authenticator code field, because the account has no second factor) |
| Registration requires the customer session | **Pass** — `test_unauthenticated_registration_is_rejected` (passing) |
| Complete a passkey registration in this browser | **Not verified** — no platform authenticator in the automated browser (UI waits for the device) |
| Credential associated with the correct customer | **Pass** — `test_an_authenticated_customer_registers_a_passkey_for_their_own_account`, `test_an_account_id_in_the_body_never_decides_credential_ownership` (passing) |
| Rename / revoke one / revoke all | **Pass at API + test level** — `test_a_passkey_can_be_renamed`, `test_a_single_passkey_can_be_revoked_and_no_longer_authenticates`, `test_every_passkey_can_be_revoked_at_once` (passing); the staff UI equivalent was driven in the browser (§17.2) |
| Revoked credentials rejected | **Pass** — automated test plus the live HTTP proof in §17.2 |
| Re-authentication required for management | **Pass** — password always, plus the second factor when the account has one |
| Customer credential cannot access staff authentication | **Pass** — `test_a_customer_passkey_cannot_authenticate_a_staff_account` (passing) |
| Staff credential cannot access customer authentication | **Pass** — **new test** `test_a_staff_passkey_cannot_authenticate_a_customer_account` (passing) |
| Customer A cannot view, rename or revoke Customer B's credentials | **Pass** — `test_another_account_cannot_see_or_revoke_the_credential`, **extended this run** to assert that a cross-account rename returns 404 and leaves the label unchanged |
| Responsive layout | **Pass** — no horizontal overflow at 375 px (375/375) and desktop |

The customer account used for this run was created through the public registration endpoint
from inside the container, because that route (`throttle:5,1`) was rate-limited from the
preview proxy's shared IP at the time. The sign-up **form's submit path is therefore not
verified** in this run; the customer sign-in form was.

## 17.5 Real-device biometric acceptance — NOT VERIFIED

No physical authenticator is attached to this environment. Nothing in this report claims a
completed fingerprint, Face ID, Touch ID, Windows Hello or security-key authentication.

| Platform | Result |
| --- | --- |
| Android — Chrome with fingerprint / face | **NOT VERIFIED** — no device |
| iPhone / iPad — Safari with Face ID or Touch ID | **NOT VERIFIED** — no device |
| Windows — Windows Hello | **NOT VERIFIED** — no device |
| macOS — Safari / Touch ID | **NOT VERIFIED** — no device |
| External FIDO2 security key | **NOT VERIFIED** — no key |

What *was* verified is everything except the sensor: real ES256 attestations and assertions
were produced by the repository's software authenticator and accepted by the server over real
HTTP (registration 201, revocation 200, revoked assertion 422), and the browser reaches the
native WebAuthn call in both the login and registration paths. The device-local user
verification itself remains untested.

## 17.6 Registration security review — PASS

| Control | Evidence |
| --- | --- |
| Requires an authenticated account | Both management route groups sit behind `auth:sanctum` + the audience middleware; `test_unauthenticated_registration_is_rejected` |
| Challenge unpredictable | 32 bytes from `random_bytes` per ceremony (`WebAuthnService::creationOptions`) |
| Challenge expires | `webauthn.challenge_minutes` = 5; `WebAuthnChallenge::isUsable()`; `test_registration_challenge_expires` |
| Challenge single use | `consumed_at` set on success; `test_registration_challenge_cannot_be_reused` |
| Challenge bound to account, guard and purpose | `resolveChallenge()` compares purpose + guard; `completeRegistration()` compares morph type/id with the session account |
| RP ID validated | `CeremonyStepManagerFactory` + library validator against `webauthn.rp_id`; `test_registration_for_a_different_relying_party_is_rejected` |
| Origin validated | Exact-match `allowed_origins`; `test_registration_from_a_different_origin_is_rejected` |
| Attestation + authenticator data verified by the library | `AuthenticatorAttestationResponseValidator`; no custom cryptography anywhere |
| User verification enforced | `USER_VERIFICATION_REQUIREMENT_REQUIRED`; `test_registration_without_user_verification_is_rejected` |
| Credential IDs unique | Unique index on `credential_id` + explicit duplicate check; `test_duplicate_credential_registration_is_rejected` |
| Ownership cannot be reassigned by request | Account comes from the session; user handle must match the account; `test_an_account_id_in_the_body_never_decides_credential_ownership`, `test_a_customer_cannot_register_a_credential_for_another_customer`, `test_cross_guard_credential_registration_is_rejected` |
| Public key stored correctly, private key never seen | Only the serialised `CredentialRecord` (public key, AAGUID, transports) is persisted; `credential_record` and `user_handle` are hidden from serialisation |
| No biometric data stored | No fingerprint/face template or image column exists anywhere in the schema |

## 17.7 Authentication security review — PASS

| Control | Evidence |
| --- | --- |
| Challenge unpredictable / expiring / single use | `random_bytes(32)`, 5-minute lifetime, `consumed_at`; `test_an_expired_authentication_challenge_is_rejected`, `test_a_replayed_authentication_challenge_is_rejected` |
| Replayed assertion rejected | Challenge consumed after the first successful verification |
| RP ID and origin validated | Library validators; `test_authentication_for_a_different_relying_party_is_rejected`, `test_authentication_from_a_different_origin_is_rejected` |
| Signature verified server-side | `AuthenticatorAssertionResponseValidator` against the stored public key; `test_an_invalid_signature_is_rejected` |
| Counter handled correctly | Library verification plus stored `signature_counter`; synced passkeys reporting a zero counter are accepted (`test_a_synced_passkey_with_a_zero_signature_counter_is_accepted`) |
| Credential must belong to the account | Guard + user handle checks; `test_a_wrong_user_handle_is_rejected`, `test_a_credential_from_another_account_is_rejected_when_an_identifier_is_given` |
| Account status enforced | `is_active` / archived checks before a session is issued; `test_a_deactivated_account_cannot_authenticate_with_a_passkey` |
| No cross-guard authentication | `guard` column + `passkeyGuard()`; both directions test-covered (§17.4) |
| No session before verification | `test_no_session_exists_before_the_assertion_is_verified`; the new invalid-second-factor test asserts no token is minted |

## 17.8 Credential-management security review — PASS (one documented exception)

| Control | Evidence |
| --- | --- |
| Credentials scoped to the authenticated account | Every query goes through `$account->passkeys()`; route-model binding resolves any credential, then ownership is re-checked and a miss returns 404 |
| Rename cannot change ownership | Only `label` is written; cross-account rename returns 404 (test extended this run) |
| Revoke cannot affect another account | Same scoping; `test_another_account_cannot_see_or_revoke_the_credential` |
| Revoked credentials rejected later | `isActive()` check + live HTTP proof (422, no token) |
| Re-authentication for registration and revocation | Password always, plus the existing second factor when the account has one |
| **Rename does not require re-authentication** | **Finding F1** — deliberate as implemented: a label change carries no security effect and ownership is enforced. Registering and revoking are the security-relevant operations and both require password + second factor. Flagged for an owner decision, not changed (changing it would alter the approved UX/policy) |
| Audit records identify the correct actor | `account_security_events` rows carry the acting `customer_id`/`user_id`, IP and user agent; `channel = webauthn` |
| Notifications leak nothing sensitive | `PasskeySecurityAlertMail` receives only an event name and a device label / count |

## 17.9 Session and token security review — PASS

- Passkey sign-in reuses the existing `ApiTokenSession` and `completeCustomerLogin` /
  `completeStaffLogin` paths; no parallel session mechanism was introduced.
- Remember Me keeps its contract: HttpOnly `sd_staff_remember` / `sd_customer_remember`
  cookie with a `null` token in the body (`test_a_remembered_passkey_sign_in_uses_the_existing_remember_cookie`).
- Logout invalidates the passkey-issued session (`test_logout_invalidates_the_passkey_session`).
- Customer and staff sessions stay separated (distinct guards, cookies and storage keys).
- No private key, biometric data, challenge secret or token is written to browser storage by
  the passkey code: `passkeys.ts` only converts base64url and calls `navigator.credentials`;
  the credential id exposed to the UI is the opaque `public_id`, never the raw credential id.

## 17.10 Configuration security review — PASS

- `WEBAUTHN_RP_ID` is explicit (derived from `APP_URL` only as a documented default).
- `WEBAUTHN_ALLOWED_ORIGINS` is an exact-match list; the library rejects anything else. No
  wildcard is accepted anywhere.
- Development origins come from `APP_URL` / `FRONTEND_URL`; nothing in the code turns a
  localhost allowance into a production allowance — production must set the variables
  explicitly (§15).
- HTTPS is required by the platform for WebAuthn; the preview and production both serve HTTPS.
- `WEBAUTHN_STAFF_PASSKEY_SATISFIES_MFA` and `WEBAUTHN_CUSTOMER_PASSKEY_SATISFIES_MFA`
  default to `false`, so the approved MFA policy is unchanged.
- No secret, private key or credential is committed to source control; the report contains none.

## 17.11 Negative and abuse tests — PASS

Every case below is an automated test (all passing) unless marked *live*.

| Case | Coverage |
| --- | --- |
| Expired registration challenge | `test_registration_challenge_expires` |
| Reused registration challenge | `test_registration_challenge_cannot_be_reused` |
| Expired authentication challenge | `test_an_expired_authentication_challenge_is_rejected` |
| Replayed authentication assertion | `test_a_replayed_authentication_challenge_is_rejected` |
| Invalid signature | `test_an_invalid_signature_is_rejected` |
| Wrong origin (both ceremonies) | `test_registration_from_a_different_origin_is_rejected`, `test_authentication_from_a_different_origin_is_rejected` |
| Wrong relying-party ID (both) | `test_registration_for_a_different_relying_party_is_rejected`, `test_authentication_for_a_different_relying_party_is_rejected` |
| Unknown credential | `test_an_unknown_credential_is_rejected` |
| Revoked credential | `test_a_revoked_credential_cannot_authenticate` + *live* 422 with no token |
| Credential belonging to another customer | `test_a_credential_from_another_account_is_rejected_when_an_identifier_is_given` |
| Staff credential used against customer login | **added this run** — `test_a_staff_passkey_cannot_authenticate_a_customer_account` |
| Customer credential used against staff login | `test_a_customer_passkey_cannot_authenticate_a_staff_account` |
| Unauthorized rename | **added this run** — cross-account PATCH returns 404, label unchanged |
| Unauthorized revocation | `test_another_account_cannot_see_or_revoke_the_credential` |
| Missing required TOTP for staff | `test_staff_registration_requires_the_existing_second_factor`, `test_staff_revocation_requires_the_existing_second_factor` |
| Invalid TOTP after a successful passkey assertion | **added this run** — `test_an_invalid_second_factor_after_a_verified_passkey_issues_no_session` (422, no token minted) |
| Expired re-authentication | Not applicable by design: re-authentication is per request, not a time-limited ticket, so there is nothing that can expire |
| Duplicate credential registration | `test_duplicate_credential_registration_is_rejected` |
| Authentication after account deactivation | `test_a_deactivated_account_cannot_authenticate_with_a_passkey` |

Failure paths never create an authenticated session: every rejection path returns a 422/403
before the session services are called, and the new invalid-second-factor test asserts the
token table does not grow.

## 17.12 Remember Me and existing authentication regression — PASS

Run together in this session: `PasskeyRegistrationTest`, `PasskeyAuthenticationTest`,
`PasskeyManagementTest`, `TwoFactorStaffTest`, `TwoFactorCustomerTest`,
`RememberMeAuthenticationTest` → **88 tests, 574 assertions, 0 failures** (before this run's
three test additions), and the full suite afterwards (§17.14).

Password login (customer and staff), Remember Me, TOTP challenge and enrollment,
recovery-code paths, logout, session expiry, passkey login, passkey revocation and
customer/staff separation are all covered by those suites and unchanged by this run.

## 17.13 Responsive and UI acceptance — PASS for the states reached

- Staff panel and customer panel: no horizontal overflow at 375 px, 768 px and desktop
  (`scrollWidth` equals `clientWidth` at every width checked).
- Controls are labelled ("Rename …", "Remove …" accessible names, field labels, heading id
  referenced by the section's `aria-labelledby`).
- Success and failure states are explicit: "Passkey renamed.", "That passkey can no longer
  sign in to this account.", "No passkeys yet…", the authenticator-unavailable note, and the
  inline validation errors from the existing form helpers.
- No credential id, public key or user handle is shown in the UI; only the opaque `public_id`,
  a device label and timestamps.
- Light theme was inspected; Dark/System use the same design tokens and were not re-checked
  in this run.

## 17.14 Automated tests and build — results from this run

| Command | Result |
| --- | --- |
| `php -d memory_limit=1024M vendor/bin/phpunit tests/Feature/PasskeyRegistrationTest.php tests/Feature/PasskeyAuthenticationTest.php tests/Feature/PasskeyManagementTest.php tests/Feature/TwoFactorStaffTest.php tests/Feature/TwoFactorCustomerTest.php tests/Feature/RememberMeAuthenticationTest.php` | **OK — 88 tests, 574 assertions**, 0 failures |
| `php -d memory_limit=1024M vendor/bin/phpunit tests/Feature/Passkey*.php` (after the three test additions) | **51 tests, 311 assertions**, 0 failures |
| `php -d memory_limit=1024M vendor/bin/phpunit` (full backend suite) | **1451 tests, 8818 assertions, 0 failures, 8 skipped**, 2 min 14 s |
| `npm run lint` (frontend) | **0 errors**, 191 warnings (all pre-existing advisories) |
| `npx tsc -b` | **exit 0** |
| `npm run test:rbac` … `test:twofactor` (10 frontend suites) | **all exit 0** |
| `npm run build` (TypeScript + Vite production build) | **Pass** |

The 8 skipped tests are pre-existing (unrelated to passkeys) and were not skipped to obtain a
green result. The backend suite runs on in-memory SQLite; MySQL 8.4.13 was exercised only
through the running application (registration, listing, rename, revocation, audit writes),
not by the PHPUnit suite.

## 17.15 Findings, limitations and outstanding risks

**F1 — Rename does not require re-authentication.** Registering and revoking a passkey
require the password plus the existing second factor; renaming (a label change) does not.
Ownership is enforced, so this is not an ownership or session risk, but it is a deviation
from "every credential-management action requires re-authentication". Changing it would
alter the approved UX/policy, so it is reported rather than changed — owner decision.

**F2 — The staff enrollment screen provisions its setup key twice on mount** (development
build only, React StrictMode double-invoked effect). Two `enrollment/provision` calls were
observed in one mount, and the setup key displayed in the page did not match the key stored
server-side, so a code computed from the displayed key is rejected. This is the **existing
two-factor enrollment component**, not passkey code, and it does not affect production builds
(effects are not double-invoked) — but it makes browser-driven staff enrollment unreliable in
the dev preview. Out of scope for this passkey task; reported for a separate fix.

**F3 — Consumed challenges are retained.** `webauthn_challenges` rows are marked consumed and
expire logically, but nothing prunes them. Purely operational (table growth); the rows are
single-use and unusable after expiry.

**F4 — Hardware biometric acceptance is untested** (see §17.5). This is the blocking item for
full acceptance.

**F5 — The customer sign-up form's submit path was not exercised** because the public
registration route was rate-limited from the preview IP (§17.4). The endpoint itself was
verified directly.

Remaining risks: a user who loses every passkey depends on the existing password + TOTP /
recovery-code path (unchanged); synced passkeys cannot be located or verified by the server;
the application cannot know which biometric a device used and never claims one.

## 17.16 Git, database and deployment confirmation

- Branch `passwordless-biometric-auth`, HEAD `6250448d289526583902841a48d002f32e8c82d2`.
- This run changed **only** `backend/tests/Feature/PasskeyAuthenticationTest.php` and
  `backend/tests/Feature/PasskeyManagementTest.php`. No product, configuration or migration
  file was modified.
- No database outside the sandbox container was accessed; no migration was run; every fixture
  created for the run was deleted and the baseline re-verified.
- **No merge into `main`, no deployment to production, no history rewrite.**

## 17.17 Classification

### CONDITIONALLY READY

The implementation and every mandatory security control in §17.6–§17.10 pass, and the staff
(including Super Administrator) and customer browser workflows are verified — including
credential listing, rename, revocation with re-authentication, revoked-credential rejection
over live HTTP, and preservation of the staff MFA policy.

The classification is **not** READY FOR OWNER ACCEPTANCE because genuine hardware biometric
acceptance (Android fingerprint/face, iOS Face ID/Touch ID, Windows Hello, macOS Touch ID,
external security key) has **no supporting evidence** — no physical authenticator is attached
to this environment — and the owner has not waived it. Two non-blocking findings (F1, F2) and
one operational note (F3) are also outstanding.

To move to **READY FOR OWNER ACCEPTANCE**: perform §17.5 on real devices (register, sign out,
sign in with the passkey, confirm the session contract, revoke, confirm rejection), record the
device/OS/browser for each, and decide F1.

---

# 18. Final security remediation and acceptance pass

This section covers the remediation of finding **F1** (rename did not require re-authentication),
its regression coverage, the acceptance work that could be completed in this environment, and the
updated classification. The passkey system itself was not rebuilt, the WebAuthn library was not
replaced, no authentication policy was changed, and nothing was merged or deployed.

## 18.1 State found at the start of this pass

| Item | Actual state (verified, not assumed) |
| --- | --- |
| Branch | `passwordless-biometric-auth` |
| HEAD at start | `31b0904` — *Finalize and document biometric authentication and passkey implementation* |
| Working tree at start | **Clean.** The prior pass's work (two test files and this report) had already been committed in `31b0904`; there were no uncommitted or stashed changes to preserve |
| Passkey implementation present | Yes — service layer, routes, both controllers, customer/staff panels, migrations |
| Prior results present | Yes — §17 (staff/Super Administrator/customer browser acceptance, 1451 tests / 8818 assertions) |

No reset, clean, stash, history rewrite, force-push or branch switch was performed. No file was
overwritten; the two existing tests that encoded the old rename behaviour were **strengthened**, not
deleted, weakened or skipped.

## 18.2 The original renaming defect

**F1 — renaming a passkey succeeded with no proof of identity.** A signed-in session could change
the device label of any credential it owned with a single `PATCH`, without the password and without
the staff authenticator code. Registration (`POST .../options`) and revocation (`DELETE`) both
required re-authentication; rename did not.

## 18.3 Root cause

The requirement lived in one place only — `App\Services\WebAuthn\PasskeyService`:

| Operation | Re-authentication before this pass |
| --- | --- |
| `beginRegistration()` | `$this->reauthenticate($account, $request)` |
| `revoke()` | `$this->reauthenticate($account, $request)` |
| `revokeAll()` | `$this->reauthenticate($account, $request)` |
| **`rename()`** | **none** — it went straight to `ownedCredential()` and saved the label |

`PasskeySettingsController::update()` simply forwarded the label, so the gap was in the service
(the single authority for credential mutations), not only in the interface. Fixing the form alone
would have left the API open.

## 18.4 Backend enforcement added

`PasskeyService::rename()` now performs the existing re-authentication **first**:

```php
public function rename(Model $account, string $publicId, ?string $label, Request $request): WebAuthnCredential
{
    // A label change is still a credential-management action: it needs the
    // same password (+ second factor when enrolled) proof as revocation, and
    // it is verified against the session's own account, never a submitted id.
    $this->reauthenticate($account, $request);

    $credential = $this->ownedCredential($account, $publicId);
    ...
}
```

Properties of the enforcement:

| Requirement | How it is met |
| --- | --- |
| Customer rename requires customer re-authentication | `reauthenticate()` checks the **session account's** own password hash (`CompatiblePasswordHasher`) |
| Staff rename requires password **and** the existing second factor | `hasEnabledTwoFactor()` → TOTP (or recovery code) through the existing `TwoFactorService`; the mandatory staff MFA policy is untouched |
| Super Administrator keeps every requirement | Super Administrator is a staff account; no role bypass exists in the path |
| Backend-validated, not frontend-only | The service throws `ValidationException` (`422`) before any write; a direct API call cannot bypass it |
| Missing/incorrect password rejected | `password` is `required`; a wrong hash yields `password` → *"The password you entered is incorrect."* |
| Invalid or missing TOTP rejected for staff | Missing → `code` → *"Enter the current code from your authenticator app to continue."*; invalid → `code` → *"That authenticator or recovery code is not valid."* |
| Bound to the authenticated account | The account is `$request->user()`; the password/TOTP are checked against that account only |
| Bound to the requested operation | The proof is verified inline for the request that performs the change; no session-wide re-authentication window exists to inherit, expire or replay |
| Only the owner's credential is affected | `ownedCredential()` scopes by `$account->passkeys()` and returns `404` for anything else — even after a valid proof by the other account |
| Public key, ownership and sign-in ability preserved | Only `label` is written; `credential_record`, `authenticatable_*`, `signature_counter` and `revoked_at` are untouched |
| Recorded in the existing audit stream | `webauthn_credential_renamed` with `{credential, label}`, plus `webauthn_reauthentication_succeeded` / `..._failed` from the shared helper |
| No second password system | The existing `reauthenticate()` and `TwoFactorService` are reused unchanged |
| No MFA weakening | `staff_passkey_satisfies_mfa` / `customer_passkey_satisfies_mfa` and the mandatory staff enrollment are untouched |

One small addition, to satisfy the duplicate-request requirement: an identical repeat of the same
label is a **no-op** — it still requires the proof, but writes no label change and no second audit
event.

## 18.5 Frontend changes

`frontend/src/components/account/PasskeySecurityPanel.tsx` (the single panel used by the customer
account page and the staff/Super Administrator profile page):

- The rename form now explains the requirement: *"Confirm your identity to rename this passkey.
  Renaming changes the label only — the passkey keeps working."*
- It collects **Current password** and, when the account has a second factor
  (`second_factor_required` from the API, staff default), **Authenticator code**.
- Field-level validation messages appear under the field that failed, for both client-side rules and
  the server's `422` (`passkeyFieldErrors()` maps `password` / `code` / `recovery_code`).
- A duplicate submit is impossible: the handler returns early while busy and the button is disabled
  ("Saving…").
- Success (`Passkey renamed.`) and failure messages are shown in the existing notice/alert styles.
- No new design tokens: `sd-field`, `sd-input`, `sd-btn`, `--color-danger` are reused, so Light, Dark
  and System themes and the responsive layout are unchanged.

New pure module `frontend/src/lib/passkeyReauthentication.ts` holds the shared field rules
(`buildPasskeyReauthentication`, `passkeyFieldErrors`) so the form and the unit tests share one
implementation. No secret or authenticator code is logged anywhere.

## 18.6 Regression tests added

**Backend** — `backend/tests/Feature/PasskeyManagementTest.php` (12 new tests; the two existing
rename tests were strengthened to send the proof):

| # | Test |
| --- | --- |
| 1 | `test_renaming_without_re_authentication_is_rejected` (422 `password`, label unchanged, no rename event) |
| 2 | `test_a_passkey_can_be_renamed_after_re_authentication` (was `test_a_passkey_can_be_renamed`, now with the password) |
| 3 | `test_renaming_with_an_incorrect_password_is_rejected` |
| 4 | `test_staff_renaming_requires_the_existing_second_factor` (missing **and** invalid code) |
| 5 | `test_staff_renaming_with_password_and_code_succeeds` |
| 6 | `test_a_super_administrator_rename_still_requires_the_second_factor` |
| 7 | `test_re_authentication_is_bound_to_the_request_and_is_not_carried_over` |
| 8 | `test_a_staff_member_cannot_rename_another_staff_members_credential` (404) |
| 9 | `test_staff_credentials_cannot_be_renamed_through_the_customer_endpoints` (404) |
| 10 | `test_customer_credentials_cannot_be_renamed_through_the_staff_endpoints` (403 / 404) |
| 11 | `test_a_renamed_passkey_keeps_its_identity_and_still_authenticates` (record identical, sign-in succeeds) |
| 12 | `test_renaming_is_written_to_the_existing_security_stream` + `test_a_repeated_identical_rename_is_idempotent_and_writes_one_event` |

The existing cross-account test (`test_another_account_cannot_see_or_revoke_the_credential`) now also
proves its own identity before the rename attempt, so the `404` is an ownership result rather than an
earlier validation stop.

**Frontend** — `frontend/tests/passkeys.test.mjs` (new `npm run test:passkeys`, 6 tests): password
required, customer payload, staff code required, code normalisation, both fields reported at once,
server rejection mapped back to its field.

## 18.7 Customer acceptance

Environment: the running preview stack (nginx → Laravel API + Vite dev server), MySQL 8.4.11 inside
the compose project, mobile viewport 686 px (the viewport in use).

| Step | Result |
| --- | --- |
| Dedicated disposable customer | Created through the application's own model/service (`preview.rename.fixture@example.test`) |
| Sign in through the real customer login page | **PASS** — `/account/login` → `/account` |
| Open the passkey panel | **PASS** — panel listed one credential ("Preview Phone") |
| Re-authentication required for rename | **PASS** — the form asked for the current password (no authenticator field: this customer has no second factor, as designed) |
| Empty submit | **PASS** — *"Enter your current password."* shown under the field, no request sent |
| Wrong password | **PASS** — `PATCH` → **422**, *"The password you entered is incorrect."* shown inside the rename form, label unchanged |
| Correct password | **PASS** — `PATCH` → **200**, *"Passkey renamed."*, label persisted as *"Renamed Preview Phone"*, `credential_record` (public key) unchanged, credential not revoked |
| Audit trail | **PASS** — exactly **1** `webauthn_credential_renamed`, 1 `webauthn_reauthentication_failed`, 2 `webauthn_reauthentication_succeeded` for the fixture |
| Register a passkey with a real authenticator in the browser | **NOT VERIFIED** — the preview browser exposes no platform authenticator or virtual authenticator; the fixture credential was created through the application's registration service so the **rename UI** could be exercised |
| Revoke, then confirm the revoked credential cannot authenticate | **Automated-test verified this run** (`test_a_single_passkey_can_be_revoked_and_no_longer_authenticates`, `test_every_passkey_can_be_revoked_at_once`); not repeated in the browser this pass |

All fixtures were deleted afterwards: the customer row, its credential, challenges, security events
and tokens are gone (`remaining_customers=0`). This is a browser verification of the **rename**
flow only; it is not presented as a browser passkey-registration test.

## 18.8 Staff acceptance

| Check | Status |
| --- | --- |
| Staff rename without re-authentication rejected | Automated-test verified (422 `password`) |
| Staff rename with password but no authenticator code rejected | Automated-test verified (422 `code`) |
| Staff rename with an invalid code rejected | Automated-test verified (422 `code`) |
| Staff rename with password + valid code succeeds | Automated-test verified (200, label persisted) |
| Staff passkey panel, rename and revocation in the browser | Verified in the previous pass (§17.2); not re-run in the browser this pass — this pass changed only the rename form's fields and the service guard |
| Mandatory staff TOTP on passkey sign-in | Unchanged and still covered (`test_a_staff_member_signs_in_with_a_passkey_and_then_completes_the_existing_second_factor`) |

## 18.9 Super Administrator acceptance

| Check | Status |
| --- | --- |
| Super Administrator rename still requires the second factor | Automated-test verified (`test_a_super_administrator_rename_still_requires_the_second_factor`) |
| Super Administrator passkey sign-in is not weaker than the staff policy | Unchanged and still covered (`test_a_super_administrator_passkey_login_is_not_weaker_than_the_staff_policy`) |
| Super Administrator browser acceptance | Verified in the previous pass (§17.3); not re-run this pass |

## 18.10 Genuine hardware biometric acceptance — NOT VERIFIED

No physical authenticator of any kind is attached to this environment: no Android or iOS device, no
Windows or macOS machine with a platform authenticator, no USB/NFC security key, and the automation
browser exposes no virtual authenticator. Therefore **no platform was tested**:

| Platform | Required test | Result |
| --- | --- | --- |
| Android (Chrome, fingerprint / face) | register, native prompt, local auth, sign out, passkey sign-in, session, logout, revoke | **NOT VERIFIED** |
| iPhone / iPad (Safari, Face ID / Touch ID) | same | **NOT VERIFIED** |
| Windows (Windows Hello) | same | **NOT VERIFIED** |
| macOS (Safari / Touch ID) | same | **NOT VERIFIED** |
| External security key (USB/NFC) | registration and authentication | **NOT VERIFIED** |

No device model, OS version, browser version, authenticator type, registration or authentication
result can be recorded, because no ceremony was performed on real hardware. No biometric success is
claimed anywhere in this report: the software authenticator used by the test suite proves
cryptographic correctness only, and a native browser prompt (which this environment cannot show)
would still not be proof of a biometric.

## 18.11 Security regression — results

| Suite / area | Result |
| --- | --- |
| `tests/Feature/PasskeyManagementTest.php` + `tests/Feature/PasskeyAuthenticationTest.php` | **48 tests, 326 assertions, 0 failures** |
| Full backend suite (`vendor/bin/phpunit`) | **1463 tests, 8904 assertions, 0 failures, 8 skipped** (2 min 18.7 s) |
| Password login, staff TOTP, recovery codes, Remember Me, session expiry, guard separation | All covered by the full suite above and passing |
| Cross-account ownership, unauthorized credential operations | Covered by the new tests (8, 9, 10) and the existing cross-account tests |
| Revoked credential rejected | Covered (`test_a_single_passkey_can_be_revoked_and_no_longer_authenticates`) |
| Re-authentication cannot be bypassed through a direct API call | Covered — the guard is in the service, and tests 1/4/7 call the endpoint directly |
| No private keys or biometric data stored | Unchanged — only the public credential record and metadata are stored |

## 18.12 Updated backend test counts

| Metric | Baseline (§17.14) | After this pass |
| --- | --- | --- |
| Tests | 1451 | **1463** (+12) |
| Assertions | 8818 | **8904** (+86) |
| Failures | 0 | **0** |
| Skipped | 8 (pre-existing) | **8 (the same pre-existing skips)** |

The suite runs on in-memory SQLite. MySQL 8.4.11 was exercised only through the running application
(the browser acceptance above), not by PHPUnit.

## 18.13 Frontend tests, TypeScript, lint and build

| Command | Result |
| --- | --- |
| `npm run test:passkeys` | **6 tests, 6 pass, 0 fail** |
| `npm run test:twofactor` | **5 tests, 5 pass, 0 fail** |
| `npx tsc -b` | **exit 0** |
| `npm run lint` (`oxlint`) | **0 errors, 191 warnings** — the same pre-existing advisories as §17.14; the changed files add no warning (`oxlint` on the panel + new module: 1 pre-existing warning, 0 errors) |
| `npm run build` (`tsc -b` + Vite + postbuild) | **Pass** — built in 1.28 s, SPA `.htaccess` written |

## 18.14 The 2FA enrollment anomaly (F2) — status

**Reconfirmed, not fixed** (out of this task's authorization).

- **Location:** `frontend/src/components/auth/TwoFactorEnrollmentPanel.tsx` — `useEffect(() => { void
  provision(); }, [provision])` has no "already started" guard, so React StrictMode's double-invoked
  effect in a development build issues **two** `POST /auth/2fa/enrollment/provision` calls per mount.
- **Backend behaviour (probe, in-memory SQLite):** `TwoFactorService::beginEnrollment()` generates a
  **new random secret on every call** and overwrites the stored one. Two calls produced two different
  secrets with the **second** stored (`{"first_differs_from_second":true,"stored_equals_second":true,
  "stored_equals_first":false}`). Whichever response the component renders last is not necessarily the
  secret stored last, which is how a displayed setup key can differ from the server's — the same
  symptom §17.15/F2 reported.
- **Production vs development:** StrictMode double-invokes effects only in development builds, so the
  double provisioning is a development/preview artifact. The rotating-secret behaviour itself is
  environment-independent.
- **Existing staff MFA enrollment:** affected only in the development/preview flow (a spurious
  *"Two-factor authentication is already enabled"* banner and, in the race, a mismatched key).
  Enforcement itself is intact: an unenrolled staff account still cannot reach the console.
- **Not changed.** Fixing it means changing the existing 2FA enrollment component/flow (for example a
  start-once guard, or reusing a pending secret instead of rotating it). That is outside the
  authorized scope and needs separate authorization.

## 18.15 Remaining limitations

1. Genuine biometric hardware acceptance has not been performed on any platform (§18.10).
2. A full passkey ceremony cannot be driven in this preview browser (no authenticator, virtual or
   physical); registration was verified by automated tests and by the service layer, not by a browser
   ceremony.
3. The customer browser acceptance above covers the rename flow; it does not repeat passkey
   registration, sign-in and revocation in the browser (those were verified in the previous pass for
   staff and are automated-test verified for customers).
4. Consumed `webauthn_challenges` rows are still not pruned (F3, operational only).

## 18.16 Outstanding risks

- **F6 (new, pre-existing 2FA behaviour, reported only):** `TwoFactorService::verifyTotp()` passes
  `last_used_counter` (stored as `1` — a boolean-ish return from the library) as the library's
  "older timestamp", so a code accepted once is **accepted again within its validity window**. A probe
  confirmed `first=true second=true` for the same code, and the passkey rename endpoint accepted a
  replayed code in an early version of the new test. This is not a passkey defect: it is the existing
  shared TOTP verifier used by login and by passkey re-authentication. It does not allow a
  re-authentication bypass (a password is still required, and a proof from an earlier request is not
  carried over), but it does mean a code is not single-use. **Not changed** — it is the existing 2FA
  architecture and needs separate authorization.
- F2 above (development-only enrollment flow).
- Lost-device recovery still depends on the unchanged password + TOTP / recovery-code path.
- Synced passkeys cannot be located or verified by the server, and the application cannot know which
  biometric a device used (it never claims one).

## 18.17 Git state for this pass

- Branch: `passwordless-biometric-auth`.
- HEAD at the start of the pass: `31b0904` (clean tree). This pass adds one commit on top of it.
- Files changed by this pass:
  - `backend/app/Services/WebAuthn/PasskeyService.php` (rename enforcement + idempotent repeat)
  - `backend/tests/Feature/PasskeyManagementTest.php` (12 new tests, 2 strengthened)
  - `frontend/src/components/account/PasskeySecurityPanel.tsx` (rename form)
  - `frontend/src/lib/passkeyReauthentication.ts` (new, pure field rules)
  - `frontend/tests/passkeys.test.mjs` (new)
  - `frontend/package.json` (`test:passkeys` script)
  - this report
- No reset, clean, stash, rebase, amend, force-push or branch switch. No merge into `main`.

## 18.18 Database safety

- Automated tests ran with `RefreshDatabase` on **in-memory SQLite** (`DB_DATABASE=:memory:`);
  `Tests\TestCase` refuses to run against any protected database name, including
  `special_delicacies_db` and `erm_db`, and refuses any non-disposable MySQL database.
- The browser acceptance wrote only through the running application to the **sandbox compose MySQL
  instance** (the isolated preview environment). No host, ServBay, staging or production MySQL was
  contacted, and no migration, seed or `migrate:fresh` was run against any database.
- Every fixture created for the browser checks was deleted at the end of the pass (customer,
  credential, challenges, security events, tokens, staff account) and the absence was verified
  (`remaining_customers=0`, `preview_rows_left=0`).

## 18.19 No merge, push or deployment

- No merge into `main`, no pull request, no deployment, no production change, no history rewrite.
- The platform commits the working branch automatically at the end of a turn; that is the only
  publication of these changes and it stays on `passwordless-biometric-auth`.

## 18.20 Evidence classification

| Status | Items |
| --- | --- |
| **Implemented** | Backend rename guard, idempotent repeat, frontend rename form with field-level errors, pure helper module, regression tests, this report |
| **Automated-test verified** | Every rename re-authentication case (1–17 of the task list, including Super Administrator, cross-account, cross-guard, audit event, idempotency), revoked-credential rejection, passkey registration/authentication suites, full backend suite, frontend unit tests |
| **API verified** | Rename `422`/`200` responses with and without the proof, audit rows written |
| **Browser verified** | Customer rename: re-authentication fields, client-side field error, `422` mapped to the password field, successful rename with persisted label and intact public key (desktop-width layout, mobile 686 px viewport in use) |
| **Genuine hardware verified** | Nothing — no platform tested |
| **Not verified** | Android, iOS, Windows Hello, macOS Touch ID, external security keys; browser passkey registration/sign-in ceremony in this environment; staff/Super Administrator rename in the browser this pass (verified in §17.2/§17.3) |

## 18.21 Classification

### CONDITIONALLY READY

The rename re-authentication defect is fixed at the backend service (the single authority for
credential mutations), covered by 12 focused regression tests and 6 frontend tests, and re-verified
in the browser for a customer. Staff and Super Administrator MFA requirements are unchanged and
covered. The full backend suite (1463 tests, 8904 assertions) and the frontend type-check, lint and
production build pass.

It is **not** READY FOR OWNER ACCEPTANCE because genuine biometric hardware acceptance (§18.10) has
no supporting evidence on any platform and the owner has not waived it. Two non-blocking items remain
open: F2 (development-only 2FA enrollment flow) and F6 (pre-existing TOTP replay window in the shared
verifier) — both reported, neither changed without authorization. To move to READY: perform §18.10 on
real devices and record the device/OS/browser for each, and decide on F2 and F6.
