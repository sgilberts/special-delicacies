<?php

namespace App\Services\Inventory;

use App\Exceptions\InventoryRuleException;
use App\Models\StockBatch;
use App\Models\StockItem;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockUnit;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;

/**
 * Phase 21 (T1, owner approved) — a transfer needs no second-person approval but
 * must be atomic: the outgoing and incoming movements commit together or not at
 * all, and the source can never go negative.
 */
class StockTransferService
{
    public function __construct(
        private readonly StockLedgerService $ledger,
        private readonly AuditService $audit,
    ) {}

    /**
     * @return array{reference:string, out:StockMovement, in:StockMovement}
     */
    public function transfer(
        StockItem $item,
        StockLocation $source,
        StockLocation $destination,
        mixed $quantity,
        StockUnit $unit,
        ?StockBatch $sourceBatch,
        User $actor,
        ?string $reason = null,
        ?string $idempotencyKey = null,
    ): array {
        if ((int) $source->id === (int) $destination->id) {
            throw new InventoryRuleException('The source and destination locations must differ.');
        }

        if (! $source->is_active || ! $destination->is_active) {
            throw new InventoryRuleException('Both locations must be active.');
        }

        if (! $item->isEligibleAt((int) $source->id)) {
            throw new InventoryRuleException("{$item->name} is not held at {$source->name}.");
        }

        if (! $item->isEligibleAt((int) $destination->id)) {
            throw new InventoryRuleException("{$item->name} is not accepted at {$destination->name}.");
        }

        if ($item->tracks_batches) {
            if (! $sourceBatch) {
                throw new InventoryRuleException("{$item->name} is batch tracked. Select the source batch.");
            }

            if ((int) $sourceBatch->stock_item_id !== (int) $item->id
                || (int) $sourceBatch->stock_location_id !== (int) $source->id) {
                throw new InventoryRuleException('The selected batch does not belong to the source location.');
            }
        } elseif ($sourceBatch !== null) {
            throw new InventoryRuleException("{$item->name} is not batch tracked, so a batch cannot be supplied.");
        }

        $reference = ReferenceGenerator::make('TRF');
        $reason ??= "Transfer from {$source->name} to {$destination->name}";

        return DB::transaction(function () use (
            $item, $source, $destination, $quantity, $unit, $sourceBatch, $actor, $reason, $reference, $idempotencyKey
        ): array {
            $out = $this->ledger->postWithinTransaction([
                'item_id' => $item->id,
                'location_id' => $source->id,
                'batch_id' => $sourceBatch?->id,
                'movement_type' => StockMovement::TYPE_TRANSFER_OUT,
                'quantity' => $quantity,
                'unit_id' => $unit->id,
                'reason' => $reason,
                'source_type' => 'stock_transfer',
                'source_reference' => $reference,
                'idempotency_key' => $idempotencyKey ? "{$idempotencyKey}:out" : null,
            ], $actor);

            $destinationBatch = $sourceBatch;

            if ($sourceBatch) {
                // The destination holds its own batch row so batch quantity is
                // always traceable to a single location.
                $destinationBatch = StockBatch::query()->firstOrCreate(
                    [
                        'stock_item_id' => $item->id,
                        'stock_location_id' => $destination->id,
                        'batch_reference' => $sourceBatch->batch_reference,
                    ],
                    [
                        'supplier_id' => $sourceBatch->supplier_id,
                        'goods_receipt_id' => $sourceBatch->goods_receipt_id,
                        'received_quantity' => 0,
                        'remaining_quantity' => 0,
                        'received_at' => now()->toDateString(),
                        'expiry_date' => $sourceBatch->expiry_date,
                        'status' => $sourceBatch->status,
                        'created_by' => $actor->id,
                    ]
                );
            }

            $in = $this->ledger->postWithinTransaction([
                'item_id' => $item->id,
                'location_id' => $destination->id,
                'batch_id' => $destinationBatch?->id,
                'movement_type' => StockMovement::TYPE_TRANSFER_IN,
                'quantity' => $quantity,
                'unit_id' => $unit->id,
                'reason' => $reason,
                'source_type' => 'stock_transfer',
                'source_reference' => $reference,
                'idempotency_key' => $idempotencyKey ? "{$idempotencyKey}:in" : null,
            ], $actor);

            $this->audit->log(
                $actor,
                'inventory.transfer_completed',
                "Transferred {$quantity} {$unit->code} of {$item->sku} from {$source->name} to {$destination->name}",
                $out,
                null,
                [
                    'transfer_reference' => $reference,
                    'out_movement' => $out->reference,
                    'in_movement' => $in->reference,
                    'quantity' => (string) $quantity,
                    'unit' => $unit->code,
                    'batch' => $sourceBatch?->batch_reference,
                ]
            );

            return ['reference' => $reference, 'out' => $out, 'in' => $in];
        });
    }
}
