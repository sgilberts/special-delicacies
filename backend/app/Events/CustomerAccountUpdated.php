<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Tells one signed-in customer's own browsers that one of their account
 * datasets changed.
 *
 * Only the resource name and the affected record id travel on the wire. The
 * client re-reads that dataset through its own authenticated API, so no
 * financial figure, provider detail or identity is broadcast. The channel is
 * private to the customer it names and is authorised in routes/channels.php.
 */
class CustomerAccountUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $customerId,
        public string $resource,
        public ?int $recordId = null,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('customer.account.'.$this->customerId)];
    }

    public function broadcastAs(): string
    {
        return 'account.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'resource' => $this->resource,
            'id' => $this->recordId,
        ];
    }
}
