# Special Delicacies - Implementation Log

## Project Development Record

This document records implementation work and verified outcomes. Planned features are never described as completed.

---

## Follow-up: Public Ordering, Payments, Branding, Roles, and Operations

**Status:** Implemented and verified  
**Completion Date:** 2026-11-24

### Scope and behavior

- Corrected table QR output to `/table/?token=<token>` and ensured public table ordering receives the token from the query string.
- Added Paystack hosted checkout configuration in Admin Settings. The server initializes and verifies GHS transactions, validates signed webhooks, and keeps the secret key encrypted in the database. Public ordering offers cash or online payment; delivery checkout exposes active zones and the delivery-fee inclusion choice.
- Made public restaurant content, restaurant logo, and favicon reflect saved database settings. Uploaded assets use public storage URLs resolved against the API host.
- Added custom role CRUD and permission assignment, deletion for revoked QR records, user profile editing/photo/password changes, password visibility controls, and modal confirmations for destructive/logout actions.
- Applied global theme tokens to public view colors and button contrast. Added/updated Reverb monitor guidance and kept broadcast configuration dependent on the selected server/hosted broadcaster.

### Verification

- Backend suite: **272 passed (1,033 assertions)**.
- Frontend production build: completed successfully. Vite reports that one generated JavaScript chunk exceeds its 500 kB advisory threshold.
- Live Paystack payment was not run; it requires merchant credentials and an externally reachable webhook. Reverb operation likewise depends on deployment WebSocket/TLS/process configuration. Follow [FEATURES-AND-OPERATIONS.md](FEATURES-AND-OPERATIONS.md), [PAYMENT-GATEWAY-SETUP.md](PAYMENT-GATEWAY-SETUP.md), and [broadcasting-deployment.md](broadcasting-deployment.md).

---

## Phase 1 - Project Foundation

**Status:** COMPLETED — Phase 1 successfully accepted.

### Summary of Phase 1 Deliverables
- Project directories (`frontend/`, `backend/`, `docs/`, `README.md`).
- ServBay local development environment with PHP 8.4, Composer 2.11, Node.js 26.13, npm 11.20, and MySQL 8.4.
- React 19 + TypeScript + Vite frontend with Tailwind CSS and universal theme switching (Light/Dark/System).
- Laravel 13 backend connected to `special_delicacies_db`.
- Laravel Sanctum authentication package installed.
- Versioned API prefix `/api/v1/` with verified health endpoint (`GET /api/v1/health`) and protected user endpoint (`GET /api/v1/user`).
- Frontend-to-backend HTTPS communication verified.

---

## Phase 2 - Database and Backend Foundation

**Status:** COMPLETED & AUDITED.

### 1. Database Implementation
The approved schema contains **14 tables in total**, including the pre-existing `users` table.

#### Completed Migrations
1. `2026_11_22_224329_add_phone_and_is_active_to_users_table`:
   - Added `phone` (VARCHAR 30, unique, nullable) and `is_active` (BOOLEAN, default true) to `users`.
2. `2026_11_22_230001_create_roles_and_permissions_tables`:
   - Created `roles`, `permissions`, `role_user` (pivot), and `permission_role` (pivot).
3. `2026_11_22_230002_create_menu_categories_and_items_tables`:
   - Created `menu_categories` and `menu_items` with `DECIMAL(10, 2)` pricing, availability flags, and sort orders.
4. `2026_11_22_230003_create_restaurant_tables_and_qr_codes_tables`:
   - Created `restaurant_tables` and `table_qr_codes` (with SHA-256 token hash storage, active flag, generator ID, and revocation timestamp).
5. `2026_11_22_230004_create_delivery_zones_table`:
   - Created `delivery_zones` with zone names and `DECIMAL(10, 2)` delivery fees.
6. `2026_11_22_230005_create_orders_tables`:
   - Created `orders`, `order_items` (preserving historical snapshots of item names, unit prices, and line totals), and `order_status_histories`.
7. `2026_11_22_230006_create_restaurant_settings_table`:
   - Created `restaurant_settings` for system key-value configuration.
8. `2026_11_22_233001_update_foreign_key_deletion_rules` (Audit Migration):
   - Converted `table_qr_codes -> restaurant_tables`, `order_items -> orders`, and `order_status_histories -> orders` from `CASCADE` to `RESTRICT` to prevent accidental destructive deletion of historical records and audit trails.
9. `2026_11_22_233002_add_idempotency_key_to_orders_table` (Audit Migration):
   - Added unique nullable `idempotency_key` (VARCHAR 64) to `orders` table.

All migration `down()` methods were verified with safe rollback testing.
Isolation verified: `erm_db` was never accessed or modified.

### 2. Eloquent Models and Relationships
Implemented the following models with fillable protections, relationship methods, scopes, and casts:
- `App\Models\User`: Added `HasApiTokens`, `roles()`, `hasRole()`, `hasPermission()`, `hasAnyPermission()`, eager loading protections.
- `App\Models\Role`: `users()`, `permissions()`, `givePermissionTo()`.
- `App\Models\Permission`: `roles()`.
- `App\Models\MenuCategory`: `items()`, `availableItems()`, `scopeActive()`, `scopeOrdered()`.
- `App\Models\MenuItem`: `category()`, `scopeAvailable()`, `scopeOrdered()`, cast `price` to `decimal:2`.
- `App\Models\RestaurantTable`: `qrCodes()`, `activeQrCode()`, `orders()`, `scopeActive()`.
- `App\Models\TableQrCode`: `table()`, `generator()`, `scopeActive()`.
- `App\Models\DeliveryZone`: `orders()`, `scopeActive()`, cast `delivery_fee` to `decimal:2`.
- `App\Models\Order`: `items()`, `statusHistories()`, `table()`, `deliveryZone()`, `waiter()`, `kitchenStaff()`, `deliveryStaff()`, `canTransitionTo()`, `idempotency_key`.
- `App\Models\OrderItem`: `order()`, `menuItem()`, casts for `unit_price` and `line_total`.
- `App\Models\OrderStatusHistory`: `order()`, `user()`.
- `App\Models\RestaurantSetting`: `getValue()`, `setValue()`, `scopeGroup()`.

### 3. Business Services and Security
- `App\Services\QrCodeService`:
  - Cryptographically secure 64-character token generation (`bin2hex(random_bytes(32))`).
  - SHA-256 hashing for storage; raw token is never persisted in database.
  - Enforces single-active-token rule per table transactionally.
  - Resolves table from plain token without exposing internal IDs.
  - Token revocation support.
- `App\Services\OrderService`:
  - Transactional order creation.
  - Server-side price authority: queries DB `MenuItem` prices, completely ignoring client-submitted prices.
  - Validates menu item availability (`is_available = true`).
  - Preserves historical snapshots: item name, unit price, quantity, and line total.
  - Keeps delivery fee separate from subtotal: `total = subtotal + delivery_fee`.
  - State machine lifecycle transition enforcement and audit logging in `order_status_histories`.
  - Duplicate-order protection: handles explicit idempotency keys (`idempotency_key` or `X-Idempotency-Key` header), computes deterministic fingerprints for payload deduplication, utilizes atomic cache locks (`Cache::lock`), and catches database-level unique constraint collisions gracefully.

### 4. RBAC and Middleware Enforcement
- Four approved roles seeded:
  - Administrator (`administrator`): Full access.
  - Waiter/Waitress (`waiter-waitress`): Orders and menu view; strictly restricted from editing menu prices and settings.
  - Kitchen Staff (`kitchen-staff`): Orders and menu view; strictly restricted from accessing administrative settings and price modification.
  - Delivery Staff (`delivery-staff`): Orders and delivery zones view.
- Middleware registered in `bootstrap/app.php`:
  - `EnsureUserHasPermission` (`permission:...`) with robust multi-argument / delimiter parsing.
  - `EnsureUserHasRole` (`role:...`) with robust multi-argument / delimiter parsing.
- Deactivated accounts (`is_active = false`) are automatically rejected with 403 Forbidden.

### 5. Corrective Audit Deliverables
1. **Currency Correction:**
   - Corrected `RestaurantSettingSeeder` currency from USD to Ghana Cedi: `GHS` and symbol `GH₵`.
   - Verified through database re-seeding and automated tests.
2. **Foreign-Key Deletion Rules:**
   - Replaced `cascadeOnDelete` with `restrictOnDelete` on `table_qr_codes -> restaurant_tables`, `order_items -> orders`, and `order_status_histories -> orders`.
   - Added comprehensive foreign-key deletion restriction tests in `Tests\Feature\ForeignKeyRestrictionTest`.
3. **Duplicate-Order Protection:**
   - Added `idempotency_key` unique column to `orders`.
   - Updated `OrderService` and `CreateOrderRequest` to prevent duplicates from double-clicking, network retries, and rapid resubmission.
   - Added automated tests in `Tests\Feature\DuplicateOrderTest`.
4. **Security & Route Enhancements:**
   - Hardened `User` model relationship loading (`loadMissing('roles.permissions')`).
   - Added tests ensuring Waiters and Delivery Staff cannot access `/admin/settings`.

### 6. Automated Testing Verification
Total test suite: **49 passed tests, 142 assertions** (Execution time: ~9.3s):
- `Tests\Feature\DeliveryZoneTest`: 3 tests passing.
- `Tests\Feature\DuplicateOrderTest`: 3 tests passing.
- `Tests\Feature\ForeignKeyRestrictionTest`: 5 tests passing.
- `Tests\Feature\MenuTest`: 3 tests passing.
- `Tests\Feature\OrderTest`: 8 tests passing.
- `Tests\Feature\RbacTest`: 6 tests passing.
- `Tests\Feature\RestaurantSettingTest`: 3 tests passing.
- `Tests\Feature\SecurityAndApiTest`: 10 tests passing.
- `Tests\Feature\TableQrTest`: 6 tests passing.
- Unit & example tests: 2 tests passing.

---

## Phase 3 - Public Restaurant Website

**Status:** COMPLETED & AUDITED.

### 1. Frontend Architecture & Package Setup
- **Dependencies Installed:**
  - `react-router-dom`: Client-side routing and layout management.
  - `lucide-react`: Semantic icon system.
  - `react-hook-form` & `zod` & `@hookform/resolvers`: Type-safe form validation.
  - `tailwindcss` & `@tailwindcss/vite`: Tailwind CSS v4 CSS-first styling.
- **Tailwind v4 Configuration:**
  - Configured `@tailwindcss/vite` in `vite.config.ts`.
  - Added `@import "tailwindcss";` at top of `src/index.css`.
  - Configured path aliases (`@/*` pointing to `./src/*`) in `vite.config.ts` and `tsconfig.app.json`.
- **Root Mounting & Routing:**
  - Configured `BrowserRouter` inside `ThemeProvider` in `src/main.tsx`.
  - Configured layout routes in `src/App.tsx`:
    - Parent route `/` rendered by `PublicLayout`.
    - Child routes: `/` (`HomePage`), `/about` (`AboutPage`), `/menu` (`MenuPage`), `/gallery` (`GalleryPage`), `/contact` (`ContactPage`).
    - Catch-all route (`*`) redirects to `/`.

### 2. Layout Components & Responsive Mobile Ergonomics
- **`PublicLayout.tsx`:**
  - Wraps all public pages with `PublicHeader`, `<main className="public-main"><Outlet /></main>`, `PublicFooter`, and `MobileBottomNav`.
  - Bottom padding configuration in `src/index.css`:
    ```css
    .public-main {
      padding-bottom: calc(68px + env(safe-area-inset-bottom, 0px));
    }
    @media (min-width: 768px) {
      .public-main {
        padding-bottom: 0;
      }
    }
    ```
    Guarantees page content, forms, and footers are never obstructed by the fixed mobile bottom navigation bar on mobile viewports.
- **`MobileBottomNav.tsx`:**
  - Fixed mobile dock (`fixed bottom-0 left-0 right-0 md:hidden z-50`).
  - Implements viewport safe-area padding: `paddingBottom: "env(safe-area-inset-bottom, 0px)"`.
  - 5 primary navigation destinations: Home, Menu, Gallery, About, Contact.
  - Touch target accessibility: 60px height and equal flex width per destination (all well exceeding the 44px minimum touch target).
  - High-contrast visual active state (`var(--color-accent)`) and ARIA labels.
- **`PublicHeader.tsx`:**
  - Sticky header (`sticky top-0 z-40`).
  - Mobile view (`<768px`): Compact branding, `ThemeToggle`, and hamburger menu button.
  - Desktop view (`>=768px`): Full navigation links with active indicators and `ThemeToggle`.
- **`PublicFooter.tsx`:**
  - Responsive multi-column layout on desktop, stacked on mobile.
  - Contains branding, opening hours, contact details, site links, and copyright info.
- **Reusable Shared UI:**
  - `ThemeToggle.tsx`: Seamless Light/Dark toggle.
  - `SectionHeading.tsx`: Consistent eyebrow, heading, and subtitle styling.
  - `LoadingSpinner.tsx`, `EmptyState.tsx`, `ErrorState.tsx`: Accessible operational states.

### 3. Public Pages Implementation
- **`HomePage.tsx`:**
  - Hero banner with espresso gradient overlay, tagline, and dual action CTAs.
  - Feature highlights section (Crafted With Passion, Fresh Ingredients, Memorable Experiences).
  - Dynamic featured menu items preview loaded from `/api/v1/menu` with fallback states.
  - Document title set to "Special Delicacies | Fine Dining & Takeaway".
- **`AboutPage.tsx`:**
  - Hero banner with espresso background styling.
  - "Our Story" narrative with clearly marked `[PLACEHOLDER]` text blocks.
  - Mission & Values section: 3 core pillars (Quality Food, Community First, Excellence Always).
  - Meet the Team section with 3 placeholder leadership profiles.
  - Call-to-action banner driving users to the Menu and Contact pages.
  - Document title set to "About Us | Special Delicacies".
- **`MenuPage.tsx`:**
  - Header with copper brand accent bar.
  - Sticky category filter bar with horizontal scroll on mobile and `min-h-[44px]` touch targets.
  - Dynamic category grouping displaying item counts and descriptions.
  - Responsive grid: 1 column mobile, 2 columns tablet, 3 columns desktop.
  - Image fallback and currency formatting strictly in Ghana Cedi (`GH₵XX.XX`).
  - Robust loading, empty, and error recovery states with retry handler.
  - Document title set to "Menu | Special Delicacies".
- **`GalleryPage.tsx`:**
  - Category filter pills ("All", "Food", "Restaurant", "Events") with `min-h-[44px]` touch targets.
  - 12 placeholder items across 3 categories featuring distinct copper, gold, and sage brand tints.
  - Interactive Lightbox modal with close button, `Escape` key dismissal, and backdrop click dismissal.
  - Document title set to "Gallery | Special Delicacies".
- **`ContactPage.tsx`:**
  - Two-column desktop layout (`lg:grid-cols-12` -> 7-col form, 5-col info) stacked on mobile.
  - React Hook Form + Zod schema validation for Name, Email, Phone, Subject, and Message.
  - Real-time submission to backend `POST /api/v1/contact`.
  - Backend validation error handling (422) mapped to field errors.
  - Success confirmation view with option to send another message.
  - Contact cards (Address, Phone, Email) and Opening Hours table with `[Placeholder]` labels.
  - Document title set to "Contact Us | Special Delicacies".

### 4. Backend Contact API Endpoint
- **Request Validation (`App\Http\Requests\ContactRequest`):**
  - `name`: Required, string, max 150 characters.
  - `email`: Required, valid email format, max 200 characters.
  - `phone`: Optional, string, max 30 characters.
  - `subject`: Required, string, max 200 characters.
  - `message`: Required, string, min 10 characters, max 3,000 characters.
- **Controller (`App\Http\Controllers\Api\V1\ContactController`):**
  - Logs incoming contact submission with context.
  - Returns structured JSON response: `{"success": true, "message": "Thank you for your message. We will be in touch shortly."}`.
- **Route Registration:**
  - `POST /api/v1/contact` registered in `routes/api.php`.
- **Automated Feature Tests (`Tests\Feature\ContactTest`):**
  - 4 automated feature tests verifying valid submission, missing fields rejection, invalid email rejection, and optional phone support.

### 5. Verification & Audit Results
- **Frontend Build:** `npm run build` passed with zero errors (built in 1.37s).
- **Frontend Linting:** `npm run lint` (`oxlint`) passed with zero errors and zero warnings across 23 files (116 rules).
- **Backend Test Suite:** `php artisan test` passed with **55 tests and 167 assertions** (Duration: 6.91s).
- **Live Local API Endpoints (via curl):**
  - `GET https://api.special-delicacies.local/api/v1/health` -> 200 OK
  - `GET https://api.special-delicacies.local/api/v1/menu` -> 200 OK
  - `POST https://api.special-delicacies.local/api/v1/contact` -> 200 OK
- **Ergonomics & Design Compliance:**
  - Safe-area-inset bottom padding verified (`env(safe-area-inset-bottom, 0px)`).
  - Minimum touch targets (>= 44px) verified on all buttons, links, inputs, and tabs.
  - Content obstruction avoided via `.public-main` dynamic padding.
  - Brand colors strictly applied: Espresso (`#302019`), Copper (`#BD7048`), Gold (`#D8AA65`), Sage (`#78866C`), Cream (`#F5EEE5`).
  - Currency strictly formatted in Ghana Cedi (`GH₵`) across all pages.

---

## Future Phases (Planned)

The following phases are planned and not yet started:
- Phase 4: Menu management
- Phase 5: Tables and QR codes
- Phase 6: Customer dine-in ordering
- Phase 7: Real-time operations (Laravel Reverb / Echo)
- Phase 8: Home delivery
- Phase 9: Administration
- Phase 10: Integration and quality assurance
- Phase 11: Documentation finalisation and deployment


---

## Phase 5: Tables and QR Code Management

**Status:** Completed  
**Completion Date:** 2026-11-23

### 1. Scope & Accomplishments
- **Administrative Table Management:** Full CRUD operations for restaurant dining tables (`RestaurantTableController`), including capacity constraints, uniqueness verification, active/inactive toggling, and relation-safe deletion guards preventing removal of tables with existing orders.
- **QR Code Management & Cryptographic Security:** Implemented `AdminTableQrController` utilizing `QrCodeService`. Enforces 256-bit cryptographically secure random tokens (`bin2hex(random_bytes(32))`), one-way SHA-256 storage (`table_qr_codes.token_hash`), atomic transaction-based regeneration (revoking previous active QR codes automatically), and instant revocation.
- **Admin Collapsible Sidebar Layout:** Replaced top-nav `AdminLayout.tsx` with a modern collapsible sidebar supporting 256px expanded desktop state, 64px compact icon-only desktop state with tooltips, slide-out mobile drawer with backdrop overlay, localStorage persistence (`sd_admin_sidebar_collapsed`), and full Light/Dark/System theme support using approved Special Delicacies design tokens.
- **Public QR Resolution & Landing Page:** Created minimal public customer verification endpoint `GET /api/v1/table-lookup/{token}` and dedicated frontend landing page (`/table/:token`) confirming identified table number and capacity while strictly barring food ordering, cart, or payment features.
- **Granular RBAC Permissions:** Added 6 granular permissions (`tables.create`, `tables.update`, `tables.delete`, `tables.qr.view`, `tables.qr.generate`, `tables.qr.revoke`) assigned exclusively to Administrator role.

### 2. Verification & Automated Test Results
- **Backend Test Suite:** 107 passed (407 assertions) in 26.44s (`php artisan test`).
- **Phase 5 Feature Tests (`Phase5TableManagementTest`):** 24 passed (104 assertions) in 11.19s.
- **Frontend TypeScript (`npx tsc --noEmit`):** 0 errors.
- **Frontend Production Build (`npm run build`):** Built successfully with zero errors.
- **Frontend Linting (`npm run lint`):** 0 errors across all 39 source files.
- **Safety Checks:** `erm_db` untouched; `special_delicacies_db` preserved without destructive schema resets.


---

## Phase 6: Customer Dine-In Ordering & Nginx Routing Repair

**Status:** Completed  
**Completion Date:** 2026-11-23

### 1. Scope & Accomplishments
- **Priority 1: Nginx Direct-Route 404 Repair:**
  - Diagnosed root cause: missing fallback route directory generation in `frontend/scripts/postbuild.js` for Phase 5 routes, combined with Nginx running prior configuration in memory.
  - Hardened `C:\ServBay\etc\nginx\vhosts\special-delicacies.local.conf` with static asset 404 block (`try_files $uri =404`) and SPA fallback (`try_files $uri $uri/ /index.html`).
  - Backed up configuration to `special-delicacies.local.conf.bak`.
  - Updated `scripts/postbuild.js` to generate fallback directories for `admin/tables`, `admin/qr-codes`, and `table`.
  - Verified that direct URL navigation and page refresh on `/admin/tables` and `/admin/qr-codes` return HTTP 200 without Nginx 404s, while missing static assets return genuine HTTP 404s.
- **Priority 2: Customer Dine-In Ordering:**
  - Extended `/table/:token` route into a full-featured, mobile-first dine-in ordering application.
  - Implemented category navigation, real-time search, dish customization modal with special preparation instructions, and floating bottom cart bar.
  - Implemented comprehensive cart review with quantity steppers, item removal, and price calculation in Ghana Cedis (`GH₵`).
  - Extended `CreateOrderRequest` and `OrderService` to accept `qr_token`, validate it via `QrCodeService`, confirm table status, ignore client-submitted prices, snapshot item data, and record initial `pending` order status.
  - Reused atomic mutex locks and idempotency keys to eliminate double-click or network retry duplicates.
  - Created celebratory order confirmation view displaying order number, table identification, preparation status, and itemized receipt.
- **Automated Testing:**
  - Added 15 new feature tests in `Phase6DineInOrderTest.php`.
  - Full backend test suite passing at **122 tests (451 assertions)** in 27.40s.
  - Frontend TypeScript checking (`npx tsc --noEmit`), linting (`oxlint`), and production build passing with 0 errors.


---

## Phase 9: Administration

**Status:** Completed  
**Completion Date:** 2026-11-23

### 1. Scope & Accomplishments
- **Central Admin Dashboard:** Real-time statistics aggregated from database queries covering orders by lifecycle stage, verified revenue, cash awaiting confirmation, resource counts, and period filtering.
- **Staff & User Management:** Complete staff lifecycle management with CRUD, account activation/deactivation, token invalidation upon deactivation/password reset, privilege escalation protection, and last-admin safety guards.
- **Role & Permission Management:** Granular inspection and update interface for the 4 operational roles, protecting critical administrator permissions against accidental stripping.
- **Administrative Order Oversight:** Omnichannel order monitoring (dine-in and delivery), status inspection, audit timeline, and cash-on-delivery payment collection confirmation.
- **Restaurant Settings & Website Content:** Tabbed administrative settings interface and dynamic CMS for public-facing homepage, about story, contact details, and gallery items.
- **Append-Only Audit Trail:** Dedicated dmin_audit_logs table and AuditService that automatically sanitizes sensitive fields into [REDACTED].
- **Frontend Quality:** Fully responsive desktop sidebar (256px/64px) and mobile drawer matching brand design tokens. TypeScript and build verified with 0 errors.

### 2. Verification & Automated Test Results
- **Backend Test Suite:** 261 passed (972 assertions) with 0 failures (php artisan test).
- **Phase 9 Feature Tests (Phase9AdministrationTest):** 59 passed (328 assertions) with 0 failures.
- **Frontend TypeScript (
px tsc --noEmit & 	sc -b):** 0 errors.
- **Frontend Production Build (
pm run build):** Built successfully with SPA postbuild fallback directories.
- **Frontend Linting (
pm run lint):** 0 errors.
- **Database Safety:** erm_db completely untouched; only special_delicacies_db used.

---

## Follow-up: Gateway Management, Branding, and Super Admin

**Status:** Completed  
**Completion Date:** 2026-11-24

- Added and applied the payment-gateway schema migration, including provider configuration and an order-to-gateway reference. Existing administrator role assignments are preserved while the role becomes **Super Admin** (`super-admin`).
- Added admin gateway record management for Paystack, Hubtel, and Kora, including enabled/default selection, encrypted secrets, deletion safeguards, public checkout discovery, hosted checkout, verification, and provider callbacks.
- Fixed restaurant-settings loading isolation, uploaded logo/favicon URL handling and live refresh, and admin/staff branding surfaces.
- Updated the current feature, setup, architecture, database, and overview documents for gateway and role behavior.
- Verification: `php artisan test --compact` passed 275 tests (1,060 assertions); `npm run build` passed. The build reports the existing large JavaScript chunk advisory.

---

## Phase 14.3 — School Meal Groups, Students and Dietary Records

**Status:** Completed  
**Completion Date:** 2026-11-30

- Added the additive `create_school_student_and_dietary_tables` migration: `school_meal_groups`, `school_students`, `school_dietary_requirements`, `school_student_dietary_requirements` and `school_dietary_change_log`. No existing table or column is altered.
- Student records are deliberately minimal: a display label, the school's own reference, grade level and meal group. A student is never a customer and holds no contact detail, credential, date of birth or guardian data (design §4).
- Allergy is structurally distinct from preference: a dedicated `restriction_type` plus `severity` (`safety_critical` | `advisory`), with a controlled allergen vocabulary. The safety-critical block in the UI never merges into the advisory list.
- School-wide requirements need no student record. Records are deactivated, never deleted (D13); only `students.manage` / `dietary.manage` holders may change them (D14).
- Every dietary write appends to `school_dietary_change_log` with actor, subject, before/after values and the `affects_submitted_orders` flag. The flag is false until P14.5 snapshots instructions onto order lines.
- School-only isolation: a dedicated `EnsureSchoolOrganisation` middleware returns 404 for a corporate organisation before any permission check, and every endpoint still resolves `{organisation}` through `EnsureOrganisationPermission`.
- Added the `Students & dietary` school portal page (meal groups, student records, school-wide and individual dietary records, allergy warnings and change history) linked from the school account page.
- Verification: 9 new feature tests (75 assertions) cover creation, data minimisation, cross-school isolation, role enforcement, allergy/preference separation, the change log, deactivation and corporate rejection; `SchoolAccountTest` and `MigrationRollbackVerificationTest` still pass. `tsc -b` and `npm run lint` report 0 errors. The full student/dietary flow was driven in the running app: meal group, student, safety-critical allergy record, warning block and change history all rendered and persisted.

---

## Phase 16 — Quotations, Invoicing and Advanced Payments

**Status:** implemented and verified; **not accepted** — owner decisions outstanding
**Completion Date:** 2026-11-30

- Discovery produced `docs/PHASE-16-QUOTATIONS-INVOICING-AND-ADVANCED-PAYMENTS-DESIGN.md`; the completion report is `docs/PHASE-16-QUOTATIONS-INVOICING-AND-ADVANCED-PAYMENTS-COMPLETION-REPORT.md`.
- **No migration, table, column or permission was added.** Every gap was closed by extending the existing Stage 3/4A/4B/4C services over their existing tables.
- Payment schedules now absorb the rounding remainder in the final percentage milestone (limited to one minor unit per percentage row, so percentages that overshoot are still rejected) and record a change to an already-scheduled document as `payment_schedule_amended` with the previous milestones and an optional reason. Paid amounts remain derived from real allocations.
- Added a customer receipts surface: `GET /customer/payments` and `GET /customer/payments/{id}/receipt` over `CustomerPaymentHistoryService`, plus the `/account/payments` page. Only succeeded, verified and received invoice-purpose payments are visible; organisation receipts need the organisation `financials.view` permission; another payer's receipt answers 404.
- Added `CommercialDocumentNotifier`: one plain-text notification through the existing mail configuration when a quotation or invoice is issued (never for a draft, never twice, never blocking the issue).
- Reservations expose a derived deposit + balance `payment_schedule` inside the existing `financials` block. No deposit percentage, due date or deadline policy was changed or invented.
- Fixed `CommercialDocument::promotedInvoice()` (missing `HasOne` import).
- Verification: 9 new feature tests (63 assertions); full suite 749 tests / 4319 assertions on SQLite and 749 tests / 4331 assertions on MySQL 8.4 in a single process; `npm run build` passes, `npm run lint` reports 0 errors, RBAC and customer frontend suites pass. Both changed surfaces were driven in the running app at mobile and desktop widths, in light and dark themes.
- Follow-up (2026-12-01): `ReservationConcurrencyTest` now rebuilds the disposable MySQL schema in `tearDown()` as well as `setUp()`, so the rows it commits for its forked workers can no longer leak into later test classes — the full MySQL suite passes in one process with no exclusions.
- Follow-up (2026-12-01): dark-theme check of the receipts page found the selected row rendering as a light card (the global `button[style*="var(--color-accent)"]` rule caught its inline selected border, while its secondary text kept the dark-theme colour). The selected state is now a border class, verified in the running app with the row back on the dark surface.

---

## Phase 18 — Tracking, Notifications and Customer Experience

**Status:** implemented and verified for the API and rendering paths; **not accepted** — owner review outstanding
**Completion Date:** 2026-12-01
**Report:** `docs/PHASE-18-TRACKING-NOTIFICATIONS-IMPLEMENTATION-REPORT.md`

- Added one **additive** migration, `2026_12_01_100001_create_tracking_notification_tables`: `customer_notifications`, `notification_deliveries` and `notification_preferences`. No existing table or column is altered, so every Phase 12–17 record and financial document is untouched.
- `NotificationService` is the single entry point: it resolves recipients (customer, active organisation representatives, or a guest address), records each message once per recipient through a unique dedupe key, and delivers it on the enabled channels, storing each channel's outcome. E-mail reuses the configured mailer and SMS reuses the existing `SmsOtpDelivery` contract; a transport failure is recorded and never blocks or rolls back the business change.
- `LifecycleNotifier` bridges the existing lifecycles to notifications: order status, catering events, reservation events, commercial-document issue, corporate programme events, school programme events, received payments and deposits (gateway, cash, delivery fee, online and staff-verified deposits) and kitchen production stages. Each hook runs after the authoritative record commits and none of them mutates it. Kitchen stages the order status already mirrors (`preparing`, `ready`, `completed`) are excluded so a customer never receives two messages for one milestone.
- `TrackingTimeline` builds one read-only timeline (`events` + `next_step`) for orders, catering requests, reservations, commercial documents, corporate and school orders, derived only from records those services already wrote. The catering, reservation, corporate, school and customer-document presenters expose it, and public order tracking now returns it.
- New notification centre at `/account/notifications` (category filter, unread-only, mark one/all read, e-mail and SMS preferences) and a header `NotificationBell` that renders nothing for signed-out visitors. One shared `TrackingTimeline` component renders the same milestones on the public order, catering and reservation tracking pages.
- New customer routes: `GET /customer/notifications`, `POST /customer/notifications/{id}/read`, `POST /customer/notifications/read-all`, `GET|PATCH /customer/notifications/preferences`, and `GET /customer/organisations/{organisation}/notifications` (existing organisation `view` permission, no new permission invented).
- In-app notification is always recorded — it is the customer's own communication history; only e-mail and SMS can be switched off. Guest communication is retained on the record and never appears in an account inbox.
- Verification: 8 new feature tests (42 assertions) cover public tracking timelines, the order status notification, guest records staying out of the inbox, the notification centre's list/mark-read, per-customer preferences, organisation isolation, the received-payment receipt and the kitchen-stage notification; the full backend suite runs 819 tests / 4,818 assertions with only the 7 pre-existing GD image-upload errors; `npx tsc -b` and `npm run lint` report 0 errors. The `/account/notifications` and `/track-order` routes were loaded in the running app with no 404 and no console errors. The signed-in notification centre and real e-mail/SMS delivery are **not automatically verified** — the sandbox has no customer account and no mail/SMS credentials, so delivery attempts are recorded as `skipped`/`failed` rather than claimed as sent.

---

## Phase 19 — Reporting and Management Oversight

**Status:** implemented and verified for the API, calculations and the signed-in browser surface; **not accepted** — owner review outstanding
**Completion Date:** 2026-12-01
**Reports:** `docs/PHASE-19-IMPLEMENTATION-REPORT.md`, `docs/PHASE-19-METRIC-DEFINITIONS.md`, `docs/PHASE-19-API.md`

- **No migration, table, column, index or model was added.** Every report is a read-only aggregate over records Phases 4–18 already write.
- Eleven reporting services under `app/Services/Reporting/`: a shared `ReportPeriod` (business-timezone presets, inclusive boundaries, equal-length previous window), `CurrencyTotals` (integer minor units per currency — nothing is converted or combined), `BaseReportService` (server-side pagination, money formatting, search escaping) and one service per report area. Aggregation happens in SQL with `COUNT`/`SUM`/`CASE WHEN`, correlated `selectSub` subqueries and `leftJoinSub`; no report loads a table into PHP and none issues a per-row query.
- Receivable balances reuse the rule `PaymentAllocationService::balance()` already enforces: invoice total − unreversed allocations − applied credit, floored at zero.
- 13 read endpoints and 11 CSV exports under `/api/v1/admin/reports`. Exports stream the same filtered query the screen uses and neutralise spreadsheet formula injection on every text cell.
- 14 granular permissions (`reports.dashboard.view`, `reports.catering.view`, `reports.corporate.view`, `reports.school.view`, `reports.production.view`, `reports.reservations.view`, `reports.quotations.view`, `reports.receivables.view`, `reports.payments.view`, `reports.refunds.view`, `reports.delivery.view`, `reports.customers.view`, `reports.exceptions.view`, `reports.export`) added to `RoleAndPermissionSeeder`. The seeder rule that withholds `financials.`/`chat.`/`customers.` from the ordinary `admin` role now also withholds `reports.`, so a re-seed never grants reporting to every administrator. Verified in the sandbox database: Super Admin 14, Admin 0.
- Money already received, allocations and refunds additionally require a financial reporting grant; without it the overview hides the finance group and the reservation/customer reports omit their financial columns.
- New `/admin/reports` area in the admin shell: permission-filtered tabs, a period control shared across tabs, summary cards with previous-period comparison, filters, server-side paginated tables that collapse to cards below `md`, drill-down links into the owning module, scoped CSV download, metric definitions, and loading/empty/error states. Sidebar entry appears only with a `reports.*` permission.
- Deliberately **not** implemented: revenue recognition, venue-capacity utilisation (no bookable operating period exists), delivery on-time percentage (only “completed after the committed ready time”, with its measurable denominator), quotation deadlines/ageing (no deadline exists), customer segmentation or lifetime value.
- School reporting never selects a student record, student label or dietary instruction text; a test asserts a seeded student name and allergy note never appear in the response.
- Verification: 14 new feature tests (70 assertions) cover date boundaries, zero-baseline comparison, currency separation, the receivable balance rule with an active and a reversed allocation plus applied credit, verified-vs-pending receipts, unallocated receipts excluding reversals, distinct refund states, school privacy, empty periods, per-endpoint permission isolation, customer accounts blocked, CSV formula-injection neutralisation, export scope and the permission matrix. Full backend suite: 833 tests / 4,930 assertions with only the 7 pre-existing GD image-upload errors. Frontend: 14 new unit tests for the reporting helpers, 56 tests across the existing suites, `npx tsc -b` clean, `npx oxlint src` 0 errors, `npm run build` succeeds.
- Browser verification with the seeded development super-admin: 13 tabs, sidebar entry, overview cards and money “previous” hints, event catering rows, an invoice showing `600.00` outstanding after a `400.00` active allocation (“Partially paid”), a receipt with `400.00` active allocated and `0.00` unallocated, exception groups, desktop table and mobile cards, no horizontal overflow at either breakpoint, dark theme, no console errors. The temporary verification rows were deleted afterwards and all six affected tables confirmed back at their pre-check counts.
- Not automatically verified in the browser: the CSV download gesture (covered by feature tests), tab visibility for a role-restricted account (covered by unit and feature tests) and the System theme option (delegated to the existing `ThemeToggle`).

---

## Phase 20 — Customer CRM, Loyalty and Marketing

**Status:** P20.0 (baseline and discovery) complete, then P20.1 – P20.6 implemented on the restrictive defaults; **not accepted** — owner review outstanding
**Completion Date:** 2026-12-01
**Reports:** `docs/PHASE-20-DISCOVERY-AND-DESIGN.md`, `docs/PHASE-20-OWNER-DECISIONS.md`,
`docs/PHASE-20-IMPLEMENTATION-REPORT.md`, `docs/PHASE-20-LOYALTY-RULES.md`, `docs/PHASE-20-API.md`

- Baseline verified on branch `crm-loyalty-marketing` at `9f13f102455722e143699cd5756e807197be2839` with a clean working tree. PR #32 (Phase 18) and PR #33 (Phase 19) are both **merged** into `main` from separate source branches and both merge commits are ancestors of this branch, so Phase 20 builds directly on the accepted Phase 19 baseline. No PR was merged, no history rewritten and no branch deleted.
- **No file, migration, table, column, endpoint, permission or interface was added by the P20.0 package.** The only changes in that package are the two Phase 20 documents and this log entry; the implementation package below adds the schema, endpoints and interfaces.
- Discovery recorded the existing customer identity (`customers`, verification timestamps, `account_security_challenges`), the organisation model (`organisations.type`, memberships, per-membership grants), the service-history join map for orders, catering, commercial documents, reservations, corporate and school programmes, the Phase 19 customer activity report and its metric definitions, the append-only customer credit ledger, the Phase 18 notification pipeline and its transactional-only preference model, the mail (`log`) and SMS (`UnavailableSmsOtpDelivery`) provider state, and the audit and RBAC conventions.
- Recorded finding **F1:** order receipts are written with `order_id` only and never carry `customer_id`, so `payment_transactions.customer_id` alone is an incomplete customer-spend measure; `CustomerFinancialOverviewService` and the Phase 19 financial report therefore omit ordinary order receipts from customer-attributed payments. Phase 20 does not change that behaviour; the attribution basis is an owner decision.
- The design proposes additive CRM, loyalty, voucher, consent, campaign, referral and important-date models, a `domain.action` permission set granted to `super-admin` only, config-first policy files that fail closed, and a documentation plan that defers `PHASE-20-LOYALTY-RULES.md`, `PHASE-20-MARKETING-CONSENT-AND-CAMPAIGNS.md`, `PHASE-20-API.md` and `PHASE-20-IMPLEMENTATION-REPORT.md` to the packages that can record real, approved behaviour.
- Verification: baseline backend suite **833 tests / 4,971 assertions / 5 skipped / 0 failures** on SQLite and the same on a disposable MySQL 8.4.13 schema (`sd_p20_baseline`, created for the run and dropped afterwards; `special_delicacies_db` untouched). Frontend `npm run lint` 0 errors (107 warnings) and `npm run build` succeeded. No Phase 20 behaviour exists to verify in a browser.
- Environment note: `php artisan test` aborts mid-suite at the 128 MB PHP default because the child process does not inherit `-d memory_limit`; run `vendor/bin/phpunit -d memory_limit=-1` directly.

### P20.1 – P20.6 — implementation

**Status:** implemented and verified; **not accepted** — owner review outstanding
**Completion Date:** 2026-12-01
**Report:** `docs/PHASE-20-IMPLEMENTATION-REPORT.md` (rules: `PHASE-20-LOYALTY-RULES.md`, endpoints: `PHASE-20-API.md`)

- Five **additive** migrations create the CRM, loyalty, voucher and marketing tables and 20 permissions; no existing table, column, index or record is altered. Permissions are granted to `super-admin` only, matching `customers.*` and `financials.*`.
- Approved owner decisions **C1**, **C2**, **L2**, **L8** and **V3** are implemented and recorded in the register (§10). Everything else keeps the restrictive default; where a default would itself be a business rule the capability is disabled — no loyalty redemption, no manual point adjustment, no spending segments or lifetime value, no campaign send, no percentage voucher, no public promotion, no referrals or birthday offers.
- Loyalty points are awarded on verified receipts at the approved 10 points per GHS 1.00, idempotently per receipt, floored to whole points, restaurant orders only, delivery fee excluded. Confirmed refunds reverse proportionally as a new `reverse` entry; the original award is never edited and the balance never goes negative. The ledger is separate from the customer credit ledger. A rate change is audited with the previous and new values and applies prospectively only.
- A voucher redemption is a record: `orders.total` and the gateway amount are never changed. One voucher per order, fixed amount only, total usage limit mandatory, targeted issuance only.
- Marketing consent is append-only and separate from the transactional notification preferences; campaign drafting and approval use different permissions and sending answers `409` while disabled.
- Frontend: five lazy-loaded admin routes under a new permission-gated **Customer Management** sidebar group (`/admin/crm`, `/admin/customer-feedback`, `/admin/loyalty`, `/admin/vouchers`, `/admin/marketing`) and three customer routes linked from `/account` (`/account/loyalty`, `/account/feedback`, `/account/marketing`). A UI defect that printed refusal messages twice on the loyalty and marketing pages was fixed.
- Verification: Phase 20 suites **107 tests / 452 assertions** on SQLite and the same on a disposable MySQL 8.4 schema (dropped afterwards); full backend suite **918 tests / 5,237 assertions / 5 skipped / 7 errors**, every error the pre-existing missing GD extension in image-upload tests. Frontend `npm run lint` 0 errors (114 warnings), `npx tsc -b` clean, `npm run test:rbac` 12 pass, `npm run test:customers` 19 pass, `npm run build` succeeded.
- Browser: signed in as a disposable super-admin and a disposable customer. All five admin pages and all three customer pages rendered with the expected content (rate `10.0000` with its previous→new history, the L8 redemption banner, segment counts, consent and feedback forms), no console errors, no horizontal overflow at the mobile viewport. Writing actions and non-super-admin grant visibility were covered by feature tests only.
- Cleanup: the earlier acceptance voucher, campaign, feedback, loyalty entries, orders and receipts and the temporary acceptance accounts were deleted, together with this run's disposable accounts; the disposable MySQL schemas were dropped. `special_delicacies` keeps only seeded staff users and the seeded categories.


---

## Phase 25 — Staff and Customer Notification Centre

**Status:** implemented and verified; **not accepted** — owner review outstanding
**Completion Date:** 2026-12-04

- One additive migration creates `staff_notifications`; no existing table, column or record is altered. `StaffNotificationService` records a notification per eligible staff member (fan-out keyed to module permissions) and `LifecycleNotifier` records the customer-facing counterpart for order, reservation, catering, corporate, school, document, payment, refund, customer and support events. The business record stays authoritative: deleting a notification never changes the order, invoice, booking or receipt it describes.
- Admin endpoints (`/admin/notifications`) and customer endpoints (`/customer/notifications`) are scoped to the signed-in owner; a staff member cannot read or delete another staff member's row, and a customer cannot read another customer's row. Reverb private channels (`staff.notifications.{user}`, `customer.notifications.{customer}`) push creation and deletion to open consoles.
- Frontend: an admin bell with an unread count, `/admin/notifications` list with category and unread filters, bulk read and delete, `/admin/notifications/{id}` detail, and the matching customer centre and detail pages. Contextual actions deep-link to the related record; the owning list highlights the row through `useFocusHighlight`.
- **Defect found and fixed during acceptance:** notification deep links are stored as `/track-order?order_number=…`, but `OrderTrackingPage` only read `?order=` (the parameter every public link uses), so the action landed on an empty tracking form. The page now accepts both parameters; existing public links are unchanged.
- Verification: `NotificationDetailAndDeletionTest` covers ownership isolation, fan-out, deduplication, read state, deletion and the deep-link paths. Full backend suite **1184 tests / 7245 assertions / 7 skipped / 0 failures**. Frontend: `npm run lint` 0 errors (157 warnings), `npx tsc --noEmit -p tsconfig.app.json` clean, `npm run test:notifications` 11 pass.
- Browser (customer journey, disposable customer and order): sign-in, the centre listing the unread order notification with its unread count, opening the detail (which marks it read), the "View Order" action resolving the order on the tracking page, deleting the notification through the confirmation dialog, and the empty "You are all caught up." state. The order remained trackable after the notification was deleted. No console errors.
- Not automatically verified in the browser: real-time delivery over Reverb (the sandbox runs the `log` broadcast driver; covered by channel tests) and a second concurrent staff session seeing a deletion appear.
- Cleanup: the disposable staff account, customer, order, notification and preference rows created for acceptance were deleted; `special_delicacies` is back to its seeded staff users with no orders, customers or notifications.

---

## Follow-up — Organisation Notification Destination

**Status:** Implemented and verified; **not merged** — independent review outstanding

**Completion Date:** 2026-12-04

**Branch:** `org-notification-destination` (based on `origin/main` at `37eec7b`; preserves `080de09` and `239c2ec`)

- The staff notification category `organisation` existed in the model and presentation rules but had no destination and no producer. Creating an organisation now records one `organisation.created` notification for staff holding `customers.view` (Super Admin always receives it), with `action_path` `/admin/organisations/{id}` and the label **View Organisation**. The dispatch runs after the organisation and its owner membership commit, and never mutates either record.
- Added the minimal read endpoint `GET /api/v1/admin/organisations/{organisation}`. The route accepts the existing module view permissions (`customers.view`, `corporate_orders.view|manage|approve`, `school_accounts.view|manage`); the controller then narrows access by organisation type: a corporate organisation opens for the corporate-orders permissions or `customers.view`, a school for the school-account permissions or `customers.view`. No financial permission is implied and no new permission was invented.
- Owner and representative contact details are returned only to staff holding `customers.view`; other authorised staff receive the organisation profile, approval policy and record counts without personal contact data.
- Added the read-only staff page `/admin/organisations/:organisationId` and the **Organisations** category filter on `/admin/notifications`. The page reuses the existing organisation model and API conventions, has no list/create/edit controls, and does not duplicate the Organisations module. The notification's View Organisation action opens the exact organisation through SPA navigation.
- Existing notification read, individual delete, bulk delete, ownership isolation and contextual links are unchanged; deleting the notification leaves the organisation intact.
- Verification: new `OrganisationNotificationDestinationTest` (2 tests, 34 assertions) covers dispatch, recipient scoping, exact action path, detail presentation, read marking, deletion safety and type-scoped authorisation. Notification, tracking, school-account and corporate-order regressions: 45 tests / 260 assertions, 0 failures. Full backend suite: 1,193 tests / 7,238 assertions / 7 skipped, with only the 7 pre-existing GD image-upload errors. Frontend: `npm run build` (including `tsc -b`) succeeds, `npm run lint` reports 0 errors (157 pre-existing warnings), and all four unit-test suites pass.
- Browser (seeded super-admin, disposable organisation): the notification list showed the organisation notification; opening it marked it read; View Organisation opened `/admin/organisations/1` with the exact reference, owner and approval policy without a full page reload; deleting the notification through the confirmation dialog returned to the list and the organisation still loaded afterwards. No console errors.
- Limitations: real-time Reverb delivery of the new notification was not re-verified in a two-session browser test (the notification service and broadcast events are covered by the existing suite); the 7 full-suite errors are the pre-existing missing GD extension for image-upload tests, unrelated to this change.
- Cleanup: the disposable customer, organisation, membership, audit rows, token and notifications created for browser verification were deleted by their exact ids; no dangling references remain.
