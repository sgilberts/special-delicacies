<?php

namespace App\Events\Inventory;

use App\Models\StockMovement;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 21 — a stock movement was committed.
 *
 * Broadcast on the private inventory channel only, after the transaction
 * commits, and with no cost or supplier payload.
 */
class StockMovementPosted implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public StockMovement $movement) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('inventory.operations')];
    }

    public function broadcastAs(): string
    {
        return 'inventory.movement.posted';
    }

    public function broadcastWith(): array
    {
        return [
            'reference' => $this->movement->reference,
            'item_id' => $this->movement->stock_item_id,
            'item_sku' => $this->movement->item?->sku,
            'location_id' => $this->movement->stock_location_id,
            'location' => $this->movement->location?->name,
            'movement_type' => $this->movement->movement_type,
            'direction' => $this->movement->direction,
            'quantity' => (string) $this->movement->quantity,
            'base_quantity' => (string) $this->movement->base_quantity,
            'unit' => $this->movement->unit?->code,
            'occurred_at' => $this->movement->occurred_at?->toIso8601String(),
        ];
    }
}
