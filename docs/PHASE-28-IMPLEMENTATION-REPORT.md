# PHASE 28 — IMPLEMENTATION REPORT

**Phase:** 28 — Full-system integration, end-to-end QA and release-readiness validation
**Verification pass date:** 2026-12-01
**Status:** implementation complete and verified; **not accepted** — owner review outstanding

This report states the evidence level for every claim. It does not declare the phase accepted.

---

## 1. Evidence legend

| Tag | Meaning |
| --- | --- |
| **IMPLEMENTED** | Present in the repository source |
| **TEST-VERIFIED** | Exercised by an automated PHPUnit or Node test in this session |
| **FRONTEND-CHECKED** | Linted, type-checked and built in this session |
| **BROWSER-VERIFIED** | Driven in the running application in this session |
| **NOT AUTOMATICALLY VERIFIED** | Not exercised end to end in this environment |

## 2. Repository and branch baseline

| Item | Value |
| --- | --- |
| Phase branch at discovery | `system-integration-qa` |
| Phase HEAD at discovery | `32279bc` (merge of PR #45) |
| Pull request | **PR #46** — Phase 28 integration work, **merged** into `main` (`f3148d1`); not re-opened, not merged again by this phase |
| Continuation branch | `mysql-regression-run` |
| Continuation commits | `8f187ea` (migration rollback ordering, business-intelligence tests), `cf10a47` (navigation refactor, mobile drawer, profile menu, reservation ceiling, content deduplication) |
| Working tree | clean at the start and end of this verification pass |
| History | no rebase, reset, amend, squash or force-push; no merge to `main`; no deployment |

## 3. What Phase 28 changed

Phase 28 adds no new business capability. The only source changes are defect fixes, environment
corrections and the post-Phase-25 UX remediation approved for this phase.

### 3.1 Defect D-28-01 — menu planning insight crashed on a nullable cost estimate

**DEFECT.** `GET /api/v1/admin/intelligence/menu-planning` answered `500` with
`Trying to access array offset on null` at `MenuPlanningInsightService.php:179` whenever a menu
item had no cost estimate.

**Fix.** `?? null` guards on the nullable cost estimate so an incomplete cost is reported as
`Cost incomplete` / `—` instead of crashing the endpoint. A regression case was added to
`BusinessIntelligenceTest`.

**Evidence.** `GET` returned `200` in 0.113 s with `items: 2`, `warnings:
['insufficient_historical_data']`; the page renders two rows with `Cost incomplete` and no error
state at desktop and mobile. **PASS** (see the integration evidence §I5).

### 3.2 Defect D-28-02 — three legacy migrations could not roll back on MySQL

**DEFECT.** `migrate:rollback` failed on MySQL because three `down()` methods dropped a covering
index before the foreign key that depends on it.

**Fix.** Each `down()` now drops the foreign key first, then the index, then the column(s). Details
and the full up → down → up evidence are in `PHASE-28-DATABASE-AND-MIGRATION-REPORT.md` §4.

**Evidence.** `migrate:fresh` → `migrate:rollback` (all 111 migrations) → `migrate` completed
without error on a disposable MySQL 8.4.13 database. **PASS**

### 3.3 Post-Phase-25 UX remediation

| Change | Detail | Evidence |
| --- | --- | --- |
| Admin sidebar regrouped | `adminNavigation.ts` builds the sidebar from **11 functional headings** (Overview, Sales & Orders, Restaurant Operations, Delivery Operations, Reservations & Catering, Inventory & Procurement, Financial Management, Customer Support, Customer Engagement, Intelligence, System Administration). Every entry keeps its original route and permission gate; regrouping never widens access. | **FRONTEND-CHECKED**; **BROWSER-VERIFIED** (signed in as super admin, sidebar renders the groups) |
| Header account menu | New `ProfileMenu` replaces scattered account links: avatar trigger with `aria-haspopup`/`aria-expanded`, a `role="menu"` with **My Profile, Restaurant Settings, Reverb Monitor, Log out**, permission-gated entries, Escape/outside-click close and focus restore | **BROWSER-VERIFIED** — menu opens with exactly those four items |
| Public mobile navigation | New `PublicNavDrawer` (7 destinations: Home, Menu, Gallery, Catering, Reservations, About, Contact) plus the existing bottom bar, so Catering and Reservations are reachable on a phone | **BROWSER-VERIFIED** — opens, lists 7 links, closes, no horizontal overflow |
| Content request deduplication | `useRestaurantContent` shares one in-flight `/content` request between mounted consumers instead of one call per component | **BROWSER-VERIFIED** — one `/content` request on a home-page load with several consumers |
| Reservation duration ceiling | Approved ceiling raised from the provisional 240 minutes to **1,440 minutes (24 hours)** in `ReservationSettings`, the seeded policy and a guarded data-only migration; a regression test pins the ceiling and the policy enforcement | **TEST-VERIFIED** (`PostPhase25ReservationDurationTest`) |
| Finance page labels | Removed the internal "Stage 4C · Finance" heading prefix from the credit-note and refund pages | **FRONTEND-CHECKED** |

## 4. Environment corrections

| Correction | Reason | Evidence |
| --- | --- | --- |
| GD extension added to the backend image | Six image-upload tests threw `LogicException: GD extension is not installed` | the four affected files re-ran green (11 + 13 + 3 + 10 tests) |
| `pcntl` extension added to the backend image | The forked-process concurrency tests need `pcntl_fork`; without it they skip | concurrency process ran 7 tests / 14 assertions, **OK** |
| Disposable MySQL databases per chunk | The suite must never migrate the preview database | `Tests\TestCase` guard plus four `special_delicacies_mysql_chunk*_test` databases |

## 5. Verification summary

| Area | Result |
| --- | --- |
| Backend suite on MySQL 8.4.13 | **1,157 tests / 7,078 assertions / 0 failures** (1,150 in four chunks + 7 in the dedicated concurrency process) |
| Backend suite on SQLite | Passed as recorded in the integration evidence (§K1); the MySQL run is the authoritative engine evidence |
| Migration cycle | 111 migrations up → all rolled back → re-applied, **OK** |
| Frontend lint | **0 errors**, 167 pre-existing warnings, 231 files |
| Frontend build | `tsc -b` + `vite build` **OK** (1.00 s), SPA fallback written |
| Frontend tests | 56 pass / 0 fail (`test:rbac` 12, `test:customers` 19, `test:notifications` 11, `test:reports` 14) |
| SPA deep links | 134 registered routes answer the SPA document; the 6 reported failures are the Vite dev server's own 200-for-missing-asset behaviour, documented in both production fallbacks |
| Browser checks | Home (mobile + desktop), theme light/dark, public drawer, admin sign-in, profile menu, intelligence pages — no console errors, no horizontal overflow |

## 6. Known limitations (reported, not passing)

* No live payment provider credentials exist here, so a real initiate → provider → return round
  trip was not attempted; forgery, idempotency and verification are covered by API checks and the
  gateway suite.
* No SMS provider, so phone-OTP verification cannot complete; only the email-verified customer
  path is reachable, which is why two-organisation browser isolation is not verified.
* No Reverb server and a single preview browser, so live push between two sessions is not
  verified.
* Catalogues that some walkthroughs need (tables, stock items, recipes, reservations) are not
  seeded in this environment; those flows are covered at service/API level and reported as
  **NOT VERIFIED** in the browser.
* The dataset is small, so performance figures show absence of pathological queries rather than
  production throughput.
* A screen-reader pass and an automated accessibility audit (axe/Lighthouse) were not run.

## 7. Acceptance status

**Not accepted.** Phase 28 delivers evidence, not a new capability; acceptance is the owner's
decision after reviewing `PHASE-28-TEST-AND-ACCEPTANCE-REPORT.md`.
