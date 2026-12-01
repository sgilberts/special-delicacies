# PHASE 28 — TEST AND ACCEPTANCE REPORT

**Phase:** 28 — Full-system integration, end-to-end QA and release-readiness validation
**Date:** 2026-12-01
**Engine:** MySQL 8.4.13 (authoritative) and in-memory SQLite (fast profile)
**Status:** verified; **acceptance is the owner's decision**

---

## 1. Automated test results

### 1.1 Backend — MySQL 8.4.13 (authoritative)

Run with `BASE44_MYSQL_TEST_DATABASE` naming four disposable databases, one PHPUnit process per
chunk. Details in `PHASE-28-DATABASE-AND-MIGRATION-REPORT.md` §3.

| Run | Tests | Assertions | Failures | Skipped |
|---|---|---|---|---|
| Chunk 1 | 278 | 2,352 | 0 | 0 |
| Chunk 2 | 284 | 1,593 | 0 | 0 |
| Chunk 3 | 292 | 1,338 | 0 | 0 |
| Chunk 4 | 296 | 1,781 | 0 | 0 |
| Concurrency process (`BASE44_MYSQL_CONCURRENCY=1`) | 7 | 14 | 0 | 0 |
| **Total** | **1,157** | **7,078** | **0** | **0** |

The seven concurrency tests are the only ones that need `pcntl` and a real MySQL connection; they
fork separate processes and prove row locking, unique-index and idempotency behaviour that SQLite
cannot demonstrate. Run inside the shared process they self-skip with an explicit reason rather
than passing silently.

### 1.2 Backend — SQLite (fast profile)

Executed in six chunks as recorded in `PHASE-28-INTEGRATION-TEST-EVIDENCE.md` §K1: 1,150 tests,
7,002 assertions, 0 product failures. The six `GD extension` errors in that record were an
environment omission, resolved by adding GD; the four affected files then passed.

### 1.3 Frontend

| Check | Result |
|---|---|
| `npm run lint` | **0 errors**, 167 pre-existing `react-hooks` warnings, 231 files, exit 0 |
| `npm run build` | `tsc -b` + `vite build` **OK** (built in 1.00 s), postbuild SPA `.htaccess` written |
| `npm run test:rbac` | 12 pass, 0 fail |
| `npm run test:customers` | 19 pass, 0 fail |
| `npm run test:notifications` | 11 pass, 0 fail |
| `npm run test:reports` | 14 pass, 0 fail |
| **Total frontend tests** | **56 pass, 0 fail** |

### 1.4 SPA deep links

`npm run verify:spa` against the running dev server: **134 registered routes** all answer the SPA
document. The six reported failures are the dev server answering `200 index.html` for
`/assets/missing-verify-404.*` and `/img/missing-verify-404.png`; both production fallbacks
(`dist/.htaccess`, `frontend/deploy/nginx/spa-fallback.conf`) contain an explicit "missing static
asset stays a genuine 404" rule, so this is a **dev-server artefact, not a product defect**.

### 1.5 Migration cycle

`migrate:fresh` → `migrate:rollback` (all 111 migrations) → `migrate` completed on a disposable
MySQL database. **PASS**

## 2. Scenario verdicts

| Scenario | Verdict | Basis |
|---|---|---|
| A — Public ordering, pickup, tracking, privacy | **PASS** | live API; tracking payload carries no customer PII; unknown reference `404` |
| A8 — delivery with a cash fee only | **NOT VERIFIED** | requires a configured online gateway (0 rows here) |
| B — Payment lifecycle, forgery, idempotency | **PASS** at API level | forged webhooks rejected or acknowledged without writing; unknown reference `404` |
| B — real provider round trip | **NOT VERIFIED** | no live provider credentials; not initiated by design |
| C — Commercial documents and customer payment | **PASS** at service/API level | finance suite; UI walkthrough **NOT VERIFIED** |
| D — Organisation and recurring meals | **PASS** at service/API level | contract/recurring suites; browser walkthrough **NOT VERIFIED** (phone OTP unavailable) |
| E — Reservation and event | **PASS** at service/API level | reservation suites incl. concurrency; booking UI **NOT VERIFIED** (no seeded catalogue) |
| F — Inventory and kitchen | **PASS** at service/API level | inventory/recipe/kitchen suites incl. row locking |
| G — Procurement and suppliers | **PASS** at service/API level | procurement suites |
| H — Delivery | **PASS** for authorisation and service behaviour | delivery suites + live RBAC; dispatch UI **NOT VERIFIED** |
| I — Intelligence | **PASS** after D-28-01 | assistant round trip and anomaly acknowledgement **NOT VERIFIED** live |
| J — Auth, RBAC, isolation | **PASS** | live matrix over 25 endpoints × 5 roles |
| K — Automated regression | **PASS** | see §1 |
| L — Real-time / queue / scheduler | **PARTIAL** | authorisation and queue verified; live push **NOT VERIFIED** |
| M — Performance | **PASS** at this dataset size, with the scale caveat | see the performance report |
| N — Browser acceptance | **PASS** for the surfaces listed below | remainder **NOT VERIFIED** |

## 2. Browser checks performed in this pass

| Surface | Gesture | Result |
|---|---|---|
| Public home, mobile (675 px) | load | renders hero, nav, bottom bar; no horizontal overflow; **PASS** |
| Content deduplication | load home with several content consumers | exactly **1** `/content` request; **PASS** |
| Public nav drawer | open via the header menu button | dialog "Site navigation" opens with **7** links; **PASS** |
| Public nav drawer | close via the close button | dialog closes; **PASS** |
| Public nav drawer, dark theme | open while `data-theme=dark` | panel background `rgb(41, 33, 28)`, ink `rgb(245, 238, 229)` — dark surface, cream ink; **PASS** |
| Public nav drawer, light theme | open while resolved theme is light | panel background `rgb(255, 255, 255)`, ink `rgb(48, 32, 25)`; **PASS** |
| Admin sign-in | app's own form with the documented seeded dev account | signed in, landed on `/admin`; **PASS** |
| Admin account menu | open from the header | `role="menu"` opens with My Profile, Restaurant Settings, Reverb Monitor, Log out; **PASS** |
| Console errors | all of the above | **0**; **PASS** |

Earlier in the phase the browser pass also covered the intelligence dashboard and the menu
planning page (desktop and mobile), the customers list at mobile, and theme switching with
persistence — recorded in the integration evidence §N.

## 3. Explicitly not verified

* Customer account, ordering, tracking and organisation screens behind a customer login.
* Waiter / kitchen / delivery / finance operational screens driven as those roles (their API-level
  `403`/`200` matrix is verified).
* A permission-denied action rendered in the UI.
* Two-session real-time updates.
* Full quotation → invoice → payment → credit-note walkthrough in the browser.
* Reservation booking and delivery dispatch walkthroughs (no seeded catalogue, no gateway).
* Real payment provider round trip; phone OTP; screen-reader and automated accessibility audit.

These require seeded catalogues, a second verified identity, a websocket server, provider
credentials or tooling that this environment does not have. They are reported as **NOT VERIFIED**,
never as passing.

## 4. Acceptance recommendation

From an engineering standpoint the phase's exit criteria are met: the full backend suite passes on
the production engine with zero failures and zero skips, migrations roll back and re-apply, the
frontend lints, builds and passes its suites, and every scenario is either PASS or explicitly
NOT VERIFIED with its reason.

Acceptance remains the owner's decision. The NOT VERIFIED list in §3 is the set of behaviours a
human should exercise against a seeded, provider-connected staging environment before release.
