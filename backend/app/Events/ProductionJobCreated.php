<?php

namespace App\Events;

use App\Models\ProductionJob;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 17 (P17.10) — a new eligible production job reached the kitchen.
 *
 * Private operational channels only. The payload carries no customer contact
 * details, address, student name or financial figure; authorised screens
 * re-fetch the detail through the API.
 */
class ProductionJobCreated implements ShouldBroadcast, ShouldDispatchAfterCommit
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
        ];
    }

    public function broadcastAs(): string
    {
        return 'production.job.created';
    }

    public function broadcastWith(): array
    {
        return [
            'reference' => $this->job->reference,
            'source_type' => $this->job->source_type,
            'fulfilment_method' => $this->job->fulfilment_method,
            'fulfilment_date' => $this->job->fulfilment_date?->toDateString(),
            'required_ready_at' => $this->job->required_ready_at?->toIso8601String(),
            'status' => $this->job->status,
            'safety_warning_count' => (int) $this->job->safety_critical_count,
        ];
    }
}
