<?php

namespace App\Events;

use App\Models\StaffNotification;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A staff notification arrived. Only the identifier, category, title and the
 * recipient's unread count travel over the socket — never customer contact
 * details, amounts or document contents.
 */
class StaffNotificationCreated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public StaffNotification $notification) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('staff.notifications.'.$this->notification->user_id)];
    }

    public function broadcastAs(): string
    {
        return 'staff.notification.created';
    }

    public function broadcastWith(): array
    {
        return [
            'notification' => [
                'id' => $this->notification->id,
                'category' => $this->notification->category,
                'title' => $this->notification->title,
                'created_at' => $this->notification->created_at?->toIso8601String(),
            ],
            'unread_count' => StaffNotification::query()
                ->where('user_id', $this->notification->user_id)
                ->unread()
                ->count(),
        ];
    }
}
