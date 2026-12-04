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

## Previous acceptance classification (superseded by §22)

**CONDITIONALLY READY FOR OWNER REVIEW**

The implementation, tests and public-surface verification are complete and green (1 253 backend tests,
frontend prefetch/typecheck/lint/build, browser checks of the homepage, reservations, the auth surfaces,
the loader hand-off and the branded e-mail). Two non-blocking items remain:

1. the environment revision is **queued for validation** (with `backend-setup.sh` and `SETUP-NOTES.md` to
   follow in a second revision), and
2. the signed-in admin surfaces (sidebar/header logo, branding panel, order oversight) are **not
   automatically verified** because the staff session lives in `sessionStorage` and login reloads the
   document — they need one manual pass in the owner's own preview.

---

# Final Admin Acceptance and Environment Publication

Continuation session, 2026-12-04. Scope: the outstanding authenticated admin verification, branding
consistency, loader and e-mail regression checks, the environment revision and its publication status.
No feature was added, replaced or refactored; nothing was merged, deployed, reset or force-pushed; no
protected database was contacted.

## 1. Starting branch and HEAD

| Item | Value |
| --- | --- |
| Session branch | `school-weekly-menus` |
| Starting HEAD | `81d8145 Add branding and environment configuration report` |
| Parent commit | `3b6cca9 Merge pull request #58 from sgilberts/final-oversight-check` |
| Relation to `origin/main` | 0 behind / 1 ahead |
| Working tree at start | clean (`git status --porcelain` produced no output) |
| PR #58 | already merged by the owner; not reopened or modified |

## 2. Final branch and HEAD

Same branch, same commit `81d8145`, plus this turn's update to this report (the platform commits and
pushes the branch at the end of the turn). No branch switch, rebase, reset, amend or force-push occurred.

## 3. Working-tree status

Clean at the start. After this turn the only modified source-repository file is this report. No
application code, migration, asset or configuration file in the source checkout was changed. The
environment repository holds the revised `docker-compose.base44.yml`, `backend-setup.sh` and
`SETUP-NOTES.md` as a queued validation draft (see §14 and §18).

## 4. Authenticated admin login verification — PASSED

The staff sign-in was driven through the application's own form in the running preview:

- `/admin/login` → filled the email and password inputs and submitted "Sign In to Console" with the
  seeded Super Admin fixture (`super-admin@special-delicacies.local`).
- The response wrote `special_delicacies_token` to `sessionStorage`; the SPA navigated to `/admin` and the
  dashboard rendered "Welcome back, Restaurant Super Admin".
- The session survived SPA navigation to four admin routes and a subsequent fresh document load.
- No authentication code was modified, no token was forged, no route guard was bypassed, and no
  credential was weakened or printed.

The earlier report's blocker ("the session cannot be carried across the login reload") did not reproduce:
the login path is a client-side navigation that stores the token in `sessionStorage`, so the whole flow
fits inside a single browser script.

## 5. Header logo verification — PASSED (both states)

| State | Result |
| --- | --- |
| Stored configuration (no logo) | Header renders the neutral brand tile (`svg.lucide-utensils`), no `<img>`, 0 broken images |
| Temporary database logo | Header renders exactly the uploaded `/storage/branding/logo_….jpg` (`<img>`, `naturalWidth > 0`) |

No stock or default restaurant logo appeared in either state, and no default-logo flash was observed.

## 6. Sidebar logo verification — PASSED (both states)

- Without a configured logo the sidebar header shows the neutral brand tile (no `<img>`).
- With the temporary database logo the sidebar header rendered the same authoritative
  `/storage/branding/logo_….jpg` file, and it was still the same file after SPA navigation.
- At the mobile breakpoint the header logo variant (`lg:hidden`) rendered the same file.

## 7. Branding panel verification — PASSED

`/admin/settings` in the authenticated session:

- The "Restaurant Logo" block and the "Brand Appearance & Loader" panel both render.
- With nothing configured the panel states the preview uses *"the brand tile, because no logo is uploaded
  yet"* and shows 0 `img[alt="Logo preview"]` — it reflects the stored configuration rather than a stale
  cache.
- With the temporary logo the same panel showed the logo preview and switched its note to *"your uploaded
  logo"*.
- The favicon block and its upload control are present (2 favicon references).
- Saving uses the existing endpoints (`PUT /api/v1/admin/settings`, `POST /api/v1/admin/content/logo`,
  `POST /api/v1/admin/content/favicon`); this verification wrote nothing through them except the temporary
  logo described in §20, which was removed again.
- No unrelated setting (name, hours, delivery flags, accent, loader toggle) was modified.

## 8. Order Oversight verification — PASSED

`/admin/orders` under the authenticated session: page title "Order Oversight", its subtitle, the seven
status counters, the three money cards, the filter pills, the search field, the live-update notice, and
the empty state "No orders match the current view." The initial loading spinner resolved on its own (the
check waited for it to disappear before asserting the empty state), so there is no endless-loading
regression. Header and sidebar branding stayed consistent, and no default logo appeared.

## 9. Additional authenticated page verification — PASSED

`/admin/financials` rendered "Financials & Gateways" with its four metric cards and the payment-gateway
panel, using the same layout and the same branding source. Together with the dashboard, Order Oversight
and Settings, four authenticated pages that share the shell were opened in a signed-in session.

## 10. Light/dark theme branding — PASSED

Cycling the theme toggle to Dark re-rendered the console on dark surfaces (sidebar `#1a1715`, content
`#12100f` in the capture) with the same branding treatment: the logo/neutral tile, its size and position
were unchanged, and the header/sidebar composition stayed correct.

## 11. Loader regression — PASSED

- Full-screen loader count was **0** on every SPA transition (dashboard → Order Oversight → Settings →
  Financials).
- On `/admin/settings` the single `.sd-loader` element is the branding panel's preview tile
  (`.sd-loader--preview`), not the full-screen variant.
- Route-level feedback is unchanged (`RouteLoading` still exists for chunks that are still arriving).
- Accessibility (source-verified): the loader wrapper carries `role="status"`, `aria-live="polite"` and
  `aria-label="<brand> is loading"`; the halo and progress track are `aria-hidden`; the `slow` state
  exposes a "Retry now" button. `@media (prefers-reduced-motion: reduce)` in `index.css` disables the
  loader and route-bar animations.
- **0 console errors and 0 failed requests** across the four authenticated pages.

## 12. Prepared-data handoff — previously verified, retained

Not re-executed this turn because no source file changed. The earlier evidence stands: the first document
entry on `/reservations` issued `/reservations/config` once and handed the data to the page, and ordinary
SPA navigation no longer shows the full-screen loader (re-confirmed this turn on the admin shell).

## 13. Stitch e-mail template rendering — PASSED

Rendered through the existing authenticated preview endpoint (`GET /api/v1/admin/content/email-preview/{template}`);
nothing was sent (`MAIL_MAILER=log`, no message dispatched).

| Template | HTTP | Bytes | Brand present | `localhost` |
| --- | --- | --- | --- | --- |
| `otp` | 200 | 9 798 | yes (6) | 0 |
| `password-recovery` | 200 | 13 909 | yes (7) | 0 |
| `notification` | 200 | 10 868 | yes (6) | 0 |
| `reservation` | 200 | 12 080 | yes (6) | 0 |
| `invoice` | 404 | — | — | — |

- The OTP keeps its "Never share this code" notice; password recovery keeps its "did not request"
  notice. The Stitch-derived structure (eyebrow, details card, CTA, security notice, footer) is intact.
- With the temporary logo configured, the rendered OTP HTML contained the same `/storage/branding/logo_…`
  URL — the e-mail header uses the same authoritative branding source as the app.
- Plain-text alternatives are wired for all four mailables (`text: 'emails.text.*'` in `AccountOtpMail`,
  `PasswordRecoveryMail`, `CustomerNotificationMail`, `ReservationNotificationMail`) and the four text
  views exist under `resources/views/emails/text/`.
- **Invoice / document notification is not part of the existing implementation** — the preview controller
  supports exactly `otp`, `password-recovery`, `notification`, `reservation`, and `/email-preview/invoice`
  answers 404. Not applicable, not a defect.
- SMTP, Arkesel and Hubtel settings were not touched.

## 14. Environment configuration revision

A revised environment draft was submitted and accepted as **queued for validation** (see §18). It changes:

- `docker-compose.base44.yml`: the shared `x-backend-env` anchor (no duplicated env block), the preview
  database name `special_delicacies_preview_db`, `DB_ROOT_PASSWORD` only on the one-shot `backend-setup`
  service, and the corrected `queue` healthcheck.
- `backend-setup.sh` and `SETUP-NOTES.md`: see §15 and §16.

## 15. `backend-setup.sh` changes

The script now follows the Compose environment and fails safely instead of falling back:

1. **Required variables** — `DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD` are
   checked with `printenv`; a missing one aborts with its name and nothing else.
2. **No SQLite fallback** — any driver other than `mysql` aborts.
3. **Protected databases** — `special_delicacies_db` and `erm_db` are refused by name, and provisioning is
   limited to names matching `*_preview_db`, `*_test_db` or `*_test`.
5. **Provisioning** — `CREATE DATABASE IF NOT EXISTS` / `CREATE USER IF NOT EXISTS` / grants, only when
   `DB_ROOT_PASSWORD` is present (that variable exists only on this one-shot service), idempotent, and
   wrapped in a `try/catch` that exits non-zero with the reason.
7. **Connectivity before schema work** — a PDO connection as the application user must answer `SELECT 1`
   before `migrate`/`db:seed`; failure aborts the setup service, so the API never starts on a stale.
4. **`.env` alignment** — the gitignored `backend/.env` gets its `DB_*` lines (including `DB_PASSWORD`)
   rewritten from the resolved environment, and `APP_KEY` is generated only when absent. No credential is
   echoed.
5. **Config cache** — `php artisan config:clear` runs before migrations and again at the end.

Verified this turn (no writes to any protected database):

```
sh -n backend-setup.sh                                        -> syntax OK
DB_DATABASE=special_delicacies_db  -> "refusing to run against protected project database"
DB_DATABASE=erm_db                 -> "refusing to run against protected project database"
DB_DATABASE=some_random_db         -> "not a disposable preview database"
DB_PASSWORD unset                  -> "missing required environment variable(s): DB_PASSWORD"
DB_CONNECTION=sqlite               -> "DB_CONNECTION must be mysql for this stack"
application-user connection probe  -> connected: special_delicacies_preview_db
```

## 16. `SETUP-NOTES.md` changes

The notes now document: the services and startup order, the disposable-preview-database rule and the
guards that enforce it, every required environment variable by group, the two mechanisms that propagate
the environment to `php artisan serve` (`variables_order = "EGPCS"` and `--no-reload`), the configuration
cache rule (`config:clear`, never `config:cache`), every healthcheck and the tool it uses, how to verify
the active connection without printing a credential, how to diagnose a stale `.env` (symptom, two
commands, fix), the single-origin proxy rationale, the seeded development logins referenced by variable
name only, and the remaining limitations. No credential, password or token appears in the file.

## 17. Healthcheck validation — PASSED (this sandbox)

| Service | Probe | Result |
| --- | --- | --- |
| `db` | `mysqladmin ping` | healthy |
| `api` | `curl -fsS http://127.0.0.1:8000/up` | healthy (also after a cold `restart api`) |
| `queue` | `php artisan queue:monitor database:default --max=5000` | healthy |
| `reverb` | `curl -s -o /dev/null -m 3 http://127.0.0.1:8080/` | healthy |
| `web` | `curl -fsS http://127.0.0.1:5173/` | healthy |
| `proxy` | `wget -q -O /dev/null http://127.0.0.1:3000/` | healthy |

No probe uses `pgrep` (absent from `php:8.4-cli`) and no package was added to keep a probe working. After
restarting the API container: all six services healthy, `GET /` → 200, `GET /api/v1/content` → 200, and
`mysql | special_delicacies_preview_db | 114 migrations` with no SQLite file present.

## 18. Actual publication / validation status — NOT CONFIRMED

- `configure_environment` accepted the revised revision and answered:
  *"Configuration draft queued for validation … It is not published yet."*
- `inspect_environment` still shows **"Environment validation: failed"** with
  *"Last environment validation failure: build: Sandbox build failed"*. That is the previously recorded
  failure, not a result for the new draft.
- No validation logs are exposed to this sandbox. The same `Dockerfile.backend` builds successfully here —
  `docker compose build api` → `Image special-delicacies-backend:dev Built`, and a clean
  `docker compose build --no-cache api` → `Image special-delicacies-backend:dev Built` — so the failure
  cannot be reproduced or diagnosed locally.
- **The publication is not claimed to have passed.** It is queued; the validated revision can only be
  confirmed on a later run. The running stack in this sandbox was started from the same working-tree
  configuration (not from the queued draft) and all six services are healthy, so this sandbox's preview is
  unaffected either way.

## 19. Tests newly executed this pass

- `docker compose config -q` on the revised compose → valid.
- `docker compose build api` (backend image) → built.
- `sh -n backend-setup.sh` plus the five guard runs and the application-user connection probe (§15).
- `docker compose ps` for all six services; API cold restart then `GET /` and `GET /api/v1/content`.
- Backend image builds: `docker compose build api` (cached) and `docker compose build --no-cache api`, both
  → `Image special-delicacies-backend:dev Built`.
- Active connection check: `mysql | special_delicacies_preview_db | 114 migrations`, no SQLite file.
- Authenticated browser run: sign-in, dashboard, Order Oversight, Settings/branding, Financials, dark
  theme, mobile header; full-screen loader count, broken images, console errors, failed requests.
- Temporary-logo propagation run (header, sidebar, mobile header, loader preview, favicon, public header,
  e-mail HTML) and its restoration.
- E-mail preview rendering for four templates (§13) and the plain-text wiring check.
- Source checks: loader `role`/`aria-live`, reduced-motion rules, text-view wiring.

No backend or frontend test suite was re-run: no application source file changed this turn.

## 19. Previously reported tests retained as historical evidence

Retained from the earlier session and **not re-executed** here: 1 253 backend tests passed with 8
pre-existing skips; `npx tsc -b` clean; `npm run lint` 0 errors; production frontend build passed; the 5
prefetch hand-off tests passed; public homepage branding, SPA navigation, reservation hand-off, customer
and staff auth surfaces and branded OTP rendering verified.

## 20. Temporary branding check and restoration

To prove the branding source is genuinely universal, one throwaway logo was uploaded through the real
Settings → "Upload Logo" control (an existing repository photograph, not a new or fabricated brand mark),
and removed straight afterwards:

| Surface | With the temporary logo |
| --- | --- |
| Admin header | the uploaded `/storage/branding/logo_….jpg` |
| Admin sidebar | same file |
| Mobile header | same file |
| Branding panel preview tile | same file; note changed to "your uploaded logo" |
| Favicon | same file with `?v=` version suffix |
| Public homepage header | same file (2 header images) |
| OTP e-mail HTML | same file |

Restoration, verified in the same pass:

- deleted the `restaurant_logo` setting row created by the upload (`1` row deleted, 0 remaining);
- removed the uploaded file from `storage/app/public/branding/` (1 file removed, directory empty);
- `GET /api/v1/content` → `restaurant_logo: null`, `favicon_url: null`;
- public page: 0 logo images, favicon back to `/favicon.svg`, hero renders, 0 broken images;
- admin shell: 0 logo images, neutral brand tile back in header and sidebar, 0 full-screen loaders.

Nothing was left behind: the setting row count returned to its pre-check state (the key is absent again).

## 21. Files modified

- `docs/PR-58-BRANDING-LOADER-STITCH-EMAIL-FINAL-REPORT.md` (this report) — the only source-repository
  change this turn.
- Environment repository (queued draft, not yet published): `docker-compose.base44.yml`,
  `backend-setup.sh`, `SETUP-NOTES.md`. Unchanged there: `Dockerfile.backend`, `nginx.conf`,
  `.base44/environment.json`.
- No application source, migration, asset or dependency changed; no database row or file left behind.

## 21b. Screenshots captured this turn

- Admin dashboard, signed in:
  https://media.base44.com/images/public/preview_lens/6b0972190792b64a6f3688e8/4dc39d2bf70782817726586f38868606_preview-lens-a4acb30b-a9c9-4e59-b2e0-a01d5d01786f.png
- Branding settings panel, signed in:
  https://media.base44.com/images/public/preview_lens/6b0972190792b64a6f3688e8/9bf1177084ca0b652a0b50481d06f20e_preview-lens-879b7ce9-9a30-4234-b205-182316154393.png
- Admin dark theme:
  https://media.base44.com/images/public/preview_lens/6b0972190792b64a6f3688e8/90cbaa669643727058b4d1a56465c25b_preview-lens-744645be-5991-474a-b114-806473da0ad5.png
- Order Oversight, loaded:
  https://media.base44.com/images/public/preview_lens/6b0972190792b64a6f3688e8/235285075072ce3be81792e959d89cc7_preview-lens-99558bdc-6333-4409-b3ac-59328be28002.png
- Financials & Gateways, signed in:
  https://media.base44.com/images/public/preview_lens/6b0972190792b64a6f3688e8/713c57644098217de6bde94386f81c32_preview-lens-4718fca2-c91d-4571-bd46-1528f03097b9.png
- Temporary logo in header + sidebar (since removed):
  https://media.base44.com/images/public/preview_lens/6b0972190792b64a6f3688e8/4f704b7dbd2d8ddde4cf6cb587bff3d8_preview-lens-655d508c-d8e2-4507-b16c-99e55df42b1e.png
- Temporary logo at the mobile breakpoint (since removed):
  https://media.base44.com/images/public/preview_lens/6b0972190792b64a6f3688e8/62fad6ea6fd640827c3a99821a28973d_preview-lens-87244dd5-3729-44bb-aa63-190a81146593.png
- Branding restored, admin chrome:
  https://media.base44.com/images/public/preview_lens/6b0972190792b64a6f3688e8/e50fc3a80d4764b25d96b473243c916a_preview-lens-ea55c6a3-ded0-46ed-8f84-65b729ad2bda.png

## 22. Security and Git preservation review

- **No protected database was contacted.** `special_delicacies_db` and `erm_db` are only ever named in the
  guard that refuses them; they are unreachable from this sandbox (no published MySQL port, no external
  credentials).
- **No credential printed.** Every environment check used `printenv <KEY>` for presence or a driver/schema
  name only; no value appears in this report, the logs or the environment repository.
- **No secret added.** No `.env` was created in the source checkout; the environment repository contains no
  secret; `/run/base44/app.env` remains untouched.
- **No history rewrite.** No rebase, reset, amend, squash or force-push; the branch only moves forward.
- **No auth, payment or financial behaviour changed.** Only this report was modified in the source
  repository this turn.
- **Temporary state fully reverted** (§20): 1 setting row and 1 uploaded file removed, verified by API and
  by the rendered UI.

## 23. Remaining limitations

1. **Environment publication is not confirmed.** The revised draft is queued for validation; the last
   recorded result is a failure ("build: Sandbox build failed") that predates this draft and whose detail
   is not visible from this sandbox. The identical `Dockerfile.backend` builds here — including a clean
   `docker compose build --no-cache api` this turn — and all six services run healthy, so the failure is
   not reproduced locally.
2. **Loader slow/retry state** was not triggered (no state slow enough), and the reduced-motion behaviour
   was source-verified rather than emulated in the browser.
3. **Invoice/document e-mail template** does not exist in the current implementation, so it could not be
   rendered; the four supported templates were.
4. **Branding version** is derived from the stored settings rather than a dedicated counter, so the
   cache-busting query changes whenever any branding setting changes. That is the existing behaviour and
   was not altered.
5. The logo propagation check used a temporary image, since no logo is configured in the preview database;
   the authoritative stored state remains "not configured".

---

## Final acceptance classification

**CONDITIONALLY READY**

The authenticated admin surfaces that blocked the previous report are now verified in a signed-in session
(login, header and sidebar branding, branding panel, Order Oversight, Financials, light and dark themes),
branding was proven to propagate from the database configuration to the header, sidebar, mobile header,
loader, favicon, public site and e-mail, the loader showed no regression, the four e-mail templates render
branded without `localhost` links, and the environment script and notes are revised and locally validated.

One dependency remains open and is not something this sandbox can settle: the revised environment
revision is **queued for validation**, and the previously recorded validation result is a failure. Until
that validation reports success, the environment publication requirement is not met, so the work is not
classified as fully ready for owner acceptance.
