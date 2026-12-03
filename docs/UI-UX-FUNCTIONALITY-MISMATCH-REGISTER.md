# UI/UX Functionality Mismatch Register

Confirmed mismatches introduced by the Google AI Studio UI/UX modification (commit
`0a6b26b refactor: update environment, fonts, and UI components` and its follow-up
`45be07a chore: update echo config, API types, and tsconfig`), with the correction applied in this
reconciliation. Only frontend files were changed. No backend, schema, financial or permission code
was touched.

**Baseline recorded before any change**

- Branch: `functional-reconciliation` (HEAD `45be07a`, working tree clean).
- The AI Studio commit changed 193 files (9,862 insertions / 47,977 deletions); 53 admin pages and
  17 customer-portal pages were rewritten, most down to 11–60 line stubs.
- Baseline frontend build: `tsc -b` passed (the stubs compile; they simply do not call the API).

---

## M1 — Admin and customer-portal pages replaced by hardcoded demo records

| Field | Detail |
|---|---|
| Module | Staff/operational/admin portals, customer portal (school, corporate, organisations, documents, payments) |
| Page/component | 70 pages (list below) |
| Requirement | `docs/UI-UX-FUNCTIONALITY-REQUIREMENTS-INVENTORY.md` §4–§9; `docs/FEATURES-AND-OPERATIONS.md`; each module's implementation report |
| Intended behaviour | Each screen loads real records from its documented endpoint and exposes the documented actions (create/edit/approve/verify/advance) |
| Existing backend endpoint | Present and unchanged for every module (e.g. `api/v1/admin/inventory/*`, `/admin/procurement/*`, `/admin/financials/*`, `/customer/organisations/{org}/school/*`) |
| Current frontend behaviour (before) | `AdminWorkspaceModule` rendered literal demo rows — e.g. `SKU-RICE-01`, `PO-2026-312`, `SUP-INV-118`, `GH₵ 45,200.00` — and customer pages rendered a generic list from `CustomerPortalModulePage`. No create/edit/approve action existed on these screens |
| Root cause | The redesign replaced the page bodies with presentation-only mock screens instead of re-skinning the existing components |
| Required correction | Restore the last functional implementation of each page. Those implementations already import the shared Stitch primitives (`InventoryUi`, `FinanceUi`, `IntelligenceUi`, `ProductionUi`), so they inherit the new visual language automatically |
| Files affected | 70 page files under `frontend/src/pages/admin` and `frontend/src/pages/customer` (see §Restored files in the reconciliation report) |
| Verification | `tsc -b` clean; production build succeeds; browser: signed-in super-admin sees real, API-backed screens for Inventory → Stock Items (filters/tabs/empty state, no demo SKUs), Procurement → Purchase Orders (no demo PO), Roles & Permissions, Financials → Payables (no demo invoice), Financial Overview (fake totals gone), Staff Directory, Kitchen Display |

## M2 — Real-time broadcasting replaced by a no-op Echo client

| Field | Detail |
|---|---|
| Module | Real-time (orders, kitchen, delivery, chat) |
| Page/component | `frontend/src/lib/echo.ts` (consumed by `useOrdersRealTime`, `useKitchenRealTime`, `AdminReverbPage`, `AdminChatPage`, `ChatWidget`) |
| Requirement | `docs/PHASE-2-CACHING-TRACKING-CHAT.md`; `docs/broadcasting-deployment.md`; `docs/FEATURES-AND-OPERATIONS.md` §Release verification 6 |
| Intended behaviour | A real `laravel-echo` + `pusher-js` client connects to Reverb over the configured host/port with Sanctum channel authorization; private channels receive order/kitchen/delivery/chat events |
| Existing backend endpoint | `/api/v1/broadcasting/auth`, Reverb server on `REVERB_*` |
| Current frontend behaviour (before) | `echo.ts` exported a `NoopChannel` whose `listen()` stored callbacks and never fired; no socket was ever opened. Every live screen was silently frozen |
| Root cause | The redesign replaced the broadcaster with a placeholder to avoid needing a socket in the design sandbox |
| Required correction | Restore the real Echo client (Reverb/Pusher/disabled modes, token header for channel auth) |
| Files affected | `frontend/src/lib/echo.ts` |
| Verification | `tsc -b` clean; build succeeds. Live event delivery itself needs two concurrent participants and is reported as not automatically verified |

## M3 — Public content endpoint wrong; favicon handling removed

| Field | Detail |
|---|---|
| Module | Public website content and branding |
| Page/component | `frontend/src/hooks/useRestaurantContent.ts`, `frontend/src/lib/assetUrl.ts` |
| Requirement | `docs/FEATURES-AND-OPERATIONS.md` §Saved website content and media — "read from the database through `GET /api/v1/content`" |
| Intended behaviour | Home/menu/gallery use saved content; the browser tab icon reflects the saved favicon |
| Existing backend endpoint | `GET /api/v1/content`; `POST /api/v1/admin/content/favicon` |
| Current frontend behaviour (before) | Requested `/public/content` → **HTTP 404**, so the hook always served hardcoded defaults; `applyFavicon` had been deleted |
| Root cause | Endpoint renamed during the rewrite; helper dropped |
| Required correction | Use `/content`; restore `applyFavicon` and call it when content loads |
| Files affected | `useRestaurantContent.ts`, `lib/assetUrl.ts` |
| Verification | `curl /api/v1/content` → 200 with restaurant data; `curl /api/v1/public/content` → 404 (proving the old path was wrong); home page renders |

## M4 — QR dine-in page could never place an order

| Field | Detail |
|---|---|
| Module | Public QR ordering |
| Page/component | `frontend/src/pages/public/QrLandingPage.tsx` |
| Requirement | `docs/FEATURES-AND-OPERATIONS.md` §Table QR ordering; `CreateOrderRequest.php` |
| Intended behaviour | QR printouts use `/table/?token=<64-char>`; the token resolves to the active table; the order is created with `qr_token`, `items[]` and a valid `payment_method`, and the guest is redirected to provider checkout when paying online |
| Existing backend endpoint | `GET /api/v1/table-lookup/{token}`, `POST /api/v1/orders` |
| Current frontend behaviour (before) | Token read only from the path segment (QR links use a query parameter), then fell back to a demo token `tbl-t1-demo` and displayed a fabricated "Table T1 / Main Dining Hall"; the POST sent `table_number` and `payment_method: "pay_at_table"` and no `qr_token` — the backend accepts only `cash|gateway` and requires `restaurant_table_id` for dine-in, so every order was rejected (422) |
| Root cause | Redesign re-implemented the flow from a demo mock instead of the existing contract |
| Required correction | Accept `?token=` (and keep the path form), remove demo fallbacks, show real error states, post `qr_token` + `order_type: dine_in` + valid payment method, honour `payment_checkout_url`, offer the online option when `payment-options` reports it |
| Files affected | `pages/public/QrLandingPage.tsx` |
| Verification | Browser: `/table?token=not-a-real-code` shows "This table QR code is invalid or has been revoked. Please ask a member of staff for help." and no fake table; payload verified against `CreateOrderRequest` rules; actual order creation is a protected-DB write and is not executed |

## M5 — Delivery checkout payload rejected by the backend

| Field | Detail |
|---|---|
| Module | Home delivery checkout |
| Page/component | `frontend/src/pages/public/DeliveryCheckoutPage.tsx` |
| Requirement | `docs/FEATURES-AND-OPERATIONS.md` §Home delivery checkout; `CreateOrderRequest.php` |
| Intended behaviour | Zone + address + fee treatment; food paid online (`payment_method=gateway`, email required); fee paid online or to the rider; notes stored as `customer_notes` |
| Existing backend endpoint | `GET /api/v1/delivery-zones`, `GET /api/v1/payment-options`, `POST /api/v1/orders` |
| Current frontend behaviour (before) | Sent `payment_method: "pay_on_delivery"` (not in `cash,gateway`), `notes` (not a validated field), no `delivery_fee_payment_method`, no `include_delivery_fee`, and never redirected to `payment_checkout_url` — every delivery order failed validation |
| Root cause | Demo-oriented rewrite of the checkout form |
| Required correction | Send `gateway` + required email, `delivery_fee_payment_method`, `include_delivery_fee`, `customer_notes`; redirect to provider checkout; warn when no online gateway is configured |
| Files affected | `pages/public/DeliveryCheckoutPage.tsx` |
| Verification | Payload matches the Form Request; typecheck/build clean; end-to-end payment requires provider credentials (not executed) |

## M6 — Payment result reported success without verification

| Field | Detail |
|---|---|
| Module | Payment result / verification |
| Page/component | `frontend/src/pages/public/PaymentResultPage.tsx` |
| Requirement | `docs/PAYMENT-RESULT-AND-ORDER-TRACKING.md`; `docs/FEATURES-AND-OPERATIONS.md` §Online payments |
| Intended behaviour | Verify the provider reference server-side and show paid / pending / cancelled / unknown truthfully, with tracking and retry |
| Existing backend endpoint | `GET /api/v1/payments/verify/{reference}`, `GET /api/v1/orders/track/{orderNumber}` |
| Current frontend behaviour (before) | Defaulted the reference to `SD-PAY-DEMO` and, on any verification error, set the status to `"succeeded"` and displayed "Payment Confirmed" — a false financial statement |
| Root cause | Placeholder rewrite of the result screen |
| Required correction | Rebuild the redesigned card on the real verification + tracking logic with honest states; keep the new visual shell |
| Files affected | `pages/public/PaymentResultPage.tsx` |
| Verification | Typecheck/build clean; states are driven by the API response |

## M7 — API client lost customer order token and cache invalidation

| Field | Detail |
|---|---|
| Module | Frontend integration layer |
| Page/component | `frontend/src/lib/api.ts` |
| Requirement | `docs/PHASE-2-CACHING-TRACKING-CHAT.md`; `docs/FEATURES-AND-OPERATIONS.md` |
| Intended behaviour | Guest order submission uses the customer token; `cachedGet` returns the Axios response; mutations invalidate cached GETs |
| Existing backend endpoint | All `/api/v1` calls |
| Current frontend behaviour (before) | Dropped the `special_delicacies_customer_token` header for `POST /orders`, dropped automatic cache invalidation after mutations, and changed `cachedGet` to return `T` instead of the response (breaking every caller that reads `.data`) |
| Root cause | Rewrite of the shared client |
| Required correction | Restore prior semantics, keep the safer `baseURL` fallback and optional-prefix invalidation |
| Files affected | `lib/api.ts` |
| Verification | `tsc -b` clean; all `cachedGet` callers compile |

## M8 — Permission helper widened access

| Field | Detail |
|---|---|
| Module | Frontend permission-aware rendering |
| Page/component | `frontend/src/lib/permissionAccess.ts` |
| Requirement | `docs/STAGE-4D-PERMISSIONS-MATRIX.md`; `docs/FEATURES-AND-OPERATIONS.md` §Staff profiles, roles |
| Intended behaviour | A capability is rendered only when the user holds one of the required permissions (or is super-admin) |
| Existing backend endpoint | `permission:` middleware (unchanged, authoritative) |
| Current frontend behaviour (before) | `hasAnyPermission(perms, [])` returned `true`, so a caller with an empty requirement list rendered restricted UI to everyone; the signature also rejected `readonly string[]` |
| Root cause | Rewrite of the helper |
| Required correction | Restore the stricter prior implementation |
| Files affected | `lib/permissionAccess.ts` |
| Verification | `tsc -b` clean; RBAC unit tests pass (12 tests) |

## M9 — Demo credentials advertised on the staff login screen

| Field | Detail |
|---|---|
| Module | Staff authentication UI |
| Page/component | `frontend/src/pages/admin/AdminLoginPage.tsx` |
| Requirement | `docs/STAGE-4B-AUTHENTICATED-BROWSER-ACCEPTANCE-REPORT.md`; `docs/FEATURES-AND-OPERATIONS.md` |
| Intended behaviour | Staff sign in with their own credentials; no demo accounts or shared passwords are exposed |
| Existing backend endpoint | `POST /api/v1/auth/login` (unchanged) |
| Current frontend behaviour (before) | A "Quick Fill Demo Role (password: password)" panel listed four staff e-mails and filled the password `password`, which is not a valid seeded credential |
| Root cause | Design-sandbox convenience left in the shipped UI |
| Required correction | Remove the demo panel and its hardcoded account list; keep the designed form |
| Files affected | `pages/admin/AdminLoginPage.tsx` |
| Verification | Browser: seeded super-admin signs in with real credentials and lands on `/admin` |

## M10 — Shared domain types and service helpers deleted

| Field | Detail |
|---|---|
| Module | Frontend integration layer |
| Page/component | `frontend/src/types/api.ts`, `types/crm.ts`, `types/customers.ts`, `lib/inventory.ts`, `lib/intelligence.ts`, `lib/reports.ts`, `lib/crm.ts`, `lib/customers.ts`, `lib/color.ts`, `lib/sectionLoad.ts` |
| Requirement | Every module's API contract (see API docs per phase) |
| Intended behaviour | Typed models for orders, inventory, procurement, finance, intelligence, CRM and reports |
| Existing backend endpoint | n/a (types mirror the API Resources) |
| Current frontend behaviour (before) | Hundreds of domain types/helpers deleted (`PaginatedResponse`, `StockItemSummary`, `PurchaseOrderRow`, `PayablesSummary`, `DashboardResult`, `CampaignRow`, …), leaving restored pages uncompilable |
| Root cause | Rewrite trimmed the type layer to what the mock screens needed |
| Required correction | Restore the prior type/service modules and re-add the five record types the redesigned public pages introduced (`OrderRecord`, `OrderItemRecord`, `ReservationRecord`, `CateringRequestRecord`, `PublicGalleryItem`, `CustomerSummary`) |
| Files affected | the ten files above, plus `types/api.ts` and `types/customers.ts` merges |
| Verification | `tsc -b` clean; frontend unit tests pass (56 assertions across 4 suites) |

## M11 — Global stylesheet lost the shared component layer

| Field | Detail |
|---|---|
| Module | Design system |
| Page/component | `frontend/src/index.css` |
| Requirement | `docs/FEATURES-AND-OPERATIONS.md` §Themes and responsive behavior — "Keep new UI styles on the `--color-*` tokens" |
| Intended behaviour | Shared primitives (`sd-card`, `sd-panel`, `sd-btn`, `sd-input`, `sd-section`, …) styled from the universal tokens so light/dark/system and accent themes stay in sync |
| Existing backend endpoint | n/a |
| Current frontend behaviour (before) | The 1,637-line stylesheet was cut to 160 lines; ~560 lines of shared component classes were deleted, so restored screens would render unstyled |
| Root cause | Rewrite reduced CSS to the redesigned public pages only |
| Required correction | Re-add the component layer unchanged, plus compatibility tokens that alias the current palette (`--accent-saffron: var(--spice-saffron)`, status tokens, radii, type scale, console tokens). No new colours were introduced |
| Files affected | `frontend/src/index.css` |
| Verification | Browser light + dark screenshots of a restored screen show the new palette, typography and card styling; `data-resolved-theme="dark"` background `rgb(20,17,15)` |

## M12 — Password recovery page lost its API integration

| Field | Detail |
|---|---|
| Module | Password recovery (staff and customer) |
| Page/component | `frontend/src/pages/account/PasswordRecoveryPage.tsx` |
| Requirement | `docs/STAGE-4B-AUTHENTICATED-BROWSER-ACCEPTANCE-REPORT.md` |
| Intended behaviour | Request a reset by e-mail or phone, submit the OTP and the new password |
| Existing backend endpoint | `POST /api/v1/auth/password/forgot`, `/password/phone/forgot`, `/password/reset`, `/password/phone/reset` |
| Current frontend behaviour (before) | 68-line static form with no API call |
| Root cause | Rewrite of the account screen |
| Required correction | Restore the wired page |
| Files affected | `pages/account/PasswordRecoveryPage.tsx` |
| Verification | `tsc -b` clean; build succeeds |

---

## Recorded but intentionally unchanged

| Item | Why not changed |
|---|---|
| `AdminCategoriesPage`, `AdminTablesPage`, `AdminDeliveryZonesPage`, `AdminCateringPage`, `AdminReservationsPage`, `AdminMenuOverviewPage`, `AdminCrmPage`, `AdminFinancialsPage` are API-backed but expose fewer actions than before | Each still performs its primary documented operation; restoring them wholesale would replace working redesigned screens. Listed as follow-up work |
| `DeliveryConfirmationPage` no longer itemises the order | Cosmetic; order detail remains available through tracking |
| `docs/ARCHITECTURE.md` phase table is stale | Documentation-only; historical file retained |
| `AdminWorkspaceModule.tsx` is now unused | Harmless; removing it is housekeeping, not a functional fix |

## Backend defects discovered

None. Every mismatch above is a frontend integration or presentation defect; the backend routes,
validation rules, policies and calculations behaved as documented and were not modified.
