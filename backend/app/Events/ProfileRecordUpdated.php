<?php

namespace App\Events;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells staff screens that a customer or staff profile was saved.
 *
 * Only the record id is broadcast; the screen re-reads the record through its
 * own permission-checked API. The channels are private and require the same
 * permission as the page (`customers.view` or `staff.view`).
 */
class ProfileRecordUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public string $kind, public int $recordId) {}

    /** Announce once the save has committed; a socket problem never fails it. */
    public static function announce(Customer|User $account): void
    {
        $kind = $account instanceof Customer ? 'customers' : 'staff';
        $id = (int) $account->getKey();
        DB::afterCommit(function () use ($kind, $id): void {
            try {
                event(new self($kind, $id));
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('profiles.'.$this->kind)];
    }

    public function broadcastAs(): string
    {
        return 'profile.updated';
    }

    public function broadcastWith(): array
    {
        return ['id' => $this->recordId];
    }
}
