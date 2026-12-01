# Frontend Route 404 Repair Report

**Date:** 1 December 2026 · **Project:** Special Delicacies frontend
**Result:** The cause of direct-route 404 responses was identified and the ServBay Nginx site configuration was updated. The updated Nginx configuration passes `nginx -t`.

## Findings

The React Router route table in `frontend/src/App.tsx` contains the public, account, admin, delivery, reservation, school, corporate, and production routes used by the frontend. The inspected navigation targets map to those routes; for example, `/admin/production/packaging`, `/admin/production/dispatch`, and `/admin/school-orders/production` are all defined.

The live ServBay frontend virtual host had only a static `location /` with an index file. It did not rewrite unknown file paths to the SPA entry point. As a result, the web server tried to find route names such as `admin/customers` as files under `frontend/dist` and returned its own 404 before React Router could render the page.

Before the update, direct requests to `/admin/customers` and `/account/documents` both returned HTTP 404 from Nginx.

## Changes

- Added an asset-specific Nginx location that serves existing bundles and returns a real 404 for missing assets.
- Added the SPA fallback `try_files $uri $uri/ /index.html;` for all non-asset paths so React Router can resolve direct visits and refreshed nested routes.
- Applied the equivalent config to the local ServBay virtual host at `C:\ServBay\etc\nginx\vhosts\special-delicacies.local.conf`.
- Updated the tracked deployment example at `frontend/deploy/nginx/spa-fallback.conf`.
- Rebuilt the frontend. The build also generated `frontend/dist/.htaccess` for Apache deployments.

## Verification

- `npm run build` completed successfully: TypeScript, Vite, and postbuild steps all passed.
- Nginx configuration validation passed with `nginx -t`.
- Direct-route checks reproduced HTTP 404 before the running Nginx master loaded the updated configuration.

## Activation

ServBay generated this virtual-host file and may replace manual edits when its site settings are saved. Keep the tracked Nginx example as the source of truth and apply its `root`, `index`, static-asset `location`, and SPA `location` directives through ServBay's site configuration when regenerating the vhost.

The running Nginx master is elevated. The unprivileged reload returned `Access is denied`; the administrator reload is pending approval. Until the updated config is loaded by the ServBay-managed master, direct-route requests may continue to show 404 even though the on-disk config is correct.
