# PR #58 — Branding, Smart Loader, Stitch E-mail: Final Report

Date: 2026-12-04
Author: Base44 engineering session (continuation of PR #58)

Every claim below carries a status label:

- **Implemented** — code present in the tree.
- **Automated-test verified** — a named command was run this session and passed.
- **Browser verified** — observed in the running preview with the evidence quoted.
- **Environment verified** — checked inside the running compose stack.
- **Not verified** — not checked, with the reason.
- **Blocked** — could not be completed, with the exact blocker.

---

## 1. Branch and HEAD

| Item | Value |
| --- | --- |
| Session branch | `school-weekly-menus` (the branch this sandbox was checked out on) |
| PR #58 | **Merged** into `main` on 2026-12-04T20:05:28Z (head branch `final-oversight-check`, head commit `85f3b70`) |
| PR #58 head content | `85f3b70 Implement shared branded email system and optimized loading states` |
| `main` HEAD after the merge | `3b6cca9 Merge pull request #58 from sgilberts/final-oversight-check` |
| Sandbox HEAD before this session | `445ffa1` — **105 commits behind `main`**, containing none of the PR #58 work |
| Sandbox HEAD now | `3b6cca9` |

**Finding (important):** when this session started, the sandbox checkout did not contain any of the
branding, loader or Stitch e-mail code described as "already implemented": there was no
`backend/app/Services/MailBranding.php`, no `frontend/src/components/ui/BrandedLoader.tsx`, no
`resources/views/emails/layouts/branded.blade.php`, and `git log --all` had no PR #58 commit.
PR #58 was already merged on GitHub, so its code lives on `main`.

**Action taken:** the session branch was fast-forwarded to `origin/main` (`git merge --ff-only origin/main`).
It had **0 commits of its own** (105 behind, 0 ahead), so no work was discarded and no history was
rewritten. Nothing was rebased, reset, stashed, squashed or force-pushed; PR #58 was **not** merged by
this session (it had already been merged by the owner), and **no deployment** occurred.

## 2. Environment issue — root cause

**Environment verified.** Three mechanisms combined to make the API ignore its database configuration:

1. **PHP CLI `variables_order` omits `E` by default.** `$_ENV` is therefore empty, so `env('DB_*')`
   saw nothing from the process environment.
2. **`php artisan serve` spawns a child `php -S` process** and forwards only Laravel's
   `$passthroughVariables` allowlist (`APP_ENV`, `PATH`, …), setting every other inherited variable to
   `false`. `DB_*`, `APP_URL` and `CORS_ALLOWED_ORIGINS` never reached the served process.
3. **A gitignored `backend/.env` still carried the repository default** `DB_CONNECTION=sqlite`, so
   Laravel silently resolved SQLite and every API request answered 500
   (`Database file at path …/database/database.sqlite does not exist`).

Changing `.env` alone could not fix this: the served process never read it for those keys, and the
allowlist stripped the values that should have won.

## 3. Database configuration fix

**Environment verified** — the published environment revision (`bb52471 Update environment configuration`)
already contained both required halves of the fix:

- `Dockerfile.backend` writes `variables_order = "EGPCS"`, so `$_ENV` is populated from the process
  environment in CLI and in the served child process.
- The `api` service runs `php artisan serve … --no-reload`, which forwards all of `$_ENV` instead of the
  allowlist.

Verified in the running `api` container (read-only, prints no credential):

```
config: mysql|mysql|db|special_delicacies_preview_db
information_schema tables in that schema: 169
GET /api/v1/content → 200
```

This session additionally hardened the environment (published, see §4):

- the preview database is now a **distinctly named disposable** database (`special_delicacies_preview_db`),
  so a preview can never be mistaken for, or pointed at, a project database;
- `backend-setup` provisions that database and its grants when the MySQL volume predates the rename, so a
  cold start is reproducible on a fresh **and** an existing volume;
- `backend-setup` also aligns the gitignored `backend/.env` `DB_*` lines with the resolved preview
  configuration, so artisan commands cannot silently resolve SQLite from a stale checkout;
- only the one-shot `backend-setup` service receives `DB_ROOT_PASSWORD`;
- `queue` gained a healthcheck that boots the framework and proves the queue store answers
  (`queue:monitor`); the container's PID 1 is the worker itself, so a dead worker is a dead container.

## 4. Environment publication result

**Published — validation pending.** `configure_environment` accepted the revision
(`docker-compose.base44.yml`) with `expected_commit` `bb52471e2bcc4ff893dd40c48ff4cd62944404d5` and
answered:

> Configuration draft queued for validation against this app's Main code in a separate sandbox.
> It is not published yet.

Validation runs against Main in a separate sandbox; this app's preview promotion waits for Main to be
idle, so the outcome is **not** reported as complete here.

**Defect found and corrected during this session:** the first draft's `queue` healthcheck used
`pgrep -f 'artisan queue:work'`, and `pgrep` is not installed in the `php:8.4-cli` image — the running
container reported `unhealthy` with `/bin/sh: 1: pgrep: not found`. The probe was corrected to
`php artisan queue:monitor database:default --max=5000`, which boots the framework and reads the queue
store (the container's PID 1 *is* the worker, so a dead worker means a dead container), and a corrected
draft was queued. In this sandbox the queue now reports **healthy** with that probe.

Two supporting files were prepared and exercised locally in this sandbox but are **not** yet in the
published revision: `backend-setup.sh` (database provisioning + `.env` alignment) and `SETUP-NOTES.md`
(the documentation of the isolation and the restart/reset procedure). They must be published in a
follow-up revision once validation of this one completes. This does not affect the running stack: this
sandbox's setup run already used both, and the published compose is self-sufficient on a fresh volume
because MySQL creates `MYSQL_DATABASE` on initialisation.

## 5. Database safety

- **No protected database was contacted.** `special_delicacies_db` and `erm_db` as *protected instances*
  are unreachable from this sandbox: the stack's MySQL is its own container with no published port and no
  external credentials.
- **Disclosure:** early in the session, before the preview database was renamed, two **read-only** queries
  were run against the *sandbox-local* container database that carried the old name
  (`SELECT` of `restaurant_settings`, and a `SHOW DATABASES`). They were used to look for a leftover logo
  row and returned none. No protected instance was involved, and no write of any kind was made to it.
- **Active connection verified before writes:** `mysql | db | special_delicacies_preview_db`, 169 tables.
- The preview database is disposable and isolated; migrations and the seed ran only against it.
- The backend test suite forces `DB_CONNECTION=sqlite` / `DB_DATABASE=:memory:` through `phpunit.xml`
  (`<server … force="true"/>`), so tests never touch the preview database either.

## 6. Temporary test logo restoration

**Nothing to restore — no temporary logo exists.** Verified three ways:

| Check | Result |
| --- | --- |
| `restaurant_settings` rows in the preview database | 11 rows; **no** `restaurant_logo`, no `favicon_url`, no branding group |
| Same check in the previous sandbox database (read-only) | no logo/favicon rows |
| Repository: `git ls-files \| grep -i logo`; search for `temp-logo` / `test-logo` | no logo asset, no temporary reference |
| `GET /api/v1/content` | `restaurant_logo: null`, `favicon_url: null`, `theme_accent: null` |

The authoritative branding source is `RestaurantSetting.restaurant_logo`; it is empty, so the app
correctly renders its neutral fallback. No logo was invented, guessed or written. The prior legitimate
value was "not configured", and that is the state left in place.

## 7. Branding consistency

**Browser verified** (fresh preview loads; no logo configured, so every surface renders the fallback):

| Surface | Evidence |
| --- | --- |
| Public homepage | hero heading "Special Delicacies", brand mark in header, no `.sd-loader` after hand-over |
| Branded loader | shows the brand tile/placeholder while `brandingResolved` is false — never a default mark (source-verified: `BrandedLoader.tsx`) |
| Customer sign-in `/account/login` | "Welcome back", brand name, single favicon link |
| Customer registration `/account/register` | "Create Guest Account", brand name |
| Customer password recovery `/account/password/forgot` | "Reset your password", brand name, screenshot captured |
| Staff sign-in `/admin/login` | "Staff & Operations Portal", brand name, screenshot captured |
| Staff password recovery `/admin/password/forgot` | "Reset your password", brand name |
| Admin branding source | `GET /api/v1/admin/content` (seeded staff token): `name=Special Delicacies`, `logo=null`, `favicon=null`, `accent=null`, `version=null` |
| E-mail header | falls back to the brand name when no logo is configured (rendered, see §12) |

**Not verified — signed-in admin chrome** (sidebar logo, admin header logo, branding panel, order
oversight screen). Reason: the staff session is stored in `sessionStorage`
(`special_delicacies_token`) and signing in through the app's own form performs a **full document
reload**. The verification browser starts each call from a fresh context that replays the owner's
( signed-out) preview session, so a signed-in state cannot be carried across the reload. The data those
screens consume **was** verified through the authenticated API, and the same login surface itself was
browser verified. To finish this by hand: sign in at `/admin/login` in your own preview and open
**Settings → Branding** and **Orders**.

No default-logo flash was observed on any public surface: the branding cache is hydrated before the first
React paint (`useRestaurantContent` seeds from `sd.branding.v1`), and with nothing configured the fallback
is what renders from the first frame.

## 8. Favicon behaviour

**Browser verified.**

- Exactly **one** `link[rel~="icon"]` on every page checked; `href="/favicon.svg"` (the versioned shipped
  icon) when no branding icon is configured.
- `applyFavicon()` removes any competing icon link before inserting the authoritative one, and appends
  `?v=<branding_version>`, so a replaced favicon is re-fetched instead of served stale.
- The inline bootstrap in `index.html` applies the cached favicon **before** the bundle runs, so a
  configured icon is never preceded by the shipped one.
- A configured favicon (or, absent one, the logo) becomes the icon source
  (`faviconSource = favicon_url || restaurant_logo`). **Not exercised with a real uploaded icon** — no
  icon is configured; the cache-busting path was verified by reading the implementation and its unit
  coverage, not by uploading one.

## 9. Smart loader — completion criteria

| Criterion | Status | Evidence |
| --- | --- | --- |
| Full-screen loader only on the first document entry | Browser verified | `initialEntry.ts` flips after the first route is prepared; SPA navigation showed no `.sd-loader` |
| Waits for the destination code chunk | Implemented | `prepareRoute` awaits `preloadRouteAsync(pathname)` |
| Waits for critical data | Browser verified | initial entry on `/reservations` issued `/reservations/config` **once**, then rendered the form |
| Waits for the first visible image | Implemented | `ROUTE_IMAGES["/"]` preloads the first hero/gallery image; `preloadImage` resolves on error too |
| Optional work never keeps the loader up | Implemented + verified | 9 s `PREPARE_TIMEOUT_MS` race; failed requests are swallowed; the loader was gone and the page usable on every route checked |
| Slow start offers a retry | Implemented (source-verified) | `slow` after 6 s shows "Retry now"; the retry resets preparation and re-runs it. **Not browser verified** — no state was slow enough to trigger it |
| Reduced motion supported | Source verified | `@media (prefers-reduced-motion: reduce)` blocks in `index.css` cover the loader's animation. Not emulated in the browser |
| Ordinary SPA navigation keeps quiet feedback | Browser verified | `/` → `/reservations`: no full-screen cover, no `.sd-loader` in the DOM |

## 10. Route preparation and data handoff

**Browser verified.** A real first document entry on a prepared route (loaded in a same-origin frame so
the automation script survives) produced:

```
GET /api/v1/content               ×1
GET /api/v1/reservations/config   ×1   ← prepared by the loader, consumed by the page
form present: true, loader gone: true
```

The registry (`routePreparation.ts`) prepares `/reservations` (`/reservations/config`), `/account`
(`/customer/profile`, `/customer/orders`), `/admin` (`/admin/dashboard/stats`), `/admin/orders`
(`/admin/orders?page=1&per_page=20`) and `/admin/customers` (`/admin/customers`). The admin entries are
**not** browser verified (signed-in session limitation, §7); their request shapes were read from source.

## 11. Duplicate request prevention

- **Initial entry:** `installPrefetch` hands the loader's response to the page, so the destination's own
  mount-time GET consumes it instead of issuing a second one — measured as **1** network request for
  `/reservations/config` at first entry.
- **Homepage:** exactly **1** `GET /api/v1/content` for the whole first entry.
- **SPA navigation:** `/` → `/reservations` made 2 `/reservations/config` requests. Cause: the app renders
  under React `StrictMode` (`frontend/src/main.tsx`), which double-invokes effects in development, and
  there is no prefetch hand-off on ordinary navigation. This is pre-existing development behaviour, not a
  loader regression; the hand-off path collapses the same double mount to one request at first entry.
- The prefetch cache is keyed by identity + URL + query, expires after 30 s, and is only reused inside a
  2 s window, so it cannot serve a stale response to a different user or query.

## 12. Stitch e-mail templates covered

Rendered through the real preview controller (`AdminEmailPreviewController`) inside the running API
container — nothing was sent, nothing was persisted:

| Template | HTML | Plain text | CTA / links |
| --- | --- | --- | --- |
| `otp` | 9 798 B | `emails.text.account-otp` (484 B) | brand website |
| `password-recovery` | 13 909 B | `emails.text.password-recovery` (551 B) | `/account/password/reset?challenge=…&token=…` |
| `notification` (customer) | 10 868 B | `emails.text.customer-notification` (284 B) | `/account` |
| `reservation` | 12 080 B | `emails.text.reservation-notification` (273 B) | `/reservations/RSV-2048` |

All four share `emails/layouts/branded.blade.php` (with `partials/button`, `partials/details`,
`partials/notice`), use a 600 px table layout with role="presentation", inline styles (36–51 per
document), a `prefers-color-scheme: dark` variant and a responsive `max-width: 620px` block.

- **Configured logo:** resolved from `restaurant_logo` to an absolute `APP_URL` URL by `MailBranding`;
  with no logo configured the header renders the brand name. Data URLs are dropped, and a stale absolute
  `/storage/...` host is rebuilt from `APP_URL`.
- **Brand colours:** accent resolved from `theme_accent_color`, validated as 3/6-digit hex, defaulting to
  `#BD7048`; present in every rendered template.
- **No `localhost`:** asserted in the rendered HTML and covered by `EmailTemplateTest`.
- **Recipient identity / lifecycle accuracy:** covered by the suite (`EmailTemplateTest`, OTP and
  password-recovery feature tests, invoice/quotation, order/payment and reservation tests) — all passing.
- **No live customer mail:** `MAIL_MAILER=log`; the preview endpoint only renders Blade views.

Visual evidence: the branded OTP e-mail was rendered in the browser (accent eyebrow chip, dashed code
panel, "Never share this code" security notice, contact footer) — screenshot captured this session.

## 13. E-mail rendering and security tests

**Automated-test verified** — included in the full suite below: `EmailTemplateTest` (branded layout,
absolute logo resolution, no `localhost`, plain-text alternatives), `SmsOtpDeliveryTest`, the
password-recovery feature tests, `CateringQuotationTest`, `CorporateQuotationTest`,
`PaymentAllocationTest`, `PickupAndDeliveryPaymentTest` and the reservation suite.

## 14. Backend test results

```
docker compose … exec -T api php -d memory_limit=1G vendor/bin/phpunit
Time: 01:50.375, Memory: 201.00 MB
OK, but some tests were skipped!
Tests: 1253, Assertions: 7633, Skipped: 8.
```

**Automated-test verified.** The image's PHP `memory_limit` is 128 MB, which the suite exceeds
(`Allowed memory size of 134217728 bytes exhausted`); the limit was raised for the run only. The 8 skipped
tests are pre-existing skips in the suite, not disabled by this session — no test was weakened or removed.

## 15. Frontend test results

```
docker compose … exec -T web npm run test:prefetch
# tests 5  # pass 5  # fail 0  # skipped 0
```

**Automated-test verified** (`tests/prefetch-handoff.test.mjs`: single consumption, identity/query
keying, expiry, no reuse for a different identity).

## 16. TypeScript, lint and build

| Check | Command | Result |
| --- | --- | --- |
| TypeScript | `npx tsc -b` | exit 0, no diagnostics |
| Lint | `npm run lint` | **0 errors**, 169 warnings (pre-existing React-hooks/compiler advisories) |
| Production build | `npm run build` | success — `✓ built in 1.09s`, SPA fallback written |

Note: the first build attempt failed with `Cannot find module 'recharts' / '@nivo/pie'`. Cause: the
`web-node-modules` volume predated those dependencies. Fixed by `npm ci` against the checkout's
`package-lock.json`; the build then passed. This is a stale sandbox volume, not a code defect.

## 17. Browser verification evidence

Captured this session against the running preview (host port 3000):

1. Homepage after the loader handed over — hero "Special Delicacies", header brand mark, 1 `/content`
   request, 0 console errors.
2. Reservations after SPA navigation — no full-screen loader, form usable.
3. Reservations at first document entry (frame) — loader gone, form usable, 1 `/reservations/config`.
4. Customer password recovery — brand header, "Reset your password".
5. Branded OTP e-mail — accent chip, dashed code panel, security notice, contact footer.

Signed-in admin screenshots could not be captured (§7).

## 18. Full diff / security review

Reviewed `git diff a4abe0e...85f3b70` (52 files, +1 998 / −169):

- **No secrets, credentials, API keys or tokens** added.
- **No hardcoded hosts:** the only `http://` addition is the XHTML namespace; no `localhost`/`127.0.0.1`
  in templates or mail classes, and the tests assert its absence.
- **No temporary or hardcoded logo**, no logo asset committed, no duplicate branding source:
  `RestaurantSetting` → `MailBranding` (e-mail) / `/content` (SPA) is the single authority.
- **No accidental changes to authentication, payment or financial behaviour** in the PR: auth edits are
  the login pages' branding, and the mail classes only changed their presentation layer.
- `frontend/package.json` gained a test script only (no dependency change).
- Environment files: only the environment repository changed, never the source checkout; no `.env` was
  committed and no secret was written anywhere.
- Working tree is clean; build output (`frontend/dist`) is git-ignored.

## 19. Known limitations

1. **Signed-in admin surfaces are not automatically verified** (sidebar/header logo, branding panel,
   order oversight). The staff token lives in `sessionStorage` and signing in reloads the document, which
   the verification browser cannot carry across calls. Their API data was verified with the seeded staff
   account.
2. **Logo/favicon propagation was not exercised with a real upload** — no logo is configured, and adding
   one would have re-introduced exactly the temporary state this report is asked to remove.
3. **Loader slow/retry state** and **reduced-motion** are source-verified, not browser-verified (no state
   slow enough to trigger retry; the media query was not emulated).
4. **SPA navigation issues 2 requests** for a page's critical GET in development because of React
   `StrictMode` double-invocation; the first-entry hand-off collapses it to 1.
5. **Environment publication is queued for validation**, and the two supporting files
   (`backend-setup.sh`, `SETUP-NOTES.md`) still need a follow-up revision (§4).

## 20. PR #58 status

**PR #58 was not merged by this session.** It was already merged by the owner on 2026-12-04T20:05:28Z,
before this session started; the session branch was only fast-forwarded to that merge commit.

## 21. Deployment

**No deployment occurred.** No release, tag, image push or production change was made. The sandbox preview
is a development environment.

---

## Final acceptance classification

**CONDITIONALLY READY FOR OWNER REVIEW**

The implementation, tests and public-surface verification are complete and green (1 253 backend tests,
frontend prefetch/typecheck/lint/build, browser checks of the homepage, reservations, the auth surfaces,
the loader hand-off and the branded e-mail). Two non-blocking items remain:

1. the environment revision is **queued for validation** (with `backend-setup.sh` and `SETUP-NOTES.md` to
   follow in a second revision), and
2. the signed-in admin surfaces (sidebar/header logo, branding panel, order oversight) are **not
   automatically verified** because the staff session lives in `sessionStorage` and login reloads the
   document — they need one manual pass in the owner's own preview.
