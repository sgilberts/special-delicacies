# PHASE 11B.5 — CUSTOMER IDENTITY & ORGANISATION FOUNDATION

**Workstreams A and B — Completion Report**
**Branch:** `organisation-type-foundation-2`
**Reported regression baseline at start of task:** 577 passed, 0 failed, 3,289 assertions (owner's local checkout)

---

## 1. Organisation classification implementation (TASK A)

| Item | Detail |
| --- | --- |
| Column | `organisations.type` — `string(20)`, `NOT NULL`, `DEFAULT 'corporate'`, indexed |
| Allowed values | `corporate`, `school` (only these two) |
| Model constants | `Organisation::TYPE_CORPORATE`, `Organisation::TYPE_SCHOOL`, `Organisation::TYPES` |
| Model default | `protected $attributes = ['type' => Organisation::TYPE_CORPORATE]` so in-memory models match the persisted default |
| Create validation | `type` → `sometimes\|required\|in:corporate,school`; omitted means `corporate` |
| Update validation | `type` → `sometimes\|required\|in:corporate,school` |
| API exposure | `data.type` on create, show, update, status change and the membership listing |
| Authorization | Reuses the existing `profile.update` organisation permission (owner + administrator) through the existing `EnsureOrganisationPermission` middleware and the locked `assertLockedPermission()` check inside the transaction. Managers and ordinary members keep `view`/`members.view` only. No new roles or permission names were introduced. |
| Audit | `organisation.created` and `organisation.profile_updated` audit entries now include `type` in the changed-field list |
| Backward compatibility | Additive column with a `corporate` default; every pre-existing organisation keeps its ownership, memberships, status and profile untouched and reads as `corporate` |

**Classification is not enforced as immutable** — an owner or administrator can reclassify an organisation, matching the existing treatment of the other profile fields.

## 2. Customer address implementation (TASK B)

New customer-owned address book, attached to the existing `customers` identity — no second profile system.

| Field | Column | Rules |
| --- | --- | --- |
| Address label | `label` string(60) | required, 1–60 |
| Recipient/contact name | `contact_name` string(120) | required, 2–120 |
| Contact phone | `contact_phone` string(30) | required, 5–30, phone character set |
| Address details | `address_line` string(500) | required, 3–500 |
| Area/locality | `area` string(120) | nullable |
| City | `city` string(120) | required, 2–120 |
| Region | `region` string(120) | nullable |
| Delivery instructions | `delivery_instructions` text | nullable, ≤500 |
| Default designation | `is_default` boolean | default `false`; exactly one default per customer enforced in a locked transaction |
| Active status | `is_active` boolean | default `true` |

Behaviour:
- The **first** address for a customer automatically becomes the default.
- Creating an address with `is_default = true`, or `POST /addresses/{id}/default`, clears any other default for that customer inside a `SELECT … FOR UPDATE` transaction on the customer row, so concurrent requests cannot produce two defaults.
- Deleting the default promotes the most recently created remaining address, so a customer is never left without a default while addresses exist.
- Empty optional strings are stored as `NULL`.
- Addresses are scoped to `customer_id` only. They are not linked to organisations, memberships, staff users or orders.
- Guest checkout is untouched: addresses are never required to place an order.

## 3. Files created and modified

**Created (backend)**
- `backend/database/migrations/2026_11_30_000001_add_type_to_organisations_table.php`
- `backend/database/migrations/2026_11_30_000002_create_customer_addresses_table.php`
- `backend/app/Models/CustomerAddress.php`
- `backend/app/Http/Controllers/Api/V1/CustomerAddressController.php`
- `backend/tests/Feature/OrganisationTypeTest.php`
- `backend/tests/Feature/CustomerAddressTest.php`

**Created (frontend)**
- `frontend/src/pages/customer/CustomerAddressesPage.tsx`

**Modified (backend)**
- `backend/app/Models/Organisation.php` — type constants, fillable, default attribute
- `backend/app/Models/Customer.php` — `addresses()` relation
- `backend/app/Http/Controllers/Api/V1/OrganisationController.php` — type validation, persistence, API output, audit
- `backend/routes/api.php` — customer address routes

**Modified (frontend)**
- `frontend/src/App.tsx` — `/account/addresses` route
- `frontend/src/pages/customer/CustomerAccountPage.tsx` — "Addresses" link
- `frontend/src/pages/customer/OrganisationsPage.tsx` — organisation type select, type shown on each membership card
- `frontend/src/pages/customer/OrganisationDetailPage.tsx` — organisation type select in the profile form, type shown in the header

No existing controller, service, model, route or page was replaced or restructured.

## 4. API routes added or changed

Added (inside the existing `auth:sanctum` + `EnsureCustomerAccount` customer group):

| Method | Route | Purpose |
| --- | --- | --- |
| GET | `/api/v1/customer/addresses` | list the signed-in customer's addresses |
| POST | `/api/v1/customer/addresses` | create an address (`throttle:30,1`) |
| PATCH | `/api/v1/customer/addresses/{address}` | update own address |
| DELETE | `/api/v1/customer/addresses/{address}` | delete own address |
| POST | `/api/v1/customer/addresses/{address}/default` | make own address the default |

Changed response shape (no route change):

| Method | Route | Change |
| --- | --- | --- |
| GET | `/api/v1/customer/organisations` | each item now includes `type` |
| POST | `/api/v1/customer/organisations` | accepts `type`, returns `data.type` |
| GET | `/api/v1/customer/organisations/{organisation}` | returns `data.type` |
| PATCH | `/api/v1/customer/organisations/{organisation}` | accepts `type`, returns `data.type` |
| PATCH | `/api/v1/customer/organisations/{organisation}/status` | returns `data.type` |

## 5. Frontend pages and components added or changed

- **New:** `CustomerAddressesPage` at `/account/addresses` — list, create, edit, set default, activate/deactivate, delete (with the existing `ConfirmDialog`), validation/error/notice states, light/dark/system tokens from the existing design system, responsive single-column → two-column layout.
- **Changed:** `CustomerAccountPage` — adds an "Addresses" button beside the existing account actions.
- **Changed:** `OrganisationsPage` — organisation type select in the create form, type shown on each membership card.
- **Changed:** `OrganisationDetailPage` — organisation type select inside the existing profile form (disabled for non-managers and suspended organisations), type shown in the organisation header.
- No new design system, API client or auth context was introduced; the pages use the existing `customerApi` and route conventions.

## 6. Migrations created but not executed against owner databases

| Migration | Change | Rollback |
| --- | --- | --- |
| `2026_11_30_000001_add_type_to_organisations_table` | adds indexed `type` column, default `corporate` | drops index then column |
| `2026_11_30_000002_create_customer_addresses_table` | new table, FK `customer_id → customers.id` (`cascadeOnDelete`), indexes `(customer_id, is_active)` and `(customer_id, is_default)` | drops the table |

MySQL 8.4.11 compatible: no partial/functional unique indexes are used; the single-default invariant is enforced transactionally in the application layer.

Rollback and re-apply are covered by `CustomerAddressTest::test_phase_11b5_migrations_roll_back_and_reapply_cleanly`.

**Owner execution instructions (not run here):**
```bash
cd backend
php artisan migrate --force        # applies both additive migrations
# rollback if needed:
php artisan migrate:rollback --step=1   # drops customer_addresses
php artisan migrate:rollback --step=1   # removes organisations.type
```

### Migration execution disclosure

- **No migration or seeder was executed against `special_delicacies_db` or `erm_db` on the owner's machine, and neither database was connected to, inspected or queried.**
- The two new migrations **were applied once to the disposable preview database** created by this sandbox's own throwaway MySQL container (`app-db-1`), because the running preview has to have the schema before the new screens can be exercised. That database is created by the preview environment for this session, contained no production, financial or customer data, and is not the owner's database despite sharing the default name.
- No seeder was run by this task.

## 7. Customer ownership enforcement

- Every address read/write resolves the record through `$customer->addresses()`; a record owned by somebody else returns **404**, so existence is never disclosed.
- Updates and deletes re-check ownership inside the locked transaction (`abort(404)` if the row's `customer_id` changed).
- Verified by tests: list isolation, PATCH/DELETE/default cross-account → 404, stored record unchanged, no audit row written.
- Address routes reject guests (401) and staff tokens (403), because they sit behind `auth:sanctum` + `EnsureCustomerAccount`.

## 8. Organisation membership and cross-organisation authorization results

| Check | Result |
| --- | --- |
| Member (role `member`/`manager`) reading its organisation | allowed |
| Member attempting profile/type change | 403, unchanged |
| Administrator changing name/type | allowed |
| Administrator performing owner-only actions (status) | 403 |
| Non-member accessing another organisation (show, members, profile, member role/status) | 404, unchanged |
| Owner membership cannot be re-roled/suspended/removed | 403 |
| Suspended/pending/removed memberships cannot access the organisation | 404 |
| Organisation type change preserves ownership and all memberships | verified |

All of the above are covered by the existing `OrganisationFoundationTest` suite (unchanged and passing) plus the new `OrganisationTypeTest`.

## 9. Invitation security regression results

Unchanged code; re-run and passing:
- single-use acceptance (second acceptance → 409)
- acceptance activates exactly the invited customer once
- wrong-customer acceptance → 404
- expired invitation → 410 and marked `expired`
- cancelled/rejected invitation cannot be accepted later
- duplicate pending invitation → 409, cancellation allows reissue of the same record

No invitation behaviour was modified.

## 10. Backend test results (new and focused)

`php artisan`/PHPUnit via the app container:

- `OrganisationTypeTest` — 9 tests: create corporate (default), create school, reject unsupported type on create, reject unsupported type on update, owner + administrator can change type, member 403 / outsider 404, type change preserves memberships and profile, legacy row without a stored type reads as `corporate`, listing exposes the classification.
- `CustomerAddressTest` — 10 tests: create + first-is-default, list/update own only, delete own, change default leaves exactly one default, create-as-default clears the previous default, cross-customer access/modification → 404, required-field validation, guest checkout without an address book, guest/staff rejection, migration rollback + re-apply.

**Result: OK (19 tests, 101 assertions).**

Identity/organisation regression selection (`OrganisationTypeTest`, `CustomerAddressTest`, `OrganisationFoundationTest`, `CustomerIdentityTest`, `AdminCustomerManagementTest`, `CommercialDocumentsTest`, `RbacTest`, `SecurityAndApiTest`): **OK (92 tests, 586 assertions).**

## 11. Frontend test results

- `npm run test:rbac` — 12 passed, 0 failed
- `npm run test:customers` — 19 passed, 0 failed

## 12. TypeScript, lint and build results

- `tsc -b` — exit 0, no errors
- `oxlint` — 0 errors, 63 warnings (all pre-existing, none in the new/changed files)
- `npm run build` — success (Vite production build + postbuild route fallbacks)

## 13. Full backend PHPUnit result

**OK (532 tests, 2,991 assertions), 0 failures, 0 errors.**

**Baseline note:** the task quoted 577 passing tests / 3,289 assertions from the owner's local checkout. This branch contains **513 pre-existing test methods** (532 − 19 new), so the difference is in the branch contents available here, not in a regression: every test present on this branch passes. No test was skipped, weakened or deleted.

**Environment note:** the sandbox backend image did not ship the PHP GD extension, so seven pre-existing image-upload tests (`AdminMenuItemTest`, `ChatFeatureTest`, `PaymentGatewayManagementTest`, `UserProfileTest`) errored with `GD extension is not installed`. GD (with JPEG/FreeType support) was installed into the running container for the suite run only; the repository and its configuration were not changed for this, and those tests pass with GD present. The owner's local environment already has GD, which is consistent with the 577-test baseline.

## 14. Known limitations

1. **Single default address is enforced in the application layer**, not by a database unique index — MySQL 8.4 has no partial unique index and a generated-column trick was deliberately avoided to keep the migration simple. The transactional lock makes it safe for concurrent writes.
2. **No pagination** on the address list; a customer's address book is expected to be small. Inactive addresses are still listed (they are marked "Inactive" and can be reactivated).
3. **Organisation type changes follow the existing `profile.update` permission** (owner + administrator). No owner-only restriction or new permission name was added, per the instruction not to invent permission names.
4. **No address-to-order link.** Checkout still uses the order's own `delivery_address` field; addresses are not offered during checkout yet (that would be order-integration work outside Workstreams A/B).
5. **The organisation type is not yet consumed** by the corporate/school meal workstreams; this task only provides the classification foundation.
6. The preview verification used a temporary QA customer and organisation, which were deleted afterwards (addresses, memberships, audit rows, tokens and the customer/organisation rows removed by their exact ids).

## 15. DEC-03 — explicitly deferred

Not implemented, by instruction:
- no `orders.organisation_id`, no order ownership/linking rules
- no backfill or assignment of historical/guest orders
- no change to checkout, fulfilment ownership or organisation order visibility

## 16. DEC-08 — explicitly deferred

Not implemented, by instruction:
- no SMS provider selected or installed, no SMS credentials or paid SMS services
- no change to OTP delivery channels, verification strength or password-recovery delivery
- the existing email-based verification architecture is untouched

## 17. Protected databases

**Confirmed:** `special_delicacies_db` and `erm_db` on the owner's machine were **not** connected to, inspected, queried, migrated, seeded or modified. All automated tests ran on in-memory SQLite, guarded by the existing `TestCase` protected-database check. The only MySQL touched was this sandbox's own throwaway preview container (see §6 disclosure).

## 18. Migrations and seeders

**Confirmed:** no migration or seeder was executed against an owner database. The two additive migrations were applied only to the disposable sandbox preview database so the new UI could be verified; the owner's migration execution steps are documented in §6. Automated rollback/re-apply is covered by a test.

## 19. Financial and refund architecture

**Confirmed unchanged:** payment allocations, payment reversals, customer credit ledger calculations, deposit workflows, refund eligibility safeguards, Paystack refund webhooks, Kora refund integration, Hubtel manual-only refund handling, `RefundRequest`/`RefundEvent` lifecycle, refund-aware reporting, and legacy `Refund` deprecation protections. No financial test changed its result; Stage 4C/4D/5 were not started.

## 20. No unrelated phase started

**Confirmed.** Work is limited to organisation classification, customer addresses, and the security verification of the existing organisation/invitation/customer flows.

---

## Implemented vs inspected/tested

| Area | Status |
| --- | --- |
| `organisations.type` column, constants, validation, API exposure, UI | **Implemented** |
| Organisation type authorization (owner/administrator vs member/outsider) | **Implemented** (reuses existing permission) + **tested** |
| Customer address table, model, controller, routes | **Implemented** |
| Address ownership scoping and 404 isolation | **Implemented** + **tested** |
| Single-default invariant and default promotion on delete | **Implemented** + **tested** |
| Addresses UI (list/create/edit/default/activate/delete) | **Implemented** + verified in the running app |
| Guest checkout without an account/address | **Inspected + tested** (unchanged code) |
| Organisation membership / cross-organisation isolation | **Inspected + tested** (unchanged code) |
| Invitation acceptance/expiry/rejection/duplicate use | **Inspected + tested** (unchanged code) |
| Customer vs staff authentication separation | **Inspected + tested** (unchanged code) |
| Financial and refund architecture | **Inspected only** (no changes) |

## Running-app verification (preview)

Driven in the live preview with a throwaway QA customer (deleted afterwards):

1. `/account/addresses` — created "Home" through the form → card shows **Default** badge and the address renders correctly.
2. Edited the same address (city → Tema) through **Edit → Save address** → card and API both show Tema.
3. Added a second address with **Use as my default address** → exactly one default (Office), Home's badge removed.
4. Deleted Office through its card + confirm dialog → Home promoted back to default, API confirms one default.
5. `/account/organisations` — created "QA School" with type **School** → membership card shows "School · ORG-…"; API returns `type: school`.
6. Opened the organisation, changed type to **Corporate**, saved → header shows "Corporate", API returns `type: corporate`.
7. Mobile (375 px) address page — no horizontal overflow (`scrollWidth === clientWidth`), cards and form stack correctly.
8. No console errors during either flow.

Screenshots captured: addresses with default badge, two addresses with the new default, after deletion with promoted default, organisation created as School, organisation reclassified to Corporate, mobile address layout.
