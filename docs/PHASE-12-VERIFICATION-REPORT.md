# Phase 12 — Verification Report

Date: 2026-11-30
Scope: closing the verification gaps recorded in the Phase 12 implementation report
(§17, "Limitations and not-verified items"). No product behaviour changed except the
one defect found and fixed during this verification (see §4).

---

## 1. What was checked

| Gap from the implementation report | Result |
| --- | --- |
| Customer and admin catering screens were never visually checked (they sit behind sign-in) | **Verified** — see §3 |
| Catering suites had never run against MySQL | **Verified** — 60 tests, 365 assertions on MySQL 8.4 |
| No concurrency run for order confirmation | **Verified** — two simultaneous confirmations, exactly one order created (§5) |
| Email/SMS catering notifications | **Still not wired** — in-app status only (owner decision, §6) |
| Minimum catering lead time, guest-approval mechanism, notification channels | **Owner decisions outstanding** — §6 |

## 2. Method

The sandbox runs the application through the repository's development Compose stack
(MySQL 8.4, Laravel backend, Vite frontend, queue, Reverb). Verification data was created
through the application's own services (`CateringRequestService`, `CateringQuotationService`,
`CateringOrderService`, `PaymentAllocationService`) — no rows were inserted with SQL — and
signed in with the seeded development accounts through the real sign-in forms. All created
records were deleted after the run; the database was returned to its prior state.

## 3. Signed-in screen verification

Admin (`/admin/catering`, `/admin/catering/production`) and customer
(`/account/catering`, `/account/catering/:reference`) screens were loaded with a live
request in each relevant state: one request left at *received*, one driven through review,
quotation, approval, invoice, deposit schedule, settled deposit and confirmation.

Confirmed on screen:

- **Admin requests board** — summary counters (new enquiries 1, in production 1), search and
  status filter, request list with references and status badges, and the detail panel with
  contact details, customer link, requested items, quotation/invoice actions and request actions.
- **Admin production board** — confirmed order with event date, service time, guest count,
  fulfilment method, item list, stage badge (production planning), planning notes, assignee
  selector and stage actions.
- **Customer catering list** — both requests with event metadata, references, status badges and
  the confirmed order's total.
- **Customer catering detail** — requested items, accepted quotation (revision 1) with lines and
  total, and the payment schedule ("Settled GHS 500.00 of GHS 10360.00 · Outstanding GHS 9860.00",
  deposit paid, balance pending).

No console errors on any of these screens; no horizontal overflow at the mobile breakpoint.

## 4. Defect found and fixed during verification

**Promoted catering invoices were not linked to their catering request.**
`CommercialDocumentService::promoteQuotation()` copied the quotation's commercial fields to the
new invoice but not `catering_request_id` / `catering_revision`. Consequently
`GET /api/v1/admin/catering/summary` — which sums verified allocations over invoices
`whereNotNull('catering_request_id')` — reported a settled amount of `0.00` for catering invoices
that had genuinely been paid.

Fix: the promotion copies the catering link and revision from the source quotation.
Regression test: `CateringPaymentAndConfirmationTest::test_the_promoted_invoice_carries_the_catering_link_and_is_counted_in_the_settled_summary`.

Evidence in the running application after the fix, with a GH₵ 500.00 deposit allocated to a
GH₵ 10,360.00 catering invoice:

```
verified_settled_amount = 500.00 GHS
```

## 5. MySQL and concurrency evidence

Both suites were run against a disposable MySQL 8.4 database created inside the Compose MySQL
service (`migrate --force`, `RefreshDatabase` per test), then dropped:

```
PHPUnit 12.5.45   Runtime: PHP 8.4.28
............................................................      60 / 60 (100%)
OK (60 tests, 365 assertions)
```

Concurrency run: one catering request in `awaiting_payment` with its invoice fully settled, then
two PHP processes released simultaneously against the same request, each calling
`CateringOrderService::confirm()`:

```
A: {"ok":true,"order":"SD-20261130-663F5D23709D1EAE", ...}
B: {"ok":false,"error":"DomainException",
    "message":"Only a request awaiting payment can be confirmed.", ...}
orders for request 1: 1   status: confirmed
```

The row lock in `confirm()` serialised the attempts: exactly one order was created and the second
attempt was refused. (Single-host test; it does not exercise MySQL replication or multi-node
deadlock retries.)

## 6. Still open — owner decisions

1. **Minimum lead time** — `catering_min_lead_days` is a restaurant setting and currently defaults
   to `0`, so a request can name today's date. Recommendation: set 3 days for event catering and
   1 day for bulk orders; the value is already enforced server-side and surfaced as the date
   input's minimum.
2. **Guest quotation approval** — approval currently happens either in the customer account (after
   claiming the request) or by staff on the customer's instruction. Recommendation: add a signed,
   expiring approval link to the guest notification email so a guest can accept or decline without
   an account; the quotation already carries an expiry date to bound the link.
3. **Notification channels** — no catering email or SMS is sent today. Recommendation: email for
   every status change, SMS for quotation issued, payment due and dispatch, using the existing
   mail and Arkesel SMS infrastructure. This is implementation work, not verification, and is not
   included in this branch.

## 7. Environment notes

- The 38 (now 60) PHPUnit "warnings" reported by `php artisan test` are the missing
  `/workspace/backend/.env` file inside the container, not application output.
- Verification data, the disposable MySQL database and all temporary scripts were removed; the
  application database contains the same rows it held before this run.
