# Phase 25 — Credit Limits and Approvals Guide

## 1. Two different things that are easy to confuse

| | Prepaid customer credit | Customer credit limit |
| --- | --- | --- |
| What it is | Money the customer already holds with the business | A ceiling on how much the customer may owe at once |
| Where it lives | `customer_credit_ledger_entries` (append-only, Stage 4B) | `customer_credit_limits` (Phase 25) |
| Effect on an invoice | Can be **applied** to reduce an outstanding balance | Never changes an invoice balance |
| Who controls it | Deposit/credit permissions | Credit-limit set and approve permissions |
| Reporting | Reported as prepaid credit, separately | Reported as limit, exposure and available credit |

They are never added together, subtracted from each other, or shown as one
number. A customer with GHS 500 of prepaid credit and a GHS 2,000 limit has
GHS 500 of the business's money and permission to owe up to GHS 2,000 — not
GHS 2,500 of anything.

## 2. The limit lifecycle

```
proposed (pending)
   ├── approved ──► suspended ──► removed
   │      └──────────────────────► removed
   └── rejected
```

- **pending** — a proposal awaiting a decision. It confers no permission and
  reports no available credit.
- **approved** — the live ceiling.
- **suspended** — a previously approved ceiling that is no longer live.
- **rejected** — the proposal was declined.
- **removed** — the ceiling was withdrawn (or replaced by a newer approval).

Rules enforced on the backend:

1. Exactly one payer scope per limit (customer **or** organisation).
2. One pending proposal per payer and currency.
3. At most one live limit per payer and currency: approving a new one removes the
   previous live one in the same transaction.
4. The proposer cannot approve or reject their own proposal.
5. Only a pending limit can be approved or rejected; only an approved limit can
   be suspended; only an approved or suspended limit can be removed.
6. Every transition writes an append-only event with the acting user, the
   from/to status, the amount and the reason, plus an audit-log entry.

## 3. Exposure and available credit

- **Exposure** — the sum of outstanding balances of that payer's issued invoices
  in the limit's currency, using the canonical invoice balance rule.
- **Available credit** — `max(0, approved limit − exposure)`.

Both are computed on the backend. Exposure is calculated for the whole page of
limits in a single grouped query, so the list does not issue one query per row.

## 4. Enforcement — deliberately off

`config('financials.credit_limit_enforcement')`, driven by
`FINANCIAL_CREDIT_LIMIT_ENFORCEMENT`, defaults to `false`.

While it is `false`:

- limits are recorded, displayed and reported;
- no order, invoice or allocation is blocked because of a limit;
- the API returns `enforcement.enabled = false` with an explanation, and the
  interface shows that explanation.

Turning enforcement on is a deliberate configuration change that must follow an
owner decision (D25-06): which transaction types it applies to, how a
transaction over the limit is handled, and what happens to concurrent requests.
The record and the approval workflow are already in place, so enforcement is a
policy change rather than a data migration.

## 5. Who can do what

| Action | Permission |
| --- | --- |
| View limits, exposure and available credit | `financials.credit_limits.view` |
| Propose, amend, suspend, remove | `financials.credit_limits.set` |
| Approve or reject | `financials.credit_limits.approve` |

Independent approval is a backend rule, not an interface convention: a direct
API call by the proposer is refused with `422`.

Recommendation for the owner: give `set` to finance staff who prepare terms, and
`approve` only to a manager who is not the person preparing them. Super Admin
holds both, so a Super Admin who proposes a limit still needs a second user with
`approve` to activate it.

## 6. Approval model used elsewhere (unchanged)

Phase 25 does not change any existing approval. For reference:

| Action | Initiator | Approver |
| --- | --- | --- |
| Refund | `financials.refunds.initiate` | `financials.refunds.approve` |
| Credit note | `financials.credit_notes.create` | `financials.credit_notes.approve` |
| Credit reversal | `financials.credit_reversals.initiate` | `financials.credit_reversals.approve` |
| Credit limit | `financials.credit_limits.set` | `financials.credit_limits.approve` |

No thresholds exist anywhere in the application, and Phase 25 invents none. An
expense, supplier-payment or period-closure approval matrix needs D25-15.
