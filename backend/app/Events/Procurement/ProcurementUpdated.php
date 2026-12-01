<?php

namespace App\Events\Procurement;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Phase 21 — a requisition, purchase order, goods receipt or supplier invoice
 * changed state.
 *
 * The private procurement channel is authorised by procurement permission; the
 * payload carries a reference and status only, never an amount or supplier
 * contact detail.
 */
class ProcurementUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $documentType,
        public string $reference,
        public string $status,
        public ?int $id = null,
    ) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('procurement.operations')];
    }

    public function broadcastAs(): string
    {
        return 'procurement.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'document_type' => $this->documentType,
            'reference' => $this->reference,
            'status' => $this->status,
            'id' => $this->id,
        ];
    }
}
