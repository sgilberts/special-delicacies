# Refund and credit accounting: current behaviour

Written from code on branch `audit-security-finance`. One behaviour was also run against a disposable database: a refund request for a held cancelled-order charge is refused with HTTP 409 "The payment must have exactly one identified payer." Paths are under `backend/app/Services/` unless stated. Line numbers are approximate, so method names are given too.

## Successful refunds
- Flow: `requested → approved → submitted → confirmed` (`RefundService::create` :94, `approve` :163, `submit` :226, `confirm` :355).
- By default approver and confirmer must differ from the requester, and provider refunds are off (`backend/config/stage4c.php`). Payouts are manual and need a reference and evidence. With provider refunds on (Paystack only), `submitting` holds an unknown outcome until `reconcile` (:308).
- The receipt stays `succeeded` (`mark_transaction_refunded` is false). Refunds are reported from `refund_requests`.
- Confirmation updates reservation deposits (`refreshReservation` :447) and attempts loyalty reversal. It does not change an order's `payment_status` or an invoice balance.

## Pending refunds
`requested`, `approved`, `submitting` and `submitted` already reserve the money: it cannot be allocated, credited or refunded again (`PaymentAllocationService::COMMITTED_SQL` :26, `refundCommittedMinorForPayment`). A reservation's paid figure falls only on confirmation when no invoice exists (`ReservationPaymentService::refreshPaid` :293).

## Failed and rejected refunds
`reject` (:184, from requested or approved) and `fail` (:409, from approved or submitted) release the reserved money. A definite provider refusal returns the refund to `approved`, not `failed` (`markProviderRejected` :595). `fail` does not ask the provider, even for a provider-submitted refund.

## Reversed refunds, chargebacks
Verified: there is no reversed refund state (`app/Models/RefundRequest.php` :19–31), and a confirmed refund cannot be undone. `GatewayPaymentService::consumeWebhook` (:470) acts on charge events only. There is no refund webhook and no chargeback or dispute handling.

## Payment allocations and reversals
- Only verified `invoice`-purpose receipts with no order and one payer can be allocated by staff (`PaymentAllocationService::allocate` :275, `assertInvoiceReceipt` :563). Server-verified invoice and reservation receipts are applied automatically (`allocateSystem` :440).
- A reversal is a new record that frees the receipt and reopens the invoice (`reverse` :371). It is always for the whole allocation line. `InvoiceSettlementSync::apply` (:21) then updates the reservation and linked orders.

## Unapplied incoming money
- Invoice receipts: any amount above what is owed, or the whole amount if the service is closed, is recorded and left unapplied (`settleReceipt` :534).
- Late success after `failed` or `cancelled` is recorded for reservation deposits and invoice payments (`applyVerified` in `ReservationPaymentService` :187, `ReservationInvoiceService` :594, `CustomerInvoicePaymentService` :349).
- **Owner-approved policy (do not change):** an online charge received after an ordinary food order is cancelled is recorded and never applied. The order stays unpaid and finance is flagged (`PaymentTransactionService::recordGatewaySuccess` :33, `$held` :61; `LifecycleNotifier::paymentHeldForRefund` :330). No new checkout can be opened (`GatewayPaymentService::initialize` :166). No loyalty points are given (`Loyalty/LoyaltyEarningService` :61).
- An order **already paid** when cancelled stays `paid`. Only pending receipts are cancelled (`OrderService::updateStatus` :455); no refund is raised.

## Customer credits, credit notes, deposits
- Credit comes from designating a classified deposit or advance (`CustomerCreditService::designateCredit` :101) or issuing a credit note. Applying credit syncs the invoice (`applyCredit` :151, sync :178).
- Credit reversals need a request and approval. Only credit *entries* can be reversed, not applications (`CustomerCreditReversalService::initiate` :72–82).
- A credit note adds credit and, by default, applies it up to the invoice balance; any excess stays as credit (`CreditNoteService::issue` :152–220). It moves no cash.
- Online deposits complete on provider verification. Staff deposits need a second person (`DepositService::decideStaffDeposit` :256). Both end in `DepositReceiptService::complete` (:24).

## Outstanding balances and revenue reporting
- Invoice outstanding = total − active allocations − applied credit, floor zero (`PaymentAllocationService::balance` :127; `Finance/ReceivablesService` :32). Orders without an invoice are not receivables there.
- "Verified receipts" sum all `succeeded` receipts, **including held charges**, with no deduction for refunds (`Reporting/OverviewReportService::verifiedReceipts` :327; `Finance/OperationalSummaryService::receipts` :48). Refunds and credit notes are shown separately.
- `backend/app/Http/Controllers/Api/V1/Admin/FinancialController::snapshot` excludes cancelled orders from daily collections (:27) but not from channel totals (:53–57).
- The payments report's "unallocated" is receipt minus allocations only (`Reporting/FinancialReportService::paymentSummary` :581). It therefore includes ordinary order receipts and ignores credit and refunds.
- The `/admin/financials` cards read `verified_receipts`, `pending_collections`, `customer_credits` and `refunds_pending` (`frontend/src/pages/admin/AdminFinancialsPage.tsx`). `snapshot` does not return those fields, so from the code the cards show zero.

## Refund-review workflow

**What finance sees for a held charge**
- A staff notification, "Payment to review — {order}", for users with `financials.view`. It says to refund or credit it.
- Its "View Receipt" link is `/admin/financials?payment={id}` (`LifecycleNotifier` :351). That page does not read the parameter and lists no transactions.
- The receipt is available through `GET /api/v1/admin/financials/transactions[/{id}]` and the CSV export, showing `succeeded` and the order status. No frontend screen calls the transaction list. It also appears in the payments report as unallocated.
- The customer is told the payment was not applied and that the team will contact them.

**Which actions can resolve it: none in the application.** The earlier audit finding is confirmed.
- Order receipts are created without `customer_id` or `organisation_id` (`recordPending` :15, `recordGatewaySuccess` :46). Their purpose defaults to `order`.
- `/admin/refunds` lists the receipt as refundable (`RefundService::eligiblePayments` :27), with a blank payer. Requesting a refund fails: "The payment must have exactly one identified payer." (`assertRefundablePayment` :499).
- Payment allocation and credit designation also reject it. Credit notes need an invoice.
- There is no "resolved" or "reviewed" marker. Money returned outside the app (for example in the Paystack dashboard) is not recorded.

The same payer check blocks refunds of **every** ordinary order receipt, including cash and already-paid cancelled orders. It can also block reservation deposits, which may name both a guest and an organisation, or neither (comment in `allocateSystem`).

## Decisions needing owner approval

1. **How should finance refund an order receipt?** Now: impossible. Options: (a) allow refunds for order receipts, including guests, identified by the order; (b) copy the payer onto receipts (guests still blocked); (c) keep it outside the app and add a recorded "resolved" note. Recommendation: (a), keeping approval and evidence rules; keep the held-charge policy unchanged. Include existing receipts.

2. **Where should finance work held charges?** Now: notification only, with a dead-end link. Options: a held-payments queue; a transaction view on Financials; status quo. Recommendation: a queue with open and resolved states. Fix the empty summary cards too.

3. **Should a credit note update reservation `amount_paid` and order payment status?** Verified: `issue` creates the application entry but never calls `InvoiceSettlementSync`; stored figures stay stale until another ledger event. Options: sync on issue; leave as is. Recommendation: sync, after confirming that credit should count as "paid".

4. **How should an applied credit note be voided?** Now: `void` (:249) says to reverse the applied credit first (:270), but applications cannot be reversed. Options: add application reversal; let void undo its own application; make issue final. Recommendation: let void undo both together, with separate approval.

5. **What cash is due for an order linked to a partly paid invoice?** Verified: `OrderService::confirmPayment` (:576) and `PaymentTransactionService::writeCashReceipt` record the full order total. The receipt is not allocated to the invoice, so the invoice balance is unchanged and money may be collected twice. Options: collect only the invoice balance through invoice cash; block order cash for linked orders; record and allocate the balance. Recommendation: block order cash and use the invoice cash flow.

6. **What if a deposit is verified after being marked failed or cancelled?** Verified: `DepositReceiptService::complete` accepts only `pending` (:41–42) and throws, so the money is not recorded, unlike other payment types. Options: record it as a normal deposit; record it held for review; leave as is. Recommendation: record it after provider verification and flag it. For staff-rejected deposits, keep the rejection final.

7. **May staff mark a provider-submitted refund failed without checking the provider?** Now: yes, which frees the money for a second refund. Options: require a provider check; require evidence and a second approver. Recommendation: require the provider check.

8. **How should chargebacks and reversed refunds be recorded?** Now: not at all. Options: manual adjustment record; provider webhooks; outside the app. Recommendation: start with a manual, approved record, then add webhooks.

9. **Should paid orders that are cancelled be flagged?** Now: they stay `paid` with no refund prompt. Options: flag to the same finance queue; leave manual. Recommendation: flag, without automatic refunds.

10. **What should "collected" and "unallocated" mean?** Now: reports differ on held charges, refunds and order receipts. Options: gross receipts clearly labelled; net of refunds and held money. Recommendation: show gross, refunded, held and net separately, using one definition everywhere.
