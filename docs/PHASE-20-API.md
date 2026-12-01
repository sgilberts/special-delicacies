# Phase 20 — API Reference (CRM, Loyalty, Feedback, Vouchers, Marketing)

Every endpoint below is implemented in `backend/routes/api.php`. All admin routes sit inside the existing
`auth:sanctum` + `EnsureStaffAccount` group and carry their own `permission:` middleware, so a direct API
call cannot bypass the portal's visibility rules. Customer routes resolve the customer from the
authenticated token — **no customer id is ever accepted from the request body or query string**.

Response envelope follows the rest of the API: `{"success": true, "data": …, "message": …}`; validation
errors return Laravel's `422` shape; a missing permission returns `403`; an unknown record returns `404`.

Policy that is not yet approved is enforced **server side** from `config/crm.php`, `config/loyalty.php`
and `config/marketing.php` — the interface only reflects it.

---

## 1. Customer (own data)

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/api/v1/customer/loyalty` | Own points balance, programme summary and reward availability |
| GET | `/api/v1/customer/loyalty/history` | Own points ledger, paginated (`per_page`, default 20) |
| GET | `/api/v1/customer/feedback` | Own feedback submissions |
| POST | `/api/v1/customer/feedback` | Submit internal feedback — `rating` (1–5, optional), `comment` (≤2000, optional); throttled `10/min` |
| GET | `/api/v1/customer/marketing-consent` | Per-channel consent state plus the statement that marketing is separate from order notifications |
| PATCH | `/api/v1/customer/marketing-consent` | Grant/withdraw per channel (`email`: boolean, …); throttled `30/min` |

Notes:

- Loyalty and feedback routes are inside the authenticated customer group; feedback requires a signed-in
  customer (decision C2), so a guest cannot submit it.
- Marketing consent is stored in `marketing_consent_events` (append-only) and is never derived from
  `notification_preferences`. Changing it never stops transactional messages.
- A customer only ever sees their own rows: another customer's record is not addressable.

---

## 2. Administration — CRM (`crm.*`)

| Method | Endpoint | Permission | Purpose |
|---|---|---|---|
| GET | `/api/v1/admin/crm/segments` | `crm.manage_segments` | Segment definitions with membership counts |
| GET | `/api/v1/admin/crm/categories` | `crm.view` | Category list with customer counts |
| GET | `/api/v1/admin/crm/customers` | `crm.view` | CRM customer listing — `search`, `category`, `page`, `per_page` (≤100) |
| GET | `/api/v1/admin/crm/customers/{id}` | `crm.view` | Profile: identity, categories, counts, notes summary |
| GET | `/api/v1/admin/crm/customers/{id}/history` | `crm.view_customer_history` | Consolidated service history — `source`, `from`, `to`, `page`, `per_page` |
| POST | `/api/v1/admin/crm/customers/{id}/categories` | `crm.manage_categories` | Assign a category — `category` (required, slug); throttled `30/min` |
| DELETE | `/api/v1/admin/crm/customers/{id}/categories/{category}` | `crm.manage_categories` | Remove a category assignment; throttled `30/min` |
| GET | `/api/v1/admin/crm/customers/{id}/notes` | `crm.view` | Internal notes |
| POST | `/api/v1/admin/crm/customers/{id}/notes` | `crm.manage_notes` | Add a note — `body` (required, ≤2000), `is_pinned` (optional); throttled `30/min` |

Behaviour:

- Categories are stored explicitly (`customer_category_assignments`), several per customer (decision C1).
  Each assignment and removal writes a `customer_audit_logs` row.
- The consolidated history merges orders, catering requests, reservations, commercial documents,
  corporate and school programmes, feedback, loyalty entries and notes, filtered by source and date range.
- Spend and lifetime value are **not** part of the profile payload. The existing
  `GET /admin/customers/{id}/financials` (`customers.view_financials`) remains the only financial view, so
  CRM access alone never reveals money (decision C5).
- Segment thresholds come from `config/crm.php → segments[]`; no spending or "high value" segment exists
  until C3/C4 are decided.

## 3. Administration — Customer feedback (`crm.*`)

| Method | Endpoint | Permission | Purpose |
|---|---|---|---|
| GET | `/api/v1/admin/customer-feedback` | `crm.view_feedback` | Internal feedback queue (status, search, pagination) |
| PATCH | `/api/v1/admin/customer-feedback/{id}` | `crm.moderate_feedback` | Moderate — status (`pending`/`approved`/`rejected`/`hidden`), optional internal response; throttled `30/min` |

Feedback is never published (decision C2, `config/crm.php → feedback.public_publication = false`). Every
moderation writes an audit row recording the acting staff member and before/after status.

## 4. Administration — Loyalty (`loyalty.*`)

| Method | Endpoint | Permission | Purpose |
|---|---|---|---|
| GET | `/api/v1/admin/loyalty/settings` | `loyalty.view` | Programme configuration plus recent rate-change history |
| PUT | `/api/v1/admin/loyalty/settings` | `loyalty.manage_program` | Change `is_enabled`, `points_per_unit` (0–1000), `include_delivery_fee`, `earning_basis`; throttled `20/min` |
| GET | `/api/v1/admin/loyalty/accounts` | `loyalty.view` | Accounts ordered by balance — `search`, `page`, `per_page` |
| GET | `/api/v1/admin/loyalty/accounts/{customer}` | `loyalty.view_ledger` | One customer's ledger entries |
| GET | `/api/v1/admin/loyalty/rewards` | `loyalty.manage_rewards` | Reward definitions |
| POST | `/api/v1/admin/loyalty/rewards` | `loyalty.manage_rewards` | Create a reward definition; throttled `20/min` |
| PUT | `/api/v1/admin/loyalty/rewards/{id}` | `loyalty.manage_rewards` | Update a reward definition; throttled `20/min` |

A rate change is validated, written to `loyalty_programme_settings` with `updated_by`, and audited with the
previous and new values. Existing ledger entries keep their own rate, so history is never rewritten.
Reward definitions exist but nothing is redeemable while the catalogue is unapproved (L8): the redemption
service rejects every attempt. See `PHASE-20-LOYALTY-RULES.md`.

## 5. Administration — Vouchers (`marketing.*`)

| Method | Endpoint | Permission | Purpose |
|---|---|---|---|
| GET | `/api/v1/admin/vouchers` | `marketing.view` or `marketing.manage_vouchers` | Listing — `search`, `status` (`active`/`inactive`), `page`, `per_page` |
| POST | `/api/v1/admin/vouchers` | `marketing.manage_vouchers` | Create — `code`, `name`, `description`, `discount_type` (`fixed`), `discount_value`, `minimum_order_value`, `starts_at`, `ends_at`, `usage_limit_total` (required), `usage_limit_per_customer`, `is_active`; throttled `20/min` |
| PUT | `/api/v1/admin/vouchers/{id}` | `marketing.manage_vouchers` | Update a voucher; throttled `20/min` |
| POST | `/api/v1/admin/vouchers/{id}/issue` | `marketing.manage_vouchers` | Issue to a named customer; throttled `20/min` |
| GET | `/api/v1/admin/vouchers/{id}/redemptions` | `marketing.view` or `marketing.manage_vouchers` | Redemption records for one voucher |
| POST | `/api/v1/admin/vouchers/redemptions/{id}/reverse` | `marketing.manage_vouchers` | Reverse a recorded redemption — `reason` (required, ≤500); throttled `20/min` |

Enforced rules:

- Fixed-amount vouchers only; a percentage voucher is rejected until a maximum-discount rule is approved (V1).
- A total usage limit is mandatory on every voucher; the per-customer limit defaults to 1 (V5).
- Targeted issuance only — there is no public code redemption surface (V4).
- **A redemption is a record.** `orders.total` and the gateway amount are never changed by a redemption
  (V3, owner approved); the listing states this, and a feature test asserts it.
- One voucher per order, no stacking (V2).

## 6. Administration — Marketing (`marketing.*`)

| Method | Endpoint | Permission | Purpose |
|---|---|---|---|
| GET | `/api/v1/admin/marketing/consent` | `marketing.view` | Consent overview — `search`, `page`, `per_page` |
| POST | `/api/v1/admin/marketing/consent/{customer}` | `marketing.manage_consent` | Record a consent event — `channel`, `state` (`granted`/`withdrawn`), `lawful_basis_note`; throttled `30/min` |
| GET | `/api/v1/admin/marketing/audience` | `marketing.manage_campaigns` | Audience preview for a channel (`channel`) |
| GET | `/api/v1/admin/marketing/campaigns` | `marketing.view` or `marketing.manage_campaigns` | Campaign listing |
| POST | `/api/v1/admin/marketing/campaigns` | `marketing.manage_campaigns` | Draft — `name`, `description`, `channel`, `subject` (required), `body` (required); throttled `20/min` |
| PUT | `/api/v1/admin/marketing/campaigns/{id}` | `marketing.manage_campaigns` | Update a draft; throttled `20/min` |
| POST | `/api/v1/admin/marketing/campaigns/{id}/submit` | `marketing.manage_campaigns` | Move a draft to `awaiting_approval`; throttled `20/min` |
| POST | `/api/v1/admin/marketing/campaigns/{id}/approve` | `marketing.send_campaigns` | Approve a submitted campaign; throttled `20/min` |
| POST | `/api/v1/admin/marketing/campaigns/{id}/send` | `marketing.send_campaigns` | Attempt to send; **answers `409` while sending is disabled**; throttled `20/min` |

Enforced rules:

- Consent is explicit per channel, append-only, and separate from transactional notification preferences (M1).
- Email is the only enabled marketing channel; SMS stays disabled (M2).
- Drafting and approving are separate permissions, and the approver must be a different person from the
  drafter (`config/marketing.php → campaigns.require_independent_sender`).
- Sending is disabled (`campaigns.sending_enabled = false`, M3/M4 open): `send` always answers `409` with
  "Campaign sending is not available." No live marketing message can be produced during implementation.
- Recipient outcomes are limited to `queued`, `sent`, `failed`, `skipped_no_consent`,
  `skipped_invalid_channel` — never "delivered" or "opened" (M5).
- No promotion appears on the public website (V7).

---

## 7. Permissions

Created by `2026_12_02_000005_add_crm_loyalty_marketing_permissions` and granted to `super-admin` only.
The default `admin` role receives none of them, matching the existing `financials.*` and `chat.*` policy.

| Prefix | Permissions |
|---|---|
| `crm.` | `view`, `view_customer_history`, `manage_categories`, `manage_notes`, `manage_segments`, `view_customer_value`, `view_feedback`, `moderate_feedback` |
| `loyalty.` | `view`, `manage_program`, `view_ledger`, `adjust_points`, `manage_rewards`, `approve_redemption` |
| `marketing.` | `view`, `manage_vouchers`, `manage_campaigns`, `manage_consent`, `send_campaigns`, `view_campaign_results` |

Four of these permissions are created for approved workflows that do not exist yet, so **no endpoint uses
them**: `crm.view_customer_value` (C4/C5 open), `loyalty.adjust_points` (L7 open),
`loyalty.approve_redemption` (L8 open) and `marketing.view_campaign_results` (M5 open). Granting them
today changes nothing.
