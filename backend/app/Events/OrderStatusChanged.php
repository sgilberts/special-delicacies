<?php

namespace App\Events;

use App\Models\Order;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

/**
 * Phase 28 — order oversight status feed.
 *
 * Emitted once per committed status transition so every open Order Oversight
 * dashboard reconciles the row, the counts and the timeline without a reload.
 * Only operational fields are broadcast: no payment credentials, no customer
 * secrets and no totals (financial visibility is enforced by the API, not by a
 * broadcast channel).
 */
class OrderStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Order $order,
        public ?string $previousStatus = null,
        public ?string $note = null,
        public ?string $actorName = null,
        public ?int $actorId = null,
    ) {
        $this->order->loadMissing(['table']);
    }

    /** @return array<int, \Illuminate\Broadcasting\Channel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('orders.oversight')];
    }

    public function broadcastAs(): string
    {
        return 'order.status.changed';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'event_id' => (string) Str::uuid(),
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'order_type' => $this->order->order_type,
            'previous_status' => $this->previousStatus,
            'status' => $this->order->status,
            'payment_status' => $this->order->payment_status,
            'table_number' => $this->order->table?->table_number,
            'updated_at' => $this->order->updated_at?->toIso8601String(),
            'actor' => $this->actorName,
            'actor_id' => $this->actorId,
            'note' => $this->note,
        ];
    }
}
