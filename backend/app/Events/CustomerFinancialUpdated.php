<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A customer's own commercial document changed state because money moved
 * (a payment allocation, a credit application or a reversal).
 *
 * The payload is deliberately minimal: it names the affected document and the
 * authoritative totals the server just committed, so a customer screen can
 * refetch only that one record and patch it in place. No other customer, no
 * ledger detail and no staff-only information is broadcast, and the private
 * channel is authorised for that single customer.
 */
class CustomerFinancialUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $customerId,
        public string $kind,
        public int $documentId,
        public string $documentNumber,
        public string $status,
        public string $paymentState,
        public string $settledAmount,
        public string $outstandingBalance,
        public string $currency,
        public string $occurredAt,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('customer.'.$this->customerId)];
    }

    public function broadcastAs(): string
    {
        return 'financial.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'kind' => $this->kind,
            'document_id' => $this->documentId,
            'document_number' => $this->documentNumber,
            'status' => $this->status,
            'payment_state' => $this->paymentState,
            'settled_amount' => $this->settledAmount,
            'outstanding_balance' => $this->outstandingBalance,
            'currency' => $this->currency,
            'occurred_at' => $this->occurredAt,
        ];
    }
}
