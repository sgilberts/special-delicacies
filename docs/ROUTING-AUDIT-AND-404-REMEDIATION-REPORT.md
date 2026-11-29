# Routing audit and 404 remediation report

**Project:** Special Delicacies (Laravel 13 API + React 19/TypeScript SPA)
**Scope:** Complete frontend/backend route audit, 404 remediation, regression protection.
**Status:** Audit complete. Four defects found and corrected; no feature was fabricated; nothing was merged, deployed or published.

---

## 1. Verified branch, HEAD and working tree

| Item | Value |
| --- | --- |
| Branch | `stage-5.5-decisions-and-verification` |
| HEAD at start | `01546185fbaba1eda9de451df719b5a77f492f09` (`Implement Stage 5.5 deposit decision recording and verification`) |
| Parent | `0413075601c1ec909c9cda275edbb914cd69fbd3` (`Implement policy-neutral reservation deposit foundation`) |
| Working tree at start | Clean — `git status --short --branch` reported no modified, staged or untracked files |
| Branch relation | The Stage 5.5 work (`0413075`) and the Stage 5.4 reservation lifecycle (`cf35325`) are both in this branch's history, so the audit ran on the actual Stage 5 implementation, not on `main` |

No reset, clean, rebase, force-push or history rewrite was performed. No branch was created or switched, and `main` was not touched.

---

## 2. Frontend routing architecture inspected

- Router: `react-router-dom` v7, declarative `<Routes>` in `frontend/src/App.tsx`, one lazy-loaded component per page.
- Two shells:
  - `PublicLayout` for the public website and the member portal (`/`, `/about`, `/menu`, `/gallery`, `/contact`, `/account/**`, `/delivery/**`, `/track-order`, `/payment/result`, `/table/:token`).
  - `AdminLayout` for the administrative portals under `/admin`, wrapped in `ProtectedRoute`.
- Guards:
  - `components/admin/ProtectedRoute.tsx` — requires an authenticated staff user, optionally re-validates the session and checks `requiredPermissions` against the user's permissions/roles; renders a 403 panel (not a redirect into another area) when permission is missing.
  - `pages/customer/CustomerProtectedRoute.tsx` — requires a valid customer token via `GET /customer/profile`, otherwise redirects to `/account/login`.
- Navigation sources inspected: `AdminLayout` sidebar (permission-filtered sections), public header/footer, mobile bottom navigation, dashboard cards and quick actions, table/action menus, breadcrumb-free detail panels, profile menu, notification/toast links, and links built from records (`/account/documents/:type/:id`, `/account/organisations/:id`, `/admin/orders?search=…`, `/track-order?order_number=…`).
- API client: `lib/api.ts` (axios, `baseURL = VITE_API_BASE_URL = https://<api-host>/api/v1`, bearer token) and `lib/customerApi.ts`.

**Result:** all 34 page components under `src/pages/**` are imported and routed; every internal link target resolves to a registered route. No stale links, deleted components, renamed paths, parameter-name mismatches, case or trailing-slash mismatches were found.

---

## 3. Backend routing architecture inspected

- `routes/api.php` — a single `Route::prefix('v1')` group (273 registered routes in total, 267 under `api/v1`), grouped by `auth:sanctum`, `EnsureStaffAccount`, `EnsureCustomerAccount`, `EnsureOrganisationPermission` and `permission:` middleware.
- `routes/web.php` — one welcome route; the API is never served from a web path.
- `bootstrap/app.php` — middleware aliases (`permission`, `role`), the API group, and exception rendering.
- Route model binding, dynamic identifiers, nested resources and controller actions were checked against `php artisan route:list --json`.

**Result:** no missing controller action, no route/controller mismatch, no parameter-name mismatch, no route-model-binding mismatch, and no static route shadowed by an earlier parameter route (checked pairwise across the whole API).

---

## 4. Route inventory

The complete inventory is generated and committed at **`docs/ROUTING-INVENTORY.md`**:

- 50 parameter-free frontend routes and 4 parameterised frontend routes, with the fallback each depends on.
- All 273 backend routes with method, URI and controller action.

The machine-readable frontend list is `frontend/spa-routes.json`; it is the single source of truth for static-host fallbacks and is kept in sync with `App.tsx` by `frontend/tests/routing.test.mjs`.

---

## 5. Identified issues and root causes

| # | Issue | Root cause | Classification |
| --- | --- | --- | --- |
| R1 | Direct navigation or refresh on `/admin/reservations`, `/admin/venues`, `/admin/customers`, `/admin/refunds`, `/admin/credit-notes`, `/admin/credit-reversals`, `/admin/chat/settings` and `/account/deposits` returned **404** on the built site | `frontend/scripts/postbuild.js` generated static-host fallback directories from a **hardcoded route list** that had drifted behind `App.tsx` (the list predates the Stage 4C/5 pages) | Server/SPA fallback (not a router defect) |
| R2 | An unknown frontend path silently redirected to `/`; `/admin/<unknown>` ejected the user out of the portal to the public homepage | The wildcard route was `<Route path="*" element={<Navigate to="/" replace />} />`; no not-found page existed | Client-side error handling |
| R3 | `GET /api/v1/...` without an `Accept: application/json` header returned **HTTP 500** (`Route [login] not defined`) instead of **401** | The API had no JSON-expectation middleware; the authentication middleware tried to build a web login redirect that does not exist | API error handling |
| R4 | The Apache fallback would answer `/api/*` with the SPA shell (`index.html`) | The rewrite ended with an unconditional `RewriteRule ^ index.html [L]` | Server fallback separation |

Explicitly **not** treated as defects (verified, then left alone): 403 responses for permission refusals, 404 responses for missing records on existing routes, 422 for missing query parameters, and 403 when a staff account calls the customer-portal API.

---

## 6. Files changed

| File | Change |
| --- | --- |
| `frontend/spa-routes.json` | **New.** Single source of truth for static and dynamic frontend routes. |
| `frontend/scripts/postbuild.js` | Generates fallback directories from the manifest instead of a hardcoded list; writes an Apache rule that never answers `/api/*` with the SPA shell. |
| `frontend/src/pages/public/NotFoundPage.tsx` | **New.** Theme-token 404 page (Light/Dark/System), mobile and desktop, “Go back” plus a portal-aware return link. |
| `frontend/src/App.tsx` | Wildcard now renders `NotFoundPage` (global and inside the admin shell) instead of redirecting to `/`. |
| `backend/app/Http/Middleware/ForceJsonResponse.php` | **New.** Declares the JSON expectation for API requests. |
| `backend/bootstrap/app.php` | Prepends `ForceJsonResponse` to the `api` group; renders JSON for `api/*` in the exception handler. |
| `frontend/tests/routing.test.mjs` | **New.** Route-registration and fallback regression tests (8 tests). |
| `frontend/package.json` | Adds `test:routing`. |
| `backend/tests/Feature/RoutingAuditTest.php` | **New.** Route existence, method, prefix, 401/403/404 separation and fallback tests. |
| `docs/ROUTING-INVENTORY.md` | **New.** Generated full route inventory. |
| `docs/ROUTING-AUDIT-AND-404-REMEDIATION-REPORT.md` | This report. |

No routing architecture was replaced, no page was duplicated and no business logic was touched.

---

## 7. Routes repaired

| Original path | Corrected path / configuration | Root cause | Correction applied | Test evidence | Browser verification |
| --- | --- | --- | --- | --- | --- |
| `/admin/reservations` (refresh/direct on a built site) | `/admin/reservations` — fallback directory generated from `spa-routes.json` | Missing from the hardcoded postbuild list | Manifest-driven generation | `test:routing` “every parameter-free route … has a static-host fallback”; static-server probe returns **200** after the fix | **Verified** — page renders “Reservations” when opened directly |
| `/admin/venues` | same | same | same | same | **Verified** — “Venues & Booking Configuration” |
| `/admin/customers` | same | same | same | same | **Verified** — “Customers” |
| `/admin/refunds` | same | same | same | same | Not opened individually; covered by the route sweep and the manifest test |
| `/admin/credit-notes` | same | same | same | same | Not opened individually; covered by the route sweep and the manifest test |
| `/admin/credit-reversals` | same | same | same | same | **Verified** in the 29-route sweep — “Customer credit reversals” |
| `/admin/chat/settings` | same | same | same | same | **Verified** in the sweep — “Chat availability” |
| `/account/deposits` | same | same | same | same | Not opened (requires a customer account); covered by the manifest test |
| `/<unknown>` | `/<unknown>` renders the 404 page | Silent redirect to the homepage | Wildcard renders `NotFoundPage` | `test:routing` “unknown paths render the not-found page …” | **Verified** — “This page could not be found” at `/this-page-does-not-exist` |
| `/admin/<unknown>` | 404 page inside the portal shell | Redirected out of the portal | Admin-scoped wildcard | same | **Verified** — 404 page with the admin sidebar and “Return to dashboard” |
| `GET /api/v1/*` without `Accept: application/json` | 401 JSON | Missing JSON expectation in the API group | `ForceJsonResponse` + JSON rendering for `api/*` | `RoutingAuditTest::test_unauthenticated_api_request_without_json_accept_returns_401`; live `curl` returns `401 application/json` (was `500`) | n/a (API) — verified with `curl` |
| `/api/*` on the static host | Apache 404, never `index.html` | Unconditional SPA rewrite | `RewriteRule ^api(/|$) - [L]` | `test:routing` “the Apache fallback never answers API requests …”; static-server probe returns **404** for `/api/v1/health` | n/a (server) — verified with a static server |

---

## 8. Routes intentionally retained as unavailable

- **Dynamic detail routes on a rewrite-less static host.** `/account/organisations/:organisationId`, `/account/documents/:documentType/:documentId`, `/delivery/confirmation/:orderNumber` and `/table/:token` cannot have a directory per identifier. They are served by the Apache rewrite (`RewriteRule ^ index.html [L]`, plus the existing table-token rule) or by a custom `404.html`. On a bare static server with neither, a deep dynamic URL still returns 404 — that is a hosting limitation, documented in `spa-routes.json` under `dynamic`, not an application defect.
- **No permission was granted** to make a guarded page load. `/admin/chat/settings` is linked only for `chat.manage_settings`, and the backend still refuses the data to anyone else with 403.

---

## 9. Features that are not implemented (reported, not fabricated)

These areas were looked for during the audit and do **not** exist as frontend routes. No page, placeholder or fake link was created for them:

- Organisations administration for staff (organisations exist for the member portal only).
- Events, testimonials, a media library and ministry/service-category management.
- Standalone reconciliation and financial-report pages: the API exposes `GET /admin/financials/reconciliation` and `GET /admin/financials/reports`, but no frontend route consumes them.
- A public `/login` page for staff (staff sign in at `/admin/login`).

---

## 10. RBAC and authentication verification

| Check | Result |
| --- | --- |
| Super-admin can open the administrative portals | **Verified** in the browser (seeded `super-admin@special-delicacies.local`) across 29 admin routes |
| Staff without a permission receives 403, not 404 | **Verified** by test — waiter → `GET /admin/financials/snapshot` returns 403 JSON |
| Staff cannot use the customer portal API | **Verified** by test — 403 `Customer account required.` |
| Unauthenticated API call returns 401 | **Verified** live (`curl`, no `Accept` header) and by test |
| Signed-out visitor on an admin route | **Verified** in the browser — redirected to `/admin/login`, no admin content rendered |
| Signed-out visitor on a member route | **Verified** in the browser — redirected to `/account/login` |
| Direct URL cannot bypass a guard | **Verified** — `/admin/definitely-not-a-route` while signed in renders inside the guarded shell; signed out it redirects to the login page |
| Hidden navigation is not a security control | Unchanged: every protected action is enforced by route middleware, and the 403 path was re-verified |

No role, permission, middleware or guard was added, removed or weakened.

---

## 11. Server fallback and rewrite findings

- Development/preview: Vite dev server with SPA fallback; `curl` returns 200 for `/`, `/admin`, `/admin/reservations`, `/admin/customers`, `/account` and `/track-order`.
- Built site: `scripts/postbuild.js` writes `dist/.htaccess` and copies `index.html` into one directory per static route.
  - **Before:** `dist/admin` contained 25 directories but **not** `reservations`, `venues`, `customers`, `refunds`, `credit-notes`, `credit-reversals`; `dist/account` had no `deposits`. A plain static server returned 404 for those URLs.
  - **After:** 50 fallback directories are generated, including all of the above. A plain static server (`python3 -m http.server`) now returns **200** for `/admin/reservations`, `/admin/venues`, `/admin/customers` and `/account/deposits`, and **404** (not the SPA shell) for `/api/v1/health`.
- `frontend/dist` is git-ignored build output, so the correction ships as source (`postbuild.js` + `spa-routes.json`); any already-deployed build must be rebuilt and redeployed by the owner.

---

## 12. Automated test results

**Frontend** (`docker compose exec web npm run …`):

| Suite | Result |
| --- | --- |
| `test:routing` (new) | **8 passed, 0 failed** |
| `test:rbac` | 12 passed, 0 failed |
| `test:customers` | 19 passed, 0 failed |
| `test:venues` | 4 passed, 0 failed |
| `test:reservations` | 5 passed, 0 failed |

`npm run build` (TypeScript project build + Vite production build + postbuild) completed successfully: `Postbuild: 50 static route fallbacks, 404.html and .htaccess generated successfully.`

**Backend** (`docker compose exec api php artisan test`):

- Full suite: **0 failures, 0 errors, 3598 assertions** across 711 tests.
- The runner reports each test as a *warning* rather than a pass because the container has no `backend/.env` file (environment variables are injected by Compose); this is a pre-existing environment condition unrelated to routing, and it affects the suite identically before and after this change.
- New suite `Tests\Feature\RoutingAuditTest`: 45 tests — route existence and HTTP method for 37 endpoints, API-prefix separation, 401/403/404 separation, and public endpoints answering without authentication. **All pass.**

---

## 13. Browser verification

Performed in the preview browser against the running stack (Vite on host port 3000, Laravel on 8000, MySQL 8.4), signed in with the seeded super-admin account.

| Scenario | Result |
| --- | --- |
| 29 administrative routes opened through the SPA (`/admin`, reservations, venues, tables, QR codes, menu overview, categories, items, orders, customers, financials, payment allocations, deposits & credit, refunds, credit notes, credit reversals, commercial documents, chat, chat settings, staff, roles, settings, content, audit trail, profile, waiter, kitchen, delivery, delivery zones, Reverb) | Every route rendered its own page heading in the admin shell; **zero 404 network requests** during the sweep |
| `/admin/reservations` (the reported page) | Renders “Reservations” with its filters and register |
| Unknown public path | 404 page with “Go back” and “Return to homepage” |
| Unknown admin path while signed in | 404 page inside the portal shell with the sidebar and “Return to dashboard” |
| Console | No application errors during the sweep |
| Mobile viewport (675 px) | 404 page and admin pages render without layout breakage |
| Dark theme | **Verified** — with the app in dark mode the 404 card renders on the dark surface (`rgb(41, 33, 28)` card, `rgb(245, 238, 229)` heading, `rgb(25, 21, 18)` page) with legible contrast; the page uses only the shared design tokens, so Light, Dark and System all apply |

Not automatically verified, and left for the owner to confirm by hand:

- The signed-in **member/customer** portal: the seed data contains no customer account, and creating one would leave records outside the approved test set. Only the signed-out redirect to `/account/login` was verified.
- A signed-in **full-page refresh** of a nested admin route: the automation browser re-applies the owner's saved preview session on every fresh load, which currently resolves as signed-out (`GET /auth/me` → 401), so the reload lands on the login page. Server-side refresh is verified (the dev server and the static host both return the SPA for `/admin/reservations`), and the SPA renders correctly from a direct URL.

---

## 14. Remaining defects and risks

1. **The owner's preview session is stale.** `GET /api/v1/auth/me` returned 401 for the saved preview session during this audit, so the preview shows the sign-in screen. Signing in again restores the portals; this is session expiry, not a routing defect.
2. **Deployed builds must be rebuilt.** The missing fallback directories existed in the generated `dist` output; a site already deployed from an older build keeps returning 404 for those admin paths until it is rebuilt and redeployed.
3. **Rewrite-less static hosts.** Dynamic detail URLs need rewrite support or a custom `404.html`; documented in `spa-routes.json`.
4. **Permission-guarded pages show a short full-page “Verifying administrative access…” state** while the session is re-validated. This is existing behaviour, not a 404, and was left unchanged.
5. The app re-fetches `/api/v1/content` on mount and every 30 s per hook instance. It is unrelated to routing and was not changed.

---

## 15. Confirmations

- No feature was fabricated: no placeholder page, no fake link, no catch-all dashboard, and no unimplemented area was made to look functional.
- No authentication, authorisation, RBAC rule, middleware or permission was removed, weakened or granted.
- No financial logic, reservation logic, CMS behaviour, theme behaviour or Stage 5.1–5.5 rule was modified. D-5K (reservation-date effective window) and D-5L (ambiguity refusal) are untouched; D-5E to D-5J remain pending. No deposit obligation was created, no policy was activated and no payment collection was started.
- No branch was merged, no pull request was created, nothing was deployed or published to a shared environment, and `main` was not modified.

**Stop point:** the audit and remediation are complete. The next stage (Stage 5.6) was not started.
