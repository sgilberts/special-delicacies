# Notification, Theme, Loader and Culinary Intelligence — Acceptance Report

**Date:** 2026-12-04
**Scope:** Echo bootstrap stabilization and PR #53 acceptance evidence for the Special Delicacies operations suite.

This report separates what was **implemented**, what is **automated-test verified**, what is **browser verified**, what is **measured**, what is **not verified**, and what is **blocked**. Nothing below is claimed as passing without the command or browser observation that produced it.

---

## 1. Starting branch and commit

- Branch: `org-notification-destination-2`
- HEAD at the start of this pass: `f083105` — *Fix Echo initialization to prevent crash when broadcaster key is missing*
- Working tree: clean (no uncommitted changes at the start)

## 2. Final branch and commit

- Branch: `org-notification-destination-2`
- Working tree at the end of this pass: `frontend/src/lib/echo.ts` (modified), `frontend/src/lib/realtimeConfig.ts` (new), `frontend/tests/realtime-config.test.mjs` (new), `frontend/package.json` (new `test:realtime` script), this report.
- No branch switch, reset, rebase, amend, force-push or history rewrite was performed. No branch was deleted. No merge or deployment was performed.

## 3. PR #53 status and head

| Field | Value |
| --- | --- |
| Number | #53 |
| Title | `feat(notifications): add staff organisation notification destination` |
| Source branch | `org-notification-destination` |
| Target branch | `main` |
| Status | OPEN, **CONFLICTING** |
| Head commit | `e232789` — *Implement recipe serving scaling and intelligence follow-up support* |
| Changed files | 39 (+4,803 / −36) |

**Important divergence (recorded, not resolved here):** PR #53's head is built on `37eec7b`. `main` has since advanced to `e87120b` (merge of PR #54, theme; PR #52, notifications), and the organisation notification destination from #53 is **already present on `main`** (`backend/tests/Feature/OrganisationNotificationDestinationTest.php` exists on `main`). PR #53's head does **not** contain the Echo bootstrap fix. The verified continuation is this branch, which is `main` + serving scaling / business-intelligence follow-up + the Echo fix. Reconciling the two branches is an owner decision and was not performed.

## 4. Echo blank-preview root cause

`frontend/src/lib/echo.ts` constructed the realtime client at module scope. With `VITE_BROADCAST_DRIVER` unset (default `reverb`) and no `VITE_REVERB_APP_KEY`, `pusher-js` executed:

```
throw 'You must pass your app key when you instantiate Pusher.'
```

That is a thrown **string** at module scope, so no React render ever happened: `#root` stayed empty, and the platform reported only `uncaught exception: Uncaught`. The defect was reproduced on a fresh load (`#root` innerHTML length `0`).

## 5. Echo disabled-mode verification

**Implemented:** the realtime decision was extracted into `frontend/src/lib/realtimeConfig.ts` (`resolveRealtimeConfig`), which returns `disabled: true` when the broadcaster is `none`/`null` **or when no key is configured**. `lib/echo.ts` then reuses the existing `createDisabledEcho()` client — no second abstraction was introduced.

**Automated-test verified** (`npm run test:realtime`, 10 tests / 10 pass):

- no broadcaster key → disabled, empty key;
- unset broadcaster defaults to `reverb` and stays disabled;
- `none` / `null` / `NONE` → disabled even with a key present;
- configured `reverb` key → enabled;
- `pusher` prefers its own key and falls back to the reverb key.

**Browser verified** (fresh load, anonymous visitor):

- `#root` innerHTML = 33,291 characters, `h1` = “Special Delicacies”;
- hero image `hero-jollof.jpg` loaded (`complete && naturalWidth > 0`);
- 0 console errors, 0 failed network requests;
- no socket is constructed in disabled mode, so no failed WebSocket attempts occur by construction (asserted by the disabled-client branch above).

**Consumer interface check:** `echo.private`, `echo.channel` and `echo.leave` are the only methods used anywhere in `frontend/src` (verified by grep). `createDisabledEcho()` implements `private`, `channel`, `join`, `leave`, `leaveChannel`, `disconnect`, `socketId` and a `connector.pusher.connection` stub, so no undefined-method errors arise in disabled mode. Pages keep their polling fallbacks.

## 6. Echo configured-mode verification

**BLOCKED.** The sandbox runs the API with `BROADCAST_CONNECTION=null`; there is no Reverb/broadcast service and no `VITE_REVERB_APP_KEY`, so a real socket, private-channel authentication, authorized/unauthorized subscription behaviour, reconnection and live notification delivery could not be exercised. The configured path is covered only by configuration-resolution tests (broadcaster/key/host/auth endpoint), not by a live connection. No credentials were invented.

## 7. API base URL verification

`resolveRealtimeConfig` was tested for:

| Case | Expected | Result |
| --- | --- | --- |
| Absolute base `https://api.example.test/api/v1` | `https://api.example.test/api/v1/broadcasting/auth` | pass |
| Relative base `/api/v1` | `/api/v1/broadcasting/auth` | pass |
| Empty / `null` / `undefined` base | `/api/v1/broadcasting/auth` | pass |
| Trailing slash | no duplicated `/api/v1` | pass (4 variants) |
| `/api/v1` suffix already present | exactly one `api/v1` in the path | pass |
| Socket host | explicit `VITE_REVERB_HOST` → API hostname → page host | pass |

The previous failure mode — `(import.meta.env.VITE_API_BASE_URL).replace(...)` throwing on an absent value — is gone; a relative or missing base now resolves same-origin, matching `lib/api.ts`.

## 8. Storefront browser results

Fresh load at the tablet viewport:

- Initial HTML served by the dev server (200), React mounted, `#root` populated.
- Header: brand tile, “Special Delicacies”, links Home / Menu / Gallery / Catering / Reservations / About / Contact, Account and Order Now actions.
- Home hero, service cards and footer rendered; hero photograph loaded.
- 0 console errors, 0 failed requests.

## 9. Brand-colour propagation (browser verified)

Signed in as the seeded development super-admin, changed the administrator brand colour and observed the public site:

| Step | Observation |
| --- | --- |
| Original brand colour | `#bd7048` (public `--color-accent` = `#bd7048`) |
| Set brand colour to `#0f6b5c`, saved | confirmation “Brand settings saved” |
| Public home after save | `--color-accent` = `#17a18a`; buttons, logo tile and floating chat button rendered teal |
| Restore `#bd7048`, saved | public `--color-accent` back to `#bd7048` |

The temporary test colour was restored; the stored setting was verified back to its original value. 0 console errors.

## 10. Light / Dark / System theme results

Driven through the public theme control (`data-testid="theme-toggle"`), cycling light → dark → system:

| Mode | `--color-background` | `--color-text` | `--color-accent` |
| --- | --- | --- | --- |
| Light | `#faf7f2` | `#1e1713` | `#bd7048` |
| Dark | `#14110f` | `#f5efe6` | `#d58c63` |

The dark capture shows dark cards, dark header and light text — the token change is rendered, not merely selected. `system` resolves to the OS preference (light in this environment). Mobile viewport (375 px): no horizontal overflow (`scrollWidth 375` = `clientWidth 375`).

## 11. Loader settings and browser results

- **Implemented / settings verified:** the branded loader toggle and live preview exist in Brand Appearance & Loader, saving `page_loader_enabled`; `AppBootGate` renders `BrandedLoader` only while the session and brand payload are loading, and the plain theme surface when the loader setting is off.
- **Not verified this pass:** the slow-bootstrap, failed-logo and failed-initialisation paths were not forced in the browser, and reduced-motion rendering was not measured. No claim is made that the loader never flickers.

## 12. SPA navigation and prefetch results

- `/menu`, `/about`, `/contact` all resolved as SPA navigations (`mode: "spa"`), with the same document retained (`window` marker survived) — no full page reload.
- Browser `history.back()` returned to the previous route in the same document.
- `/menu` rendered “Our Menu” with 12 menu entries.
- `npm run verify:spa` against the production build: **every registered route answered a direct request with the SPA document**. The check's remaining 6 assertions concern missing static assets (`/assets/…`, `/img/…`) and fail because both `vite` dev and `vite preview` serve `index.html` for unknown paths; the deploy target is Apache, where the postbuild `.htaccess` returns 404 for missing files. This is a pre-existing server/tooling mismatch, not an application regression.
- Prefetching: `routePreload.ts` only preloads routes the caller is authorised for and warms only the first page of a list through the shared cached GET client (code review). Request counts during the public navigation sweep showed no duplicate API calls. Admin-side prefetch volume was **not measured** this pass.

## 13. Culinary Intelligence browser results

**Not browser-verified this pass.** The workspace is admin-gated and the flows (recommendations, recipe opening, follow-up questions, offline knowledge search) would call the configured AI provider. Backend behaviour is covered by `CulinaryIntelligenceTest` (part of the 71 focused tests below).

## 14. Recipe serving-scaling results

- Frontend rules (`clampServings`, `stepServings`, `canStepServings`) tested: 4 tests / 4 pass (bounds 1–60, whole numbers, stepper disabled only at bounds).
- Backend scaling covered by `CulinaryIntelligenceTest`: reference quantities by default, scale up, scale down with fractional quantities, preparation/cooking times never scaled, maximum accepted and out-of-range rejected, repeated changes never compound, unknown reference → not found.
- The scaling UI itself was not driven in the browser this pass.

## 15. Business Intelligence follow-up results

Covered by `BusinessIntelligenceTest` (in the 71 focused tests): explanation and advice follow-ups, “compare with last week”, same-tool re-measurement, comparison reported as unavailable when history is missing, denied without the original tool permission, unsupported follow-ups stay unsupported. Browser driving of the assistant page was not performed this pass.

## 16–18. Staff notifications, customer notifications, live delivery

- **Automated-test verified:** `NotificationDetailAndDeletionTest`, `TrackingNotificationTest`, `OrganisationNotificationDestinationTest` pass (part of the 71 focused tests): destination paths, recipient scoping, read marking, individual deletion, organisation-representative visibility, customer notification centre unread/read behaviour.
- **Browser verified:** none of the notification gestures were driven this pass.
- **Live two-session delivery: BLOCKED.** No broadcast service exists in the sandbox (`BROADCAST_CONNECTION=null`), so an authorized private-channel event cannot be produced or received. No delivery claim is made.

## 19. Backend test results

Focused suites (direct PHPUnit, in-memory SQLite):

```
vendor/bin/phpunit --filter="(CulinaryIntelligenceTest|BusinessIntelligenceTest|
  NotificationDetailAndDeletionTest|OrganisationNotificationDestinationTest|
  TrackingNotificationTest|RestaurantSettingTest|Phase7ReverbAndCancellationSecurityTest)"

OK (71 tests, 458 assertions)
```

Full suite (`php -d memory_limit=1024M vendor/bin/phpunit`, with a throwaway `APP_KEY` for the isolated test run):

```
Tests: 1211, Assertions: 7380, Errors: 7, Skipped: 7, Failures: 0
```

All 7 errors are `LogicException: GD extension is not installed.` in the image-upload tests (`AdminMenuItemTest` ×4, `ChatFeatureTest`, `PaymentGatewayManagementTest`, `UserProfileTest`) — the pre-existing environment gap, unrelated to this change.

## 20. Frontend test results

| Suite | Result |
| --- | --- |
| `test:notifications` | 11 tests / 11 pass |
| `test:rbac` | 12 / 12 |
| `test:customers` | 19 / 19 |
| `test:reports` | 14 / 14 |
| `test:culinary` | 4 / 4 |
| `test:realtime` (new) | 10 / 10 |

## 21. TypeScript

`npx tsc -b` — exit 0, no diagnostics.

## 22. Lint

`npx oxlint` — **160 warnings, 0 errors** across 271 files. The two files touched in this pass report 0 warnings. The warnings are pre-existing.

## 23. Production build

`npm run build` (tsc + vite build + postbuild) — succeeded; `✓ built in 1.12s`; SPA fallback `.htaccess` written.

## 24. Test-container warning investigation

`php artisan test` reported every test as a warning with `file_get_contents(/app/.env)`. Cause: `artisan test` boots the framework, which tries to read a `.env` file that does not exist in the throwaway test container. The tests themselves are unaffected — the same suites run through `vendor/bin/phpunit` with `phpunit.xml` (in-memory SQLite, forced `APP_ENV=testing`) report `OK` with no warnings. Likewise, running the full suite without an `APP_KEY` produced 60 errors and 14 failures from missing encryption; with a throwaway test key it produced the clean result in §19. Conclusion: a test-runner configuration gap, not a test-environment defect. No production credential was introduced.

## 25. QA cleanup result

The active database is the sandbox SQLite file (`/app/database/database.sqlite`). A scan of every text column for `qa@`, `example.test`, `qa.` and `test-qa` returned **no matches**; `customers`, `organisations` and notification tables contain 0 rows. `culinary.qa@example.test` does not exist. Nothing was deleted.

The protected databases `special_delicacies_db` and `erm_db` were **not** connected to, inspected, queried, migrated, seeded, reset or modified.

## 26. Files created and modified in this pass

- `frontend/src/lib/realtimeConfig.ts` (new) — pure realtime configuration resolution.
- `frontend/src/lib/echo.ts` (modified) — consumes the resolver; disabled client reused when no key.
- `frontend/tests/realtime-config.test.mjs` (new) — 10 focused tests.
- `frontend/package.json` — `test:realtime` script.
- `docs/NOTIFICATION-THEME-LOADER-CULINARY-INTELLIGENCE-ACCEPTANCE-REPORT.md` (this file).

Committed earlier on this branch: serving scaling + business-intelligence follow-up (`e78dbfd`), Echo bootstrap fix (`f083105`).

## 27. Outstanding defects and limitations

1. **Reverb-enabled behaviour is unverified** — no broadcast service in the sandbox; live private-channel delivery, reconnection and recipient isolation are blocked (§6, §16–18).
2. **PR #53 is stale and conflicting** — its head predates `main`'s #52/#54 merges, duplicates work already on `main`, and lacks the Echo fix (§3).
3. **Loader edge paths unverified** — slow bootstrap, failed logo, failed initialisation and reduced motion (§11).
4. **Admin browser flows not driven this pass** — Culinary Intelligence workspace, serving stepper interaction, assistant follow-ups, notification gestures (§13–18). Backend tests cover their logic.
5. **SPA missing-asset 404 assertions** fail against Vite's dev/preview servers by design; the Apache fallback is the production behaviour (§12).
6. **7 full-suite errors** from the missing GD extension in the test image (pre-existing).

## 28. Protected databases

Not accessed. All database work used the sandbox SQLite development file and PHPUnit's in-memory SQLite.

## 29. Merge and deployment

No merge and no deployment occurred. PR #53 remains open and unmerged.

---

## Final acceptance classification

**CONDITIONALLY READY FOR OWNER REVIEW**

The Echo bootstrap defect is fixed, unit tested and browser verified; the storefront, SPA navigation, theme modes and administrator brand-colour propagation were verified in the browser; the focused backend suites, the full backend suite (7 pre-existing GD errors), all frontend suites, TypeScript, lint and the production build pass. The blocking limitations are the unverified Reverb-enabled delivery path (no broadcast service in the sandbox), the stale/conflicting PR #53 branch, and the admin browser flows not driven in this pass — all documented above rather than claimed as passing.
