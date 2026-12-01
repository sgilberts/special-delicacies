# Frontend Route 404 Repair Report

**Date:** 1 December 2026 · **Project:** Special Delicacies frontend
**Result:** The ServBay Nginx site configuration now serves the React SPA for valid direct routes. Nginx configuration validation passes, and live route checks return the app entry point.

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
- Direct requests to `/`, `/about`, `/menu`, `/delivery`, `/admin/login`, `/admin/customers`, `/admin/production`, `/admin/production/packaging`, `/admin/production/dispatch`, `/admin/school-orders/production`, `/account/documents`, `/account/documents/invoice/1`, `/account/corporate/1/orders/1`, `/delivery/confirmation/demo-order`, and `/table/demo-token` all returned HTTP 200 with the SPA document.
- A request to `/definitely-missing-route` also reaches the SPA, where React Router renders the not-found page.
- A missing JavaScript asset still returns HTTP 404, so the SPA fallback does not mask missing bundles.

## Activation

ServBay generated this virtual-host file and may replace manual edits when its site settings are saved. Keep the tracked Nginx example as the source of truth and apply its `root`, `index`, static-asset `location`, and SPA `location` directives through ServBay's site configuration if regenerating the vhost.
