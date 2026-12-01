# PHASE 28 — IMPLEMENTATION PLAN

**Phase:** 28 — Full-system integration, end-to-end QA and release-readiness validation
**Status of this document:** execution plan, recorded before the test runs it governs
**Companion documents:** `PHASE-28-BASELINE-AND-MODULE-INVENTORY.md` (discovery),
`PHASE-28-END-TO-END-TEST-PLAN.md` (scenario detail),
`PHASE-28-INTEGRATION-TEST-EVIDENCE.md` (recorded results)

Phase 28 adds **no new business capability**. Its deliverable is evidence: a documented,
reproducible answer to the question "does the accepted Phase 1–27 system hold together end to
end, on the engine it actually runs on?"

---

## 1. Objective

1. Exercise every major workflow of the application across module boundaries — public ordering,
   payments, commercial documents, organisations, reservations, inventory, procurement, kitchen,
   delivery, intelligence and administration.
2. Prove authorisation and tenant/customer isolation hold at every boundary.
3. Run the complete automated backend suite against **MySQL 8.4**, the engine the application
   actually uses, in addition to the in-memory SQLite profile.
4. Verify the production build, the SPA route table and the frontend test suites.
5. Record every defect found, fix only what is a genuine product defect, and re-verify the fix.
6. State honestly what could not be verified in this environment and why.

## 2. Scope

**In scope:** verification, defect remediation, environment corrections needed to run the suite,
and the documentation that records all three.

**Out of scope:** new features, changed business rules, schema redesign, deployment, and any
Phase 29 work. Accepted Phase 1–27 business rules are treated as the specification; where the
system contradicts them, the contradiction is a defect.

## 3. Evidence model

Every claim in the Phase 28 documents carries one of these tags.

| Tag | Meaning |
| --- | --- |
| **IMPLEMENTED** | Present in the repository source |
| **TEST-VERIFIED** | Exercised by an automated PHPUnit or Node test during this phase |
| **BUILD-VERIFIED** | Type-checked, linted and built during this phase |
| **BROWSER-VERIFIED** | Driven in the running application through the preview browser |
| **NOT AUTOMATICALLY VERIFIED** | Not exercised end to end; the reason is always stated |

A scenario that could not be driven end to end is never reported as passing.

## 3. Scenario matrix

The scenarios are defined in `PHASE-28-END-TO-END-TEST-PLAN.md` and reported in
`PHASE-28-INTEGRATION-TEST-EVIDENCE.md`:

| ID | Scenario | Primary evidence |
|---|---|---|
| A | Public customer ordering, tracking and privacy | live API + browser |
| B | Online payment lifecycle and webhook forgery | live API + gateway suite |
| C | Commercial documents and customer payment | finance suite |
| D | Organisation and recurring meal workflow | contract/recurring suites |
| E | Reservation and event workflow | reservation suites + scheduler |
| F | Inventory and kitchen workflow | inventory/kitchen suites |
| G | Procurement and supplier workflow | procurement suites |
| H | Delivery workflow | delivery suites + RBAC |
| I | Phase 27 intelligence workflow | live API + browser + suite |
| J | Authentication, RBAC and isolation matrix | live API matrix |
| K | Automated regression (SQLite and MySQL) | PHPUnit runs |
| L | Real-time, queue and scheduler | artisan + channels |
| M | Performance measurements | timed `curl` |
| N | Browser acceptance | preview browser |

## 3. Evidence model

Every claim in the Phase 28 documents carries one of these tags:

| Tag | Meaning |
|---|---|
| **PASS** | The command or browser gesture was run and produced the stated result |
| **NOT VERIFIED** | Could not be exercised in this environment; the reason is stated |
| **DEFECT** | A behaviour contradicted an accepted rule or crashed |

A scenario is never marked PASS on the strength of reading code. Where a UI walkthrough was not
possible, the service/API-level evidence is reported separately from the browser evidence.

## 4. Defect handling

1. Reproduce the defect with the smallest command that shows it.
2. Fix only the defect, in the project's own style; do not change accepted business rules.
2. Add a regression test that fails before the fix and passes after it.
4. Re-run the failing check plus the tests of the affected callers.
5. Record before/after evidence in the evidence document.

Defects found in Phase 28:

| ID | Defect | Resolution |
|---|---|---|
| D-28-01 | Menu planning insight answered `500` (`Trying to access array offset on null`) when a menu item had no complete cost estimate | `?? null` guards in `MenuPlanningInsightService`; regression test added |
| D-28-02 | Three legacy migrations failed `migrate:rollback` on MySQL because they dropped a covering index before the foreign key that depends on it | `down()` reordered to drop foreign keys first (see the database report) |

## 4. Environment corrections

Anticipated and applied while running the suite; none changes application behaviour:

| Correction | Why |
|---|---|
| GD extension in the backend image | Image-upload tests threw `LogicException: GD extension is not installed` |
| `pcntl` extension in the backend image | The true parallel-process concurrency tests need `pcntl_fork` |
| Disposable MySQL databases per chunk | The suite must never run destructive migrations against the preview database; `Tests\TestCase` refuses a non-disposable target |

## 5. Execution approach

1. **Chunked backend runs.** A single PHPUnit process exceeds the CLI memory limit, so the suite
   is partitioned into four balanced chunks (by test-unit weight), each with its own process and
   its own disposable MySQL database. The concurrency suites run in a separate dedicated process
   with `BASE44_MYSQL_CONCURRENCY=1`.
2. **MySQL opt-in.** `Tests\TestCase` forces in-memory SQLite unless
   `BASE44_MYSQL_TEST_DATABASE` names a disposable `special4_preparation_*_test` database
   (pattern `^special_delicacies_[a-z0-9_]+_test$`). Passing `-c phpunit.mysql.xml` alone does
   **not** switch engines; the environment variable is what does. A run without it silently
   exercises SQLite, so the connection is verified before results are accepted.
4. **Browser verification** in the preview browser at mobile and desktop widths, signed out and
   signed in with the seeded development super-admin.
6. **Defect loop.** A defect is reproduced first, fixed minimally in the existing code style, and
   the same check is re-run before it is reported as fixed.

## 8. Deliverables

| Document | Content |
|---|---|
| `PHASE-28-BASELINE-AND-MODULE-INVENTORY.md` | discovery: what exists before the phase |
| `PHASE-28-END-TO-END-TEST-PLAN.md` | scenario definitions |
| `PHASE-28-IMPLEMENTATION-PLAN.md` | this plan |
| `PHASE-28-IMPLEMENTATION-REPORT.md` | what the phase changed |
| `PHASE-28-INTEGRATION-TEST-EVIDENCE.md` | scenario-by-scenario recorded results |
| `PHASE-28-DATABASE-AND-MIGRATION-REPORT.md` | schema, migration and MySQL run evidence |
| `PHASE-28-FINANCIAL-INTEGRITY-REPORT.md` | money-path guarantees and their evidence |
| `PHASE-28-PERFORMANCE-AND-ACCESSIBILITY-REPORT.md` | timing measurements and accessibility review |
| `PHASE-28-TEST-AND-ACCEPTANCE-REPORT.md` | consolidated verdicts and acceptance status |

## 6. Exit criteria

* The full backend suite passes on MySQL 8.4 with no product failures (skips only for tests that
  require a capability the environment cannot provide, each named).
* The frontend lints with 0 errors, type-checks, builds and passes its Node test suites.
* Every scenario in §2 carries a verdict of PASS, NOT VERIFIED (with a reason) or DEFECT.
* Every defect found is fixed and re-verified, or reported open.
* No accepted Phase 1–27 business rule is changed by Phase 28.
* No deployment, no merge to `main`, no history rewrite.
