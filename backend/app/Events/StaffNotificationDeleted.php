<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A notification was deleted in one of the recipient's sessions. Only its
 * identifier and the recipient's fresh unread count are broadcast, so the other
 * sessions drop the row without learning anything about it.
 */
class StaffNotificationDeleted implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public int $userId,
        public int $notificationId,
        public int $unreadCount,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('staff.notifications.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'staff.notification.deleted';
    }

    public function broadcastWith(): array
    {
        return [
            'notification_id' => $this->notificationId,
            'unread_count' => $this->unreadCount,
        ];
    }
}
