<?php

namespace App\Events;

use App\Models\ProductionJob;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 24 — a customer-safe delivery milestone on the existing order-tracking
 * channel. Same capability-addressed channel the customer already holds; the
 * payload is a milestone label and nothing else.
 */
class DeliveryTrackingMilestone implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public ProductionJob $job, public string $orderNumber) {}

    public function broadcastOn(): Channel
    {
        return new Channel(OrderTrackingUpdated::channelName($this->orderNumber));
    }

    public function broadcastAs(): string
    {
        return 'order.delivery.milestone';
    }

    public function broadcastWith(): array
    {
        return [
            'dispatch_status' => $this->job->dispatch_status,
            'milestone' => ProductionJob::DISPATCH_LABELS[$this->job->dispatch_status] ?? null,
        ];
    }
}
