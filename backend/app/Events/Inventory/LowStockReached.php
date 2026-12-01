<?php

namespace App\Events\Inventory;

use App\Models\StockItem;
use App\Models\StockLocation;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Phase 21 (S11) — a balance reached or fell below its configured minimum.
 * An alert only: no reorder quantity and no purchase suggestion is created.
 */
class LowStockReached implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public StockItem $item,
        public StockLocation $location,
        public string $quantity,
        public string $minimum,
    ) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('inventory.operations')];
    }

    public function broadcastAs(): string
    {
        return 'inventory.low_stock';
    }

    public function broadcastWith(): array
    {
        return [
            'item_id' => $this->item->id,
            'item_sku' => $this->item->sku,
            'item_name' => $this->item->name,
            'location_id' => $this->location->id,
            'location' => $this->location->name,
            'quantity' => $this->quantity,
            'minimum' => $this->minimum,
        ];
    }
}
