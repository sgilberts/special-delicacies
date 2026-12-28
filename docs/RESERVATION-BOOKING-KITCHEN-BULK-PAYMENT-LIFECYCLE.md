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

## Refunds

A refund does not reopen an invoice by itself. Money must first be released by reversing its allocation, which does. This is the existing refund rule.

## Tests

`ServicePaymentLifecycleTest`, plus the existing reservation, invoice, catering, refund and credit suites. Six payments of GHS 400 confirmed at the same moment, twice each, against a GHS 1,000 invoice on MySQL gave GHS 1,000 applied, GHS 1,400 unapplied and no duplicates.

## Limits

- No real Paystack, Hubtel or Kora charge was made. Paystack was tested with signed callbacks. Hubtel and Kora use the same settlement code, which was tested, but their own callbacks were not re-tested here beyond the existing suite.
- Reservations already completed with a balance become payable again as soon as this is deployed. No data change is needed.
