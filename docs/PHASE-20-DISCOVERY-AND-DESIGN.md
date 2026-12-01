# Phase 20 — Discovery and Design: Customer CRM, Loyalty and Marketing

**Phase:** 20 (P20.0 — baseline and discovery)
**Status:** P20.0 complete, and P20.1 – P20.6 are now implemented on the restrictive defaults (C1, C2, L2, L8
and V3 approved; every other decision still open). See `PHASE-20-IMPLEMENTATION-REPORT.md` for what shipped
and `PHASE-20-OWNER-DECISIONS.md` §10 for the approved answers. P20.7 (referrals, birthdays/anniversaries)
was **not** built: R1–R4 and B1–B3 are undecided.
**Register date:** 2026-12-01
**Companion document:** `PHASE-20-OWNER-DECISIONS.md` (the decisions that gate P20.3 – P20.7).

> This document records what the application **already contains**, verified by reading the code and running
> the existing suites, and what Phase 20 **proposes** to add. It deliberately contains no approved loyalty
> rate, voucher value, expiry period or campaign schedule: those are owner decisions and are listed in the
> companion register, not invented here.

---

## 0. Baseline verification

### 0.1 Repository state

| Item | Verified value |
|---|---|
| Working branch | `crm-loyalty-marketing` (dedicated Phase 20 feature branch) |
| HEAD commit | `9f13f102455722e143699cd5756e807197be2839` — "Update AdminUserSeeder and add expansion roadmap" |
| Working tree | clean (`git status --porcelain` returned 0 entries) |
| Remote | `origin` → `https://github.com/sgilberts/special-delicacies.git` |
| Local branches | `main`, `crm-loyalty-marketing` |

The sandbox's `origin/main` remote-tracking ref is stale (it still points at the PR #13 merge). The baseline
was therefore verified from the branch's own history rather than from that ref: `git log` on HEAD contains
both Phase 18 and Phase 19 merge commits.

### 0.2 Phase 19 dependency verification (PR #32 and PR #33)

| PR | Title | Source branch | Target | State | Merged at |
|---|---|---|---|---|---|
| #33 | Feature: Customer Notification Centre and Management Reporting System | `feature/phase-19-management-reporting` | `main` | **MERGED** | 2026-12-01T06:39:59Z |
| #32 | Implement Phase 18: Tracking Notifications and Customer Communication History | `tracking-notification-system` | `main` | **MERGED** | 2026-12-01T06:39:32Z |

**Relationship between the two PRs:** separate source branches, same target (`main`), merged two seconds
apart. They are not stacked and share no commits; #33 contains the Phase 19 reporting work, #32 contains the
Phase 18 tracking/notification work. Neither duplicates the other.

**Presence in the baseline:** the merge commits for both PRs are ancestors of the Phase 20 HEAD
(`2c7a132` = merge of #33, `1936750` = merge of #32), and the Phase 19 artefacts are present in the tree:

- `docs/PHASE-19-METRIC-DEFINITIONS.md`, `docs/PHASE-19-API.md`, `docs/PHASE-19-IMPLEMENTATION-REPORT.md`
- `backend/app/Services/Reporting/` (Phase 19 report services, including `CustomerActivityReportService`)
- `backend/app/Http/Controllers/Api/V1/Admin/ReportingController.php`
- `frontend/src/pages/admin/AdminReportsPage.tsx` and `frontend/src/components/admin/reports/`
- Phase 18: `customer_notifications`, `notification_deliveries`, `notification_preferences` tables and
  `App\Services\NotificationService`

**Phase 19 needed no migrations** — it is a read-only reporting layer over existing tables. The newest
migration in the repository is `2026_12_01_100001_create_tracking_notification_tables.php` (Phase 18).

**Conclusion:** Phase 19 is accepted **and** merged into the integration baseline. Phase 20 does not need a
stacked branch: `crm-loyalty-marketing` already contains the accepted Phase 18 and Phase 19 work, so the
baseline is safe and no PR had to be merged, rebased or otherwise touched.

**Unrelated open PR:** #14 (`organisation-type-foundation`, open) is a superseded Phase 11B.5-era branch whose
work landed through PR #15. It is untouched by Phase 20 and is not a dependency.

### 0.3 Existing suites — measured baseline

Run in the sandbox against the running compose stack.

| Check | Command | Result |
|---|---|---|
| Backend suite (SQLite `:memory:`) | `php -d memory_limit=-1 vendor/bin/phpunit --no-coverage` | **833 tests, 4971 assertions, 5 skipped, 0 failures** (53.6 s) |
| Backend suite (MySQL 8.4.13, disposable schema `sd_p20_baseline`) | `php -d memory_limit=-1 vendor/bin/phpunit -c /tmp/phpunit.p20.xml` | **833 tests, 4971 assertions, 5 skipped, 0 failures** (53.5 s) |
| Frontend lint | `npm run lint` (oxlint) | 0 errors, 107 warnings, 167 files |
| Frontend production build | `npm run build` (`tsc -b` + Vite) | succeeded |

The disposable schema was created for this run, verified by name before writing, and dropped afterwards
(`SHOW DATABASES` afterwards lists only `special_delicacies_db` and the system schemas). `special_delicacies_db`
was never written by a test run.

**Environment note (pre-existing, not a Phase 20 defect):** `php artisan test` aborts part-way through the
suite with `Allowed memory size of 134217728 bytes exhausted`. The `artisan test` wrapper spawns a child PHP
process that does not inherit `-d memory_limit`, so the 128 MB image default applies. Running `vendor/bin/phpunit`
directly with `-d memory_limit=-1` passes. Phase 20 test evidence therefore uses the direct phpunit invocation.

### 0.4 Application scale (context for the design)

| Measure | Value |
|---|---|
| Tables created by migrations | 91 |
| Migrations | 77 |
| Route definitions in `backend/routes/api.php` | 436 |
| Backend feature test files | 83 (+1 unit) |
| Admin SPA pages | 42 (`frontend/src/pages/admin`) |
| Customer portal pages | 27 (`frontend/src/pages/customer`) |

---

## 1. Existing customer profile architecture

**One customer identity, already used by every module.**

`customers` (created `2026_11_25_000001`, extended by `2026_11_26_000004` and `2026_11_27_000006`):

| Column | Type | Notes |
|---|---|---|
| `id` | bigint | primary key |
| `name` | varchar(120) | |
| `email` | varchar, **unique, nullable** | verification state in `email_verified_at` |
| `phone` | varchar(30), **unique, not null** | verification state in `phone_verified_at` |
| `password` | varchar | hashed cast |
| `is_active` | boolean, default true | |
| `archived_at` | timestamp, nullable | archive/restore lifecycle; never fillable from requests |
| `remember_token`, `created_at`, `updated_at` | | |

`App\Models\Customer` extends `Authenticatable` and uses Sanctum tokens. It already exposes `orders()`,
`paymentTransactions()`, `addresses()`, `organisationMemberships()`, `organisationInvitations()`,
`commercialDocuments()` and `creditLedgerEntries()`. **There is no category, segment, loyalty, consent,
feedback or important-date column anywhere on this table.**

**Administrative surface (existing, reused by Phase 20):**

| Piece | Location | Behaviour |
|---|---|---|
| Controller | `Api/V1/Admin/AdminCustomerController` | `index` (search/status/type/sort + status counts), `show` (profile + activity), `financials`, create/update, archive, restore |
| Service | `App\Services\CustomerManagementService` | normalisation, archive/restore, audit writes, `detail()` (profile + organisation memberships), `activity()` (merged `customer_audit_logs` + `admin_audit_logs`, latest 50) |
| Financial summary | `App\Services\CustomerFinancialOverviewService` | permission-gated; payments, deposits, outstanding invoices, credit balance, refunds |
| Page | `frontend/src/pages/admin/AdminCustomersPage.tsx` + `components/admin/customers/` | list, detail modal, form modal, financials tab |
| Navigation | `frontend/src/components/admin/AdminLayout.tsx` (line ~212, "customer support" group) | `Customers` → `/admin/customers` |

**Portal surface:** `GET`-style customer endpoints live in `Api/V1/CustomerController`, `CustomerAddressController`,
`CustomerCommercialDocumentController`, `CustomerPaymentController`, `CustomerDepositController`,
`CustomerCreditController`, `CustomerCateringController`, `CustomerReservationController`,
`CustomerNotificationController`. The portal landing page is `frontend/src/pages/customer/CustomerAccountPage.tsx`
with a row of links to notifications, addresses, deposits, documents, payments, catering, corporate, schools
and organisations.

**Design consequence:** Phase 20 extends this module. A unified CRM profile is a *read aggregation* over
these tables plus the module tables in §3 — it does not become a second customer record, and it does not
duplicate name/email/phone.

---

## 2. Existing customer identity and contact verification

| Mechanism | Implementation |
|---|---|
| Registration / login | `Api/V1/AuthController`, `Http/Requests/Auth/LoginRequest`; separate staff and customer guards (`EnsureStaffAccount`, `EnsureCustomerAccount`) |
| Email verification | `email_verified_at` on `customers`; `AccountVerificationController` + `AccountSecurityService` issue and consume challenges |
| Phone verification (OTP) | `phone_verified_at`; challenges stored in `account_security_challenges` (`purpose`, `channel`, `recipient_hash`, `secret_hash`, `expires_at`, `consumed_at`, `failed_attempts`) with cooldown indexes |
| Fully-verified gate | `EnsureCustomerFullyVerified` middleware on the customer-scoped routes that require a verified contact |
| Security history | `account_security_events`; `AccountSecurityService` records challenge issuance, consumption and failures |
| Password recovery | `PasswordRecoveryController`, `Mail/PasswordRecoveryMail`, `password_reset_tokens` |
| Remember-me | `ResolveRememberedApiToken` + `ApiTokenSession` (tab-scoped tokens) |

**Design consequence:** "verified email / verified phone" is a property of these timestamps, not a new field.
Marketing consent must never be inferred from `email_verified_at` / `phone_verified_at` — verification is
proof of control of a channel, not permission to market to it.

---

## 3. Existing order and service-history relationships

Every service area already links to the single customer identity. This is the join map Phase 20 aggregates:

| Area | Table(s) | Customer link | Organisation link | Key money/state columns |
|---|---|---|---|---|
| Restaurant orders | `orders`, `order_items`, `order_status_histories` | `orders.customer_id` (**nullable** — guest orders carry only `customer_name`/`customer_phone`) | via `organisation_id` added in `2026_11_30_000003` | `total`, `grand_total`, `delivery_fee`, `payment_method`, `payment_status`, `status` |
| Event catering | `catering_requests`, `catering_request_items`, `catering_request_events`, `catering_order_details` | `catering_requests.customer_id`, `submitted_by_customer_id` (both nullable) | `catering_requests.organisation_id` | `status` (received → completed), `quotation_id`, `invoice_id` (plain indexed columns, not FKs) |
| Quotations / invoices / credit notes | `commercial_documents`, `..._lines`, `..._histories`, `..._payment_schedules` | `commercial_documents.customer_id` (**required**) | `organisation_id` | `document_type` (quotation/invoice/credit_note), `status`, `subtotal`, `discount_amount`, `discount_description`, `tax_amount`, `total`, `currency` |
| Reservations | `reservations`, `reservation_allocations`, `reservation_status_events`, `reservation_deposit_changes` | `reservations.customer_id` (nullable) | `organisation_id` | `party_size`, `price_total`, `deposit_required`, `amount_paid`, `payment_status`, `starts_at`/`ends_at` |
| Corporate programmes | `corporate_meal_orders`, `..._days`, `..._items`, `..._events` | `submitted_by_customer_id`, `approved_by_customer_id`, `rejected_by_customer_id` | `organisation_id` (**required**) | `subtotal`, `delivery_fee`, `total`, `currency`, `status` |
| School programmes | `school_meal_orders`, `..._days`, `..._items`, `school_meal_groups`, `school_students`, dietary tables | through the owning organisation's membership | `organisation_id` (**required**), `school_profiles` | programme totals, `service_date`, dietary flags |
| Production / fulfilment | `production_jobs`, `..._items`, `..._events`, `..._dietary_warnings`, `..._package_checks` | indirectly through the order/document they fulfil | via the source record | `fulfilment_date`, `dispatch_status` |
| Organisations | `organisations` (`type` = corporate \| school), `organisation_memberships`, `organisation_membership_permissions`, `organisation_invitations` | `owner_customer_id`, membership `customer_id` | — | `status`, membership `role`/`status` |

**Identity model (important for §5.2 of the brief):**

- A **customer account** is a row in `customers`.
- An **organisation account** is a row in `organisations`, always owned by a customer (`owner_customer_id`) and
  classified by `organisations.type` (`corporate` | `school`).
- A **customer's relationship with an organisation** is a row in `organisation_memberships`
  (`role`, `status`, `joined_at`) plus optional per-membership grants in `organisation_membership_permissions`.
- A **customer category** (individual / corporate / school / event / VIP) is a *classification of a customer
  account* and does not exist yet. It must not be derived from `organisations.type`: one customer can be a
  corporate contact and a VIP individual diner at the same time.

---

## 4. Existing customer activity reporting (Phase 19)

`App\Services\Reporting\CustomerActivityReportService` (report K, `/admin/reports/customers`):

| Figure | Definition as implemented |
|---|---|
| `new_customers` | customers created in the period |
| `active_customers` | customers with ≥1 catering request, reservation or commercial document in the period |
| `orders_placed` | restaurant orders created in the period; guest orders are counted but **cannot be attributed** to a customer record |
| `payments` | successful `payment_transactions` in the period (financial grant required) |

Its own class comment states: *"This is operational activity only: no segmentation, loyalty, campaign or
lifetime-value modelling is performed here."* Period presets, currency separation and the "no invented
measure" rule are defined in `docs/PHASE-19-METRIC-DEFINITIONS.md` and must be inherited by Phase 20, not
redefined.

---

## 5. Existing payment and refund records

| Table | Role | Columns that matter to Phase 20 |
|---|---|---|
| `payment_transactions` | the single receipt ledger for orders, reservations, deposits/advances | `order_id` (nullable), `reservation_id` (nullable), `customer_id` (nullable), `organisation_id` (nullable), `payment_purpose`, `amount`, `currency` (char 3, default GHS), `status`, `verified_at`, `received_at`, `reporting_date` |
| `payment_allocation_operations` / `payment_allocations` / `payment_allocation_reversals` | apply receipts to documents; reversals never delete an allocation | `commercial_document_id`, `amount`, `currency`, `invoice_balance_before/after`, `allocated_at` |
| `customer_credit_ledger_entries` | **append-only customer credit ledger** (designation / application) | `entry_type`, `operation_reference` (unique), `amount`, `currency`, `credit_balance_before/after`; MySQL CHECK constraints enforce entry shape and single payer |
| `refund_requests` / `refund_events` | refund lifecycle | `payment_transaction_id`, `customer_id`, `organisation_id`, `amount`, `currency`, `status`, `requested_at`/`approved_at`/`confirmed_at` |
| `credit_reversal_requests` | reversal of designated credit | references the credit ledger entry |
| `staff_deposit_records` | cash deposits recorded by staff | customer-linked |
| `payment_receipt_intents`, `payment_gateways` | gateway checkout intents and provider config | provider, keys (encrypted) |

**Finding F1 — receipt-to-customer attribution is not uniform (verified).**

`PaymentTransactionService::recordGatewaySuccess()` and `::recordStatus()` create order receipts with
`order_id` only; **no `customer_id` is written**. `ReservationPaymentService` and `DepositService` do write
`customer_id`. Therefore:

- `payment_transactions.customer_id` alone is **not** a complete customer-spend measure;
- the authoritative attribution for order receipts is `payment_transactions.order_id → orders.customer_id`,
  which is itself nullable for guest orders;
- `CustomerFinancialOverviewService::overview()` currently filters `payment_transactions` by `customer_id`
  only, so it does not include ordinary order receipts in `payments_received`. Phase 19's financial report
  joins `pt.customer_id` for the same reason.

Phase 20 does not change this behaviour. Any customer-level spend, lifetime-value or points-eligibility rule
must state its attribution basis explicitly, and the existing figure must not be silently redefined. This is
owner decision **C4/C6** in the register.

---

## 6. Existing notification preferences and opt-outs

Phase 18 built one notification pipeline, and it is **transactional only**:

| Piece | Behaviour |
|---|---|
| `NotificationService::dispatch()` | one entry point; resolves recipients; records a `customer_notifications` row per recipient; dedupe key `unique(191)` prevents a retried request double-notifying |
| `customer_notifications` | `customer_id` nullable (guest), `organisation_id`, `recipient_type` (customer\|guest), `recipient_email`, `recipient_phone`, `category`, `event`, `title`, `body`, `subject_type`/`subject_id`/`subject_reference`, `action_path`, `channels` JSON, `read_at` |
| Categories | `order`, `catering`, `corporate`, `school`, `reservation`, `document`, `payment`, `production` — all service/transactional |
| `notification_deliveries` | per channel: `in_app`, `email`, `sms`; status `sent` \| `failed` \| `skipped`; `detail` |
| `notification_preferences` | **per customer, one row**: `email_enabled`, `sms_enabled` (both default `true`); created on demand by `forCustomer()` |
| In-app | always recorded, cannot be opted out (it is the customer's own history) |

**Critical constraint:** `notification_preferences` is a *transactional channel* preference. It says "may we
email you about your order". It says nothing about marketing. Phase 20 must add a **separate** marketing
consent record; it must not read `notification_preferences.email_enabled` as marketing consent, and a
marketing opt-out must not flip `email_enabled`/`sms_enabled` to false.

---

## 7. Existing email and SMS provider configuration

| Channel | Current state in this repository / environment |
|---|---|
| Email | Laravel `Mail`; `config/mail.php` default is `env('MAIL_MAILER', 'log')`. The sandbox compose sets `MAIL_MAILER=log`, so messages are written to the log — **not delivered**. Tests use `MAIL_MAILER=array`. No Postmark/Resend/SES credentials are configured (the `config/services.php` entries are empty). |
| SMS | `App\Contracts\SmsOtpDelivery` with two implementations: `Sms\ArkeselSmsOtpDelivery` (used when `SMS_PROVIDER=arkesel` **and** `ARKESEL_SMS_API_KEY` + `ARKESEL_SMS_SENDER_ID` are present) and `UnavailableSmsOtpDelivery`, which is what `AppServiceProvider` binds today — it throws `OtpDeliveryUnavailable` instead of pretending a message was sent. `NotificationService` records that as `skipped`. |
| Delivery truth | `notification_deliveries.status = sent` means *the mail transport accepted the message* (log driver: written to the log). Nothing in the codebase records a provider **delivery receipt**. |

**Consequence for §8.2 of the brief:** campaign outcome reporting may state "queued", "handed to provider"
and "failed", but must never claim "delivered" or "opened" — no such evidence exists.

---

## 8. Existing audit and RBAC architecture

### 8.1 Permissions and roles

- `permissions` (`name`, `slug`, `description`) ↔ `roles` (`name`, `slug`, `description`) through
  `permission_role`; users ↔ roles through `role_user`. `Permission`/`Role` models; `AdminRolePermissionController`
  manages assignments; `EnsureUserHasPermission` / `EnsureUserHasRole` middleware enforce on the backend.
- Naming convention: **`domain.action`** in snake_case, e.g. `customers.view`, `customers.view_financials`,
  `financials.refunds.approve`, `reports.customers.view`, `production.packaging.verify`.
- Seeding convention (`RoleAndPermissionSeeder`): the `admin` role receives every permission **except**
  `financials.*`, `chat.*`, `customers.*` and `reports.*`, which are granted explicitly per role and only to
  `super-admin` by the migration that creates them. A re-seed never silently removes a grant.
- Phase 19 established the precedent for a reporting family: `reports.*` slugs created in a migration and
  granted to `super-admin` only, then assigned deliberately.

### 8.2 Audit

| Store | Shape | Used for |
|---|---|---|
| `admin_audit_logs` | `user_id`, `action`, `entity_type`, `entity_id`, `description`, `old_values` JSON, `new_values` JSON, `ip_address`, `user_agent`, `created_at` | every consequential staff action |
| `customer_audit_logs` | `customer_id`, `action`, `entity_type`, `entity_id`, `changed_fields` JSON, `ip_address`, `user_agent`, `created_at` | customer-initiated and customer-scoped changes |
| `chat_audit_logs`, `production_job_events`, `catering_request_events`, `corporate_meal_order_events`, `school_meal_order_events`, `reservation_status_events`, `refund_events`, `commercial_document_histories` | per-domain event/history tables | module-level traceability |

`App\Services\AuditService` is the writer for admin actions. Phase 20 records category changes, loyalty
adjustments, reward redemptions, voucher edits, campaign sends and consent changes through these existing
stores plus its own append-only ledgers where a financial-style trail is required.

### 8.3 Organisation scope

`EnsureOrganisationPermission` + `OrganisationAuthorization` enforce membership scope on customer routes;
school routes additionally require `EnsureSchoolOrganisation`. Any Phase 20 endpoint that returns
organisation-linked history must reuse these, never re-implement them.

---

## 9. Proposed CRM data model

Additive only. Nothing here replaces or duplicates `customers`, `organisations` or `organisation_memberships`.

### 9.1 Customer categories

```
customer_categories
  id, slug (unique), name, description, is_active (default true), sort_order, timestamps
  seeded: individual, corporate, school, event, vip        (slugs; labels editable by owner)

customer_category_assignments
  id, customer_id → customers (restrictOnDelete),
  customer_category_id → customer_categories (restrictOnDelete),
  assigned_by → users (nullOnDelete), assigned_at, timestamps
  unique (customer_id, customer_category_id)
```

- One row per **currently** assigned category; a customer may hold several (e.g. `individual` + `vip`).
- Assignment and removal write `customer_audit_logs` (`customer.category.assigned` / `.removed`) and
  `admin_audit_logs`, so the change history lives in the existing audit trail rather than in a second
  history table.
- Category is **not** derived from `organisations.type`. The profile shows organisation relationships in
  their own section.
- Guarded by `crm.manage_categories`; read through `crm.view`.

### 9.2 Unified profile and service history

No new tables. Two read services:

| Service | Returns |
|---|---|
| `Crm\CustomerProfileService` | identity + verification state + account status + categories + organisation relationships + last activity + loyalty summary (when the module is active) + marketing consent summary (when implemented) |
| `Crm\CustomerHistoryService` | paginated, filterable union over the authoritative tables of §3: orders, catering requests, quotations/invoices/credit notes, reservations, corporate and school programmes, receipts, refunds, feedback, notifications. Each row carries `source`, `reference`, `occurred_at`, `status`, a `permission` gate and a `link` to the authoritative screen |

Rules the implementation must hold:

- Financial rows (receipts, invoices, balances, refunds, credit) are returned **only** when the caller holds a
  financial grant (`customers.view_financials` or the specific `financials.*` permission), exactly as
  `AdminCustomerController::financials` already does.
- School history is returned only when the caller may see that organisation (`EnsureOrganisationPermission` /
  staff grant), and never exposes student identity or dietary detail to a customer-facing endpoint.
- No financial transaction is copied into a CRM table.

### 9.3 Customer feedback

No review, rating, feedback or support-message model exists anywhere in the codebase (verified by search);
the chat module is staff conversation, not satisfaction. Proposed additive table:

```
customer_feedback
  id, customer_id → customers (nullOnDelete, nullable for a verified guest submission),
  organisation_id → organisations (nullable),
  order_id, catering_request_id, reservation_id, commercial_document_id  (all nullable FKs)
  rating (unsignedTinyInteger 1–5, nullable),
  comment (text, nullable),
  status: pending | approved | rejected | hidden   (default pending),
  source: portal | public_form | staff_entry,
  submitted_at, moderated_by → users, moderated_at, moderation_note,
  response_body (text, nullable), responded_by → users, responded_at,
  timestamps
  index (customer_id, submitted_at), index (status, submitted_at)
```

- At least one of `customer_id` or a subject reference is required (service-level check).
- Nothing is public until an approved publication rule exists (decision **C2**); the default is `pending`.
- No historical ratings are back-filled. The feature starts empty.

### 9.4 Customer segmentation

Proposed: **computed segments defined in `config/crm.php`**, not user-authored rules.

```
segments: [
  key, label, description, dimension, threshold?, requires: [permission]
]
```

- Every segment must have a written definition (dimension + threshold + source table) recorded in this
  document and in `config/crm.php`; the UI shows the definition next to the count.
- Spending dimensions use the approved Phase 19 definitions (verified receipts, not invoice value, per
  currency) and are gated behind a financial grant.
- A stored `customer_segments` table with arbitrary rule JSON is deliberately **not** proposed for v1:
  arbitrary rules are the fastest route to an undefined "high value" label the brief forbids. Decision
  **C3** can promote it later.

### 9.5 Customer lifetime value

**Blocked pending decision C4.** No implementation until the metric basis is approved. The design will:

- compute per currency only, never summed across currencies;
- name its basis explicitly (proposed default: net **verified receipts** attributed to the customer minus
  confirmed refunds, using the attribution rules of finding F1);
- state the period basis (Phase 19 presets) and that it is an operational indicator, not an audited figure;
- refuse to render when the basis is unset, rather than showing invoice totals labelled as value.

---

## 10. Proposed loyalty data model

**Separate from `customer_credit_ledger_entries` in every respect.** No loyalty row ever writes to the credit
ledger, and no credit row is derived from points.

```
loyalty_programme_settings            (single row; all policy fields NULL/false until approved)
  id, is_enabled (default false),
  currency (char 3, default GHS),
  earning_basis          enum: verified_receipt | allocated_payment | NULL
  points_per_unit        decimal(10,4) NULL      -- points per 1.00 of currency
  rounding_mode          enum: floor | nearest | none  NULL
  minimum_qualifying_amount decimal(14,2) NULL
  maximum_points_per_source unsigned int NULL
  award_trigger          enum: payment_verified | order_completed | NULL
  expiry_months          unsigned smallint NULL  -- NULL = never expires
  award_on_partial_payment boolean NULL
  include_delivery_fee   boolean NULL
  include_discounts      boolean NULL
  updated_by → users, timestamps

loyalty_accounts
  id, customer_id → customers (unique, cascadeOnDelete),
  points_balance (bigint, default 0), lifetime_earned, lifetime_redeemed (bigint, default 0),
  status: active | suspended | closed (default active),
  timestamps
  CHECK (points_balance >= 0)                     -- MySQL 8.4 enforces this
  index (status)

loyalty_ledger_entries                (append-only; never updated, never deleted)
  id, loyalty_account_id → loyalty_accounts (restrictOnDelete),
  entry_type: earn | adjust | reverse | redeem | expire | admin_correction,
  points (bigint, signed),
  balance_before, balance_after (bigint),
  source_type (string 40, nullable), source_id (unsignedBigInteger, nullable),
  idempotency_key (string 191, UNIQUE),
  reason (text), actor_user_id → users (nullable),
  created_at
  index (loyalty_account_id, created_at)
  index (source_type, source_id)

loyalty_rewards
  id, name, description, points_cost (unsigned int),
  is_active (default false), available_from, available_until,
  service_scope: order | catering | reservation | any,
  minimum_spend (decimal, nullable), max_redemptions_per_customer (unsigned int, nullable),
  created_by, timestamps

loyalty_redemptions
  id, reference (unique), loyalty_account_id, loyalty_reward_id,
  points_spent (unsigned int), status: pending | fulfilled | cancelled | reversed,
  subject_type / subject_id (nullable — the order/reservation the reward applies to),
  idempotency_key (unique), requested_by → users, approved_by → users,
  redeemed_at, cancelled_at, cancellation_reason, timestamps
```

**Integrity rules the implementation must enforce (independent of policy):**

1. Award idempotency — `unique(idempotency_key)` with a deterministic key
   `earn:{source_type}:{source_id}` makes a replayed payment callback a no-op.
2. Duplicate redemption — `unique(idempotency_key)` plus `SELECT … FOR UPDATE` on the account row, then a
   balance check inside the same transaction, so concurrent redemption cannot overspend.
3. Non-negative balance — service check plus a MySQL `CHECK (points_balance >= 0)`.
4. Immutability — the ledger is append-only; corrections are new `adjust`/`reverse` entries, never edits.
5. No award for `pending`/`failed` receipts, cancelled orders or unverified payments — enforced in the
   qualifying-transaction resolver, not in the caller.
6. Points are integers; monetary values keep the existing `decimal(14,2)` / minor-unit conventions. No
   float arithmetic touches points or money.

---

## 11. Proposed promotional, voucher, campaign and referral data model

### 11.1 Promotions and vouchers

```
promotions
  id, name, description, is_public (default false),
  status: draft | active | paused | ended,
  starts_at, ends_at, created_by, approved_by, timestamps

vouchers
  id, promotion_id → promotions (nullable), code (unique, case-insensitive collation),
  description,
  discount_type: fixed | percent,
  discount_value (decimal(14,2)),
  minimum_order_value (decimal(14,2), nullable),
  maximum_discount (decimal(14,2), nullable),
  starts_at, ends_at,
  usage_limit_total (unsigned int, nullable),
  usage_limit_per_customer (unsigned int, nullable),
  eligibility: all | category | segment | specific_customers,
  service_scope: order | catering | reservation | any,
  is_active (default false),
  created_by, timestamps
  index (is_active, starts_at, ends_at)

voucher_issuances
  id, voucher_id, customer_id, issued_by, issued_at, source, timestamps
  unique (voucher_id, customer_id)

voucher_redemptions
  id, voucher_id, customer_id,
  subject_type: order | commercial_document | reservation, subject_id,
  discount_amount (decimal(14,2)), currency (char 3),
  status: applied | reversed,
  idempotency_key (unique),
  applied_at, reversed_at, reversed_by, reversal_reason, timestamps
  unique (voucher_id, subject_type, subject_id)   -- one application per subject
```

- **Order totals are never rewritten by a promotion edit.** `orders` has no discount column today
  (`subtotal`, `delivery_fee`, `total`, `grand_total`); `commercial_documents` has `discount_amount` +
  `discount_description`. Whether a voucher reduces an order's payable total (which would add an
  `orders.discount_amount` column and change the amount the payment gateway is asked for) or is recorded as a
  separate redemption record is decision **V3** — it changes money, so it needs an explicit answer.
- All validation (code existence, window, limits, eligibility, minimum value, maximum discount) happens in a
  backend `VoucherService`. The frontend may display an estimate; the backend recomputes and rejects a
  mismatch.
- Concurrency: redemption increments a counter under `SELECT … FOR UPDATE` on the voucher row, so the total
  limit cannot be exceeded by parallel checkouts.

### 11.2 Marketing consent (separate from transactional preferences)

```
marketing_consent_events            (append-only)
  id, customer_id → customers,
  channel: email | sms,
  state: granted | withdrawn,
  source: portal | staff | import | form,
  lawful_basis_note (string 255, nullable),
  recorded_by → users (nullable), recorded_at, ip_address (nullable)
  index (customer_id, channel, recorded_at)
```

Current consent = the latest event per `(customer_id, channel)`. Absence of events = **no consent**. Nothing
in the code may default to `granted`.

### 11.3 Campaigns

```
marketing_campaigns
  id, name, description, channel: email | sms,
  audience_type: segment | category | all_consented,
  audience_key (string, nullable — the segment/category key),
  voucher_id → vouchers (nullable), promotion_id → promotions (nullable),
  subject, body,
  status: draft | awaiting_approval | approved | sending | sent | cancelled,
  starts_at, ends_at, created_by, approved_by, approved_at,
  estimated_recipients (unsigned int, nullable), timestamps

marketing_campaign_recipients
  id, marketing_campaign_id, customer_id, channel,
  consent_state_at_queue (granted | withdrawn),
  status: queued | sent | failed | skipped_no_consent | skipped_invalid_channel,
  provider_message_id (nullable), failure_detail (nullable),
  queued_at, sent_at, timestamps
  unique (marketing_campaign_id, customer_id, channel)
```

- Audience is resolved **at send time**, not at draft time, and consent is re-checked per recipient.
- `skipped_no_consent` is a first-class outcome so an opt-out is visible rather than silent.
- Sending is a separate permission (`marketing.send_campaigns`) from drafting (`marketing.manage_campaigns`).
- There is no "delivered"/"opened" status: `sent` means the transport accepted the message (see §7).

### 11.4 Referrals and important dates

```
referral_programme_settings         (single row, disabled by default; every policy field NULL)
referral_attributions
  id, referrer_customer_id, referred_customer_id (unique),
  code_hash (char 64), attributed_at,
  qualifying_source_type / qualifying_source_id (nullable),
  status: attributed | qualified | rewarded | rejected,
  reward_issued_at, rejection_reason, timestamps

customer_important_dates
  id, customer_id, type: birthday | anniversary,
  month (tinyint 1–12), day (tinyint 1–31),
  source: customer | staff, disclosed_purpose_at, timestamps
  unique (customer_id, type)
```

- Only month/day is stored: an offer does not need a birth year, and storing less is safer.
- A referral link carries an opaque code only — never a customer id, email or phone in a URL.
- Both tables stay unused until decisions **R1–R4** and **B1–B3** are answered.

### 11.5 Permissions proposed for Phase 20

Following the existing `domain.action` convention. **All are created by migration and granted to
`super-admin` only**; the `admin` role does not receive them automatically, matching the `financials.*`,
`customers.*` and `reports.*` precedent.

| Permission | Guards |
|---|---|
| `crm.view` | open the CRM area and read a customer profile |
| `crm.view_customer_history` | read the consolidated service history |
| `crm.manage_categories` | assign/remove customer categories |
| `crm.manage_segments` | view segment definitions and membership counts |
| `crm.view_customer_value` | see lifetime-value / spend metrics (additionally requires a financial grant) |
| `crm.view_feedback` | read customer feedback |
| `crm.moderate_feedback` | approve, reject or hide feedback and post a response |
| `loyalty.view` | read programme configuration and account summaries |
| `loyalty.manage_program` | change earning/reversal/expiry configuration |
| `loyalty.view_ledger` | read the points ledger |
| `loyalty.adjust_points` | issue a manual adjustment (with its own approval rule) |
| `loyalty.manage_rewards` | create and edit reward definitions |
| `loyalty.approve_redemption` | approve a redemption that requires authorisation |
| `marketing.view` | open the marketing area |
| `marketing.manage_vouchers` | create and edit vouchers |
| `marketing.manage_campaigns` | draft campaigns |
| `marketing.manage_consent` | record consent and opt-out events |
| `marketing.send_campaigns` | queue a campaign for sending |
| `marketing.view_campaign_results` | read campaign recipient outcomes |

Separation of duties is preserved: `marketing.manage_campaigns` ≠ `marketing.send_campaigns`;
`loyalty.view_ledger` ≠ `loyalty.adjust_points`; `crm.view` ≠ `crm.view_customer_value`; `crm.view` ≠ any
`financials.*` grant.

---

## 12. Required owner decisions

The full register, with options, recommendations and the work package each one blocks, is
`docs/PHASE-20-OWNER-DECISIONS.md`. Summary of what is blocked:

| Area | Blocked until decided |
|---|---|
| Lifetime value | metric basis, refund treatment, currency handling, attribution of guest receipts |
| Segmentation | dimension list and every threshold |
| Loyalty | earning rate, eligible transactions, rounding, award timing, refund/reversal, expiry, manual adjustment authority, reward catalogue and redemption limits |
| Vouchers | discount types, stacking, order-total interaction, eligibility, usage limits, public visibility |
| Campaigns | consent model and capture, channel enablement, approval/send authority, provider |
| Referrals | attribution, qualifying purchase, reward split, abuse rules |
| Birthdays / anniversaries | data collection disclosure, offer rules, frequency caps |

**Independent work that may proceed without any of the above** (P20.1 and the read-only half of P20.2):
category model and assignment, unified profile aggregation, consolidated service history, feedback storage and
moderation queue, permission scaffolding, and segment *definitions* that only use counts of existing records
with an explicit, documented threshold of `0`/`1` (e.g. "has an organisation relationship", "has ≥1
reservation") — no spending-based or loyalty-based segment.

---

## 13. Migration strategy

1. **Additive only.** New tables and nullable columns; no column is dropped, renamed or retyped, and no
   existing financial calculation changes.
2. **One migration per work package**, dated `2026_12_0X_00000N`, with a working `down()` that refuses to run
   where it would destroy data (the pattern already used by
   `2026_11_26_000005_add_pickup_and_delivery_fee_tracking_to_orders.php`).
3. **No invented history.** No back-fill of points, feedback, ratings, consent or categories. Every new
   ledger starts empty; consent starts as "no consent".
4. **Permissions in their own migration**, granting `super-admin` only, exactly as
   `2026_12_01_000002_add_production_and_dispatch_permissions.php` and the Phase 19 reporting migration do.
5. **MySQL 8.4 compatibility** verified on a disposable schema before any merge; `special_delicacies_db` is
   never a migration target in this phase.
6. **Config-first policy.** `config/loyalty.php`, `config/marketing.php`, `config/crm.php` hold every
   policy value with a `null`/`false` default and an environment override. A service that finds its policy
   unset **fails closed** (refuses to award, redeem, apply or send) instead of guessing.
7. **Rollback plan.** Each package ships behind its permission grant plus its config flag, so disabling a
   package is a config change, not a schema rollback.

---

## 14. Test strategy

Every package adds feature tests in the existing style (`backend/tests/Feature/...`, `RefreshDatabase`,
`Sanctum::actingAs`). The mapping follows §14 of the brief:

| Area | Tests to write |
|---|---|
| CRM | profile retrieval; category assignment + audit row; history aggregation from each source; customer A cannot read customer B; organisation scope; feedback visibility by permission; segment definitions; LTV definitions (once approved); permission enforcement; audit history |
| Loyalty | eligible award; ineligible exclusion; duplicate award; failed payment exclusion; reversal treatment; full and partial refund; manual adjust; reversal; insufficient points; duplicate redemption; concurrent redemption (two requests, one succeeds); reward eligibility; customer isolation; ledger immutability |
| Vouchers | creation and validation; duplicate code; window enforcement; usage limits; customer eligibility; backend discount calculation; duplicate redemption; no frontend-trusted amounts |
| Campaigns | audience calculation; consent filtering; opt-out enforcement; `marketing.send_campaigns` enforcement; no live messages (`Mail::fake()` / provider double, assert nothing dispatched) |
| Referral / birthdays | duplicate attribution, self-referral, consent check, duplicate offer issuance — only for approved rules |
| Regression | the existing 833-test suite must stay green, plus the frontend `lint`, `build`, `test:rbac`, `test:customers`, `test:notifications`, `test:reports` scripts |

**No test may send a real message.** Tests keep `MAIL_MAILER=array` and the SMS contract is faked.

---

## 15. Risks and dependencies

| # | Risk | Impact | Mitigation |
|---|---|---|---|
| R1 | Receipt-to-customer attribution is inconsistent (F1) | a "customer spend" figure silently under-counts order receipts | state the basis in every metric; decision C4/C6; never redefine the existing financial overview without approval |
| R2 | Loyalty points behave like money if the ratio is invented | financial inconsistency, tax/accounting exposure | policy lives in config with `null` defaults; module disabled until approved |
| R3 | Voucher applied to an order changes the amount charged | mismatch with `payment_transactions` amount validation (`recordGatewaySuccess` rejects a mismatched amount) | decision V3 before any order-level discount; otherwise record redemptions without touching totals |
| R4 | Marketing consent confused with `notification_preferences` | unlawful marketing, and breaking transactional mail | separate table, separate permission, explicit tests |
| R5 | Mail driver is `log`; SMS provider unavailable | campaign "sent" could be mistaken for "delivered" | status vocabulary limited to queued/sent/failed/skipped; no delivery claims |
| R6 | Concurrent redemption or voucher use | over-redemption | `FOR UPDATE` + unique idempotency keys + balance CHECK |
| R7 | Organisation/school data leakage through CRM aggregation | privacy breach | reuse `EnsureOrganisationPermission` / `EnsureSchoolOrganisation`; financial rows behind financial grants |
| R8 | Customer-category assignment confused with organisation identity | duplicate identities | category is a classification of a customer account; organisation relationships shown separately |
| R9 | Audit volume from high-frequency loyalty writes | table growth | ledger is append-only and indexed on `(account, created_at)`; no per-point audit rows in `admin_audit_logs` |
| R10 | Test suite aborts under the 128 MB PHP default | false "failing" runs | run `vendor/bin/phpunit -d memory_limit=-1`; recorded in the environment notes |

**Dependencies:** Phase 18 `NotificationService` (channel preferences and delivery records), Phase 19 metric
definitions and period presets, the Stage 4C financial services (`PaymentAllocationService`,
`CustomerCreditService`, `RefundService`), the existing RBAC seeder pattern, and the shared design-token theme
system (light / dark / system, user-selectable) which every new screen must use.

---

## 16. Implementation plan (work packages)

| Package | Scope | Decision gate |
|---|---|---|
| **P20.0** | this document, the decision register, baseline verification | — |
| **P20.1** | category model + assignment + audit; unified profile aggregation; consolidated service history; feedback storage and moderation; CRM permissions; admin CRM area and portal additions | none (C1/C2 recommended defaults are safe: categories stored, feedback `pending` and never public) |
| **P20.2** | computed segment definitions (non-spending only) + activity counts; spending/LTV metrics | **C3, C4** |
| **P20.3** | loyalty schema, ledger service, idempotent awarding, reversal machinery — implemented but **disabled** | **L1–L7** |
| **P20.4** | rewards and redemption | **L8–L11** |
| **P20.5** | vouchers, backend validation, redemption records | **V1–V7** |
| **P20.6** | marketing consent, campaigns, audience preview, send controls (live sending stays off) | **M1–M6** |
| **P20.7** | referrals, birthday/anniversary offers | **R1–R4, B1–B3** |
| **P20.8** | integration and regression verification | — |

## 17. Documentation plan

| Document | Produced by | Why it cannot exist yet |
|---|---|---|
| `PHASE-20-DISCOVERY-AND-DESIGN.md` | P20.0 | **this file** |
| `PHASE-20-OWNER-DECISIONS.md` | P20.0 | **written** |
| `PHASE-20-LOYALTY-RULES.md` | P20.3 / P20.4 | **written** — records the approved earning basis and rate (L2), the disabled catalogue (L8) and the restrictive defaults for the open loyalty rows |
| `PHASE-20-MARKETING-CONSENT-AND-CAMPAIGNS.md` | P20.6 | not written — the consent model and the disabled send path are documented in `PHASE-20-API.md` §6; a separate document is deferred until M1–M6 are decided |
| `PHASE-20-API.md` | P20.1 → P20.7 | **written** — every implemented endpoint with its permission and enforced rule |
| `PHASE-20-IMPLEMENTATION-REPORT.md` | P20.8 | **written** — files, migrations, permissions, test results and browser evidence |

---

## Appendix A — Verified environment facts

| Fact | Value |
|---|---|
| Compose project | `app`, file at `$BASE44_CONFIG_ROOT/docker-compose.base44.yml` |
| Services | `db` (mysql:8.4), `backend` (php 8.4, `artisan serve`, :8000), `frontend` (node 24, Vite :5173 → host 3000), `queue`, `reverb`, one-shot `backend-deps`, `frontend-deps`, `migrate` |
| MySQL server version | **8.4.13** (image `mysql:8.4`; the brief cites 8.4.11 — same 8.4 series) |
| Business timezone | `Africa/Accra` (`APP_TIMEZONE`, and Phase 19 period presets) |
| Mail | `MAIL_MAILER=log` in the sandbox, `array` in tests |
| SMS | bound to `UnavailableSmsOtpDelivery` (no credentials) |
| Health | `GET /api/v1/health` → 200 on :8000 and through the Vite proxy on :3000 |
| Backend tests | `docker compose … exec -T backend php -d memory_limit=-1 vendor/bin/phpunit --no-coverage` |
| MySQL test run | create `sd_p20_<name>`, run phpunit with a config forcing `DB_CONNECTION=mysql`, drop the schema |
| Frontend checks | `npm run lint`, `npm run build`, `npm run test:rbac`, `npm run test:customers`, `npm run test:notifications`, `npm run test:reports` |
