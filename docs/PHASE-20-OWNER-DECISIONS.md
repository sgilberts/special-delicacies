# Phase 20 — Owner Decision Register

**Purpose:** every Phase 20 rule that affects money, customer entitlement or outbound communication, in one
place, separated into what the code **will implement** once answered and what **only the owner may decide**.
**Companion document:** `PHASE-20-DISCOVERY-AND-DESIGN.md`.
**Register date:** 2026-12-01
**Current state:** five decisions are approved and implemented — **C1** (categories), **C2** (feedback),
**L2** (earning rate and basis), **L8** (no reward catalogue) and **V3** (voucher redemption is a record).
Every other row is still open, and the code runs the restrictive default recorded here instead of
inventing a rule. Nothing that touches money, entitlement or outbound messaging proceeds on a guess: the
loyalty ledger, voucher redemption and campaign sending are the parts that stay disabled or record-only
until their rows are answered. Section 10 maps each approved answer to the code that implements it.

> Authorising Phase 20 does not approve these rules. Until a row is decided, the corresponding capability is
> either not built (P20.2 onwards) or built and **disabled** behind a config flag that defaults to off.

---

## 1. How to read this register

| Column | Meaning |
|---|---|
| **Decision** | The business question, in the owner's terms. |
| **Why it blocks** | The concrete inconsistency that appears if the code guesses. |
| **Options** | The realistic answers. |
| **Recommended default** | The safest answer consistent with the existing financial architecture. |
| **If unanswered** | What ships instead (a safe subset, or nothing). |
| **Where the rule lives** | The config key or permission that will hold the answer, so it is changeable without a deploy. |

Config files are created in the package that first needs them (`config/crm.php`, `config/loyalty.php`,
`config/marketing.php`). A service that reads an unset policy **fails closed**.

---

## 2. Summary register

| # | Decision | Recommended default | Blocks | State |
|---|---|---|---|---|
| C1 | Can a customer hold several categories, and is `individual` explicit or implied? | Several categories allowed; `individual` stored explicitly | P20.1 | Approved — implemented |
| C2 | Who may submit feedback, and when may it be shown publicly? | Signed-in customers only; never public in Phase 20 (stays `pending`/`approved` internally) | P20.1 | Approved — implemented |
| C3 | Which segment dimensions and thresholds are approved? | Activity-count dimensions only; no spending segment | P20.2 | Open |
| C4 | What is the customer lifetime-value metric basis? | Net verified receipts attributed to the customer, per currency | P20.2 | Open |
| C5 | Who may see customer spend and value inside the CRM? | `crm.view_customer_value` **plus** a financial grant | P20.2 | Open |
| C6 | Are guest receipts (order with no `customer_id`) attributed by phone number? | No attribution; guest orders are reported as unattributed | P20.2 | Open |
| L1 | Which purchases qualify for points? | Verified receipts on completed, non-cancelled orders; catering/corporate/school excluded until approved | P20.3 | Open |
| L2 | What is the earning rate and its basis? | **No rate.** Owner must supply points per GHS 1.00 | P20.3 | Approved — implemented |
| L3 | Rounding, minimum qualifying amount, maximum award | Floor to whole points; no minimum; no maximum | P20.3 | Open |
| L4 | When are points awarded? | On verified receipt (`status = succeeded`) | P20.3 | Open |
| L5 | What happens to points on refund/reversal/credit note? | Full reversal of the awarded points, proportionally for partial refunds | P20.3 | Open |
| L6 | Do points expire? | No expiry | P20.3 | Open |
| L7 | Who may adjust points manually, and is a second approval required? | `loyalty.adjust_points`, super-admin only, reason mandatory, independent approver for any positive adjustment | P20.3 | Open |
| L8 | Which rewards exist and what do they cost in points? | No catalogue. Owner must supply each reward and its points cost | P20.4 | Approved — implemented |
| L9 | Redemption limits and whether rewards combine with discounts | One reward per transaction; never combined with a voucher | P20.4 | Open |
| L10 | Cancelling or refunding a redeemed reward | Reverse the redemption and restore the points; never restore expired points | P20.4 | Open |
| L11 | Can points be earned by a guest or a phone-matched account? | No; points require a signed-in, verified customer | P20.4 | Open |
| V1 | Which discount types are allowed? | Fixed amount only until percentage rules are approved | P20.5 | Open |
| V2 | Can vouchers be combined with each other or with loyalty rewards? | One voucher per transaction, never stacked | P20.5 | Open |
| V3 | Does a voucher change the amount charged on an order? | **Record only** until approved: store the redemption, do not alter `orders.total` | P20.5 | Approved — implemented |
| V4 | Who may receive a voucher, and how is it issued? | Targeted issuance to specific customers; no public codes | P20.5 | Open |
| V5 | Usage limits (total and per customer) | Per-customer limit of 1; total limit required on every voucher | P20.5 | Open |
| V6 | Which services may a voucher apply to? | Restaurant orders only | P20.5 | Open |
| V7 | May any promotion appear on the public website? | No; private promotions only | P20.5 | Open |
| M1 | What is the marketing consent model and how is it captured? | Explicit opt-in per channel, recorded with source and timestamp; no inferred consent | P20.6 | Open |
| M2 | Which channels may send marketing? | Email only, and only to a non-`log` mailer; SMS stays disabled | P20.6 | Open |
| M3 | Who may approve and send a campaign? | Draft (`marketing.manage_campaigns`) and send (`marketing.send_campaigns`) held by different people | P20.6 | Open |
| M4 | Which provider sends campaigns? | The existing configured mail transport; no new paid platform | P20.6 | Open |
| M5 | How is campaign performance reported? | Queued / handed to provider / failed / skipped; never "delivered" or "opened" | P20.6 | Open |
| M6 | What happens to unverified or invalid channels? | Excluded from sends, reported as skipped | P20.6 | Open |
| R1 | How is a referral attributed? | Opaque code tied to the referrer; first valid attribution wins | P20.7 | Open |
| R2 | Must the referred customer complete a qualifying purchase? | Yes, one completed and paid order | P20.7 | Open |
| R3 | Who is rewarded, and when? | Referrer only, after the qualifying purchase settles | P20.7 | Open |
| R4 | Abuse rules (self-referral, duplicates) | Self-referral and same-household duplicates rejected; one reward per referred customer | P20.7 | Open |
| B1 | How are birthdays/anniversaries collected and disclosed? | Optional, customer-entered, purpose stated at collection, month/day only | P20.7 | Open |
| B2 | What is the birthday/anniversary offer? | **No offer value.** Owner must supply it | P20.7 | Open |
| B3 | Frequency caps and consent requirement | One offer per customer per year, marketing consent required | P20.7 | Open |

---

## 3. CRM decisions

### C1 — Customer category model

**Question.** May one customer hold more than one category (for example `individual` and `vip`), and is
`individual` stored as a real assignment or treated as "no category"?

**Why it blocks.** If `individual` is implied rather than stored, a VIP diner who is also a corporate contact
has no unambiguous classification, and the segmentation counts disagree with the profile screen.

**Options.** (a) Several categories per customer, all stored explicitly. (b) Exactly one category per
customer, `individual` as the default row. (c) No stored category; derive it from organisation relationships.

**Recommended default.** (a). Categories are a classification of a **customer account**, independent of
`organisations.type` (which classifies the organisation). Deriving corporate/school from an organisation
membership would misclassify the individual contact person.

**If unanswered.** P20.1 ships the category model with all five seeded categories and single-assignment per
category row; nothing is derived automatically, and no customer is categorised without a staff action.

**Where the rule lives.** `customer_categories` rows (labels editable) and `config/crm.php → categories`.

---

### C2 — Feedback submission and publication

**Question.** May a guest (no account) submit feedback, and may any feedback ever be shown publicly?

**Why it blocks.** Publication is irreversible once indexed or linked; the brief forbids making feedback
public without an approved rule.

**Options.** (a) Signed-in customers only; never public in Phase 20. (b) Signed-in customers plus verified
guests; internal only. (c) Internal plus an approved public wall on the existing public website.

**Recommended default.** (a). Every record starts `pending`; staff with `crm.moderate_feedback` may approve
for internal display or reject/hide. No public surface is built.

**If unanswered.** (a) is implemented; the public website is not touched.

**Where the rule lives.** `config/crm.php → feedback.public_publication = false`, plus the
`crm.moderate_feedback` permission.

---

### C3 — Segment definitions and thresholds

**Question.** Which dimensions define a segment, and what exact threshold makes a customer a member?

**Why it blocks.** The brief forbids arbitrary labels such as "high value" or "inactive" without an agreed
metric and threshold. A threshold chosen in code is an invented business rule.

**Options.** (a) Activity-count dimensions only, with thresholds the owner names. (b) Activity counts plus
spending bands using the Phase 19 definitions. (c) User-defined rules stored in the database.

**Recommended default.** (a) for P20.2, using only counts of existing records: has an organisation
relationship; has ≥1 catering request; has ≥1 reservation; has ≥1 corporate or school programme; has ≥1
receipt; has feedback on file. Spending bands (b) only after C4 is decided.

**If unanswered.** Only the count-based segments with a threshold of `1` are built, and the screen states each
definition verbatim.

**Where the rule lives.** `config/crm.php → segments[]` (key, label, dimension, threshold, required grant).

---

### C4 — Customer lifetime-value basis

**Question.** Which measure defines customer value: invoice value, verified receipts, or allocated payments —
and how are refunds and currencies treated?

**Why it blocks.** These are different numbers. Invoice value is not cash received; allocated payments exclude
unallocated receipts; refunds reduce value. Presenting one as another would contradict
`PHASE-19-METRIC-DEFINITIONS.md`.

**Options.** (a) Net verified receipts minus confirmed refunds, per currency. (b) Allocated payments per
currency. (c) Invoice value issued per currency (explicitly labelled as not cash).

**Recommended default.** (a), reported per currency with no conversion and no combined total, over the Phase 19
period presets, and labelled an operational indicator rather than an audited figure. Attribution follows the
answer to C6.

**If unanswered.** `crm.view_customer_value` stays unimplemented and the profile shows the underlying activity
counts and the existing permission-gated financial overview instead, with lifetime value marked "unavailable
pending a business decision".

**Where the rule lives.** `config/crm.php → customer_value.basis` (`null` by default).

---

### C5 — Who may see spend and value in the CRM

**Question.** Is `crm.view_customer_value` enough on its own, or must the viewer also hold a financial grant?

**Why it blocks.** The brief requires financial access to stay separate from CRM access. A single CRM grant
that reveals spend would breach that separation.

**Options.** (a) Both grants required. (b) `crm.view_customer_value` alone. (c) No CRM spend display; link to
the existing financial screens.

**Recommended default.** (a): `crm.view_customer_value` **and** (`customers.view_financials` or a
`financials.*` grant), mirroring how `AdminCustomerController::financials` is already separated from the
profile payload.

**If unanswered.** (a) is implemented, since it is the restrictive choice.

**Where the rule lives.** Route middleware on the value endpoint; both permissions created by migration and
granted to `super-admin` only.

---

### C6 — Guest receipt attribution

**Question.** A guest order stores `customer_name` and `customer_phone` but no `customer_id`. May Phase 20
attribute such receipts to a customer account by matching the phone number?

**Why it blocks.** Phone numbers are unique on `customers`, so matching is technically possible — but it
silently merges a walk-in order into a named account's history and spend, and would award points to someone
who never signed in.

**Options.** (a) No automatic attribution; guest orders are reported as unattributed. (b) Attribute for
reporting only, never for points or consent. (c) Attribute fully, including points.

**Recommended default.** (a). Guest orders remain visible as unattributed activity, as Phase 19 already does.

**If unanswered.** (a). No matching logic is written.

**Where the rule lives.** `config/crm.php → attribution.guest_phone_matching = false`.

---

## 4. Loyalty decisions

### L1 — Which purchases qualify for points

**Question.** Which order and service types earn points: restaurant orders, catering, reservations,
corporate programmes, school programmes — and do delivery charges and discounts count?

**Why it blocks.** The qualifying set defines the entire ledger. Catering and corporate value sits on
quotations and invoices rather than orders, so including them requires a different qualifying record.

**Options.** (a) Restaurant orders only (dine-in, delivery, pickup), delivery fee excluded, discounts excluded.
(b) Restaurant orders plus reservations. (c) All service types, each with its own qualifying record.

**Recommended default.** (a) as the starting set, with delivery fee and discounts excluded, and with catering,
reservations, corporate and school explicitly deferred until each has an approved qualifying record.

**If unanswered.** P20.3 ships the ledger, the qualifying-transaction resolver and the reversal machinery with
`is_enabled = false`; no points are awarded.

**Where the rule lives.** `config/loyalty.php → qualification.*`; enforced in the resolver, not the caller.

---

### L2 — Earning rate and basis

**Question.** How many points per unit of eligible spend, and on which basis — verified receipts or allocated
payments?

**Why it blocks.** The brief forbids inventing a points-to-currency ratio, and the basis changes the number
awarded (an unallocated receipt is still cash received).

**Options.** (a) Points per GHS 1.00 on verified receipts. (b) Points per GHS 1.00 on allocated payments.
(c) A flat award per order.

**Recommended default.** **No default.** The owner must supply the rate. The basis recommendation is (a),
because a receipt is the moment money actually arrived.

**If unanswered.** No awarding. The setting screen shows "not configured".

**Where the rule lives.** `config/loyalty.php → earning.points_per_unit` (`null`), `earning.basis` (`null`).

---

### L3 — Rounding, minimum and maximum

**Question.** How are fractional points rounded, is there a minimum qualifying spend, and is there a cap per
transaction?

**Why it blocks.** Rounding and caps change the liability in both directions; a cap also protects against a
mis-keyed amount.

**Options.** (a) Floor to whole points, no minimum, no maximum. (b) Nearest whole point, minimum spend, cap per
transaction. (c) Owner-defined combination.

**Recommended default.** (a) — the least surprising and the easiest to audit, since points are integers.

**If unanswered.** (a) is used, but it has no effect while L2 is unset.

**Where the rule lives.** `config/loyalty.php → earning.rounding`, `.minimum_amount`, `.maximum_points`.

---

### L4 — Award timing

**Question.** Are points awarded when the payment is verified, when the order completes, or at a scheduled job?

**Why it blocks.** Awarding at order placement would grant points on a payment that may never succeed; a
scheduled batch makes the balance lag behind the customer's expectation.

**Options.** (a) Immediately on verified receipt. (b) On order completion. (c) Nightly batch.

**Recommended default.** (a). The receipt is the authoritative event, it is already recorded once per
transaction, and idempotency is guaranteed by the transaction reference.

**If unanswered.** (a) is implemented but inert while the programme is disabled.

**Where the rule lives.** `config/loyalty.php → earning.trigger`.

---

### L5 — Refunds, reversals and credit notes

**Question.** What happens to points already awarded when a receipt is refunded in full, refunded in part, or
reversed?

**Why it blocks.** Without a rule, a customer keeps rewards earned on money that was returned. With the wrong
rule, a reversal can drive a balance negative or double-reverse.

**Options.** (a) Full refund reverses the full award; partial refund reverses proportionally, floored to whole
points. (b) Only full refunds reverse. (c) No automatic reversal; staff adjust manually.

**Recommended default.** (a), as a new `reverse` ledger entry linked to the original award, never an edit of
the original row. If the reversal would exceed the available balance, the balance floors at zero and the
shortfall is recorded on the entry rather than creating a negative balance.

**If unanswered.** No automatic awarding, so nothing can require reversal; manual adjustment (L7) remains the
only path.

**Where the rule lives.** `config/loyalty.php → reversal.*`.

---

### L6 — Expiry

**Question.** Do points expire, and after how long?

**Why it blocks.** Expiry is a liability and a customer-service commitment. An invented period is a policy
decision presented as an implementation detail.

**Options.** (a) Never expire. (b) Expire after a fixed number of months of account inactivity. (c) Expire
after a fixed number of months regardless of activity.

**Recommended default.** (a) for the first release, because it needs no scheduled job and no disputed
forfeiture.

**If unanswered.** (a); `expiry_months = null`.

**Where the rule lives.** `config/loyalty.php → expiry.months` (`null` = never).

---

### L7 — Manual adjustments

**Question.** May staff adjust points, who may do it, and does a positive adjustment need a second person?

**Why it blocks.** Manual points are the easiest route to unaudited value. The brief requires a named approval
rule.

**Options.** (a) `loyalty.adjust_points`, super-admin only, mandatory reason, independent approver for positive
adjustments. (b) Any holder of `loyalty.adjust_points`, reason mandatory. (c) No manual adjustment at all.

**Recommended default.** (a), matching the separation-of-duties pattern Stage 4C already uses for refunds and
credit notes.

**If unanswered.** (a) is implemented: the endpoint exists but no role holds the permission except
`super-admin`, and a positive adjustment requires a second approver.

**Where the rule lives.** `config/loyalty.php → adjustments.require_independent_approval = true`, plus the
permissions.

---

### L8 — Reward catalogue

**Question.** Which rewards exist, what does each cost in points, and what does it entitle the customer to?

**Why it blocks.** A reward's points cost is a price. Inventing it prices the owner's product without consent.

**Options.** (a) Owner supplies a short catalogue (name, points cost, benefit). (b) No rewards in the first
release; points accumulate only. (c) Rewards limited to non-financial benefits (priority booking, a free
dessert).

**Recommended default.** (b) until the owner supplies (a). The redemption machinery is built and tested
against a test reward in the suite, not a shipped one.

**If unanswered.** No rewards are seeded; the portal shows the balance and history with "no rewards available".

**Where the rule lives.** `loyalty_rewards` rows (created by staff, `is_active = false` by default).

---

### L9 — Redemption limits and stacking

**Question.** How many rewards per transaction, and may a reward be combined with a discount or voucher?

**Why it blocks.** Stacking multiplies discount exposure and makes the final price ambiguous.

**Options.** (a) One reward per transaction, never combined with a voucher. (b) One reward plus one voucher.
(c) Unlimited stacking.

**Recommended default.** (a).

**If unanswered.** (a) is enforced by a service check and a unique redemption key.

**Where the rule lives.** `config/loyalty.php → redemption.max_per_transaction = 1`, `.combine_with_vouchers = false`.

---

### L10 — Cancelling or refunding a redemption

**Question.** If a rewarded order is cancelled or refunded, are the points returned?

**Why it blocks.** Without a rule the customer either loses points they did not consume, or keeps a benefit
they did not pay for.

**Options.** (a) Reverse the redemption and restore the points. (b) Restore only if the reward was not
fulfilled. (c) No restoration.

**Recommended default.** (a), as a new `adjust` entry referencing the redemption; expired points are never
restored (they expired on their own terms).

**If unanswered.** (a); nothing is restored automatically while redemption itself is inactive.

**Where the rule lives.** `config/loyalty.php → redemption.restore_on_cancel = true`.

---

### L11 — Guest and phone-matched earning

**Question.** May points accrue to an account for an order the customer placed as a guest?

**Why it blocks.** It depends on C6. Attributing by phone number would award points to an account the person
may not control.

**Options.** (a) No. (b) Only after the customer claims the order while signed in.

**Recommended default.** (a).

**If unanswered.** (a).

**Where the rule lives.** `config/loyalty.php → earning.require_authenticated_customer = true`.

---

## 5. Voucher decisions

### V1 — Discount types

**Question.** Fixed amount, percentage, or both — and is there a maximum discount on percentage vouchers?

**Why it blocks.** A percentage voucher without a cap can discount an arbitrarily large catering order.

**Options.** (a) Fixed amount only. (b) Fixed and percentage, percentage requires `maximum_discount`. (c) Both,
uncapped.

**Recommended default.** (a) for the first release; (b) once a cap is agreed.

**If unanswered.** (a); the percentage fields exist but are rejected by validation.

**Where the rule lives.** `config/marketing.php → vouchers.allowed_discount_types`.

---

### V2 — Stacking

**Question.** May two vouchers apply to one transaction, or a voucher plus a loyalty reward?

**Recommended default.** No stacking: one voucher, and never with a reward (see L9).

**If unanswered.** No stacking is enforced server-side.

**Where the rule lives.** `config/marketing.php → vouchers.allow_stacking = false`.

---

### V3 — Does a voucher change the amount charged?

**Question.** Does an applied voucher reduce `orders.total` (and therefore the amount the gateway is asked
for), or is it recorded as a redemption against the order without altering the stored total?

**Why it blocks.** This is the one voucher decision that touches money. `PaymentTransactionService`
validates that a gateway receipt equals `orders.total` and rejects a mismatch; changing totals retroactively
would also rewrite historical orders, which the brief forbids.

**Options.** (a) Record only — the redemption row stores the discount, `orders.total` is unchanged. (b) Reduce
the payable amount for new orders only, by adding `orders.discount_amount` and computing the gateway amount
from it. (c) Reduce totals everywhere, including historically.

**Recommended default.** (a) for the first release. (b) requires a financial design (how the discount appears
in reports, and how a receipt reconciles against a discounted total); (c) is excluded because it would alter
historical financial records.

**If unanswered.** (a). No order total is ever rewritten by a promotion.

**Where the rule lives.** `config/marketing.php → vouchers.apply_to_order_total = false`.

---

### V4 — Eligibility and issuance

**Question.** Who may receive a voucher: everyone, a category, a segment, or named customers — and are codes
public?

**Recommended default.** Targeted issuance to named customers (`voucher_issuances`), no public codes, no
self-service claiming.

**If unanswered.** Only targeted issuance is implemented; `eligibility = specific_customers`.

**Where the rule lives.** `config/marketing.php → vouchers.default_eligibility`.

---

### V5 — Usage limits

**Question.** Total redemptions per voucher, and redemptions per customer.

**Recommended default.** A per-customer limit of 1 and a mandatory total limit on every voucher; a voucher
without a total limit cannot be activated.

**If unanswered.** Both limits are required by validation.

**Where the rule lives.** `vouchers.usage_limit_total`, `vouchers.usage_limit_per_customer`.

---

### V6 — Service scope

**Question.** May a voucher apply to restaurant orders, catering, reservations, or any combination?

**Recommended default.** Restaurant orders only, until the interaction with quotations and invoices is designed.

**If unanswered.** `service_scope = order`.

**Where the rule lives.** `vouchers.service_scope`.

---

### V7 — Public visibility

**Question.** May any promotion appear on the public website?

**Why it blocks.** A targeted promotion must never be visible publicly, and the brief forbids redesigning the
public site.

**Recommended default.** No. `promotions.is_public` exists but no public surface reads it in Phase 20.

**If unanswered.** No public promotion surface is built.

**Where the rule lives.** `config/marketing.php → promotions.public_visible = false`.

---

## 6. Marketing and campaign decisions

### M1 — Consent model

**Question.** How is marketing consent captured, and what counts as consent?

**Why it blocks.** The brief requires consent to be separate from transactional preferences and forbids
inferring it from registration, purchases or accepting service notifications.

**Options.** (a) Explicit opt-in per channel, recorded as an append-only event with source and timestamp;
absence of an event means no consent. (b) Opt-out model with a default of consented. (c) Consent captured only
at registration.

**Recommended default.** (a). A `marketing_consent_events` row per grant or withdrawal; current state is the
latest row; no row means no consent.

**If unanswered.** (a) is implemented, and no campaign can be sent to anyone because nobody has a consent event.

**Where the rule lives.** `config/marketing.php → consent.model = explicit_opt_in`.

---

### M2 — Channels

**Question.** Which channels may carry marketing: email, SMS, or both?

**Why it blocks.** SMS delivery is currently unavailable in this environment (`UnavailableSmsOtpDelivery`), so
an SMS campaign would be recorded as skipped, and claiming otherwise would be false.

**Recommended default.** Email only, and only when the configured mailer is a real transport rather than `log`.
SMS stays disabled until credentials and a controlled delivery verification exist.

**If unanswered.** `channels = ['email']` and `sms_enabled = false`.

**Where the rule lives.** `config/marketing.php → channels`.

---

### M3 — Approval and send authority

**Question.** Who may draft a campaign, who may approve it, and may one person do both?

**Why it blocks.** The brief requires sending to be a separate authority from drafting.

**Recommended default.** `marketing.manage_campaigns` to draft, `marketing.send_campaigns` to send, and the
sender must not be the drafter. Both granted to `super-admin` only at first.

**If unanswered.** The separation is enforced and every send is recorded in `admin_audit_logs`.

**Where the rule lives.** Permissions plus `config/marketing.php → campaigns.require_independent_sender = true`.

---

### M4 — Provider

**Question.** Which provider sends marketing email?

**Why it blocks.** The brief forbids introducing a new paid marketing platform without approval.

**Recommended default.** The existing Laravel mail transport configured for the application. No new platform,
no new credentials.

**If unanswered.** The existing transport only.

**Where the rule lives.** `config/mail.php` (existing), `config/marketing.php → campaigns.provider`.

---

### M5 — Reporting honesty

**Question.** What may campaign reporting claim?

**Why it blocks.** No delivery receipt exists in the codebase (see design §7). A "delivered" or "opened"
figure would be invented.

**Recommended default.** Only: queued, handed to provider, failed, skipped (with reason). Never delivered,
never opened, never "converted".

**If unanswered.** The restricted vocabulary is used.

**Where the rule lives.** `marketing_campaign_recipients.status` values.

---

### M6 — Unverified or invalid channels

**Question.** Are unverified email addresses and phone numbers excluded from marketing?

**Recommended default.** Yes. Email marketing requires `email_verified_at`; SMS marketing would require
`phone_verified_at`. Both are reported as skipped with a reason.

**If unanswered.** Both are excluded.

**Where the rule lives.** `config/marketing.php → consent.require_verified_channel = true`.

---

## 7. Referral and important-date decisions

### R1 — Attribution

**Question.** How is a referral tied to the referrer, and how is it protected from leakage?

**Recommended default.** An opaque random code whose hash is stored (`code_hash`); the referrer's identity is
never in the URL. First valid attribution wins; later attempts are recorded and rejected.

**If unanswered.** No referral links are issued.

**Where the rule lives.** `referral_programme_settings`, `config/marketing.php → referrals.*`.

---

### R2 — Qualifying purchase

**Question.** Must the referred customer complete a purchase before anything is rewarded?

**Recommended default.** Yes — one completed order with a verified receipt. Opening a link or registering is
never enough.

**If unanswered.** No reward logic runs.

---

### R3 — Who is rewarded, and when

**Question.** Referrer only, referred customer only, or both — and at what moment?

**Recommended default.** Referrer only, after the qualifying purchase settles, recorded once via an
idempotency key.

**If unanswered.** No rewards are issued.

---

### R4 — Abuse rules

**Question.** What blocks self-referral, duplicate accounts and repeated abuse?

**Recommended default.** Self-referral rejected; one attribution per referred customer (unique constraint); the
same verified phone/email cannot be both referrer and referred; a rejection is recorded with a reason rather
than silently dropped.

**If unanswered.** Attribution records are written but never qualify.

---

### B1 — Collecting birthdays and anniversaries

**Question.** May the application collect a birthday or anniversary, and what is disclosed at collection?

**Recommended default.** Optional and customer-entered, with the purpose stated at the point of collection;
only month and day are stored; staff may record a date the customer supplied, never infer one.

**If unanswered.** No collection field is built.

**Where the rule lives.** `customer_important_dates`, `config/marketing.php → important_dates.enabled = false`.

---

### B2 — The offer

**Question.** What does a birthday or anniversary offer actually give?

**Why it blocks.** The offer value is a price. It cannot be defaulted.

**Recommended default.** **None supplied.** No offer is generated until the owner names it.

**If unanswered.** No offers are generated.

---

### B3 — Frequency and consent

**Question.** How often may such an offer be sent, and is marketing consent required?

**Recommended default.** At most one offer per customer per type per year, and only with an active marketing
consent event for the channel at the moment of sending.

**If unanswered.** No offers are generated.

---

## 8. What proceeds without any decision

P20.1 may be built in full on the recommended defaults of C1 and C2, because both are the restrictive choice
and neither touches money, entitlement or outbound messaging:

- customer category model, assignment and audit;
- unified profile aggregation and consolidated service history, with financial rows behind existing financial
  grants;
- feedback storage and an internal moderation queue, with nothing published;
- the Phase 20 permission set, created by migration and granted to `super-admin` only;
- the admin CRM area and the portal additions that only read existing records.

Everything else stays disabled until the corresponding row above is answered.

---

## 9. Sign-off

| # | Decision | Answer | Date | By |
|---|---|---|---|---|
| C1 | Several categories per customer; `individual` stored explicitly | 2026-12-01 | Owner |
| C2 | Signed-in customers only; internal moderation, never published | 2026-12-01 | Owner |
| C3 | | | | |
| C4 | | | | |
| C5 | | | | |
| C6 | | | | |
| L1 | | | | |
| L2 | points per GHS 1.00: **10**, on verified receipts | 2026-12-01 | Owner |
| L3 | | | | |
| L4 | | | | |
| L5 | | | | |
| L6 | | | | |
| L7 | | | | |
| L8 | reward catalogue: none yet — redemption stays disabled | 2026-12-01 | Owner |
| L9 | | | | |
| L10 | | | | |
| L11 | | | | |
| V1 | | | | |
| V2 | | | | |
| V3 | Record only: a redemption never changes `orders.total` or the gateway amount | 2026-12-01 | Owner |
| V4 | | | | |
| V5 | | | | |
| V6 | | | | |
| V7 | | | | |
| M1 | | | | |
| M2 | | | | |
| M3 | | | | |
| M4 | | | | |
| M5 | | | | |
| M6 | | | | |
| R1 | | | | |
| R2 | | | | |
| R3 | | | | |
| R4 | | | | |
| B1 | | | | |
| B2 | offer: | | | |
| B3 | | | | |

---

## 10. Decision log — approved answers and what implements them

| # | Approved answer | Implemented in | Verified by |
|---|---|---|---|
| C1 | A customer may hold several categories; `individual` is a stored assignment, never implied | `config/crm.php → categories`; `customer_categories` / `customer_category_assignments`; `CustomerCategoryService` | `tests/Feature/Crm/CustomerCategoryTest.php` |
| C2 | Signed-in customers only, internal use, never published | `config/crm.php → feedback.public_publication = false`; `CustomerFeedbackService`; `CustomerFeedbackController` (customer + admin) | `tests/Feature/Crm/CustomerFeedbackTest.php` |
| L2 | 10 points per GHS 1.00 of eligible, verified receipts | `loyalty_programme_settings.points_per_unit`; `LoyaltyEarningService`; `AdminLoyaltyController` | `tests/Feature/Loyalty/LoyaltyEarningTest.php`, `LoyaltySettingsTest.php` |
| L8 | No redeemable reward catalogue yet; definitions may be drafted | `config/loyalty.php → redemption.enabled = false`; `LoyaltyRedemptionService::redeem()` rejects every attempt; `AdminLoyaltyRewardController` | `tests/Feature/Loyalty/LoyaltyRedemptionTest.php` |
| V3 | A redemption is recorded; order totals and gateway amounts are never changed | `config/marketing.php → vouchers.apply_to_order_total = false`; `VoucherService::redeem()` | `tests/Feature/Marketing/VoucherTest.php` |

Open rows keep the restrictive defaults shown in the summary table. Where a default would itself be a
business rule — the earning rate, a reward catalogue, a campaign send, a voucher that changes a total, a
referral programme, a birthday offer — the corresponding capability is disabled rather than defaulted.
See `PHASE-20-LOYALTY-RULES.md` for the loyalty rules in full and `PHASE-20-API.md` for the endpoints.
