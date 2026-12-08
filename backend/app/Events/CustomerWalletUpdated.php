<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A customer's available credit (wallet) balance changed.
 *
 * Only the customer's own private channel receives it, and only the resulting
 * balance travels — never the ledger, the source receipt or the actor.
 */
class CustomerWalletUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $customerId,
        public string $currency,
        public string $availableBalance,
        public string $occurredAt,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('customer.'.$this->customerId)];
    }

    public function broadcastAs(): string
    {
        return 'wallet.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'currency' => $this->currency,
            'available_balance' => $this->availableBalance,
            'occurred_at' => $this->occurredAt,
        ];
    }
}
