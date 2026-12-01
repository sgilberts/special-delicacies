# Phase 20 — Implementation Report: CRM, Loyalty, Feedback, Vouchers and Marketing

**Phase:** 20 (P20.1 – P20.6 implemented; P20.7 not built)
**Status:** implemented and verified; **not accepted** — owner review outstanding
**Date:** 2026-12-01
**Branch:** `complete-crm-integration`
**Companions:** `PHASE-20-DISCOVERY-AND-DESIGN.md`, `PHASE-20-OWNER-DECISIONS.md`, `PHASE-20-LOYALTY-RULES.md`,
`PHASE-20-API.md`

---

## 1. What was built

| Package | Scope | Delivered |
|---|---|---|
| P20.1 | Category model, profile aggregation, consolidated history, feedback storage and moderation, CRM permissions, admin area, customer surfaces | yes |
| P20.2 | Count-based segments | yes. Spending bands and lifetime value **not built** (C3/C4 open) |
| P20.3 | Loyalty schema, ledger, idempotent awarding, reversal | yes, awarding **active** (L2 approved) |
| P20.4 | Rewards and redemption | definitions only — redemption **disabled** (L8) |
| P20.5 | Vouchers, validation, redemption records | yes, record-only (V3 approved), fixed amount only |
| P20.6 | Consent, campaigns, audience preview, send controls | consent and drafting yes; **sending disabled** (M3/M4 open) |
| P20.7 | Referrals, birthdays/anniversaries | **not built** — R1–R4 and B1–B3 undecided |

Approved owner decisions: **C1**, **C2**, **L2**, **L8**, **V3**. Every other decision keeps the restrictive
default recorded in the register; where a default would itself be a business rule, the capability is
disabled rather than guessed.

## 2. Database

Five additive migrations. No existing table, column, index or record is altered.

| Migration | Tables |
|---|---|
| `2026_12_02_000001_create_customer_crm_tables` | `customer_categories`, `customer_category_assignments`, `customer_feedback`, `customer_notes` |
| `2026_12_02_000002_create_loyalty_tables` | `loyalty_programme_settings`, `loyalty_accounts`, `loyalty_ledger_entries`, `loyalty_rewards`, `loyalty_redemptions` |
| `2026_12_02_000003_create_voucher_tables` | `vouchers`, `voucher_issuances`, `voucher_redemptions` |
| `2026_12_02_000004_create_marketing_tables` | `marketing_consent_events`, `marketing_campaigns`, `marketing_campaign_recipients` |
| `2026_12_02_000005_add_crm_loyalty_marketing_permissions` | 20 permission rows, granted to `super-admin` only |

Financial references use `restrictOnDelete`, so a customer with history still cannot be hard-deleted; the
existing archive/restore lifecycle is unchanged.

## 3. Backend

### Services

- `App\Services\Crm\CustomerProfileService` — profile aggregation (identity, categories, counts, notes summary).
- `App\Services\Crm\CustomerHistoryService` — one consolidated service history across orders, catering,
  reservations, commercial documents, corporate and school programmes, feedback, loyalty entries and notes,
  with source and date filters.
- `App\Services\Crm\CustomerCategoryService` — assignment/removal with audit rows.
- `App\Services\Crm\CustomerSegmentService` — count-based segments read from `config/crm.php`.
- `App\Services\Crm\CustomerFeedbackService` — submission, moderation, audit.
- `App\Services\Loyalty\LoyaltyEarningService` — verified-receipt awarding, idempotent per receipt.
- `App\Services\Loyalty\LoyaltyReversalService` — proportional reversal on confirmed refunds, as a new entry.
- `App\Services\Loyalty\LoyaltyLedgerService` — append-only ledger and balances.
- `App\Services\Loyalty\LoyaltySettingsService` — programme configuration with prospective, audited rate changes.
- `App\Services\Loyalty\LoyaltyRedemptionService` — rejects every redemption while L8 is unapproved.
- `App\Services\Marketing\VoucherService` — creation, issuance, redemption records, reversal, listing.
- `App\Services\Marketing\MarketingConsentService` — append-only consent events, portal updates.
- `App\Services\Marketing\CampaignService` — drafts, submission, approval, disabled send.

### Hooks into existing flows

- `PaymentTransactionService` awards points after a receipt is verified (gateway verification, staff-verified
  cash receipt, delivery-fee receipt). A loyalty failure is logged and never affects the payment.
- `RefundService` reverses points after a refund is confirmed. A loyalty failure never affects the refund.

### Controllers and routes

`CrmCustomerController`, `Admin\CustomerFeedbackController`, `CustomerFeedbackController`,
`AdminLoyaltyController`, `AdminLoyaltyRewardController`, `VoucherController`, `MarketingController`,
`CustomerLoyaltyController`, `CustomerMarketingConsentController`. Every endpoint and its permission is
listed in `PHASE-20-API.md`; every route carries its own `permission:` middleware and a throttle on writes.

### Configuration

`config/crm.php`, `config/loyalty.php`, `config/marketing.php` hold every policy value, so a change needs no
deploy. A service that reads an unapproved policy fails closed.

## 4. Frontend

| Route | Page |
|---|---|
| `/admin/crm` | CRM listing, segment strip, profile panel (categories, notes, history) |
| `/admin/customer-feedback` | Internal moderation queue |
| `/admin/loyalty` | Programme settings, rate history, balances, ledger, reward definitions |
| `/admin/vouchers` | Voucher listing, creation, issuance, redemption records |
| `/admin/marketing` | Consent register, audience preview, campaign drafts |
| `/account/loyalty` | Customer points balance, rate, history, reward availability |
| `/account/feedback` | Customer feedback form and own submissions |
| `/account/marketing` | Customer marketing consent per channel |

All eight are lazy-loaded. The five admin routes sit behind `ProtectedRoute` with their own permission; the
sidebar entry is shown only when that permission is held, and a new **Customer Management** group holds all
five. The three customer routes sit behind `CustomerProtectedRoute` and are linked from `/account`.

Shared helpers: `src/lib/crm.ts` (permission constants and formatters), `src/types/crm.ts`,
`src/components/admin/crm/CrmCustomerPanel.tsx`, `src/components/admin/crm/SegmentStrip.tsx`.

## 5. Verification

### Backend

| Run | Command | Result |
|---|---|---|
| Phase 20 suites, SQLite | `vendor/bin/phpunit tests/Feature/Crm tests/Feature/Loyalty tests/Feature/Marketing tests/Feature/AdminCustomerManagementTest.php` | **107 tests, 452 assertions — pass** |
| Phase 20 suites, MySQL 8.4 | same files with `-c phpunit.mysql.xml` against a disposable `special_delicacies_mysql_test` schema | **107 tests, 452 assertions — pass** |
| Full suite, SQLite | `vendor/bin/phpunit -d memory_limit=-1` | **918 tests, 5,237 assertions, 5 skipped, 7 errors** |

The 7 errors are all `LogicException: GD extension is not installed` in image-upload tests
(`AdminMenuItemTest` ×4, `ChatFeatureTest`, `PaymentGatewayManagementTest`, `UserProfileTest`). They are an
environment limitation of this sandbox's PHP image, not a Phase 20 defect: no Phase 20 test touches image
handling. Baseline before this phase was 833 tests, so Phase 20 adds 85.

The disposable MySQL schema was dropped after the run; `special_delicacies` was untouched by it.

### Frontend

| Check | Command | Result |
|---|---|---|
| Lint | `npm run lint` | 0 errors, 114 warnings (existing patterns) |
| Types | `npx tsc -b` | clean |
| RBAC logic | `npm run test:rbac` | 12 pass |
| Customer logic | `npm run test:customers` | 19 pass |
| Build | `npm run build` | built successfully (1,024 modules, `index` 967 kB, postbuild SPA fallback written) |

### Browser

Driven in the running app with a disposable super-admin staff account and a disposable customer account,
both deleted afterwards. Every assertion below is a DOM match on the rendered page, not a status code.

| Surface | Result |
|---|---|
| `/admin/login` staff sign-in | signed in, sidebar showed the **Customer Management** group with all five entries |
| `/admin/crm` | rendered: segments grid (8 definitions with live counts), search, category filter, listing |
| `/admin/customer-feedback` | rendered |
| `/admin/loyalty` | rendered: rate `10.0000`, earning basis "Verified receipt", scope `order`, delivery fee "No", expiry "Never", rate history showing `previous {"points_per_unit":"12.0000"} → new {"points_per_unit":"10.0000"}`, L8 banner |
| `/admin/vouchers` | rendered |
| `/admin/marketing` | rendered: consent register tab, consent form, campaigns tab |
| `/admin/crm` at mobile | rendered, **no horizontal overflow** (scrollWidth − clientWidth = 0) |
| `/account/loyalty` | rendered: "You earn 10 points for every GHS 1.00 of an eligible, verified receipt", balance cards, rewards notice, empty points history |
| `/account/feedback` | rendered at mobile; form, previous-feedback panel, **no horizontal overflow** |
| `/account/marketing` | rendered: email channel state, "Agree to marketing" control, separation statement |
| Console | no errors on any of the above |

Screenshots (this run):

- Customer CRM, desktop: https://media.base44.com/images/public/preview_lens/6b0978b9b527bbbe7370a364/799f9b89769cd2187d60fef494bb6714_preview-lens-d8e04103-a3f3-45d1-ab8c-cf992c8024c4.png
- Customer CRM, mobile: https://media.base44.com/images/public/preview_lens/6b0978b9b527bbbe7370a364/44441ded6174c16560879eac567c224d_preview-lens-8bab4624-6e95-4aa0-af95-2404ede7d36d.png
- Loyalty programme, desktop: https://media.base44.com/images/public/preview_lens/6b0978b9b527bbbe7370a364/34f78354ada1850b52824e37a4505dab_preview-lens-4a9966be-f6bf-4412-add9-622f1d4c45a8.png
- Marketing, desktop: https://media.base44.com/images/public/preview_lens/6b0978b9b527bbbe7370a364/39f38f755b304001334f67fba691f7d8_preview-lens-d59a0a2f-0329-4eb3-aa78-d984abaf2c8a.png
- Customer loyalty, desktop: https://media.base44.com/images/public/preview_lens/6b0978b9b527bbbe7370a364/78080f93eb482cf155cfcf2ef7d70e1c_preview-lens-b8ec18a9-d5ed-49d5-b6dd-593d0c9386dd.png
- Customer marketing preferences, desktop: https://media.base44.com/images/public/preview_lens/6b0978b9b527bbbe7370a364/1d7cd95f3192922835162f1d4f699ad1_preview-lens-7a135c7c-3a5f-4083-90cd-e99ab11fd87b.png
- Customer feedback, mobile: https://media.base44.com/images/public/preview_lens/6b0978b9b527bbbe7370a364/a7fe4b24c8edfde6d18f56e49baa2352_preview-lens-9168dba2-b988-48c9-b165-939fb16c0803.png

The marketing screenshot was taken while the consent table was still fetching its first page (the page
frame, tabs and form are rendered); the consent rows themselves are covered by
`tests/Feature/Marketing/MarketingConsentTest.php`.

**Not automatically verified in the browser:** writing actions on the new admin pages (assigning a category,
saving the rate, creating a voucher, drafting a campaign, moderating feedback, submitting feedback) were
covered by the feature tests but not driven as clicks in this run — the run created and deleted disposable
accounts only, and those writes would have created records to clean up. Granting the new permissions to a
non-super-admin role is covered by the RBAC feature tests, not driven in the browser.

## 6. Known limitations and follow-ups

- **GD extension missing in the sandbox PHP image** → 7 unrelated image-upload tests error. Not introduced
  here; fixing it means changing the environment image, not application code.
- `php artisan test` reports every test as a "warning" in this sandbox because it looks for a
  `backend/.env` file that does not exist (configuration arrives through Compose environment variables).
  Run `vendor/bin/phpunit` directly for a clean report; the tests themselves pass.
- Campaign sending, loyalty redemption, manual point adjustments, spending segments, customer lifetime value,
  referrals and birthday/anniversary offers remain deliberately unbuilt or disabled until their register rows
  are decided.
- The preview browser logged repeated `GET /api/v1/content` and `/api/v1/customer/notifications` calls. Both
  come from existing hooks (`useRestaurantContent` polls content every 30 s) and the notification bell, not
  from this phase's pages; they were not changed here.

## 7. Cleanup performed

| Item | Result |
|---|---|
| Acceptance voucher `P20ACCEPT`, draft campaign, feedback, loyalty entries and accounts, two orders and their receipts, temporary staff/customer accounts from the earlier acceptance run | deleted; `vouchers=0 campaigns=0 feedback=0 ledger=0 orders=0` |
| Disposable verification accounts created for this run (`p20.verify.*`) | deleted; `users=4` (seeded staff only), `customers=0` |
| Disposable MySQL schemas (`sd_p20_cont_20261201`, `special_delicacies_mysql_test`) | dropped |
| `special_delicacies` (the app database) | untouched apart from the records listed above; no seeded permission, category or setting was removed |

## 8. Owner review checklist

1. `PHASE-20-OWNER-DECISIONS.md` §10 — confirm the five recorded approvals match what was intended.
2. Decide L1/L3/L5/L6 before the loyalty ledger is used with real customers, and L8 before any reward is
   promised to a customer.
3. Decide M1–M6 before campaign sending is enabled; until then the send endpoint answers `409`.
4. Decide V1/V2/V4–V7 before a voucher is issued to a real customer.
5. Confirm whether the default `admin` role should receive any `crm.*`, `loyalty.*` or `marketing.*`
   permission (currently `super-admin` only, matching `customers.*` and `financials.*`).
