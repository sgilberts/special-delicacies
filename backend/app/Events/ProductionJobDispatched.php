<?php

namespace App\Events;

use App\Models\ProductionJob;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 17 (P17.8) — a delivery entered, moved through, or left the dispatch lane.
 */
class ProductionJobDispatched implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public ProductionJob $job) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('production.dispatch'),
            new PrivateChannel('production.job.'.$this->job->id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'production.job.dispatched';
    }

    public function broadcastWith(): array
    {
        return [
            'reference' => $this->job->reference,
            'source_type' => $this->job->source_type,
            'dispatch_status' => $this->job->dispatch_status,
            'status' => $this->job->status,
            'fulfilment_date' => $this->job->fulfilment_date?->toDateString(),
        ];
    }
}
