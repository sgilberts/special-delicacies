# PHASE 28 — DATABASE AND MIGRATION REPORT

**Phase:** 28 — Full-system integration, end-to-end QA and release-readiness validation
**Engine under test:** MySQL 8.4.13 (containerised `mysql:8.4`), plus the in-memory SQLite test
profile for the fast path
**Verification pass:** 2026-12-01, branch `mysql-regression-run`, HEAD `cf10a47`
**Status:** evidence recorded; the phase is not declared accepted (owner decision)

---

## 1. Schema inventory

| Item | Value |
|---|---|
| Migration files | 111 (`backend/database/migrations/`) |
| Tables in a freshly migrated schema | 166 |
| Latest migration | `2026_12_11_000001_raise_reservation_max_duration_to_24_hours` |
| Test profiles | `phpunit.xml` (SQLite `:memory:`), `phpunit.mysql.xml` (MySQL) |

The schema covers identity and RBAC, catalogue and menu, orders and payments, commercial
documents, organisations and contracts, reservations, inventory, procurement, recipes and
production, kitchen, delivery, CRM/loyalty/marketing, financial management and Phase 27
intelligence.

## 1. Destructive-run protection

`Tests\TestCase::createApplication()` forces the test environment before the framework boots and
**forces SQLite `:memory:` unless `BASE44_MYSQL_TEST_DATABASE` names a disposable database.** A
second guard (`assertSafeTestDatabase`) re-checks immediately before `RefreshDatabase`,
`DatabaseMigrations` or a seeder runs.

A MySQL database is accepted only when its name matches `special_delicacies_*_test` and is not one
of the protected names (`special_delicacies`, `special_delicacies_db`, the stage-4 acceptance
databases and `special_delicacies_preview_test`). Any other target aborts the run with a
`RuntimeException`.

**Consequence for operators:** exporting `DB_CONNECTION=mysql` alone does **not** run the suite on
MySQL — `Tests\TestCase::createApplication()` overwrites it back to SQLite. A MySQL run requires:

```bash
BASE44_MYSQL_TEST_DATABASE=special_delicacies_mysql_chunk1_test \
  vendor/bin/phpunit -c phpunit.mysql.xml <test files>
```

This is the mechanism used for the run recorded in §5.

## 1. Schema inventory

| Item | Value |
|---|---|
| Migrations | 111 files (`backend/database/migrations`) |
| Tables in a fully migrated schema | 166 (measured on `special_delicacies_mysql_chunk3_test` after `migrate:fresh`) |
| Seeders | `AdminUserSeeder`, `DatabaseSeeder`, `DeliveryZoneSeeder`, `ReservationSeeder`, `RestaurantSettingSeeder`, `RoleAndPermissionSeeder`, `StaffUserSeeder` |
| Latest migration | `2026_12_11_000001_raise_reservation_max_duration_to_24_hours.php` |

All Phase 28 migrations are additive or data-only; none drops or rewrites an existing table.

## 1. Migration inventory

111 migration files, `0001_01_01_000000` … `2026_12_11_000001`. Phase 28 itself adds one
data-only migration:

| Migration | Change | Reversible |
|---|---|---|
| `2026_12_11_000001_raise_reservation_max_duration_to_24_hours` | Moves `restaurant_settings.reservation_max_duration_minutes` from the provisional `240` to the approved `1440` **only when it still holds the provisional value**; `down()` restores `240` only when the value is `1440` | Yes — data-only, idempotent, never touches reservation records |

Owner-configured values are left untouched in both directions, so the migration cannot overwrite a
deliberate policy change.

## 1. Migration inventory

| Item | Value |
|---|---|
| Migration files | 111 |
| Tables created in the fully migrated schema | 166 |
| New migrations in Phase 28 | 1 (`2026_12_11_000001_raise_reservation_max_duration_to_24_hours`) |
| Existing migrations modified in Phase 28 | 3 (`down()` ordering only — see §4) |

## 2. Disposable MySQL profile

`backend/phpunit.mysql.xml` pins the MySQL connection for the suite. The authoritative switch is
the environment variable read by `Tests\TestCase`:

```
BASE44_MYSQL_TEST_DATABASE=special_delicacies_mysql_chunkN_test
```

Because PHPUnit resolves `bootstrap="vendor/autoload.php"` and test-suite directories relative to
the configuration file, a copy of the config placed outside `backend/` must use absolute paths.
The Phase 28 run generated a temporary copy inside the container for each chunk rather than adding
files to the repository.

## 3. Rollback ordering — defect D-28-02

**Symptom.** `php artisan migrate:rollback` failed on MySQL with a `QueryException` while dropping
an index. MySQL will not drop an index while a foreign key depends on it.

**Cause.** Three legacy migrations dropped a covering index before the foreign key that uses it:

| Migration | Original `down()` | Corrected `down()` |
|---|---|---|
| `2026_11_25_000002_add_customer_id_to_orders_table` | `dropIndex` → `dropConstrainedForeignId` | `dropForeign(['customer_id'])` → `dropIndex` → `dropColumn` |
| `2026_11_25_000006_add_organisation_to_customer_audit_logs` | `dropIndex` → `dropConstrainedForeignId` | `dropForeign(['organisation_id'])` → `dropIndex` → `dropColumn` |
| `2026_11_25_000010_create_payment_allocation_tables` | indexes dropped before the foreign keys they back | both `dropForeign` calls first, then the indexes, then `dropColumn([...])` |

`up()` behaviour is untouched; SQLite tolerated the old order, which is why the defect surfaced
only on the MySQL profile.

## 5. MySQL 8.4.13 regression run — results

Executed 2026-12-01 at HEAD `cf10a47` against four disposable databases
(`special_delicacies_mysql_chunk{1..4}_test`), each migrated by the suite itself. Each chunk is a
separate PHPUnit process with its own database because a single process exceeds the CLI memory
limit and because committed concurrency fixtures must not leak between chunks.

| Chunk | Tests | Assertions | Result | Duration |
|---|---|---|---|---|
| 1 | 278 | 2,352 | OK | 1m 21.9s |
| 2 | 284 | 1,593 | OK | 1m 41.4s |
| 3 | 292 | 1,338 | OK | 1m 15.5s |
| 4 | 296 | 1,781 | OK | 1m 24.8s |
| **Subtotal** | **1,150** | **7,064** | **0 failures, 0 skipped** | |
| Concurrency process (`BASE44_MYSQL_CONCURRENCY=1`) | 7 | 14 | OK | 4m 18.4s |
| **Total** | **1,157** | **7,078** | **0 failures** | |

The concurrency process runs `ReservationConcurrencyTest` (five forked-process races: two bookings
for one table, venue-wide versus table booking, duplicate idempotency key, simultaneous deposit
checkout, duplicate payment callback) and `Inventory\StockConcurrencyTest` (row lock blocks a
second writer; quantity columns keep three decimals on MySQL). These are the only tests that
require `pcntl` and a real MySQL connection; run in the shared process they self-skip with an
explicit reason rather than passing silently.

### 3.1 A note on the run that was discarded

An earlier attempt exported only `DB_CONNECTION=mysql` and changed `DB_DATABASE` in a copy of the
MySQL profile. It reported success, but `Tests\TestCase` had already forced SQLite `:memory:`,
so it was a SQLite run in disguise. The numbers above were produced **with
`BASE44_MYSQL_TEST_DATABASE` set**, which is the only supported way to select MySQL, and are
therefore the authoritative evidence for locking, unique-index and decimal behaviour. The SQLite
profile remains the fast default and passed as recorded in the integration evidence (§K1).

## 4. Migration verification performed

### 4.1 Full up → down → up cycle

On a disposable database (`special_delicacies_mysql_chunk3_test`):

```
php artisan migrate:fresh --force     # 111 migrations applied
php artisan migrate:rollback --force  # all 111 rolled back, in reverse order
php artisan migrate --force           # all 111 re-applied
```

All three steps completed without error. This is the evidence that the three `down()` ordering
fixes (D-28-02) work: MySQL refuses to drop an index a foreign key still depends on, so each of
these migrations now drops the constraint first:

| Migration | Change |
|---|---|
| `2026_11_25_000002_add_customer_id_to_orders_table` | `dropForeign(['customer_id'])` before `dropIndex('orders_customer_created_index')`, then `dropColumn` |
| `2026_11_25_000006_add_organisation_to_customer_audit_logs` | `dropForeign(['organisation_id'])` before `dropIndex('customer_audit_org_created_index')` |
| `2026_11_25_000010_create_payment_allocation_tables` | both foreign keys dropped before the three covering indexes, then a single `dropColumn([...])` |

### 4.2 Repeated schema builds

Every one of the 1,150 MySQL tests builds its schema through `RefreshDatabase` or
`DatabaseMigrations`; the four chunk databases were migrated from empty at least twice each during
this phase, and the concurrency process runs `migrate:fresh` before and after each case.

## 5. Data-safety observations

* The suite never touched `special_delicacies_db` (the preview database). The protected-database
  guard would have aborted the run had a target resolved to it.
* The disposable chunk databases are left in place (migrated, no application data) so a later run
  can reuse them; they contain only schema and, after the concurrency process's final
  `migrate:fresh`, no rows.
* No migration in Phase 28 rewrites or deletes application records. The single data change is the
  reservation duration policy row, guarded on its previous value.
