# Phase 26 — Test and Acceptance Report

Final verification of Phase 26 (Contracts, Subscriptions and Recurring Meal
Services). This report records what was run, on what, and with what result. It
does not accept the phase on the owner's behalf.

---

## 1. Branch, HEAD and working tree

| Item | Value |
| --- | --- |
| Branch | `verify-phase-26` |
| HEAD | `2df9c6a9c2f1c5a5e24d14f131dbe589da5eea9e` |
| HEAD subject | `Merge pull request #43 from sgilberts/recurring-meal-services` |
| Phase 26 implementation commit | `817dd71` |
| Merged Phase 25 baseline | `ea51f07` (PR #42) |
| Working tree before the work | Clean |
| Working tree after the work | Only the Phase 26 documentation files added under `docs/` |
| History operations | None — no reset, rebase, amend, force-push, stash or clean |
| Merge / deployment | None |

The Phase 26 feature branch (`recurring-meal-services`) was merged through PR #43
into this line; the verification branch sits on that merge commit, so the whole
Phase 26 implementation plus the merged Phase 25 baseline were present and
untouched throughout.

---

## 2. Test environment

| Item | Value |
| --- | --- |
| Database engine | **MySQL** (`mysql:8.4` image) |
| Server version | **8.4.13** (reported by `SELECT VERSION()` and by the app connection) |
| Storage engine / collation | InnoDB, `utf8mb4_unicode_ci` |
| PHP | 8.4.28 (CLI, `php:8.4-cli` based image with `pdo_mysql`, `bcmath`, `gd`) |
| Laravel | 13 (`laravel/framework ^13.0`), PHPUnit 12.5.45 |
| Frontend | React 19 + TypeScript + Vite (Node 22 container) |

### Isolated databases created for this verification

| Database | Purpose |
| --- | --- |
| `phase26_verify` | Migration up → inspect → rollback → inspect → reapply |
| `phase26_mysql_test` | Phase 26 feature tests and integration tests on MySQL |
| `phase26_conc` | Parallel generation / order concurrency harness |
| `phase26_browser` | The running application used for browser checks |

Connection was positively verified before any migration ran:

```
connected=yes db=phase26_verify version=8.4.13
```

### Protected database

`special_delicacies_db` was **not accessed or modified**. No connection was made
to it, no migration, seed, test or query ran against it, and the application was
pointed at `phase26_browser` through a temporary Compose override instead. The
only server-level command executed was `SHOW DATABASES` (metadata), used to
confirm the isolated databases existed.

---

## 3. Migration verification (MySQL 8.4.13, `phase26_verify`)

All commands were run in a one-off API container against the isolated database:

```
docker compose … run --rm --no-deps -T \
  -e DB_CONNECTION=mysql -e DB_HOST=mysql -e DB_PORT=3306 \
  -e DB_DATABASE=phase26_verify -e DB_USERNAME=… -e DB_PASSWORD=… \
  api sh -ec 'cd /app/backend && php artisan migrate --force'
```

### 3.1 Apply

`php artisan migrate --force` → **108 migrations applied**, including:

```
2026_12_09_000001_create_phase_26_contract_tables ......... DONE
2026_12_09_000002_add_phase_26_contract_permissions ....... DONE
```

Schema inspection (`information_schema`):

| Check | Result |
| --- | --- |
| Phase 26 tables | **8** — `service_contracts`, `service_contract_locations`, `service_contract_events`, `service_contract_amendments`, `recurring_service_plans`, `recurring_service_plan_events`, `recurring_service_occurrences`, `recurring_service_occurrence_events` |
| Engine / collation | InnoDB / `utf8mb4_unicode_ci` on all eight |
| Foreign keys | **37** |
| Unique index entries | **16** (8 primary keys + 8 unique constraints) |
| Secondary index rows | **50** |
| Check constraints | 0 (none declared; integrity is carried by FK, unique and NOT NULL constraints) |
| Phase 26 permissions | **8** |
| Column counts | contracts 37, locations 12, contract events 11, amendments 16, plans 32, plan events 11, occurrences 33, occurrence events 11 |

Key constraints confirmed by name:

- `recurring_service_occurrences_occurrence_key_unique` on `occurrence_key`
- `service_contracts_reference_unique`, `recurring_service_plans_reference_unique`,
  `recurring_service_occurrences_reference_unique`
- `service_contract_amendments_version_unique` (`service_contract_id`, `version`)
- `service_contract_locations_label_unique` (`service_contract_id`, `label`)
- `occ_location_fk` and `occ_event_occurrence_fk` — explicit short names for
  MySQL's 64-character identifier limit
- Delete rules: `RESTRICT` from contract/plan/organisation parents to committed
  service records; `CASCADE` from contract → events/amendments/locations and
  occurrence → occurrence events; `SET NULL` for actor and optional links

### 3.2 Roll back (reverse order)

Step 1 — permissions migration first (it depends on nothing, but was applied last):

```
php artisan migrate:rollback --path=database/migrations/2026_12_09_000002_add_phase_26_contract_permissions.php --force
```

| Check | Result |
| --- | --- |
| Migrations recorded | 108 → **107** |
| Phase 26 tables | **8** (unchanged — only the permission migration was reverted) |
| Phase 26 permissions | **0** |
| `permission_role` links to them | **0** |
| Core tables (`users`, `organisations`, `orders`, `commercial_documents`, `production_jobs`) | all still present |

Step 2 — tables migration:

```
php artisan migrate:rollback --path=database/migrations/2026_12_09_000001_create_phase_26_contract_tables.php --force
```

| Check | Result |
| --- | --- |
| Migrations recorded | 107 → **106** |
| Phase 26 tables | **0** |
| Phase 26 foreign keys | **0** |
| Leftover `occurrence_key` index | **0** |
| Core tables | all still present |

> **Observed quirk:** with `--path=<file>`, Laravel also lists the other
> migrations of the same batch as `Migration not found` because they fall outside
> the given path. They were **not** rolled back — proved by the migration count
> (107 after the first rollback, 106 after the second) and by the intact core
> tables. A single `php artisan migrate:rollback --step=2` produces the same
> reverse-order result without those informational lines.

### 3.3 Reapply

`php artisan migrate --force` → both Phase 26 migrations applied again in
**batch 2**, and the schema was recreated identically:

| Check | After reapply |
| --- | --- |
| Phase 26 tables | **8** |
| Foreign keys | **37** |
| Unique index entries | **16** |
| Secondary index rows | **50** |
| Phase 26 permissions | **8** |
| Migrations recorded | **108** |

**Verdict: up → down → reapply verified on MySQL 8.4.13, with no residue and no
failure at any step.**

---

## 4. D26-14 — the scheduler question

### Exact wording (`docs/PHASE-26-OWNER-DECISIONS.md`, D26-14)

> **Question.** How far ahead are occurrences generated, and are they automatic,
> on demand, rolling or post-confirmation?
>
> **Safe default implemented.** On demand through
> `POST /admin/recurring-plans/{plan}/generate` (staff with
> `recurring_meals.generate`), with an optional window and a **14-day rolling
> default**, capped at 92 days, clamped to today, the plan dates and the contract
> end date. Generation never creates a past date and never duplicates an
> occurrence. Orders are generated only from **confirmed** occurrences.
>
> **Approval status.** Awaiting confirmation of the 14-day default window and
> whether a scheduler should call the same idempotent endpoint later.

### Resolution status: **NOT APPROVED**

The register records the decision as *awaiting owner confirmation*, and the
phase-level statement is *“all defaults below are awaiting owner confirmation.”*
Nothing in the repository records an approval of the generation window or of a
scheduling policy.

Consequences applied:

- **Automatic scheduled generation remains disabled.** No scheduled command,
  queue job or worker generates occurrences or orders.
- The manual/API path is the only generation path, and it was the only path
  verified.
- No cut-off time, time zone, generation horizon or frequency was invented; the
  14-day default and 92-day cap are the values the register already records as a
  safe default, not an owner decision.

---

## 5. Scheduler verification

`backend/routes/console.php` schedules exactly two commands:

```
Schedule::command('reservations:expire-holds')->everyMinute()->withoutOverlapping();
Schedule::command('kitchen:scan-delays')->everyFiveMinutes()->withoutOverlapping();
```

A repository-wide search of `routes/console.php` and `app/Console/` for
`recurring` or `contract` returns **no match**. There is therefore no scheduler
invocation, retry, overlap or concurrency to test — scheduling is disabled by
design until D26-14 is approved.

What was verified instead is the property a future scheduler would depend on:
**repeated and concurrent invocation of the idempotent generation endpoint
cannot duplicate work** (§7).

---

## 6. Automated test results

### 6.1 Phase 26 feature tests on MySQL 8.4.13

```
vendor/bin/phpunit -c <mysql config> --filter ContractRecurringServiceTest
```

**OK — 7 tests, 86 assertions.** Covered:

1. contract lifecycle with independent approval and full history;
2. occurrence generation is idempotent and never duplicates;
3. quantity confirmation preserves history and enforces the agreed minimum;
4. an occurrence generates exactly one order and is idempotent, with the
   contract price snapshot preserved;
5. an organisation representative cannot reach another organisation's contract;
6. an organisation representative can confirm the quantity of their own contract;
7. an operational role without a contract permission is refused (403).

### 6.2 Integration tests on MySQL 8.4.13

```
vendor/bin/phpunit -c <mysql config> \
  tests/Feature/ContractRecurringServiceTest.php \
  tests/Feature/OrderTest.php \
  tests/Feature/OrganisationOrderTest.php \
  tests/Feature/CorporateMealOrderTest.php \
  tests/Feature/PaymentAllocationTest.php \
  tests/Feature/Phase16CommercialWorkflowTest.php \
  tests/Feature/FinancialManagementTest.php
```

**OK — 67 tests, 423 assertions.** This exercises the existing order, corporate
order, commercial-document and payment-allocation behaviour on the same MySQL
schema that contains the Phase 26 tables.

### 6.3 Full backend suite (SQLite in-memory, the project default)

```
vendor/bin/phpunit
```

**OK — 1129 tests, 6882 assertions, 7 skipped, 0 failures** (1 m 12 s).

The 7 skips are pre-existing concurrency tests that require a disposable MySQL
database by design:

- `Inventory\StockConcurrencyTest` (2) — gated on `BASE44_MYSQL_CONCURRENCY=1`
- `ReservationConcurrencyTest` (5) — gated on a disposable MySQL test database

They are not Phase 26 tests and were not introduced or changed by this phase.

### 6.4 Frontend

| Check | Command | Result |
| --- | --- | --- |
| TypeScript project build | `npx tsc -b` | exit 0, no diagnostics |
| Lint | `npm run lint` (oxlint) | **0 errors**, 156 warnings across 216 files (existing React-compiler/style advisories; 4 of them in Phase 26 files) |
| Production build | `npm run build` (`tsc -b` + Vite build + postbuild) | exit 0, `dist/` produced, SPA fallback written |

### 6.5 Regression coverage relevant to the integration

The full suite above includes the existing order, production, inventory, kitchen
and financial suites, for example: `OrderTest`, `DuplicateOrderTest`,
`OrganisationOrderTest`, `CorporateMealOrderTest`, `ProductionJobGenerationTest`,
`ProductionLifecycleTest`, `ProductionDispatchTest`, `ProductionDietarySafetyTest`,
`ProductionBroadcastAndAuthorizationTest`, `SchoolOrderCommercialAndProductionTest`,
`Inventory\*` (9 files), `Kitchen\KitchenDisplayTest`,
`Kitchen\KitchenRealTimeTest`, `Finance\*` (6 files),
`PaymentAllocationTest`, `FinancialManagementTest`, `Delivery\*` (6 files).

### 6.6 Contract-to-order workflow uses the existing pipeline

Verified by reading the implementation and by the schema:

- `OccurrenceOrderService` writes one `orders` row, its `order_items` and
  `order_status_history` — the same records the corporate and school intake
  services write — then calls
  `ProductionJobService::attemptSyncFromOrder()`.
- The order carries `idempotency_key = occ-<sha1(occurrence_key)>`; the second
  request returns the existing order (`created: false`).
- The order item uses the occurrence's frozen `unit_price`, never the menu price.
- **No new financial table exists.** The eight Phase 26 tables hold no invoice,
  payment, receipt or ledger data; contract financial figures are read from
  `orders.commercial_document` through `PaymentAllocationService`.

**No parallel order, invoice or financial ledger was introduced.**

---

## 7. Concurrency verification (MySQL 8.4.13, `phase26_conc`)

A disposable harness created one active contract, one active plan (daily lunch,
unit price 25.00, default quantity 40) and one staff user with the Phase 26
permissions, then ran independent PHP processes against the real services and the
real MySQL schema.

### 7.1 Concurrent occurrence generation — 6 processes, same plan and date

| Observation | Result |
| --- | --- |
| Processes that reported `created: 1` | **1** |
| Processes that reported `created: 0, skipped: 1` | **5** |
| Occurrences in the database afterwards | **1** |
| Stored key | `P1|2026-12-01|L1|lunch` |
| Sequential repeat afterwards | `created: 0, skipped: 1`; still 1 occurrence |

The unique `occurrence_key` plus the `lockForUpdate`/unique-race handling holds:
overlapping execution produces exactly one service event.

### 7.2 Concurrent order generation — 6 processes, same confirmed occurrence

| Observation | Result |
| --- | --- |
| Processes that reported `created: true` | **1** |
| Processes that returned the existing order | **5** |
| Orders in the database afterwards | **1** |
| Occurrence `order_id` | set to that single order |
| Occurrence events | `generated`, `quantity_confirmed`, `order_generated` |

Duplicate request handling, retries and concurrent generation are therefore
verified at the database level on MySQL, not inferred from SQLite.

---

## 8. Browser verification

Run in the platform preview browser against the running application (Vite dev
server on port 3000, Laravel API on port 8000) pointed at the disposable
`phase26_browser` database. The preview held no saved session, so the seeded
development super-admin was signed in through the real login form.

| # | Step | Result | Evidence |
| --- | --- | --- | --- |
| 1 | Sign in (`super-admin@special-delicacies.local`) | Landed on `/admin` | script assertion |
| 2 | Open **Service Contracts** | Page renders with heading, policy banner, filters, empty state | screenshot 3 |
| 3 | **New contract** → fill dialog → **Create draft** | Contract `CTR-0001` created and listed: *Phase 26 verification contract*, Verification Corp, Corporate, open-ended from 2026-12-01, **DRAFT**, Monthly | screenshot 1 |
| 4 | Open **Recurring Meals** | Page renders: policy banner, *Service occurrences* / *Recurring plans* tabs, filters, generate-orders control | screenshot 2 |
| 5 | Mobile 375 px — Service Contracts | Renders; `scrollWidth 375 = clientWidth 375` → no horizontal overflow | screenshot 4 |
| 6 | Mobile 375 px — Recurring Meals | Renders; no horizontal overflow | earlier capture |
| 7 | Console / failed requests | No console errors, no failed network requests | script assertion |

Captures (public URLs):

1. Contract created and listed —
   https://media.base44.com/images/public/preview_lens/6b0a0df6d83dfcc0f598c070/be4e735e57c20ddc81b34cdb568b0cd1_preview-lens-cc9a5e89-b798-4570-a533-1da8286a0a69.png
2. Recurring meals workspace —
   https://media.base44.com/images/public/preview_lens/6b0a0df6d83dfcc0f598c070/951e74309302d1901c365f5d9fd4af5a_preview-lens-effbc433-cb52-4144-8462-b342e20f52ce.png
3. Service contracts register —
   https://media.base44.com/images/public/preview_lens/6b0a0df6d83dfcc0f598c070/05e2d5ac015b4c81e3ad4ec5eeb292ef_preview-lens-c1b7c1f3-e929-4613-a09d-d52f564aea8a.png
4. Service contracts on mobile —
   https://media.base44.com/images/public/preview_lens/6b0a0df6d83dfcc0f598c070/ef8be4bfd8743103ede24ef7f899bea5_preview-lens-ae56489b-a47c-4372-9978-e55775c4e006.png

### What the browser run did **not** cover

- The approval / activation buttons, plan creation, occurrence generation,
  quantity confirmation and order generation were **not** driven through the UI.
  They are covered by the automated tests and the MySQL concurrency run instead.
- The organisation-representative screen was not opened in the browser (it needs a
  customer session and an organisation membership); it is covered by tests 5–6.
- Amendments and renewal were not exercised anywhere except by reading the code
  (§10).

### Test data cleanup

The verification contract, its fixture organisation and customer, and the
subsequent occurrences were removed by re-seeding the disposable database
(`migrate:fresh --seed`). Final state: 0 contracts, 0 organisations, 0 customers,
0 occurrences, 4 seeded staff accounts. Nothing was left behind in any database.

---

## 9. Documentation completed in this pass

| Document | State |
| --- | --- |
| `docs/PHASE-26-IMPLEMENTATION-REPORT.md` | **Created** |
| `docs/PHASE-26-API.md` | **Created** |
| `docs/PHASE-26-CONTRACT-MANAGEMENT-GUIDE.md` | **Created** |
| `docs/PHASE-26-RECURRING-MEALS-GUIDE.md` | **Created** |
| `docs/PHASE-26-CORPORATE-MEALS-GUIDE.md` | **Created** |
| `docs/PHASE-26-SCHOOL-MEALS-GUIDE.md` | **Created** |
| `docs/PHASE-26-BILLING-AND-INTEGRATION-GUIDE.md` | **Created** |
| `docs/PHASE-26-TEST-AND-ACCEPTANCE-REPORT.md` | **Created** (this document) |
| `docs/PHASE-26-DISCOVERY-AND-DESIGN.md` | Retained unchanged |
| `docs/PHASE-26-OWNER-DECISIONS.md` | Retained unchanged |
| `docs/PHASE-26-IMPLEMENTATION-PLAN.md` | Retained unchanged |
| `docs/PHASE-26-DEPENDENCY-REGISTER.md` | Retained unchanged |

No application source, migration, test or configuration file was changed in this
pass — only documentation was added.

---

## 10. Remaining limitations and open owner decisions

### Limitations found during verification

1. **Amendments and renewal have no automated test** and were not driven in the
   browser. Both are implemented and were read line by line, but they are
   reported as *implemented, not automatically verified*.
2. **Amendment effective date.** The `effective_date` is stored and displayed, but
   `applyAmendment()` applies the change (and bumps the plan version) at
   **approval** time, not on the effective date. If the intent is “terms change
   from 1 January”, the approval itself must happen on/after that date, or the
   behaviour must be changed.
3. **Occurrence `dietary_breakdown`** is a reserved JSON column that no Phase 26
   code writes; per-dietary-category quantities are not implemented.
4. **School delivery-location link.** A contract location may reference a Phase 14
   `school_delivery_locations` row, but the order generator decides delivery from
   the contract location's `delivery_zone_id` + address only.
5. **Contract financial history** appears only for occurrences already linked to a
   commercial document by the existing workflow; Phase 26 never sets that link.
6. **Lint warnings.** 156 warnings (0 errors) across the app, four in Phase 26
   files.
7. **Observation, not a defect:** during rapid scripted navigation the preview
   logged repeated `GET /api/v1/content` and `GET /api/v1/auth/me` calls. No
   Phase 26 code calls either endpoint and no error resulted; it was not
   investigated further because it is outside this phase.

### Owner decisions still open (from `PHASE-26-OWNER-DECISIONS.md`)

| ID | Open question | Effect while open |
| --- | --- | --- |
| D26-02 | Permission mapping; should independent approval apply to super-admin | Super-admin may self-approve |
| D26-03 | Overlap rule and manual expiry | Overlap refused; nothing expires automatically |
| D26-04 | Whether contract price may differ from menu price | Contract price is authoritative |
| D26-05 | Frequency set and month-end clamping; holiday calendar | No holiday calendar |
| D26-06 | Min/max enforcement | Out-of-range confirmation refused |
| D26-07 | 48-hour default cut-off and late-change rule | Late change needs `recurring_meals.manage` |
| D26-08 | Attendance-driven billing adjustment | None produced |
| D26-09 | Billing frequency and invoice issuance | No automatic invoice |
| D26-10 | Invoice terms / credit for organisations | Phase 25 stays authoritative |
| **D26-14** | **Generation window and whether a scheduler may call the endpoint** | **No scheduler; manual generation only** |
| D26-15 | Amendment workflow; customer notification of price changes | No notification sent |
| D26-16 | Financial treatment of cancellation / missed service | No credit or refund |
| D26-18 | Signed documents / e-signature | Not implemented |
| D26-19 | Service reporting targets | No utilisation or SLA reporting |

---

## 11. Confirmations

- **Protected database:** `special_delicacies_db` was not accessed or modified.
  All migration, test, concurrency and browser work used databases created for
  this verification.
- **No merge:** no pull request was merged.
- **No deployment:** nothing was deployed, published or promoted.
- **No history rewrite:** no reset, rebase, amend, force-push, stash or clean.
- **No source change:** this pass added documentation only.

---

## 12. Classification

### CONDITIONALLY READY

Everything this verification set out to prove passed on MySQL 8.4.13 and in the
browser: migrations apply, roll back in reverse order and reapply cleanly; the
Phase 26 tests and the relevant integration suites pass on MySQL; concurrent
generation and order creation produce exactly one record; the admin screens render
and create a contract end to end; the frontend type-checks, lints without errors
and builds.

Acceptance is conditional on two things the owner controls:

1. **The open decisions** — above all **D26-14**, without which scheduled
   generation stays off, and the financial decisions D26-08/09/16 that keep
   billing manual.
2. **Amendments and renewal**, which are implemented but have no automated test;
   either add coverage or accept them as code-verified only.

Phase 26 is **not** marked accepted. The owner's decision is awaited.
