<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** A customer notification was deleted; the customer's other sessions drop it. */
class CustomerNotificationDeleted implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public int $customerId,
        public int $notificationId,
        public int $unreadCount,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('customer.notifications.'.$this->customerId)];
    }

    public function broadcastAs(): string
    {
        return 'customer.notification.deleted';
    }

    public function broadcastWith(): array
    {
        return [
            'notification_id' => $this->notificationId,
            'unread_count' => $this->unreadCount,
        ];
    }
}
