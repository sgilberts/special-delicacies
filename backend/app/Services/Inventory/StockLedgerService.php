<?php

namespace App\Services\Inventory;

use App\Events\Inventory\LowStockReached;
use App\Events\Inventory\StockMovementPosted;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InventoryRuleException;
use App\Models\StockBalance;
use App\Models\StockBatch;
use App\Models\StockItem;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockUnit;
use App\Models\StockUnitConversion;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The single writer of the stock movement ledger.
 *
 * Every quantity change in Phase 21 goes through `post()`. It:
 *   1. serialises on the stock item row (SELECT ... FOR UPDATE), so two
 *      concurrent issues cannot both read the same available quantity;
 *   2. converts the entered unit to the item's base unit with exact decimals;
 *   3. locks the derived balance row and rejects any movement that would make it
 *      negative (S6);
 *   4. writes the movement and updates the balance in the same transaction;
 *   5. returns the existing movement when the same idempotency key is replayed.
 *
 * `stock_balances` is only ever written here. The ledger remains authoritative.
 */
class StockLedgerService
{
    public const DIRECTIONS = [
        StockMovement::TYPE_OPENING_BALANCE => StockMovement::DIRECTION_IN,
        StockMovement::TYPE_GOODS_RECEIPT => StockMovement::DIRECTION_IN,
        StockMovement::TYPE_TRANSFER_IN => StockMovement::DIRECTION_IN,
        StockMovement::TYPE_ADJUSTMENT_INCREASE => StockMovement::DIRECTION_IN,
        StockMovement::TYPE_MANUAL_ISSUE => StockMovement::DIRECTION_OUT,
        StockMovement::TYPE_TRANSFER_OUT => StockMovement::DIRECTION_OUT,
        StockMovement::TYPE_ADJUSTMENT_DECREASE => StockMovement::DIRECTION_OUT,
        StockMovement::TYPE_WASTAGE => StockMovement::DIRECTION_OUT,
        StockMovement::TYPE_SPOILAGE => StockMovement::DIRECTION_OUT,
        StockMovement::TYPE_STOCK_COUNT_RECONCILIATION => null,
    ];

    public function __construct(private readonly AuditService $audit) {}

    /**
     * @param  array{item_id:int, location_id:int, batch_id?:int|null, movement_type:string,
     *               direction?:string|null, quantity:numeric-string|float|int, unit_id:int,
     *               reason:string, source_type?:string|null, source_id?:int|null,
     *               source_reference?:string|null, unit_cost?:numeric|null,
     *               idempotency_key?:string|null, occurred_at?:string|null}  $input
     */
    public function post(array $input, User $actor): StockMovement
    {
        try {
            return DB::transaction(fn (): StockMovement => $this->postWithinTransaction($input, $actor));
        } catch (QueryException $exception) {
            $replayed = $this->replayedMovement($input, $exception);

            if ($replayed) {
                return $replayed;
            }

            throw $exception;
        }
    }

    /**
     * A double submission sends the same idempotency key twice at once: one
     * request wins the unique index, the other loses it and rolls back. The
     * winner commits within milliseconds, so a bounded re-read returns the
     * original movement instead of an error the operator would see as a failed
     * action that actually succeeded.
     */
    private function replayedMovement(array $input, QueryException $exception): ?StockMovement
    {
        $key = $input['idempotency_key'] ?? null;

        if (blank($key) || ! $this->isDuplicateKey($exception)) {
            return null;
        }

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $existing = StockMovement::query()->where('idempotency_key', $key)->first();

            if ($existing) {
                return $existing;
            }

            usleep(50_000);
        }

        return null;
    }

    /**
     * Post inside a caller-owned transaction (transfers, receipts, count
     * reconciliation) so both sides commit or neither does.
     */
    public function postWithinTransaction(array $input, User $actor): StockMovement
    {
        $type = (string) $input['movement_type'];

        if (! array_key_exists($type, self::DIRECTIONS)) {
            throw new InventoryRuleException("Unknown stock movement type [{$type}].");
        }

        $direction = $input['direction'] ?? self::DIRECTIONS[$type];

        if (! in_array($direction, [StockMovement::DIRECTION_IN, StockMovement::DIRECTION_OUT], true)) {
            throw new InventoryRuleException('A stock movement direction (in or out) is required.');
        }

        if (filled($input['idempotency_key'] ?? null)) {
            $existing = StockMovement::query()->where('idempotency_key', $input['idempotency_key'])->first();
            if ($existing) {
                return $existing;
            }
        }

        $reason = trim((string) ($input['reason'] ?? ''));
        if ($reason === '') {
            throw new InventoryRuleException('A reason is required for every stock movement.');
        }

        $quantity = Decimal::of($input['quantity'] ?? 0);
        if (Decimal::compare($quantity, '0') <= 0) {
            throw new InventoryRuleException('A stock movement quantity must be greater than zero.');
        }

        // Serialise every movement for this item. This is the concurrency guard:
        // the second request blocks here until the first transaction commits and
        // then re-reads the balance it just changed.
        /** @var StockItem|null $item */
        $item = StockItem::query()->lockForUpdate()->find($input['item_id']);

        if (! $item) {
            throw new InventoryRuleException('The selected stock item does not exist.');
        }

        if (! $item->is_active) {
            throw new InventoryRuleException('The selected stock item is inactive.');
        }

        /** @var StockLocation|null $location */
        $location = StockLocation::query()->find($input['location_id']);

        if (! $location) {
            throw new InventoryRuleException('The selected stock location does not exist.');
        }

        if (! $location->is_active) {
            throw new InventoryRuleException('The selected stock location is inactive.');
        }

        if (! $item->isEligibleAt((int) $location->id)) {
            throw new InventoryRuleException("{$item->name} is not configured to be held at {$location->name}.");
        }

        /** @var StockUnit|null $unit */
        $unit = StockUnit::query()->find($input['unit_id']);

        if (! $unit) {
            throw new InventoryRuleException('The selected unit does not exist.');
        }

        $baseQuantity = $this->toBaseQuantity($item, $unit, $quantity);

        $batch = null;
        $batchKey = 0;

        if ($item->tracks_batches) {
            if (empty($input['batch_id'])) {
                throw new InventoryRuleException("{$item->name} is batch tracked. Select the batch for this movement.");
            }

            /** @var StockBatch|null $batch */
            $batch = StockBatch::query()->lockForUpdate()->find($input['batch_id']);

            if (! $batch) {
                throw new InventoryRuleException('The selected batch does not exist.');
            }

            if ((int) $batch->stock_item_id !== (int) $item->id || (int) $batch->stock_location_id !== (int) $location->id) {
                throw new InventoryRuleException('The selected batch does not belong to this item and location.');
            }

            if ($direction === StockMovement::DIRECTION_OUT && $batch->isExpired()) {
                throw new InventoryRuleException(
                    "Batch {$batch->batch_reference} expired on {$batch->expiry_date->toDateString()} and cannot be issued."
                );
            }

            $batchKey = (int) $batch->id;
        } elseif (! empty($input['batch_id'])) {
            throw new InventoryRuleException("{$item->name} is not batch tracked, so a batch cannot be supplied.");
        }

        /** @var StockBalance|null $balance */
        $balance = StockBalance::query()
            ->where('stock_item_id', $item->id)
            ->where('stock_location_id', $location->id)
            ->where('batch_key', $batchKey)
            ->lockForUpdate()
            ->first();

        if (! $balance) {
            $balance = StockBalance::create([
                'stock_item_id' => $item->id,
                'stock_location_id' => $location->id,
                'stock_batch_id' => $batch?->id,
                'batch_key' => $batchKey,
                'quantity' => 0,
            ]);
            $balance = StockBalance::query()->lockForUpdate()->findOrFail($balance->id);
        }

        $current = Decimal::of($balance->quantity);
        $newQuantity = $direction === StockMovement::DIRECTION_IN
            ? Decimal::add($current, $baseQuantity, 3)
            : Decimal::sub($current, $baseQuantity, 3);

        if (Decimal::isNegative($newQuantity)) {
            throw new InsufficientStockException(
                "Insufficient stock for {$item->name} at {$location->name}: available "
                .Decimal::quantity($current).' '.$item->baseUnit->code
                .', requested '.Decimal::quantity($baseQuantity).' '.$item->baseUnit->code.'.',
                ['available' => Decimal::quantity($current), 'requested' => $baseQuantity]
            );
        }

        $occurredAt = $input['occurred_at'] ?? null;

        $movement = new StockMovement([
            'reference' => ReferenceGenerator::make('MOV'),
            'stock_item_id' => $item->id,
            'stock_location_id' => $location->id,
            'stock_batch_id' => $batch?->id,
            'batch_key' => $batchKey,
            'movement_type' => $type,
            'direction' => $direction,
            'quantity' => Decimal::quantity($quantity),
            'base_quantity' => $baseQuantity,
            'unit_id' => $unit->id,
            'unit_cost' => isset($input['unit_cost']) && $input['unit_cost'] !== null
                ? Decimal::round($input['unit_cost'], 4)
                : null,
            'source_type' => $input['source_type'] ?? null,
            'source_id' => $input['source_id'] ?? null,
            'source_reference' => $input['source_reference'] ?? null,
            'reason' => $reason,
            'actor_id' => $actor->id,
            'idempotency_key' => $input['idempotency_key'] ?? null,
            'occurred_at' => $occurredAt ? \Illuminate\Support\Carbon::parse($occurredAt) : now(),
        ]);

        // A duplicate idempotency key from a simultaneous submission throws here
        // and rolls this transaction back; post() then returns the committed
        // movement so the caller still receives the original result.
        $movement->save();

        $balance->forceFill([
            'quantity' => $newQuantity,
            'stock_batch_id' => $batch?->id,
            'last_movement_at' => now(),
        ])->save();

        if ($batch) {
            $batchRemaining = $direction === StockMovement::DIRECTION_IN
                ? Decimal::add($batch->remaining_quantity, $baseQuantity, 3)
                : Decimal::sub($batch->remaining_quantity, $baseQuantity, 3);

            if (Decimal::isNegative($batchRemaining)) {
                throw new InsufficientStockException(
                    "Batch {$batch->batch_reference} does not hold enough stock for this movement."
                );
            }

            $batch->forceFill(['remaining_quantity' => $batchRemaining])->save();
        }

        $this->audit->log(
            $actor,
            'inventory.movement_posted',
            'Posted '.StockMovement::LABELS[$type]." for {$item->sku} at {$location->name}",
            $movement,
            null,
            [
                'reference' => $movement->reference,
                'direction' => $direction,
                'quantity' => $movement->quantity,
                'base_quantity' => $baseQuantity,
                'unit' => $unit->code,
                'reason' => $reason,
                'balance_after' => $newQuantity,
            ]
        );

        StockMovementPosted::dispatch($movement);

        $minimum = $item->minimumAt((int) $location->id);
        if ($minimum !== null && Decimal::compare($newQuantity, $minimum) <= 0) {
            LowStockReached::dispatch($item, $location, $newQuantity, $minimum);
        }

        return $movement;
    }

    /** Convert an entered quantity to the item's base unit. */
    public function toBaseQuantity(StockItem $item, StockUnit $unit, mixed $quantity): string
    {
        if ((int) $unit->id === (int) $item->base_unit_id) {
            return Decimal::quantity($quantity);
        }

        /** @var StockUnit $baseUnit */
        $baseUnit = $item->baseUnit;

        $direct = StockUnitConversion::query()
            ->where('stock_item_id', $item->id)
            ->where('from_unit_id', $unit->id)
            ->where('to_unit_id', $baseUnit->id)
            ->value('factor');

        if ($direct !== null) {
            return Decimal::quantity(Decimal::mul($quantity, $direct, 6));
        }

        $inverse = StockUnitConversion::query()
            ->where('stock_item_id', $item->id)
            ->where('from_unit_id', $baseUnit->id)
            ->where('to_unit_id', $unit->id)
            ->value('factor');

        if ($inverse !== null && Decimal::compare($inverse, '0') > 0) {
            return Decimal::quantity(Decimal::div($quantity, $inverse, 6));
        }

        // S4: a global conversion exists only inside one physical dimension.
        if ($unit->dimension === $baseUnit->dimension
            && $unit->factor_to_base !== null
            && $baseUnit->factor_to_base !== null) {
            return Decimal::quantity(
                Decimal::div(Decimal::mul($quantity, $unit->factor_to_base, 6), $baseUnit->factor_to_base, 6)
            );
        }

        throw new InventoryRuleException(
            "No conversion from {$unit->code} to {$baseUnit->code} is configured for {$item->name}. "
            .'Add an item-specific conversion factor.'
        );
    }

    /** Ledger sum (in base units) for an item/location, optionally a batch. */
    public function ledgerQuantity(int $itemId, int $locationId, ?int $batchId = null): string
    {
        $query = StockMovement::query()
            ->where('stock_item_id', $itemId)
            ->where('stock_location_id', $locationId);

        if ($batchId !== null) {
            $query->where('stock_batch_id', $batchId);
        }

        $in = (string) (clone $query)->where('direction', StockMovement::DIRECTION_IN)->sum('base_quantity');
        $out = (string) (clone $query)->where('direction', StockMovement::DIRECTION_OUT)->sum('base_quantity');

        return Decimal::quantity(Decimal::sub($in, $out, 3));
    }

    /** Current derived balance for an item/location (sum over batches when tracked). */
    public function balanceFor(int $itemId, int $locationId): string
    {
        return Decimal::quantity(
            (string) StockBalance::query()
                ->where('stock_item_id', $itemId)
                ->where('stock_location_id', $locationId)
                ->sum('quantity')
        );
    }

    /**
     * Compare every stored balance with the ledger. Returns mismatches only.
     *
     * @return array<int, array<string, mixed>>
     */
    public function verifyAll(): array
    {
        $mismatches = [];

        StockBalance::query()
            ->with(['item:id,sku,name', 'location:id,name'])
            ->orderBy('id')
            ->chunk(200, function ($balances) use (&$mismatches): void {
                foreach ($balances as $balance) {
                    $ledger = $this->ledgerQuantity(
                        (int) $balance->stock_item_id,
                        (int) $balance->stock_location_id,
                        $balance->stock_batch_id === null ? null : (int) $balance->stock_batch_id
                    );

                    if (Decimal::compare($ledger, $balance->quantity) !== 0) {
                        $mismatches[] = [
                            'item' => $balance->item?->sku,
                            'item_name' => $balance->item?->name,
                            'location' => $balance->location?->name,
                            'batch_id' => $balance->stock_batch_id,
                            'stored_quantity' => Decimal::quantity($balance->quantity),
                            'ledger_quantity' => $ledger,
                        ];
                    }
                }
            });

        return $mismatches;
    }

    /** Rebuild one derived balance from the ledger (authorised maintenance only). */
    public function rebuildBalance(int $itemId, int $locationId, ?int $batchId = null): string
    {
        $ledger = $this->ledgerQuantity($itemId, $locationId, $batchId);
        $batchKey = $batchId ?? 0;

        $balance = StockBalance::query()->firstOrNew([
            'stock_item_id' => $itemId,
            'stock_location_id' => $locationId,
            'batch_key' => $batchKey,
        ]);

        $balance->forceFill([
            'stock_batch_id' => $batchId,
            'quantity' => $ledger,
        ])->save();

        return $ledger;
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'Duplicate entry') || str_contains($message, 'UNIQUE constraint failed');
    }
}
