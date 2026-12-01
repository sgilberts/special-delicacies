<?php

namespace App\Events;

use App\Models\ProductionJob;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 24 — a delivery assignment or driver milestone changed.
 *
 * Broadcast only after the surrounding transaction commits, on private
 * channels: the dispatch board, the assigned driver's own channel and the
 * existing production dispatch lane. The payload carries operational state
 * only — never an address, a phone number or a customer identity.
 */
class DeliveryAssignmentUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public ProductionJob $job) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel('delivery.operations'),
            new PrivateChannel('production.dispatch'),
        ];

        if ($this->job->dispatch_assigned_to) {
            $channels[] = new PrivateChannel('delivery.driver.'.$this->job->dispatch_assigned_to);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'delivery.assignment.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'reference' => $this->job->reference,
            'dispatch_status' => $this->job->dispatch_status,
            'dispatch_label' => ProductionJob::DISPATCH_LABELS[$this->job->dispatch_status] ?? null,
            'status' => $this->job->status,
            'driver_reference' => $this->job->driverProfile?->reference,
            'vehicle_reference' => $this->job->deliveryVehicle?->reference,
            'accepted_at' => $this->job->driver_accepted_at?->toIso8601String(),
            'collected_at' => $this->job->collected_at?->toIso8601String(),
            'delivered_at' => $this->job->delivery_completed_at?->toIso8601String(),
        ];
    }
}
