# Stage 5.5 — Owner Decision Recording and Final Verification Report

**Project:** Special Delicacies
**Stage:** 5.5 — Reservation deposit foundation (policy-neutral)
**Report date:** 29 November 2026
**Status:** Submitted for owner review. Stage 5.6 is **not** authorised and was not started.

---

## 1. Verified branch and HEAD

| Item | Value |
|---|---|
| Working branch | `stage-5.5-decisions-and-verification` |
| HEAD at verification | `0413075601c1ec909c9cda275edbb914cd69fbd3` — *Implement policy-neutral reservation deposit foundation* (Stage 5.5) |
| Parent of HEAD | `cf35325a4be8165acd2629c869b26c2c8430d38f` — *Implement reservation lifecycle and guard integration* (Stage 5.4) |
| Remote base | `stage-5.4-reservation-lifecycle` @ `0413075` |
| `main` | `067e87d` — **not modified** |

This branch was created from `stage-5.4-reservation-lifecycle` @ `0413075`, so it contains the accepted Stage 5.1–5.4 implementation and the Stage 5.5 foundation.

**Branch-name note (transparency).** The requested working branch name was `policy-decisions-recording`. That branch exists on the remote at `067e87d` — the `main` tip — and therefore contains none of the Stage 5 code. Re-pointing a published branch at a different base would rewrite published history, which this task prohibits. The repository was already in a safe state: a separate working branch based on `0413075` existed, so the work continues there rather than on `stage-5.4-reservation-lifecycle` itself. No branch was reset, stashed, cleaned or force-checked-out.

## 2. Parent commit and base verification

- `git merge-base --is-ancestor` confirms the Stage 5.4 branch is an ancestor of this branch.
- The Stage 5.5 foundation commit `0413075` contains `ReservationDepositPolicyResolver`, `ReservationDepositCalculator`, `ReservationDepositPolicyService`, `ReservationDepositObligationService`, `ReservationDepositPresenter`, the two deposit controllers, the deposit routes, `Stage55DepositFoundationTest`, `docs/STAGE-5.5-DISCOVERY-REPORT.md` and `docs/STAGE-5-DECISION-REGISTER.md`.
- No Stage 5.5 implementation was re-created or replaced; this stage adds decision recording, D-5K/D-5L enforcement detail and verification.

## 3. Working-tree status

Changes for this stage, on top of `0413075` (the platform pushes them to this branch at the end of the session):

```
 M backend/app/Http/Controllers/Api/V1/Admin/ReservationDepositController.php
 M backend/app/Services/ReservationDepositObligationService.php
 M backend/app/Services/ReservationDepositPolicyResolver.php
 M backend/bootstrap/app.php
 M docs/STAGE-5-DECISION-REGISTER.md
 M docs/STAGE-5.5-DISCOVERY-REPORT.md
 M frontend/src/components/admin/ReservationDepositPanel.tsx
 M frontend/src/types/api.ts
?? backend/app/Exceptions/AmbiguousDepositPolicyException.php
?? backend/tests/Feature/Stage55DepositDecisionTest.php
```

8 files changed, 169 insertions, 13 deletions, plus the two new files above. No existing work was discarded and no unrelated module was touched.

## 4. Stage 5.5 implementation summary

Policy-neutral deposit foundation, unchanged in architecture:

- **Schema (additive, two tables):** `reservation_deposit_policies` (configuration, lifecycle `draft → active → inactive`, immutable once active) and `reservation_deposit_obligations` (immutable snapshot of what a reservation was calculated to owe under one policy version). No row is seeded.
- **Calculation:** `ReservationDepositCalculator` — integer pesewas, basis-point percentages, explicit half-up rounding (`intdiv(value × bp + 5000, 10000)`), optional minimum/maximum clamps for a percentage basis. No floating point.
- **Selection:** `ReservationDepositPolicyResolver` — category / venue / effective-window matching, one match or none, ambiguity refused.
- **Administration:** `ReservationDepositPolicyService` — validation, draft-only edits, overlap guard on activation, audit through the existing `AuditService`.
- **Obligations:** `ReservationDepositObligationService` — idempotent creation, immutable snapshot, duplicate protection, read-only position.
- **API:** policy list/create/update/activate/deactivate; `GET /admin/reservations/{id}/deposit` (read-only). No route creates an obligation.
- **UI:** read-only Deposit area inside the reservation detail sheet.

Changes made in this stage (all confined to D-5K/D-5L enforcement and documentation):

1. `AmbiguousDepositPolicyException` — a typed ambiguity error carrying identifying candidate detail.
2. The resolver throws that exception instead of a bare `DomainException`; the resolution rule itself is unchanged.
3. `position()` reports a structured `policy_conflict` and attaches candidate diagnostics only for a viewer holding a deposit policy permission.
4. `ReservationDepositController::show()` passes the authenticated viewer to `position()`.
5. The exception renderer in `bootstrap/app.php` maps the ambiguity to `409` with the same permission-gated diagnostics.
6. The frontend type and the Deposit panel gained a dedicated conflict state that states plainly that no amount was calculated.

## 5. D-5K — approval and implementation evidence

**Approved by the owner on 28 November 2026.** Recorded in `docs/STAGE-5-DECISION-REGISTER.md` §D-5K with the exact implementation rule and technical implications.

**Enforcement verified in code**

| Requirement | Where | Finding |
|---|---|---|
| Eligibility uses the reservation date | `ReservationDepositPolicyResolver::resolve()` | `$reservation->reservation_date->toDateString()` is the only date used; `effective_from <= date` and `effective_to >= date` |
| Boundaries enforced consistently | same | Both boundaries inclusive; `NULL` boundary = open-ended; identical predicate for both ends |
| Creation date cannot make a reservation eligible | same | No query reads `reservations.created_at`; no service or presenter reads it for eligibility |
| Staff-processing date cannot substitute | same | No processing timestamp is read anywhere in the resolver |
| Policy activation does not rewrite history | `ReservationDepositPolicyService::activate()` | Sets status/`activated_at` only; writes no obligation and no reservation |
| No obligation merely because a policy becomes active | `ReservationLifecycleService` | No lifecycle transition calls the obligation service |
| Timezone consistency | schema | `reservations.reservation_date`, `effective_from`, `effective_to` are `DATE` columns compared as dates — no timestamp conversion |

**Automated evidence** — `Tests\Feature\Stage55DepositDecisionTest`:

- reservation date inside the window is eligible; before and after it are not;
- both boundaries are inclusive (a single-day window matches only that day);
- a reservation created inside the window but dining outside it is **not** eligible;
- a reservation created before the window but dining inside it **is** eligible;
- activating a policy creates no obligation for an existing reservation (`deposit_required` stays false);
- deactivating a policy and activating a replacement with a different window leaves the recorded obligation's amount, percentage and window snapshot untouched.

## 6. D-5L — approval and implementation evidence

**Approved by the owner on 28 November 2026.** Recorded in `docs/STAGE-5-DECISION-REGISTER.md` §D-5L.

**Enforcement verified in code**

| Requirement | Where | Finding |
|---|---|---|
| Zero matches produce no amount | `ReservationDepositPolicyResolver`, `ReservationDepositObligationService` | Returns `null`; obligation creation refuses with a validation error; nothing is written |
| Exactly one match resolves | same | The single match is returned |
| Multiple matches are refused | same | `AmbiguousDepositPolicyException`; no row is chosen |
| No precedence rule | `ReservationDepositPolicyResolver` | `orderBy('id')` orders the diagnostic list only; no "newest", "oldest", "highest" or any other tie-break exists |
| No combining of amounts | `ReservationDepositObligationService` | Exactly one policy object reaches the calculator; there is no aggregation path |
| API handles ambiguity safely | `bootstrap/app.php` | Rendered as `409` `deposit_policy_ambiguous`; never a 500, never a silent selection |
| Diagnostics only for authorised administrators | `position()`, exception renderer | `diagnostics.candidates` / `policy_conflict.candidates` are populated only for `reservations.deposits.policy.view` or `.manage` (super-admin implicitly); every other caller gets an empty list |

**Automated evidence** — `Tests\Feature\Stage55DepositDecisionTest`:

- no matching policy → no amount, no obligation, no conflict;
- one matching policy among non-matching category and venue policies → resolved;
- two matching active policies → resolver refuses with the typed exception listing both ids, and obligation creation refuses with zero rows written;
- overlapping effective windows → refused;
- the position endpoint reports `policy_applies: false`, `required: false`, `policy: null`, `obligation: null` and a `policy_conflict` code, with **no** candidates for a plain reservation viewer;
- the same endpoint returns both candidates (ids, names, windows) for a super-admin;
- a calculation-time ambiguity is rendered as `409` with an empty candidate list for an unprivileged caller and with both candidates for a super-admin.

**Deliberate limitation:** the candidate diagnostics expose id, name, category, venue and effective window only. Amounts and percentages are withheld — they are not needed to resolve the conflict, and D-5E is undecided.

## 7. D-5E to D-5J — pending status

| ID | Topic | Status |
|---|---|---|
| D-5E | Deposit calculation basis | **OPEN** — no basis chosen; the calculator supports percentage and fixed amount but no policy exists |
| D-5F | Policy applicability and eligibility | **OPEN** — only the policy's own category/venue selectors are read; no criteria were invented |
| D-5G | Deposit timing and due dates | **OPEN** — no lifecycle hook, no deadline field, no obligation trigger |
| D-5H | Cancellation, refundability, retention, transfer | **OPEN** — no refund, forfeiture, retention or transfer behaviour |
| D-5I | Exceptions, waivers, approval authority | **OPEN** — no waiver field, endpoint, permission or audit event |
| D-5J | Deposit administration permission grants | **OPEN** — the two slugs exist, **no** `permission_role` row was written |

No pending decision was marked approved, resolved, accepted or implemented.

## 8. Database and migration findings

- **No new migration** was added in this stage. The two Stage 5.5 tables were already created by `2026_11_28_000009_create_reservation_deposit_foundation.php`, with the two permission slugs added by `2026_11_28_000010_add_reservation_deposit_permissions.php`.
- `php artisan migrate:status` in the sandbox shows migrations `2026_11_28_000001` … `000010` already applied; `migrate` reported "Nothing to migrate".
- `reservation_deposit_policies`: `effective_from` / `effective_to` are `DATE`, indexed; `status`, `basis`, integer minor-unit amounts, `char(3)` currency, nullable `category` and `venue_id`.
- `reservation_deposit_obligations`: integer minor units, `policy_snapshot` JSON, lifecycle status `open | superseded | cancelled` (no `paid`), no payment or ledger reference.
- The disposable MySQL test database is created and destroyed by the suite's own `RefreshDatabase`; the development database was never used as a test target (the suite refuses it by name).
- Verification fixtures used for the browser check were removed afterwards: `reservations`, `customers`, `venues`, `reservation_deposit_policies`, `reservation_deposit_obligations`, `reservation_table_allocations` and `reservation_status_histories` are all back to `0` rows.

## 9. API and RBAC findings

- Deposit policy routes remain gated on `reservations.deposits.policy.view` / `.manage`; the position route remains gated on `reservations.view`. No middleware was relaxed.
- **No role grant was added.** `admin`, `waiter-waitress`, `kitchen` and `delivery` still hold none of the deposit policy slugs; only `super-admin`'s implicit access reaches them (D-5J pending).
- Unauthenticated calls return `401`; a staff member without the permission returns `403` on the policy endpoints (asserted in the suite).
- The ambiguity error is `409` with `code: deposit_policy_ambiguous`; its `diagnostics.candidates` array is empty unless the caller holds a deposit policy permission.
- Policy administration writes remain audited (`reservation.deposit.policy_created`, `.policy_updated`, `.policy_activated`, `.policy_deactivated`); this stage added no new audit event and removed none.

## 10. Financial integrity findings

- Integer pesewas throughout; percentages in basis points; explicit half-up rounding unchanged.
- Obligation snapshots remain immutable (model guard) and are never rewritten by a policy change or by deactivation.
- Duplicate obligations remain prevented (the same reservation/trigger returns the existing open row).
- No parallel ledger, receipt or payment transaction is written: the obligation table references only a reservation and a policy.
- No deposit obligation can be created while no policy matches — asserted both for "no policy at all" and for "no policy in the effective window".
- No policy is configured and no percentage, amount, deadline or clamp value was introduced.

## 11. Frontend verification

- `ReservationDepositPanel` gained a dedicated conflict state: the ambiguity message, an explicit "No deposit amount has been calculated for this reservation." line, and — only when the API supplied them — the conflicting policies with their ids, names and effective windows.
- The existing empty state, obligation state and policy-error state are unchanged.
- Types in `frontend/src/types/api.ts` describe `policy_conflict` and its candidates.

## 12. Browser verification

Performed against the running sandbox (React dev server on port 3000, Laravel API on port 8000, MySQL 8.4). The replayed preview session was signed out, so the checks ran as the seeded development super-admin account (`super-admin@special-delicacies.local`).

| # | Check | Result |
|---|---|---|
| 1 | Reservation detail sheet loads | **Pass** — opened `RES-S55-VERIFY`, sheet rendered booking, deposit, customer and allocation sections |
| 2 | Deposit area shows the no-policy state | **Pass** — "No deposit policy is configured. No deposit is required for this reservation." |
| 3 | No fabricated amount or payment status | **Pass** — no currency amount anywhere in the sheet; no payment claim |
| 4 | Unauthorised staff cannot reach deposit administration | **Not verified in the browser** — see limitation below; covered by automated `401`/`403` assertions |
| 5 | D-5K / D-5L reflected in the interface | **Pass** — with two overlapping active policies the deposit area shows the refusal message, "No deposit amount has been calculated", and the two conflicting policies; no amount and no "no deposit required" claim |
| 6 | Light and dark themes | **Pass** — toggled with the app's own theme control; `data-theme` reached `dark` and back to `light`; both captures legible |
| 7 | Desktop and mobile layouts | **Pass** — desktop drawer and mobile full-width sheet; horizontal overflow `0px` at mobile width |
| 8 | Browser console | **Pass** — no error-level entries during the flow |

**Limitation on item 4:** there is no deposit-policy administration screen in the UI (none exists in this stage), and the seeded non-privileged staff accounts (`waiter-waitress`, `kitchen`, `delivery`) do not hold `reservations.view`, so a browser session cannot reach a reservations screen with them either. The permission boundary is therefore evidenced by the automated suite (`401` unauthenticated, `403` for waiter and admin on the policy endpoints, empty diagnostics for a reservation viewer) rather than by a browser gesture.

**Fixture disclosure:** the reservation and the two conflicting policies used for checks 1–5 and 7 were inserted directly into the sandbox development database for display purposes (the reservation did not go through the lifecycle service) and were deleted by exact id afterwards. Lifecycle behaviour is evidenced by the automated suite, not by that fixture. No payment provider, gateway or fabricated transaction was involved.

## 13. SQLite test results

| Run | Command (inside the `api` container) | Result |
|---|---|---|
| New D-5K/D-5L tests | `vendor/bin/phpunit --filter=Stage55DepositDecisionTest` | **12 tests, 53 assertions — pass** |
| All Stage 5.5 tests | `vendor/bin/phpunit --filter=Stage55` | **45 tests, 142 assertions — pass** |
| Stage 5.1–5.5 | `vendor/bin/phpunit --filter=Stage5` | **157 tests, 614 assertions — pass**, 3 skipped |
| Full backend suite | `vendor/bin/phpunit` | **666 tests, 3 543 assertions — pass**, 3 skipped |

The 3 skips are the MySQL-only concurrency tests (`Stage53ConcurrentAllocationTest`, `Stage54ConcurrentReservationTest` ×2); they skip by design on SQLite and run under MySQL below. No new skips and no failures were introduced.

## 14. MySQL 8.4 test results

Run against a disposable database (`special_delicacies_stage55_decision_test`) through the project's own guard in `Tests\TestCase`, which refuses protected databases.

| Run | Result |
|---|---|
| Stage 5.1–5.5 (`--filter=Stage5`) | **157 tests, 634 assertions — pass**, 0 skipped |
| Full backend suite | **666 tests, 3 563 assertions — pass**, 0 skipped |

These are MySQL 8.4 results and are reported separately from the SQLite runs above.

## 15. Full backend test results

- SQLite: 666 tests / 3 543 assertions / 3 skipped / 0 failures.
- MySQL 8.4: 666 tests / 3 563 assertions / 0 skipped / 0 failures.
- Baseline before this stage was 654 tests / 3 490 assertions; the 12 added tests are this stage's D-5K/D-5L suite.

## 16. Frontend lint, typecheck, tests and build

| Check | Command | Result |
|---|---|---|
| Lint | `npm run lint` | **0 errors**, 66 warnings (all pre-existing, unchanged) |
| Typecheck | `npx tsc --noEmit -p tsconfig.app.json` | **pass** |
| Reservation tests | `npm run test:reservations` | 5 / 5 pass |
| Venue tests | `npm run test:venues` | 4 / 4 pass |
| RBAC tests | `npm run test:rbac` | 12 / 12 pass |
| Production build | `npm run build` | **pass** — `tsc -b`, Vite build and postbuild fallbacks completed |

## 17. Known limitations and outstanding risks

1. **D-5E to D-5J are open.** No policy exists and none can be activated meaningfully until D-5E (basis) and D-2 (percentages) are answered. The engine is capable, the configuration is absent by design.
2. **Ambiguity diagnostics depend on a permission no role holds.** Until D-5J is decided, only `super-admin` sees the candidate list; every other staff member sees the refusal message with no diagnostics.
3. **Obligations cannot yet be created through the API.** There is no route that creates an obligation; the service is the only entry point. D-5G will decide when a lifecycle transition calls it.
4. **The conflict state is reachable only by misconfiguration.** Normal activation refuses a second overlapping policy, so the ambiguity path exists for rows written outside the service (imports, manual database changes) — which is exactly the second line of defence D-5L asks for.
5. **Browser coverage is not a substitute for the automated suite**, and the unauthorised-staff browser check could not be driven (see §12).
6. **Existing latent columns remain.** `reservations.deposit_*` columns are untouched and unused; the obligation table is the snapshot of record. This is unchanged from the accepted Stage 5.5 design.

## 18. Confirmation: no Stage 5.6 work

No Stage 5.6 work was performed. Specifically, this stage did **not**: integrate Paystack or any gateway; initialise or verify a payment; add a webhook; implement a refund, credit note, forfeiture or retention; add automated cancellation for non-payment; add a customer-facing deposit payment screen; add SMS or email reminders; choose a deposit percentage, fixed amount or deadline; grant a new staff permission; or start any other stage.

## 19. Confirmation: no merge, deployment or publication

No pull request was merged (#7, #8 and #9 remain untouched), nothing was deployed, and nothing was published to a shared environment. `main` was not modified. No destructive git command (reset, clean, stash, discard, forced checkout) was used. The only external change was creating and then removing a disposable MySQL test database and the browser-verification fixtures described in §12.

---

**Submitted for owner review.** Stage 5.5 is complete for D-5K and D-5L; D-5E to D-5J remain open. Stage 5.6 remains unauthorised until the owner explicitly approves it.
