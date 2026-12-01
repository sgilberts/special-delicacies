<?php

namespace App\Events;

use App\Models\ProductionJob;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 17 (P17.10) — a production job changed state, was reassigned, received a
 * safety acknowledgement, was labelled or was cancelled.
 *
 * Minimal payload on private channels only.
 */
class ProductionJobUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public ProductionJob $job) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('production.kitchen'),
            new PrivateChannel('production.packaging'),
            new PrivateChannel('production.dispatch'),
            new PrivateChannel('production.job.'.$this->job->id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'production.job.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'reference' => $this->job->reference,
            'source_type' => $this->job->source_type,
            'status' => $this->job->status,
            'dispatch_status' => $this->job->dispatch_status,
            'overdue' => $this->job->isOverdue(),
            'safety_warning_count' => (int) $this->job->safety_critical_count,
            'requires_review' => (bool) $this->job->requires_review,
        ];
    }
}
