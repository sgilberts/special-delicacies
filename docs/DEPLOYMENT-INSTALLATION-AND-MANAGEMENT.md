# Deployment Installation and Management

This guide covers the two ways the Special Delicacies backend is initialised and kept
migrated: the `deploy:install` console command used for a first installation on a server,
and the Deployment Management page a Super Administrator uses afterwards.

Both paths share one service (`App\Services\DeploymentService`), so they behave the same:
they run `php artisan migrate` and an allowlist of seeders, and they never reset, wipe or
refresh the database.

---

## 1. Prerequisites

- PHP 8.4 with the `pdo_mysql`, `bcmath`, `zip`, `pcntl`, `sockets` and `gd` extensions.
- Composer dependencies installed (`composer install --no-dev` on a server).
- A MySQL 8 database and a database user that may create tables in it.
- `APP_KEY` set. It must stay stable: it encrypts stored payment/SMS credentials.
- Shell access to the backend directory. The installer is a console command only; it is
  never reachable over HTTP, so there is no bootstrap endpoint and no bootstrap
  credential to leak, expire or reuse.

Do not point a test installation at a database that holds real data. Use a disposable
database, for example `special_delicacies_install_test`, while rehearsing.

## 2. Database configuration

Set the connection in the backend `.env` (never commit it):

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=special_delicacies_db
DB_USERNAME=<database user>
DB_PASSWORD=<database password>
```

`APP_URL` should be the API origin and `CORS_ALLOWED_ORIGINS` the frontend origin; see
[shared-hosting-deployment.md](shared-hosting-deployment.md).

The automated test suite refuses to run against `special_delicacies_db`, `erm_db` and the
other protected database names, and forces in-memory SQLite unless a disposable
`special_delicacies_*_test` database is named explicitly.

## 3. Status command

Run this first — on a brand-new database it is the only safe way to see what is missing:

```sh
php artisan deploy:install --status
```

It reads the connection, Laravel's own migration repository and the recorded deployment
state, and prints:

| Item | Meaning |
| --- | --- |
| Environment | `APP_ENV` the command is running in |
| Database | driver / database name (never a DSN or credentials) |
| Database reachable | whether `select 1` succeeded |
| Deployment initialised | whether a completed installation is recorded, and when |
| Deployment management | whether the administrator has the feature switched on |
| Bootstrap available | `yes` until a completed installation is recorded |
| Migrations applied / pending | counts from the migration repository, plus the pending file names |
| Approved seeders | each allowlisted seeder with its group and last recorded status |

The status command changes nothing, and it works before any application table exists.

## 4. Initial installation

```sh
php artisan deploy:install
```

It asks for confirmation and then:

1. checks the database connection;
2. runs `php artisan migrate --force` and re-reads the migration repository;
3. runs only the approved *essential* seeders — roles and permissions, restaurant
   settings, reservation defaults, delivery zones;
4. records `deployment.initialized_at` and `deployment.last_install_at`, switches
   Deployment Management on, and writes an `install` row to the deployment operations
   log with `actor_type = system`.

No administrator account or session is needed. Existing data is preserved: the command
never runs `migrate:fresh`, `migrate:refresh`, `migrate:reset` or `db:wipe`, and the
seeders only create what is missing.

Options:

| Option | Effect |
| --- | --- |
| `--status` | Print the status table and exit |
| `--skip-seed` | Run migrations only |
| `--with-accounts` | Also create the starter Super Administrator and the three starter staff accounts, but only if they do not exist |
| `--force` | Skip the interactive confirmation (see below) |

If a step fails the command prints a step table, exits non-zero and says the run is safe
to retry. A failure never leaves the installation marked complete.

### Bootstrap accounts

`--with-accounts` creates `super-admin@…` and the starter waiter/kitchen/delivery
accounts using the `SEED_*_PASSWORD` environment values. It never recreates an existing
account and never resets an existing password. On a server where administrators are
created another way, omit the flag.

Staff accounts must complete two-factor enrollment before the staff console accepts
their token; that is enforced for every staff API route, not only deployment.

## 5. Migration behaviour

- Only `php artisan migrate` is ever run, with `--force` in production (Laravel's
  production confirmation flag).
- The service refuses destructive command names before they reach Artisan; the guard
  exists so a future change cannot quietly add one.
- Pending migrations are read from Laravel's migration repository, so the report is
  exactly what `migrate` would apply.
- Each operation takes a cache lock for 300 seconds. A second operation answers
  HTTP 409 "Another deployment operation is already running" instead of starting a
  second migration. During a first installation, where the database cache table does not
  exist yet, the lock falls back to the file cache store so two operators still cannot
  overlap.

### Force mode

`--force` (console) or `mode: force` (the page) supplies Laravel's `--force` flag, which
only skips the interactive production confirmation. It is **not** permission to wipe or
recreate a database, and it does not change which migrations run.

## 6. Approved seeders

Only the seeders listed in `DeploymentService::SEEDERS` can be run:

| Key | Group | What it does |
| --- | --- | --- |
| `roles` | essential | Creates staff roles and permission grants; existing grants are never removed |
| `settings` | essential | Creates missing default settings only; a value an administrator changed is left untouched |
| `reservations` | essential | Creates reservation policy settings and booking categories when missing |
| `delivery_zones` | essential | Creates the starter delivery zones when none exist |
| `admin` | bootstrap | Creates the first Super Administrator only if the account does not exist |
| `staff` | bootstrap | Creates the starter waiter/kitchen/delivery accounts when missing |

An unknown name is rejected with a 422 validation error, and the console cannot be asked
to run an arbitrary seeder or an arbitrary shell command. Every seeder is idempotent, so
a retry never duplicates roles, permissions, settings, categories, zones or accounts and
never resets a password.

## 7. Deployment completion state

A completed installation is recorded as settings:

- `deployment.initialized_at` — set once an installation completes.
- `deployment.last_install_at` — the most recent completed run.
- `deployment.management_enabled` — `true` after a completed installation.

`deploy:install --status` reports "Bootstrap available: no (already installed)" once the
first two exist. The state lives in the database, so it survives restarts, cache clears
and deployments.

## 8. Deployment Settings on the public website

Deployment Settings is a public page at `/deployment-settings`. It is linked from the
public footer immediately before the customer and staff portal links, and it opens
without a session: anyone may read the deployment health, migration counts, approved
seeder list and recent operation results.

- `GET /api/v1/deployment/availability` — always answers, with `{"data":{"enabled":…}}`.
  The footer and the page use it to decide whether the page exists.
- `GET /api/v1/deployment/overview` — the public read the page renders. It answers
  **404** while the feature is off, and never includes an administrator identity, a URL
  list, a credential or environment file content.
- `/admin/deployment/*`, `/admin/deployment-settings` and
  `/admin/deployment-actions/*` — the Super Administrator endpoints that run migrations,
  seeders, maintenance commands and hosting URL changes.
- `PUT /admin/deployment-settings` writes `APP_URL`, `CORS_ALLOWED_ORIGINS`,
  `SANCTUM_STATEFUL_DOMAINS` and, when supplied, `FRONTEND_URL`, `REVERB_HOST`,
  `REVERB_PORT` and `REVERB_SCHEME` to the backend environment file. Credentials
  (application keys, Reverb secrets, database passwords) are never read or written.

The old administrator URL `/admin/deployment` forwards to the public page so bookmarks
keep working, and the entry no longer appears in the administrator navigation.

Because the storefront is a single-page application, the disabled page is enforced in
two places: the overview endpoint answers 404, and the page itself renders the 404
screen when the availability flag is false, so a bookmark or a refresh shows "Page not
found" rather than the interface. The static HTML shell of the SPA is served by the web
server and cannot itself carry a 404 status; every deployment API behind it does.

## 9. Enabled by default

`deployment.management_enabled` is **enabled** unless a Super Administrator switches it
off:

- a fresh installation writes `true`;
- a missing or null value reads as enabled, and the
  `2026_12_29_000003_default_deployment_management_enabled` migration initialises an
  existing installation with `true`;
- an explicit `false` is preserved and never overwritten by a migration or a re-install.

The backend is the only source of truth: the frontend reads the availability endpoint
and never assumes the feature is on.

## 10. Enabling and disabling Deployment Management

A Super Administrator can switch it from either place:

1. **Deployment Settings** itself — the *Deployment Management Availability* control
   with its Enabled and Disabled buttons. Disabling succeeds for the current session and
   confirms; the footer link disappears immediately and the next request answers 404.
2. **Settings → Deployment Management** in the staff console — the switch that stays
   reachable while the feature is off, so disabling never locks the administrator out.

Both write the same setting through the same service, which records the change in the
audit log and dispatches the frontend availability event.

## 11. Access enforcement

| Caller | Deployment operation API | Public page and overview |
| --- | --- | --- |
| Anonymous | 401 | Page and overview load while enabled |
| Customer account | 403 "Staff account required." | Read-only page |
| Staff without the Super Administrator role | 403 "Forbidden. Insufficient role privileges." | Read-only page |
| Super Administrator, feature on | 200 | Page with the operation controls |
| Anyone, feature off | 404 "Not found." | 404 page; the footer link is removed |

Two middleware layers enforce this on the API: the feature switch
(`deployment.enabled`, which answers 404 so a direct URL reveals nothing) and the
Super Administrator role check. The public availability endpoint is the only route that
answers while the feature is off, because it is what the footer reads.

## 12. Security restrictions

- No HTTP bootstrap endpoint: initial installation requires shell access to the server.
- Only `migrate`, the approved seeders, `optimize`, `optimize:clear` and `storage:link`
  can be run from the console or the page. There is no shell execution, no free-text
  command, no arbitrary SQL and no class name supplied by the caller.
- `optimize` and `optimize:clear` only write and clear compiled configuration, route and
  view caches. `storage:link` creates the public disk directory and the symlink. None of
  them touch records, uploads or configuration.
- Migration and seeder runs are serialised by the cache lock.
- Captured output is sanitised (`password=`, `secret=`, `token=`, `api_key=` become
  `[redacted]`), truncated, and never includes a DSN; logs record the action, actor,
  environment and outcome only.
- An operation record is best effort: if the database cannot be written (unreachable, or
  not migrated yet) the run still reports its real result instead of a second exception.

## 13. Recovery after an interrupted installation

The installer is safe to re-run; there is no partial state it cannot finish.

1. Run `php artisan deploy:install --status` and read the failing item.
2. Fix the cause — usually database credentials, a missing extension, or disk space.
3. Run `php artisan deploy:install` again (add `--force` in a non-interactive shell).
   Already-applied migrations are skipped, already-created seeders create nothing new,
   and customised settings are left alone.
4. If the run reports "Another deployment operation is already running", wait for the
   other run to finish (the lock expires after 300 seconds at the latest).
5. Only when a migration itself is broken: fix the migration and re-run. Never "repair"
   a database with `migrate:fresh` or `db:wipe` — that destroys data.
