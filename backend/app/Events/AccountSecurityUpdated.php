<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Tells one account's own browsers (or the security team's workspace) that a
 * login-security dataset changed.
 *
 * Only the resource name and the affected record id travel on the wire. The
 * client re-reads the dataset through its own authenticated API, so no IP
 * address, location or authentication material is ever broadcast. The channel
 * is private to the account it names and authorised in routes/channels.php.
 */
class AccountSecurityUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public string $audience,
        public int $accountId,
        public string $resource,
        public ?int $recordId = null,
    ) {}

    public function broadcastOn(): array
    {
        $channel = $this->audience === 'staff'
            ? 'staff.security.'.$this->accountId
            : 'customer.security.'.$this->accountId;

        return [new PrivateChannel($channel)];
    }

    public function broadcastAs(): string
    {
        return 'security.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'resource' => $this->resource,
            'id' => $this->recordId,
        ];
    }
}
