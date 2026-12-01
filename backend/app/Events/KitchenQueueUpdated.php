<?php

namespace App\Events;

use App\Models\ProductionJob;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 23 (P23.9) — a kitchen-visible production state changed.
 *
 * Broadcast only after the transaction that wrote the state commits. The payload
 * is a notification, never the operational record: it carries a stable job id and
 * a version timestamp so a receiver can drop a duplicate or stale event and then
 * re-fetch the authoritative queue.
 *
 * No customer contact detail, address, student name or financial figure is
 * included.
 */
class KitchenQueueUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public ProductionJob $job, public string $change = 'updated') {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('kitchen.operations')];

        if ($this->job->kitchen_station_id) {
            $channels[] = new PrivateChannel('kitchen.station.'.$this->job->kitchen_station_id);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'kitchen.queue.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'production_job_id' => $this->job->id,
            'reference' => $this->job->reference,
            'source_type' => $this->job->source_type,
            'status' => $this->job->status,
            'kitchen_station_id' => $this->job->kitchen_station_id,
            'change' => $this->change,
            'overdue' => $this->job->isOverdue(),
            'safety_warning_count' => (int) $this->job->safety_critical_count,
            'version' => $this->job->updated_at?->toIso8601String(),
            'occurred_at' => now()->toIso8601String(),
        ];
    }
}
