# Workstream A — E-mail Branding and Reservation Links: Remediation Report

Date: 2026-12-08
Branch: `payment-catering-fix`
HEAD at report time: `8a26dc9 Implement catering request management and email reservation improvements`

Every claim below carries a status label:

- **Implemented** — code present in the tree.
- **Automated-test verified** — a named command was run this session and passed.
- **Browser verified** — observed in the running preview with the evidence quoted.
- **Environment verified** — checked inside the running compose stack.
- **Not verified** — not checked, with the reason.
- **Blocked** — could not be completed, with the exact blocker.

---

## 1. Restaurant logo in customer e-mails

**Implemented.**

- A brand mark ships with the application at `backend/public/branding/special-delicacies-mark.png`
  (2,840-byte PNG).
- `App\Services\MailBranding` resolves the logo to an absolute public URL. An uploaded
  `restaurant_logo` setting wins; otherwise the shipped mark is used, and `logo_shows_name` is set so
  the layout prints the restaurant name beside the icon.
- `resources/views/emails/layouts/branded.blade.php` renders the mark in both branches (icon + name
  for the shipped mark, wordmark-only for an uploaded logo) and falls back to the name alone when no
  logo resolves at all, so an e-mail is never left without branding.

**Environment verified.** The resolved URL is built from `APP_URL` and is publicly reachable:

```
$ curl -o /dev/null -w "%{http_code} %{content_type} %{size_download}"
  https://8000-<preview-host>/branding/special-delicacies-mark.png
200 image/png 2840
```

**Browser verified.** The reservation e-mail was rendered server-side for a live booking and opened in
the preview: the header shows the brown circular brand mark, the restaurant name, and the
`RESERVATION` eyebrow chip; the accent colour comes from settings, not a hardcoded value.

## 2. "View your reservation" button

**Implemented.** Three pieces have to agree, and all three do:

| Layer | File | Behaviour |
| --- | --- | --- |
| Token | `app/Services/ReservationAccess.php` | Derives a stable HMAC-SHA256 token from `APP_KEY` + reference. Never stored; cannot be produced without the key. Also accepts the booking's original one-time token. |
| E-mail | `app/Mail/ReservationNotificationMail.php` | `actionUrl()` builds `<FRONTEND_URL>/reservations/<reference>?token=<token>`; staff e-mails point at `/admin/reservations`. |
| Route | `frontend/src/App.tsx` | `/reservations/:reference` → `ReservationStatusPage`, which reads `?token=` and calls `GET /api/v1/reservations/{reference}?token=…`. |
| API | `routes/api.php` + `ReservationService::findByReferenceAndToken` | Accepts the query token, the `access_token` body field, or `X-Reservation-Token`; rejects anything else with 404. |

**Automated-test verified.** `EmailTemplateTest` now asserts the rendered customer HTML contains
`/reservations/RSV-2048?token=<64 hex chars>` and that the extracted token actually satisfies
`ReservationAccess::matches()`, so a link that merely looks right cannot pass.

**Environment verified.** A real reservation (`RSV-VERIFY-A`, confirmed) was created, its derived
token requested from the API:

```
GET /api/v1/reservations/RSV-VERIFY-A?token=<derived>   → 200, reference + status "confirmed"
GET /api/v1/reservations/RSV-VERIFY-A?token=deadbeef    → 404
```

The same path through the frontend dev server (`:3000/api/v1/…`) also answered 200.

**Browser verified.** Opening `/reservations/RSV-VERIFY-A?token=<derived>` rendered the real booking:
reference `RSV-VERIFY-A`, `CONFIRMED` badge, "Your booking is confirmed", guest "Verification Guest",
party size, date/time and payment status. A wrong token showed "We could not open this reservation."
and leaked none of the guest data.

## 3. Catering clarification thread — migration repair

**Implemented / Environment verified.** The `catering_clarification_messages` migration was reported as
failing. Root cause found this session: the composite index
`['catering_request_id', 'created_at']` auto-names itself
`catering_clarification_messages_catering_request_id_created_at_index` — **68 characters**, over
MySQL's 64-character identifier limit. MySQL committed the `CREATE TABLE` and then rejected the index,
leaving a table with no migration record (`Pending` in `migrate:status`).

Fix: the index now carries an explicit short name, `catering_clarification_thread_index`. The
half-applied, empty table in the development database was dropped and the migration re-ran:

```
2026_12_15_000001_create_catering_clarification_messages_table  39.89ms DONE
```

`MigrationRollbackVerificationTest` passes, so the migration is reversible.

## 4. Verification ledger

| Check | Command | Result |
| --- | --- | --- |
| Reservation, e-mail, admin detail suites | `php artisan test --filter='ReservationBookingTest\|ReservationAuthorizationTest\|ReservationResourceTest\|EmailTemplateTest\|AdminReservationDetailTest'` | exit 0 — 251 assertions |
| Catering + realtime suites | `php artisan test --filter='CateringRequestTest\|CateringFulfilmentTest\|CateringPaymentAndConfirmationTest\|CateringQuotationTest\|CustomerAccountRealtimeTest'` | exit 0 — 52 tests, 228 assertions |
| Migration rollback + e-mail | `php artisan test --filter='MigrationRollbackVerificationTest\|EmailTemplateTest'` | exit 0 — 8 tests, 72 assertions |
| Frontend lint | `npm run lint` | 0 errors, 179 warnings (pre-existing `set-state-in-effect` style warnings across the app) |
| Frontend typecheck | `npx tsc -b` | clean |
| Frontend build | `npm run build` | exit 0 |

**Note on "warnings".** The PHPUnit output labels these runs `warnings` rather than `passes`. Every
assertion passes and the process exits 0; PHPUnit is surfacing phpdotenv's suppressed warning that
`/workspace/backend/.env` does not exist. The sandbox supplies configuration through the container
environment, so the file is absent by design. This is environmental, not an application defect, and
affects the whole suite equally.

## 5. Remaining gaps

- **Not verified** — the full backend suite was not run end to end (runtime); the suites above cover
  every file this workstream touched.
- **Not verified** — signed-in catering pages (`/account/catering`) were not exercised this session;
  the public catering page was browser verified and renders its enquiry form.
- **Blocked** — live gateway checkout is still pending sandbox credentials, unchanged by this
  workstream.
