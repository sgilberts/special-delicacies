# Workstream B — Customer Catering, Payments and Clarifications: Remediation Report

Date: 2026-12-08
Branch: `continue-existing-authorized`
Base commit: `96ae999 Implement multi-stream invoice payment, credit management, and catering updates`

Status labels used below:

- **Implemented** — code present in the tree.
- **Automated-test verified** — a named command was run this session and passed.
- **Browser verified** — observed in the running preview with an authenticated session.
- **Not automatically verified** — not driven in the browser, with the reason.
- **Observation** — behaviour left as-is, with the reason.

---

## 1. My Catering Request list and detail

**Implemented.** `frontend/src/pages/customer/CustomerCateringPage.tsx` lists every request with its
quotation, invoice, payment and balance state; `CustomerCateringDetailPage.tsx` shows the request
facts, the quotation, the invoice, the clarification thread and the payment panel.

**Browser verified** (signed in as `acceptance.catering@example.test`, tablet 771 px):

- `/account/catering` rendered `CAT-20261208-EUUBVQFI694E · Acceptance Gala Dinner` with
  `AWAITING PAYMENT`, `QUOTATION Accepted`, `INVOICE Issued`, `PAYMENT Fully Paid`, `BALANCE GH₵ 0.00`.
- The detail page rendered the quotation `QT-2026-00000001`, the invoice `INV-2026-00000002`
  (`Total GH₵ 4,800.00`, `Paid GH₵ 4,800.00`, `Balance due GH₵ 0.00`, `Payment status Fully Paid`),
  the payment history (`INVCASH-OW9HFEVGKLUWTF`), the applied credit (`GHS 100.00`), the activity
  timeline and the clarification thread.

**Implemented this session — settled invoice copy.** A request whose invoice is fully settled kept
telling the customer *"Pay the deposit to confirm your event."* `CateringPresenter` now replaces that
instruction for the customer audience when the linked invoice has a zero allocation-ledger balance:

> "Your invoice is paid in full. The restaurant will confirm your event shortly."

The request status is deliberately untouched: the request only advances when staff confirm it into a
production order (`CateringOrderService::confirm`).

**Automated-test verified.** `php artisan test --filter=CateringPaymentAndConfirmationTest` →
9 tests, 49 assertions, including the new `a settled invoice stops asking the customer for the deposit`.

**Browser verified.** After the change the detail page showed the new instruction and the old one was
gone, with `Fully Paid` still displayed on the invoice.

**Observation.** The status badge still reads `AWAITING PAYMENT` until staff confirm the request into
an order. That is the existing workflow state, not a payment state, and was not changed.

## 2. Customer payment options: online, wallet credit and cash

**Implemented.** `frontend/src/components/customer/InvoicePaymentPanel.tsx` offers the three methods
the invoice actually allows:

| Method | Customer endpoint | Behaviour |
| --- | --- | --- |
| Online | `POST /api/v1/customer/invoices/{invoice}/payment-intent`, `…/payment`, `…/verify` | Provider hosts the charge; the invoice is credited only after the backend verifies the charge against the stored intent (reference, amount and currency). |
| Wallet credit | `POST /api/v1/customer/invoices/{invoice}/credit-payment` | Spends available credit through the existing append-only credit ledger; capped by both available credit and the outstanding balance. |
| Cash | `POST /api/v1/customer/invoices/{invoice}/cash-payment` | Records a request that stays **pending**; the invoice is not touched until staff confirm receipt. |

**Automated-test verified.** `CustomerInvoicePaymentTest` (22 tests) and
`CustomerWalletAndAssistedPaymentTest` (11 tests, 61 assertions) cover partial and full payments,
over-payment rejection, forged/mismatched/wrong-currency charges, replay against another invoice,
duplicate signed callbacks, credit limits and the fully-paid refusal.

**Browser verified.** The panel rendered on the detail page with `Invoice total GHS 4800.00`,
`Amount paid GHS 4800.00`, `Outstanding balance GHS 0.00`, the pending-cash list and the applied
credit entries.

**Not automatically verified.** The method radio group and its submit action were not exercised in the
browser because the only invoice in the sandbox is fully paid, which correctly hides the method
controls. Covered by the automated tests above.

## 3. Permission-controlled staff-assisted payments

**Implemented.** `frontend/src/components/admin/finance/InvoicePaymentPanel.tsx` and
`backend/app/Http/Controllers/Api/V1/Admin/InvoicePaymentController.php`:

| Action | Endpoint | Permission |
| --- | --- | --- |
| Confirm a customer's cash request | `POST /api/v1/admin/invoice-payments/{payment}/confirm-cash` | `financials.payments.confirm_cash` |
| Record cash received at the desk | `POST /api/v1/admin/invoice-payments/invoices/{invoice}/cash-payment` | `financials.payments.confirm_cash` |
| Apply payer credit | `POST /api/v1/admin/invoice-payments/invoices/{invoice}/credit-payment` | `financials.customer_credit.manage` |
| Pending cash queue | `GET /api/v1/admin/invoice-payments/pending-cash` | `financials.payments.confirm_cash` |

**Automated-test verified.** `CustomerWalletAndAssistedPaymentTest` covers staff with and without each
permission, over-balance rejection and the pending-cash queue.

**Browser verified.** Signed in as the super admin, `/admin/commercial-documents` listed
`INV-2026-00000002`; opening it showed the payment panel with `Fully Paid`,
`Invoice amount GHS 4800.00`, `Amount received GHS 4800.00`, `Outstanding GHS 0.00`, the latest cash
receipt `INVCASH-OW9HFEVGKLUWTF · Cash · succeeded · Confirmed By Restaurant Super Admin` and
`CREDIT APPLIED GHS 100.00`.

**Not automatically verified.** The `Record cash` and `Apply credit` controls are rendered only while
the invoice is not fully paid (`!payment.fully_paid`), so they are correctly absent on this settled
invoice and were not driven in the browser. Their permission gating is covered by the automated tests.

## 4. Customer and staff clarification conversations

**Implemented.** One persisted thread per request (`catering_clarification_messages`), served by
`CateringClarificationService`, with:

- `POST /api/v1/customer/catering/{reference}/clarifications` — customer reply, returns the whole
  refreshed request and moves the request back to `under_review` when it was awaiting a reply.
- `POST /api/v1/admin/catering/{request}/clarifications` — staff message on the same thread, with the
  `catering.requests.manage` permission.
- A customer notification for every staff message and a staff notification for every customer reply.
- Both sides rendered in `CustomerCateringDetailPage` (`You` / `Special Delicacies`), with the reply
  box disabled once the request is closed.

**Automated-test verified.** `CateringClarificationConversationTest` (2 tests) asserts the full
staff → customer → staff exchange, the persisted rows, one notification per side, the status move back
to `under_review`, and that a closed request refuses further replies with `409`.

**Browser verified.** As the customer, posting a reply through the form appended it to the thread and
it was still there after leaving the list and re-opening the request. The verification reply was then
deleted, leaving the original message in place.

**Not automatically verified.** The staff side of the conversation was not typed in the admin UI; it is
covered by the automated test above.

## 5. Payment → allocation → receipt → e-mail lifecycle

**Implemented.** `CustomerInvoicePaymentService` is the single path for gateway, cash and credit
settlement. Every confirmation allocates through `PaymentAllocationService` (the canonical ledger),
records the receipt, broadcasts the customer account update, writes the audit entry and dispatches one
notification with an e-mail.

**Automated-test verified.**

- `a verified gateway payment allocates once and emails once`
- `a confirmed cash request emails the customer once`
- `duplicate signed gateway callbacks credit the invoice exactly once`
- `a payment reference cannot be replayed against another invoice`

## 6. Exactly-once payment-success e-mail

**Implemented.** `CustomerInvoicePaymentService::announce()` uses `invoice-payment:{transaction id}` as
the notification `dedupe_key` with `deliver_email => true`; a replayed callback, repeated verification
or duplicate confirmation re-uses the same key and cannot send a second copy. Credit applications use
their own dedupe key and event (`invoice_credit_applied`).

**Automated-test verified.** The two `…emails the customer once` tests above assert a single mail for a
confirmed gateway payment and for a confirmed cash request.

---

## Test runs this session

```
$ php artisan test --filter='CustomerWalletAndAssistedPaymentTest|CateringClarificationConversationTest|CustomerInvoicePaymentTest'
Tests: 35 warnings (205 assertions) — 0 failures

$ php artisan test --filter='Catering|CustomerInvoicePayment|CustomerWalletAndAssistedPayment|CustomerPortalVisibility|CommercialDocument'
Tests: 107 warnings (624 assertions) — exit 0

$ php artisan test --filter=CateringPaymentAndConfirmationTest
Tests: 9 warnings (49 assertions) — 0 failures
```

The `warnings` are the sandbox's missing `backend/.env` file (`phpdotenv`
`file_get_contents(/workspace/backend/.env)`); configuration is delivered through
`/run/base44/app.env`, so the warnings are environmental, not test failures.

## Data written during verification

A clarification reply created in the browser and the temporary password used to sign the acceptance
customer in were both removed afterwards; the account keeps its original password hash and the request
keeps only its original message.
