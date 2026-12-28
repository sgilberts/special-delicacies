<?php

namespace App\Services;

use App\Models\CommercialDocument;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\Reservation;

/**
 * Keeps the paid figures stored on a reservation or order equal to the invoice
 * ledger whenever that ledger moves: a payment, credit, or reversal.
 *
 * Only financial columns are written. Operational status is never touched.
 * Callers run this inside the transaction that changed the ledger.
 */
class InvoiceSettlementSync
{
    public function __construct(private readonly PaymentAllocationService $allocations) {}

    public function apply(CommercialDocument $invoice): void
    {
        if ($invoice->document_type !== CommercialDocument::TYPE_INVOICE || $invoice->status !== CommercialDocument::STATUS_ISSUED) {
            return;
        }

        $balance = $this->allocations->balance($invoice);
        $paid = PaymentAllocationService::toMinorUnits($balance['settled_amount']);
        $total = PaymentAllocationService::toMinorUnits($balance['invoice_total']);

        if ($invoice->reservation_id !== null) {
            $minimum = PaymentAllocationService::toMinorUnits((string) ($invoice->minimum_payment_amount ?? '0'));
            Reservation::query()->whereKey($invoice->reservation_id)->update([
                'amount_paid' => PaymentAllocationService::formatMinorUnits($paid),
                'payment_status' => ReservationPaymentService::paymentStatus($minimum, $paid, $total),
            ]);
        }

        // An order raised from this invoice is paid when the invoice is, however
        // many payments that took and whenever the last one arrived.
        $orders = Order::query()->where('commercial_document_id', $invoice->id);
        if ($total > 0 && $paid >= $total) {
            $orders->where('payment_status', Order::PAYMENT_STATUS_PENDING)->where('status', '!=', Order::STATUS_CANCELLED)->update(['payment_status' => Order::PAYMENT_STATUS_PAID]);
        } else {
            // Reopened by a reversal. An order holding its own verified receipt
            // was paid outside this invoice and stays paid.
            $orders->where('payment_status', Order::PAYMENT_STATUS_PAID)
                ->whereNotExists(PaymentTransaction::query()->selectRaw('1')
                    ->whereColumn('payment_transactions.order_id', 'orders.id')
                    ->where('payment_transactions.status', 'succeeded'))
                ->update(['payment_status' => Order::PAYMENT_STATUS_PENDING]);
        }
    }
}
