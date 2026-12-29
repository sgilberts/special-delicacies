# Service completion and payment

A service has two independent states. Finishing the work never settles the invoice, and paying never finishes the work.

| | Values |
| --- | --- |
| Service | The existing statuses of each record, unchanged |
| Payment (`ServiceFinancials`) | `not_billed`, `unpaid`, `deposit_paid`, `partially_paid`, `fully_paid`, `refunded` |

`deposit_paid` means exactly the deposit has been paid and the service has not happened yet. After completion the same amount is `partially_paid`.

## Causes found

1. `completed` was in the reservation's closed statuses, and the invoice service refused payment for all of them. Payment is now refused only for declined, cancelled and expired reservations (`Reservation::acceptsPayment`).
2. A deposit paid before the invoice was not counted on the invoice, so the customer was asked for it twice.
3. If a customer opened a second checkout and then paid the first one, the money was taken but never recorded.
4. A payment larger than the remaining balance made the whole update fail, so it was not recorded either.
5. A reversed allocation or refunded deposit left the reservation marked as paid.
6. Orders raised from an invoice stayed "payment pending" after the invoice was paid in full.

## Balance

`Outstanding = invoice total − active allocations − applied customer credit`, from `PaymentAllocationService::balance()`. Failed, pending and unverified payments have no allocation, and a reversed allocation is excluded. Without an invoice, a reservation's paid amount is its verified deposits less confirmed refunds.

`InvoiceSettlementSync` copies the result to the reservation and linked order whenever the ledger changes. It never writes a service status.

## Paying

- The server recalculates the balance under a row lock before opening a checkout. An amount above it returns `409`. The existing minimum first payment still applies.
- Only one checkout per invoice is open at a time.
- A verified charge is always recorded. It is applied up to the balance; anything above stays unapplied on the receipt, and staff are told to refund or credit it.

- A cancelled, declined, rejected or expired service takes no payment, allocation or credit. A completed one still does. `SettlementGate` decides this inside the locked transaction.
- A charge confirmed after the service closed is recorded on its receipt but not applied. Staff are told to refund or credit it, and the booking is not revived.

## Refunds

What each amount means:

| Term | Meaning |
| --- | --- |
| Gross invoice amount | The issued invoice total. It never changes after issue |
| Verified payment | A receipt confirmed by the provider or by staff (`succeeded`, with verified and received times) |
| Allocated payment | The part of a receipt applied to an invoice and not reversed |
| Pending refund | Requested, approved, submitting or submitted. Holds the money on the receipt; not reported as returned |
| Successful refund | Confirmed. The money has left the receipt for good |
| Failed or rejected refund | Has no effect. The money is available again |
| Reversed allocation | Money taken off an invoice and returned to its receipt. The original row is kept |
| Credit and adjustments | Customer credit applied to the invoice, including credit notes |
| Outstanding balance | Invoice total − active allocations − applied credit |

`Available on a receipt = amount − active allocations − credit held − refunds that are not rejected or failed`

- A refund is not subtracted from the invoice balance directly. Only unapplied money can be refunded, so staff reverse the allocation first, and that reversal reopens the balance. Subtracting the refund as well would count it twice.
- Before this change a refunded receipt could still be allocated or turned into credit.
- A deposit with an undecided refund waits. Once the refund is decided, whatever was kept counts towards the invoice.
- Confirming twice changes nothing. A confirmed refund is final; there is no refund-reversal feature.

## Lock order

`FinancialLocks` takes every row a money change touches, in one order, before reading any balance:

`service record → its orders → payer → invoice → payment → refund request` (lowest id first within a table)

| Operation | Order before |
| --- | --- |
| Invoice payment confirmed | payment → invoice → reservation |
| Invoice checkout | invoice → reservation |
| Deposit confirmed | payment → reservation → invoice |
| Staff allocation or reversal | payment → invoice |
| Receipt settlement | invoice → payment |
| Credit application | payer → invoice, or invoice → payer from the wallet |
| Refund confirmed | refund → reservation → payment |

Cancelling locks the service record first, so a payment and a cancellation queue on that row and the first to commit decides. Deadlocks are retried up to three times, then the error is raised. Customer and staff messages are sent after commit, so a retry never sends twice.

## Tests

`ServicePaymentLifecycleTest`, plus the existing reservation, invoice, catering, refund and credit suites. Six payments of GHS 400 confirmed at the same moment, twice each, against a GHS 1,000 invoice on MySQL gave GHS 1,000 applied, GHS 1,400 unapplied and no duplicates.

## Limits

- No real Paystack, Hubtel or Kora charge was made. Paystack was tested with signed callbacks. Hubtel and Kora use the same settlement code, which was tested, but their own callbacks were not re-tested here beyond the existing suite.
- Reservations already completed with a balance become payable again as soon as this is deployed. No data change is needed.
