# Admin, Customer Portal, Dashboard and Public Website Enhancements — Discovery (ENH-1)

Date: 2026-12-03
Author: Base44 implementation session

## 1. Repository baseline

| Item | Value |
|---|---|
| Working branch | `full-stack-enhancements` |
| HEAD commit at discovery | `bf0977038ee73bcc7347f54561ecd608cfd5c16b` |
| Latest integration baseline | merge of PR #50 `functional-reconciliation` (`bf09770`) |
| Working tree | clean (no tracked modifications, no untracked files) |
| Interrupted Git operation | none |
| Protected databases | `special_delicacies_db` (ServBay), `erm_db` — **not accessed** |

The Base44 sandbox uses its own disposable MySQL 8.4 container
(`app-db-1`, database `special_delicacies_db` inside the container). It is not the
ServBay instance and contains only seeded roles/users at discovery time
(menu, orders, tables, QR codes, customers, organisations and chat conversations
were all empty). All verification in this package therefore uses synthetic records
created in that container and removed afterwards.

Platform rule: the session does not rewrite history, force-push, merge to main or
create a separate setup branch. Work is committed to the session's working branch.

## 2. Architecture confirmed

- `frontend/` — React 19 + TypeScript + Vite + Tailwind CSS v4, React Router v7, Axios, React Hook Form + Zod, Laravel Echo + pusher-js.
- `backend/` — Laravel 13, PHP 8.4, Sanctum, RBAC middleware, Reverb broadcasting, MySQL 8.4.
- Public API prefix `/api/v1`.
- Auth: staff Bearer token (`special_delicacies_token`) and customer Bearer token (`special_delicacies_customer_token`); customer full features are gated by `EnsureCustomerFullyVerified`.
- CMS is a key/value store in `restaurant_settings` (`group = content` plus selected `general` keys), not a second CMS.
- QR tokens are 64-character random values hashed with SHA-256 in `table_qr_codes.token_hash`; raw tokens are never stored. The raw token is only recoverable from the application cache written when a QR code is generated.

## 3. Feature-by-feature findings

### 3.1 Customer Forgot Password
- Backend routes exist for staff and customer, email and phone: `/auth/password/*` and `/customers/password/*`.
- `AccountSecurityService` implements hashed single-use challenges, 10-minute expiry, 5 failed-attempt lockout, 60-second resend cooldown, recipient binding, token revocation after reset, and generic responses that avoid account enumeration.
- `PasswordRecoveryPage` is wired to those endpoints for both account types.
- Missing UI: resend countdown/controls, backend validation feedback, explicit delivery-unavailable guidance.
- Environment limitation (documented in `STAGE-4B-OUTSTANDING-SCOPE-RECONCILIATION.md`): mail driver is `log` and the SMS transport is the throwing `UnavailableSmsOtpDelivery` stub. Recovery mechanics are complete, but real delivery needs SMTP and an SMS provider. This package does not weaken that security design.

### 3.2 Admin menu item management
- `MenuItemController` already supports index, show, store, update, availability toggle, image removal and destroy; RBAC is enforced on routes.
- `AdminMenuItemsPage` only creates items and toggles availability — no edit or delete UI.
- `destroy` currently deletes unconditionally. `order_items.menu_item_id`, `recipes.menu_item_id`, `weekly_menu_items.menu_item_id` and meal-order item tables are nullable references; historical line snapshots keep the item name/price. Safe policy: block hard deletion when dependent records exist and explain that deactivation is the safe path.

### 3.3 Dining tables and QR landing
- Backend supports index/store/show/update/status/destroy and QR generate/regenerate/revoke; `destroy` already refuses when orders, QR records or reservation allocations exist.
- `AdminTablesPage` only creates tables and renders `/table/{t.qr_token}`. The list payload does not contain `qr_token` (raw tokens are never stored), so that link is `/table/undefined` — the QR landing link is broken from this page.
- `QrLandingPage` correctly resolves `/table-lookup/{token}` and posts `qr_token` with dine-in orders; `TableQrController` resolves a live, non-revoked token to an active table without exposing IDs.
- Fix: use the existing QR endpoints (`GET /admin/tables/{id}/qr`, `POST .../generate`) to open/copy a real link; add edit, deactivate and safe delete UI.

### 3.4 Dashboards
- Recharts and Nivo are **not installed**.
- `AdminDashboardPage` reads `orders_today`, `revenue_today`, `reservations_upcoming`, `catering_open`, `menu_items_count` from `/admin/dashboard/stats`, but the endpoint returns `orders.total`, `financials.total_sales`, `resources.*`, `breakdown.*`. The KPI tiles therefore show zeros/empty values.
- The endpoint already aggregates real records server-side and hides financial figures without `financials.view`.
- No chart series exist. Plan: add one permission-aware `/admin/dashboard/analytics` endpoint using server-side aggregation, then Recharts for Cartesian series and Nivo for composition charts. No hardcoded arrays.

### 3.5 Website Content Management
- CMS edits hero, about story/mission, opening hours, logo/favicon and gallery items.
- Contact phone, email, address and opening hours are displayed publicly but are not editable in the CMS.
- No footer/social/location fields exist, and there is no map.
- Public content is served by `PublicContentController` with ETag revalidation; the frontend hook caches in memory and does not invalidate on the `restaurant-content-updated` event.
- Plan: extend the existing key/value CMS and public payload; add Contact/Location and Footer/Social sections; wire the public footer, contact page and map to those fields.

### 3.6 Google Maps location
- Contact page has address cards only, no map.
- No coordinates or map configuration are stored.
- Plan: add CMS latitude/longitude/map URL/description/directions fields; render a keyless Google Maps embed (`output=embed`) so no billing-enabled API key is required; show a configuration empty state when unset.

### 3.7 Admin Live Chat blank page
- `AdminChatPage` assumes every conversation from `GET /admin/chat/conversations` has a `messages` array. The index endpoint returns conversation rows **without** messages, so `conv.messages[conv.messages.length - 1]` throws a TypeError as soon as at least one conversation exists, crashing the React tree to a blank page.
- The page also has no loading/error state, no message history load (`GET /admin/chat/conversations/{id}`), no polling/real-time subscription and no cleanup.
- Plan: load the list and the selected thread separately from the existing endpoints, guard empty data, add loading/error/empty states, subscribe to the existing `chat.staff.{userId}` private channel when Echo is enabled, poll as the documented fallback, and clean up.

### 3.8 Customer Corporate Meals
- `CorporateDashboardPage` calls `GET /customer/corporate` with `customerApi` (correct token).
- The endpoint sits inside `EnsureCustomerFullyVerified`. Any failure — expired session, unverified account, network — is collapsed into “We could not load your corporate accounts. Please sign in again.”
- The backend itself scopes memberships to active organisations and returns an empty array for a customer with no membership.
- Plan: distinguish 401, verification-required 403 and transient failures in the UI, keep the empty state for no membership, and verify scope with synthetic customers.

### 3.9 Public order tracking
- `OrderTrackingPage` seeds the input with a hardcoded example `SD-20261201-101` and immediately looks it up on mount, producing the reported “Order number not found” message even before the visitor types anything.
- It also expects a nested `{ order, timeline }` payload, while `PaymentController::track` returns a flat payload (`order_number`, `items`, `total`, `timeline`, …). A valid order would crash the render on `data.order`.
- Plan: no default lookup, only search on submit or an explicit `?order=` parameter, consume the real flat payload, normalise the reference server-side (trim/case), keep exact-match lookup so sequential guessing cannot enumerate orders.

## 4. Unresolved conflicts / owner decisions
1. **Recovery delivery**: real email/SMS delivery requires owner-supplied SMTP and SMS credentials. The security mechanics stay as accepted; the UI will explain when delivery is unavailable rather than faking success.
2. **Menu deletion policy**: existing documentation prefers preserving historical records. This package blocks hard deletion when dependent records exist and directs administrators to deactivate the item. No schema change.
3. **Delivery real-time channel collision**: documented separately and out of scope. It is not the cause of the chat blank page (the cause is the missing `messages` field), so it is not modified.

## 5. Verification strategy
- Backend: PHPUnit feature tests with isolated test database and delivery fakes; route/RBAC checks.
- Frontend: TypeScript (`tsc -b`), Oxlint, production build.
- Live app: preview browser against the sandbox compose stack (real Laravel API + MySQL), creating and deleting synthetic records only.
- Protected ServBay databases are never connected to.
