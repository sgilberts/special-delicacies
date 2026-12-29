# Special Delicacies - Installation and Development Guide

## 1. Purpose

This document describes the local development environment and operational instructions established for Special Delicacies.

---

## 2. Required Environment

- **Operating System:** Windows
- **Local Web Stack:** ServBay
- **PHP:** 8.4.26 (or compatible Laravel 13 PHP version)
- **Composer:** 2.11.1+
- **Node.js:** 26.13.1+
- **npm:** 11.20.0+
- **Database Engine:** MySQL 8.4.11
- **Git:** 2.56.0+

---

## 3. Project Location and Structure

`C:\ServBay\www\projects\special-delicacies`

Main directories:
- `frontend/` — React 19 + TypeScript + Vite frontend
- `backend/` — Laravel 13 backend
- `docs/` — Project documentation

---

## 4. Local Domains

- **Frontend:** `https://special-delicacies.local`
- **Backend:** `https://api.special-delicacies.local`
- **API Base:** `https://api.special-delicacies.local/api/v1`

*Note: ServBay provides the local web server environment. Do not use `php artisan serve` as a substitute for the configured local domains.*

---

## 5. Backend Setup and Migrations

Open PowerShell and navigate to the backend directory:

```powershell
cd C:\ServBay\www\projects\special-delicacies\backend
```

### 5.1 Environment Configuration
Verify that `backend/.env` is configured for the dedicated database:

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=special_delicacies_db
DB_USERNAME=your_database_username
DB_PASSWORD=your_database_password
SYSTEM_ADMIN_DEFAULT_PASSWORD=Admin@123456/AdminPassword123!
```


*Important: The database `erm_db` belongs to an external project. Never migrate, alter, or touch `erm_db`.*

### 5.2 Execute Database Migrations
Run the migrations to create the current application schema, including the online payment gateway configuration table:

```powershell
php artisan migrate
```

Verify migration status:

```powershell
php artisan migrate:status
```

On a server, use the deployment installer instead of running the two commands by hand. It
checks the connection, applies pending migrations, runs only the approved seeders and
records deployment completion, and it is safe to re-run:

```powershell
php artisan deploy:install --status   # read-only report, works before any table exists
php artisan deploy:install            # initial installation (add --with-accounts for the starter accounts)
```

See [DEPLOYMENT-INSTALLATION-AND-MANAGEMENT.md](DEPLOYMENT-INSTALLATION-AND-MANAGEMENT.md)
for force-mode semantics, the approved seeder allowlist, access enforcement and recovery
after an interrupted installation.

### 5.3 Seed Foundational Data
Seed the four approved roles, granular permissions, and initial restaurant settings:

```powershell
php artisan db:seed
```

This runs:
- `RoleAndPermissionSeeder` (idempotent; creates roles, permissions, and role-permission associations)
- `RestaurantSettingSeeder` (idempotent; initializes default operational settings)

### 5.4 Run Automated Backend Tests
Run the complete PHPUnit test suite:

```powershell
php artisan test
```

### 5.5 List API Routes
Verify that all Phase 2 API routes are registered:

```powershell
php artisan route:list --path=api
```

---

## 6. Frontend Setup

Open PowerShell in the frontend directory:

```powershell
cd C:\ServBay\www\projects\special-delicacies\frontend
```

### 6.1 Install Dependencies
```powershell
npm install
```

### 6.2 Environment Configuration
Verify `frontend/.env` contains:

```env
VITE_API_BASE_URL=https://api.special-delicacies.local/api/v1
```

*Note: Save `frontend/.env` as UTF-8 without BOM.*

For a local or production deployment, set the frontend build URL and backend `FRONTEND_URL` to the public frontend origin. The backend should use a public filesystem disk for uploaded branding and menu images; create Laravel's public storage link once:

```powershell
php artisan storage:link
```

Complete Paystack credentials in the admin **Settings → Payment Gateway** screen after applying migrations. The secret key is stored encrypted in the database, so keep `APP_KEY` stable and backed up. Configure the Paystack webhook URL as `https://<api-host>/api/v1/payments/paystack/webhook`; local webhook testing requires a public HTTPS tunnel. See [FEATURES-AND-OPERATIONS.md](FEATURES-AND-OPERATIONS.md) for checkout behavior and the release checklist.

For Reverb configuration, hosted broadcasting fallback, and WebSocket reverse proxy examples, follow [broadcasting-deployment.md](broadcasting-deployment.md).

### 6.3 Build and Lint
```powershell
npm run build
npm run lint
```

### 6.4 Direct URL Access (SPA Routing)

The frontend is a single-page application: every route is resolved in the browser by React Router, so the web server must serve the SPA document for any path it holds no file for. Without that rule, only `/` loads on a direct visit, bookmark or refresh — every other route (`/admin/customers`, `/catering`, `/account/payments`, …) answers with a web-server 404 even though in-app navigation works.

- **Nginx (ServBay default):** add the two `location` blocks in `frontend/deploy/nginx/spa-fallback.conf` to the `server` block of the frontend site (`special-delicacies.local`) — ServBay → Sites → Edit configuration — then reload the site. The API site (`api.special-delicacies.local` → `backend/public`) needs no change.
- **Apache:** `npm run build` writes `frontend/dist/.htaccess` with the same behaviour. It applies only when the virtual host allows overrides (`AllowOverride All`) for the document root.

With the rule in place: real files (bundles, images, fonts) are served as they are, a missing asset stays a genuine 404, and every other path is answered with `index.html` while keeping the requested URL, query string and fragment. Paths that are not registered in `frontend/src/App.tsx` render the application's own not-found page. The authentication and permission guards still run in the app, so a protected route shows the sign-in screen (or a 403) instead of an infrastructure 404.

**Verify it.** The route list is read from the router itself, so the check can never drift from `frontend/src/App.tsx`:

```powershell
# against the ServBay frontend site, once the rule above is applied
$env:SPA_BASE_URL="https://special-delicacies.local"; $env:SPA_API_BASE_URL="https://api.special-delicacies.local"; npm run verify:spa

# or before touching ServBay, against the build output served by a local Nginx
# that applies the same two location blocks (only `listen` and `root` adjusted)
$env:SPA_BASE_URL="http://127.0.0.1:4173"; npm run verify:spa
```

Do not point the check at `npm run preview` (Vite's preview server): it answers a missing asset with the SPA document, so the two asset-404 assertions fail even though the site configuration is correct. The check is only meaningful against a server that applies the rules above.

It requests every registered route (parameterised routes with a sample segment) and expects `200` with the SPA document, checks that the document's own assets load, that a missing asset stays a genuine `404`, and — when `SPA_API_BASE_URL` is set — that the Laravel API still answers JSON. It exits non-zero and names the failing path otherwise.

---

## 7. Verification Steps

1. **Health Check:**
   ```powershell
   curl.exe -k -s "https://api.special-delicacies.local/api/v1/health"
   ```
   Expect: `{"success":true,"message":"Special Delicacies API is running.","application":"Special Delicacies","version":"1.0.0"}`

2. **Menu Check:**
   ```powershell
   curl.exe -k -s "https://api.special-delicacies.local/api/v1/menu"
   ```
   Expect: `{"success":true,"data":[]}` (or active categories)

3. **Database Overview:**
   ```powershell
   php artisan db:show
   ```
   Confirm the current application tables exist under `special_delicacies_db`; the full list is in [DATABASE-SCHEMA.md](DATABASE-SCHEMA.md).
