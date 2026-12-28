<?php

namespace App\Services;

use App\Models\CommercialDocument;
use App\Models\Order;
use App\Models\Reservation;
use DomainException;

/**
 * Whether the service behind an invoice may still be paid for.
 *
 * Only a service that was called off is closed to payment. One that was
 * completed is not: finishing the work does not settle its invoice.
 *
 * Call it inside FinancialLocks::run() when the answer decides a write, so the
 * service cannot be cancelled between the check and the write.
 */
class SettlementGate
{
    private const CLOSED = ['cancelled', 'declined', 'rejected', 'expired'];

    /** The status that closed the service, or null when payment is allowed. */
    public function closedStatus(CommercialDocument $invoice): ?string
    {
        if ($invoice->reservation_id !== null) {
            return $this->closed(Reservation::query()->whereKey($invoice->reservation_id)->value('status'));
        }

        $orderIds = [];
        foreach (FinancialLocks::bulkOrders() as [$model, $column]) {
            $record = $model::query()->where('invoice_id', $invoice->id)->first(['id', 'status', 'order_id'])
                ?? ($invoice->{$column} ? $model::query()->find($invoice->{$column}, ['id', 'status', 'order_id']) : null);
            if ($status = $this->closed($record?->status)) {
                return $status;
            }
            $orderIds[] = $record?->order_id;
        }

        // An invoice can cover several orders; it stays payable while any is live.
        $statuses = Order::query()->where('commercial_document_id', $invoice->id)->orWhereIn('id', array_filter($orderIds))->pluck('status');

        return $statuses->isNotEmpty() && $statuses->every(fn (string $status) => $status === Order::STATUS_CANCELLED)
            ? Order::STATUS_CANCELLED
            : null;
    }

    public function assertOpen(CommercialDocument $invoice): void
    {
        if ($status = $this->closedStatus($invoice)) {
            throw new DomainException("The service on this invoice is {$status}, so it can no longer take a payment.");
        }
    }

    private function closed(?string $status): ?string
    {
        return in_array($status, self::CLOSED, true) ? $status : null;
    }
}
