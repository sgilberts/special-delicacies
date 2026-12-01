<?php

namespace App\Events;

use App\Models\Order;
use App\Models\ProductionJob;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 17 (P17.9) — customer and organisation order progress.
 *
 * Published on the same capability-addressed channel the public tracker already
 * uses (`tracking.<sha256(order_number)>`), carrying a coarse milestone only.
 * It never exposes kitchen notes, staff identity, student data, addresses or
 * financial figures.
 */
class ProductionProgressUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public ProductionJob $job, public Order $order) {}

    public static function channelName(string $orderNumber): string
    {
        return OrderTrackingUpdated::channelName($orderNumber);
    }

    public function broadcastOn(): Channel
    {
        return new Channel(self::channelName($this->order->order_number));
    }

    public function broadcastAs(): string
    {
        return 'order.production.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'milestone' => self::milestone($this->job->status),
        ];
    }

    /** Customer-safe milestone wording for a production status. */
    public static function milestone(?string $status): string
    {
        return match ($status) {
            ProductionJob::STATUS_QUEUED => 'production_queued',
            ProductionJob::STATUS_ACCEPTED => 'order_accepted',
            ProductionJob::STATUS_PREPARING => 'preparation_started',
            ProductionJob::STATUS_PREPARATION_COMPLETED, ProductionJob::STATUS_QUALITY_CHECK => 'preparation_completed',
            ProductionJob::STATUS_READY_FOR_PACKAGING, ProductionJob::STATUS_PACKAGED => 'being_packaged',
            ProductionJob::STATUS_READY_FOR_COLLECTION => 'ready_for_collection',
            ProductionJob::STATUS_READY_FOR_DISPATCH => 'ready_for_dispatch',
            ProductionJob::STATUS_COMPLETED => 'fulfilled',
            ProductionJob::STATUS_CANCELLED => 'cancelled',
            default => 'in_progress',
        };
    }
}
