<?php

namespace App\Events;

use App\Models\Order;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Str;

/**
 * Broadcast after an order status change has been committed. Carries only the
 * operational facts Order Oversight needs — never financial or customer
 * secrets.
 */
class OrderStatusUpdated extends BaseOrderEvent
{
    public string $eventId;

    public function __construct(
        Order $order,
        ?string $previousStatus = null,
        ?string $note = null,
        public ?int $actorId = null,
        public ?string $actorName = null,
    ) {
        parent::__construct($order, $previousStatus, $note);
        $this->eventId = (string) Str::uuid();
    }

    /**
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('orders.admin'),
            new PrivateChannel('orders.waiter'),
            new PrivateChannel('orders.kitchen'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'order.status.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'event_id' => $this->eventId,
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'order_type' => $this->order->order_type,
            'previous_status' => $this->previousStatus,
            'new_status' => $this->order->status,
            'status' => $this->order->status,
            'note' => $this->note,
            'actor' => [
                'id' => $this->actorId,
                'name' => $this->actorName,
            ],
            'updated_at' => $this->order->updated_at?->toISOString(),
            'timestamp' => now()->toISOString(),
        ];
    }
}
