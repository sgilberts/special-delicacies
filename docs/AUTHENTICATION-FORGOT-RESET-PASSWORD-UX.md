# Forgotten password: PIN journey

Customer and staff recovery share one interface and stay separate on the server: different routes, tables and tokens.

## Steps

| Step | Customer page | Staff page | Endpoint (customer / staff) |
| --- | --- | --- | --- |
| Request a PIN | `/account/password/forgot` | `/admin/password/forgot` | `POST /customers/password/forgot` / `/auth/password/forgot` (`/phone/forgot` for SMS) |
| Enter the PIN | `/account/password/verify` | `/admin/password/verify` | `POST /customers/password/pin/verify` / `/auth/password/pin/verify` |
| New password | `/account/password/reset` | `/admin/password/reset` | `POST /customers/password/reset` / `/auth/password/reset` |

All endpoints are under `/api/v1`. The older `email-code/reset` and `phone/reset` endpoints and the link in the email still work.

## Server rules

- A correct PIN is exchanged for a random 64-character token valid for 10 minutes (`RESET_TRANSACTION_MINUTES`). Only its hash is stored. The PIN and the emailed link stop working at that moment.
- The reset endpoint requires that token, so a browser claiming "the PIN was verified" is not enough. The token works once.
- Five wrong PINs close the request. Wrong, expired, reused and unknown-account attempts all return the same error.
- PIN lifetime comes from the existing `recovery_otp_expiry_minutes` setting (default 15, limited to 1–60).
- Requests per address (`PasswordRecoveryLimiter`): one per 60 seconds, 5 per hour, 10 per day. Known and unknown addresses are limited and answered identically, and the email is sent after the response, so timing does not reveal an account.
- A new PIN cancels the previous one.
- If no mailer is configured, the request returns `503 recovery_unavailable` for every address instead of claiming a message was sent.
- A reset signs out every session and forgets trusted browsers. Staff must still pass two-factor authentication.
- Password policy is unchanged: 10 characters or more, confirmed.

## Countdown

The request returns `expires_in` and `resend_in` in seconds. The page turns them into deadlines using the browser's clock at that moment, so a wrong device clock does not matter. Deadlines are kept in `sessionStorage`, so a refresh continues the same countdown. The PIN itself is never stored, logged or put in an address. A link token is removed from the address bar as soon as the page opens.

At zero the boxes and the Verify button are disabled. The server checks expiry again regardless.

## Code

`AccountSecurityService::verifyRecoveryPin`, `PasswordRecoveryController`, `PasswordRecoveryLimiter`; `PasswordRecoveryPage.tsx`, `components/auth/recovery/*`, `lib/passwordRecovery.ts`, `hooks/useCountdown.ts`.

## Tests

`PasswordRecoveryPinTest`, `tests/password-recovery.test.mjs`.

## Limits

- The countdown starts when the response arrives, so it can run ahead of or behind the server by the network delay.
- SMS delivery was tested with a stand-in, not a real provider.
