# GitHub Sync & Build Manager

Settings → Deployment Settings → **GitHub Sync & Build Manager** lets a Super
Administrator pull the latest changes from the GitHub repository into one
environment and build the application there. It is a real operation, not a
mock-up: it talks to the environment's own git checkout and toolchain and
records every run.

## How it fits together

```
Browser (Super Administrator)
   │  signed-in API calls (Sanctum)
   ▼
Laravel API ──► GitHub REST (optional token)   connection test, branch, commits, changed files
   │
   ├──► Deployment agent of the chosen environment
   │      • local  — the host that runs Laravel
   │      • ssh    — a VPS, restricted to approved commands
   │      • http   — the signed agent package (ServBay, shared hosting)
   │
   └──► deployment_operations  (history, live log, actor, commits)
```

The browser never sends a command. It names one of the approved operations
(`App\Services\Deployment\ApprovedOperations`); the agent builds the command
itself and runs it as an argv array without a shell.

## Prerequisites

- Deployment Management is **enabled** (the switch on the same page). While it
  is off, every endpoint below answers 404.
- You are signed in as a **Super Administrator**; every endpoint answers 403
  for anyone else.
- At least one environment is registered, and its agent answers **Test**.

## 1. Connect GitHub

Repository owner, name, URL and branch, plus a credential:

- **Fine-grained personal access token** — repository access to this one
  repository, with **Contents: Read** and **Metadata: Read**. That is enough to
  read the branch, the commits and the file list. Nothing here writes to
  GitHub.
- **No credential** — works for a public repository. The connection test then
  goes through the environment's own git (`ls-remote`), so it proves
  reachability and the branch but cannot report token permissions, and the
  changed-file list has no addition/deletion counts.

The token is encrypted at rest, never returned by the API and never logged.
`GITHUB_TOKEN` in the server environment is used as a fallback when no token is
saved in the panel.

**Test GitHub Connection** reports the repository, the branch and the latest
commit, and rejects an invalid credential with the reason GitHub gave.

## 2. Register the environments

Each environment has its own directories, branch and agent:

| Agent | Use it for | What it needs |
| --- | --- | --- |
| **Local** | the host that runs this Laravel application (VPS, staging, container) | nothing extra — the server process is the agent |
| **SSH** | a remote Linux host | SSH user, private key, restricted to the approved commands |
| **Signed HTTPS agent** | ServBay on Windows, shared hosting without SSH | the agent package in [`deploy/agent`](../../deploy/agent/README.md) |

Set the **project directory** to the checkout that should be updated
(`C:/ServBay/www/special-delicacies`, `/var/www/special-delicacies`, …) and the
frontend/backend subdirectories if they differ from `frontend` and `backend`.
**Test** reports the tools it found and their versions.

## 3. Pull Latest Changes from GitHub

1. **Refresh Repository Status** reads the deployed commit, the branch on
   GitHub and the commits and files between them.
2. **Pull Latest Changes from GitHub** asks for the confirmation phrase
   `SYNCHRONISE` and then:
   - fetches the branch (`.git/FETCH_HEAD` only — the working tree is not
     touched),
   - refuses to continue when the checkout has uncommitted changes, unless you
     tick **Snapshot the modified files first** (phrase
     `SYNCHRONISE WITH SNAPSHOT`, which stores a `git stash` entry you can
     restore),
   - merges **fast-forward only**. A diverged branch stops the run and leaves
     the previous release untouched,
   - verifies the new commit, then records the operation with the previous and
     new commit.

Tracked `.env` files are never overwritten because the merge is a
fast-forward; nothing is reset, cleaned or force-pushed. Migrations and seeders
never run as part of a synchronisation.

## 4. Build Application

Choose a scope — **Frontend**, **Backend** or **Full application** — and type
`BUILD APPLICATION`.

- **Frontend** — the package manager is read from the committed lockfile
  (`package-lock.json` → `npm ci`, `pnpm-lock.yaml` → `pnpm install
  --frozen-lockfile`, `yarn.lock` → `yarn install --frozen-lockfile`), then the
  project's own `build` script, then the generated `dist/index.html` is
  verified.
- **Backend** — `composer install` from `composer.lock` with
  `--no-dev --optimize-autoloader`, `composer validate`, and a boot check
  (`php artisan --version`).
- **Full** — both, reported together.

A build never migrates, seeds or resets the database. If the environment is
behind GitHub, the report says the build used the deployed commit.

## 5. History and logs

Every synchronisation and build is a `deployment_operations` record with the
actor, the environment, the previous and new commit, the duration, the summary
and the captured output. The page streams the live log while a run is in
flight, and the same log is available afterwards from the history table.

Only one synchronisation or build runs at a time: a second request while the
lock is held is refused with **409** instead of racing the first.

## API

All routes require `auth:sanctum`, `role:super-admin` and the deployment
middleware.

| Method | Route | Purpose |
| --- | --- | --- |
| GET | `/api/v1/admin/deployment-github` | connection settings (never the token) |
| PUT | `/api/v1/admin/deployment-github` | save owner, repository, branch, token |
| POST | `/api/v1/admin/deployment-github/test` | test the connection |
| GET | `/api/v1/admin/deployment-github/status?environment_id=` | deployed vs remote, commits, files |
| GET/POST/PUT/DELETE | `/api/v1/admin/deployment-environments` | manage environments |
| POST | `/api/v1/admin/deployment-environments/{id}/test` | probe an environment |
| POST | `/api/v1/admin/deployment-runs/sync` | synchronise (JSON) |
| POST | `/api/v1/admin/deployment-runs/sync/stream` | synchronise (server-sent events) |
| POST | `/api/v1/admin/deployment-runs/build` | build (JSON) |
| POST | `/api/v1/admin/deployment-runs/build/stream` | build (server-sent events) |
| GET | `/api/v1/admin/deployment-runs/history` | recent runs |
| GET | `/api/v1/admin/deployment-runs/{id}` | one run and its log |

## Troubleshooting

| Symptom | Cause |
| --- | --- |
| The page is a 404 | Deployment Management is switched off. |
| `403` from an endpoint | The account is not a Super Administrator. |
| Connection test fails with 401 | The token is expired, or lacks **Contents: Read**. |
| "uncommitted changes" | Commit them, or approve a snapshot. |
| "has diverged" | The checkout has local commits the branch does not; resolve it on the host. |
| "node: not found" in a build | Node.js is not on the agent host's `PATH`. |
| `409` when starting a run | Another synchronisation or build holds the lock. |
