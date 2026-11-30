# Phase 11B.5 — Customer Identity & Organisation Foundation

**Workstreams A and B — Completion Report**
**Branch:** `organisation-type-foundation`
**Backend:** Laravel 13 (PHP 8.4) · **Frontend:** React 19 + TypeScript + Tailwind CSS · **Database target:** MySQL 8.4.11 · **Currency:** GHS

This report distinguishes **implemented**, **inspected/preserved**, and **not automatically verified** work. Nothing below was produced by a new architecture audit; inspection was limited to the files needed to implement Tasks A and B and to test Task C.

---

## 1. Organisation classification (Task A) — IMPLEMENTED

| Requirement | Implementation |
| --- | --- |
| Type in the existing model/persistence | `organisations.type` (nullable `VARCHAR(20)`, indexed) added by an additive migration. `Organisation::TYPE_CORPORATE`, `TYPE_SCHOOL`, `Organisation::TYPES`. |
| Backend validation | `Rule::in(Organisation::TYPES)` on create and update; `nullable` so an organisation may be unclassified. No third category exists. |
| Exposed in API responses | `type` added to the organisation presenter (`GET/POST/PATCH /customer/organisations…`) and to the membership summary list (`GET /customer/organisations`). |
| Create/update through existing interfaces | `OrganisationController::store()` and `update()` accept `type`; no new controller, route or service was introduced. |
| Displayed in existing views | Type shown in the organisation list card and in the organisation detail header, and editable through a select in the existing organisation profile form (create form and detail form). |
| Ownership/membership preserved | No change to `owner_customer_id`, memberships, invitations or the `OrganisationAuthorization` permission matrix. |
| Permissions still enforced | Type changes ride on the existing `profile.update` permission through `EnsureOrganisationPermission`, so owner and administrator may change it; manager and member cannot. |
| Unauthorised changes blocked | Non-members receive `404` (organisation existence is not disclosed); ordinary members receive `403`. Covered by tests. |
| Backward compatibility | `type` is **nullable with no default value and no data backfill**. Pre-existing organisations remain unclassified (`null`) rather than being silently labelled corporate or school. |

**Deliberate choice:** a nullable column was preferred over a `corporate` default so that no existing organisation is reclassified without owner action. The frontend renders `null` as “unclassified”.

## 2. Customer addresses (Task B) — IMPLEMENTED

New `customer_addresses` table (additive) and `CustomerAddress` model, with `Customer::addresses()` on the existing customer identity model. No second customer/profile system was created.

Supported fields: `label`, `recipient_name`, `phone`, `address_line`, `area`, `city`, `region`, `delivery_instructions`, `is_default`, `is_active`.

| Requirement | Implementation |
| --- | --- |
| Associated with the correct customer account | `customer_id` FK → `customers.id`, `cascadeOnDelete`. |
| Customer CRUD on own addresses | `GET/POST /api/v1/customer/addresses`, `PATCH/DELETE /api/v1/customer/addresses/{address}`. |
| Ownership enforced on every operation | Every handler compares `address.customer_id` with the authenticated `Customer`; a mismatch returns `404 Address not found.` (no existence disclosure). Listing is scoped by `$customer->addresses()`. |
| Cross-customer access blocked | Tested for update and delete; the foreign address is unchanged and still exists. |
| Server-side validation | `recipient_name`, `phone` (Ghana-compatible character class), `address_line`, `city` required; lengths capped; `phone` pattern enforced; empty optional strings normalised to `null`. |
| One default address per customer | Enforced inside a transaction that locks the customer row, then clears the previous default (`clearDefault()`) before saving. |
| Safe default change | Setting a new default clears the old one; deactivating an address clears its default flag; the first address a customer creates becomes the default. |
| Guest checkout preserved | No order, checkout, payment or fulfilment code was touched. A regression test places a public (unauthenticated) delivery order and asserts the free-text `delivery_address` is still stored and that no customer address is required. |
| No forced accounts | Address endpoints sit behind customer authentication only; guests never reach them. |
| Separate from organisation/staff data | Addresses reference `customers` only. No organisation or staff FK, and no organisation membership dependency. |

**Design note:** “one default per customer” is enforced in the application layer rather than by a unique index, because a partial unique index is not portable across MySQL 8.4 and the suite’s SQLite target. Two supporting indexes (`customer_id,is_default` and `customer_id,is_active`) cover the lookups.

## 3. Files created and modified

**Created**

- `backend/database/migrations/2026_11_30_000001_add_type_to_organisations_table.php`
- `backend/database/migrations/2026_11_30_000002_create_customer_addresses_table.php`
- `backend/app/Models/CustomerAddress.php`
- `backend/app/Http/Controllers/Api/V1/CustomerAddressController.php`
- `backend/tests/Feature/OrganisationTypeTest.php`
- `backend/tests/Feature/CustomerAddressTest.php`
- `backend/tests/Feature/OrganisationAccessSecurityTest.php`
- `frontend/src/components/account/CustomerAddressesPanel.tsx`

**Modified**

- `backend/app/Models/Organisation.php` — `type` fillable, type constants.
- `backend/app/Models/Customer.php` — `addresses()` relation.
- `backend/app/Http/Controllers/Api/V1/OrganisationController.php` — `type` validation, persistence, presenter, audit field.
- `backend/routes/api.php` — four customer address routes (import added).
- `frontend/src/pages/customer/CustomerAccountPage.tsx` — mounts the address panel.
- `frontend/src/pages/customer/OrganisationsPage.tsx` — type select on create, type shown in the list.
- `frontend/src/pages/customer/OrganisationDetailPage.tsx` — type shown in the header and editable in the existing profile form.

## 4. API routes added or changed

**Added** (inside the existing `auth:sanctum` + `EnsureCustomerAccount` customer group):

| Method | Route | Notes |
| --- | --- | --- |
| GET | `/api/v1/customer/addresses` | own addresses only |
| POST | `/api/v1/customer/addresses` | `throttle:20,1` |
| PATCH | `/api/v1/customer/addresses/{address}` | `throttle:20,1`, ownership enforced |
| DELETE | `/api/v1/customer/addresses/{address}` | `throttle:20,1`, ownership enforced |

**Changed (request/response only, same paths):**

- `POST /api/v1/customer/organisations` — accepts optional `type`, returns `data.type`.
- `PATCH /api/v1/customer/organisations/{organisation}` — accepts optional `type` (guarded by the existing `profile.update` permission).
- `GET /api/v1/customer/organisations` and `GET /api/v1/customer/organisations/{organisation}` — return `type`.

No existing route, middleware or permission name was renamed or removed.

## 5. Frontend pages and components

- **New:** `CustomerAddressesPanel` (in the existing `components/account` family) — list, create, edit, set default, remove (with the app’s existing confirm dialog), inline validation/success/error states, responsive two-column form on larger screens, existing design tokens only.
- **Changed:** customer account page (panel mounted above the credit panel), organisations list page (type select + type in each membership card), organisation detail page (type in the header and a type select in the existing profile form).
- Light/dark/system theming, responsive layouts and the existing `customerApi` client/auth context are reused unchanged.

## 6. Migrations created but NOT executed

```sql
-- 2026_11_30_000001_add_type_to_organisations_table
ALTER TABLE organisations ADD COLUMN type VARCHAR(20) NULL AFTER name;
CREATE INDEX organisations_type_index ON organisations (type);

-- 2026_11_30_000002_create_customer_addresses_table
CREATE TABLE customer_addresses (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id BIGINT UNSIGNED NOT NULL,
  label VARCHAR(60) NULL, recipient_name VARCHAR(120) NOT NULL, phone VARCHAR(30) NOT NULL,
  address_line VARCHAR(500) NOT NULL, area VARCHAR(120) NULL, city VARCHAR(120) NOT NULL,
  region VARCHAR(120) NULL, delivery_instructions TEXT NULL,
  is_default TINYINT(1) NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  CONSTRAINT customer_addresses_customer_id_foreign FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE,
  INDEX customer_addresses_customer_id_is_default_index (customer_id, is_default),
  INDEX customer_addresses_customer_id_is_active_index (customer_id, is_active)
);
```

**Owner review / execution instructions (not run by this task):**

```bash
cd backend
php artisan migrate --pretend --path=database/migrations/2026_11_30_000001_add_type_to_organisations_table.php
php artisan migrate --pretend --path=database/migrations/2026_11_30_000002_create_customer_addresses_table.php
php artisan migrate --path=database/migrations/2026_11_30_000001_add_type_to_organisations_table.php
php artisan migrate --path=database/migrations/2026_11_30_000002_create_customer_addresses_table.php
```

Rollback (safe, additive only — drops the two additions and nothing else):

```bash
php artisan migrate:rollback --path=database/migrations/2026_11_30_000002_create_customer_addresses_table.php
php artisan migrate:rollback --path=database/migrations/2026_11_30_000001_add_type_to_organisations_table.php
```

Both migrations are additive: no column is altered or dropped, no row is written, and existing organisations simply carry `type = NULL`.

## 7. Customer ownership enforcement

- Address list is scoped by the authenticated customer relation; no unfiltered `CustomerAddress::all()`-style query exists.
- Update/delete compare `customer_id` and return `404` on mismatch before any write.
- The default-address invariant is maintained under a per-customer row lock.
- Tests: own create/read/update/delete pass; foreign update/delete return `404` and leave the record intact; a staff session is rejected with `403` on the address endpoints.

## 8. Organisation membership and cross-organisation authorisation

| Scenario | Result |
| --- | --- |
| Member views organisation and members | Allowed |
| Member edits organisation profile (incl. type) | `403` |
| Member lists organisation invitations | `403` |
| Administrator edits profile (incl. type) | Allowed |
| Administrator changes organisation status | `403` (owner-only) |
| Non-member reads/mutates another organisation (show, members, profile) | `404` |

All of the above are covered by `OrganisationAccessSecurityTest` and `OrganisationTypeTest`. No permission name, role or middleware was added or changed.

## 9. Invitation security regression

| Case | Result |
| --- | --- |
| Accepted invitation reused | `409`, single membership row, status stays `accepted` |
| Cancelled invitation (organisation-side rejection) accepted later | `409`, no membership created |
| Expired invitation accepted | `410`, status transitions to `expired`, no membership created |
| Invitation addressed to another customer | `404` for the outsider, invitation stays `pending` |

**Note:** the existing application expresses invitation “rejection” as organisation-side cancellation (`OrganisationInvitation::STATUS_CANCELLED`); there is no separate customer-facing reject endpoint. No new endpoint or status was invented; the security property (a rejected/cancelled invitation can never be accepted) is tested against the existing flow.

## 10. Backend test results (new suites)

```
docker run --rm -e APP_KEY=<throwaway> -v $PWD:/app -w /app base44-php-gd \
  php vendor/bin/phpunit --filter 'OrganisationTypeTest|CustomerAddressTest|OrganisationAccessSecurityTest'
OK (28 tests, 100 assertions)
```

- `OrganisationTypeTest` — 9 tests (corporate create, school create, unsupported type rejected, nullable/existing-record compatibility, owner update, administrator update, member denied, outsider denied, invalid update value).
- `CustomerAddressTest` — 10 tests (create, first-is-default, own list only, update, delete, default change clears previous, foreign access denied, required-field validation, inactive-cannot-be-default, staff session rejected, guest checkout preserved).
- `OrganisationAccessSecurityTest` — 9 tests (member/administrator boundaries, cross-organisation isolation, invitation single-use, cancelled, expired, foreign invitation, staff↔customer separation both directions).

## 11. Frontend test results

```
npm run test:rbac       → 12 tests, 12 pass, 0 fail
npm run test:customers  → 19 tests, 19 pass, 0 fail
```

No existing frontend test was modified, weakened or deleted. The new UI has no component-test harness in this repository, so it is covered by the build/typecheck rather than by a new automated UI test.

## 12. TypeScript, lint and build

| Check | Result |
| --- | --- |
| `npm run build` (`tsc -b` + Vite production build) | **Passed** — no type errors, bundle produced |
| `npx oxlint` | **0 errors**, 64 warnings (all pre-existing in unrelated files, e.g. `AdminReverbPage.tsx`) |

## 13. Full backend PHPUnit result

```
docker run --rm -e APP_KEY=<throwaway> -v $PWD:/app -w /app base44-php-gd php vendor/bin/phpunit
OK (541 tests, 2990 assertions)
```

- 0 failures, 0 errors.
- The suite runs on in-memory SQLite (the repository’s `Tests\TestCase` guard forces it and refuses protected MySQL databases); `APP_KEY` is required locally because `PaymentGateway` encrypts its credential columns, and a throwaway key was supplied per run.
- **Baseline note:** this branch contains **513 tests before this task** and **541 after** (28 added). That is lower than the 577-test figure quoted in the brief, so the owner’s local tree evidently holds more test files than this branch. Nothing was removed to reach this number; the 513 pre-existing tests all pass.

## 14. Known limitations

1. **Frontend not automatically verified in a browser.** This sandbox has no Base44 environment configuration (`docker-compose.base44.yml` absent, no services running, port 3000 not serving), so the changed screens could not be rendered. Verification is limited to typecheck, lint, unit tests and the production build.
2. Address “one default per customer” is application-enforced (transaction + row lock), not a database constraint; a direct SQL writer could create two defaults.
3. Deleting the current default address leaves the customer with no default; the UI simply shows no default until another address is set.
4. Deleting an address is a hard delete; there is no soft-delete/audit trail for addresses (no requirement specified one).
5. Addresses are not yet consumable during checkout — the order flow still takes a free-text address (DEC-03 territory); this task adds the store, not the order link.
6. A customer-facing “reject invitation” action does not exist; rejection remains organisation-side cancellation (see §9).

## 15. DEC-03 (organisation-to-order linking) — DEFERRED

Not implemented. `orders.organisation_id` was not added, no order ownership rule changed, no historical or guest order was assigned or backfilled, checkout and fulfilment ownership are untouched, and no organisation order visibility was introduced.

## 16. DEC-08 (SMS provider / OTP delivery) — DEFERRED

Not implemented. No SMS provider or credentials were added, no OTP channel changed, customer verification strength is unchanged, and password-recovery delivery is unchanged. The existing email/phone verification architecture is preserved; the address `phone` field is a delivery contact only and does not participate in verification.

## 17. Protected databases — NOT accessed

`special_delicacies_db` and `erm_db` were never connected to, inspected, queried, migrated or seeded. Every test run used the suite’s forced in-memory SQLite connection; the `Tests\TestCase` guard refuses any non-disposable target.

## 18. Migrations and seeders — NOT executed

Both migrations were created and are documented above but were not run against any application database. No seeder was run outside the test suite’s own `RefreshDatabase` cycle on in-memory SQLite.

## 19. Financial and refund architecture — UNCHANGED

No change to payment allocations, payment reversals, credit ledger calculations, deposit workflows, refund eligibility safeguards, Paystack/Kora/Hubtel refund handling, `RefundRequest`/`RefundEvent`, refund-aware reporting, or legacy `Refund` protections. The only financial-adjacent tests touched are untouched regression tests that still pass. No Stage 4C, 4D or 5 work was started.

## 20. No unrelated phase started

Work is limited to Tasks A, B and the Task C verification/tests, plus this report. The customer account page change is the single mount point for the new address panel.

---

## Summary of status

| Area | Status |
| --- | --- |
| Organisation `corporate`/`school` classification | **Implemented and tested** |
| Customer-owned addresses (CRUD, default handling, ownership) | **Implemented and tested (backend)** |
| Address frontend panel and organisation type UI | **Implemented; build/typecheck/lint pass; not visually verified (no preview environment)** |
| Organisation membership / cross-organisation isolation | **Verified by new tests, existing behaviour preserved** |
| Invitation single-use, expiry, cancellation | **Verified by new tests** |
| Staff/customer authentication separation | **Verified by new tests (both directions)** |
| Full backend suite | **541 passed, 0 failed, 2,990 assertions** |
| Frontend tests / TypeScript / lint / build | **Passed** |
| Migrations | **Created, not executed — owner review required** |
| DEC-03 / DEC-08 | **Deferred, untouched** |

**Stopping here for owner review.**
