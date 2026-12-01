<?php

namespace App\Services\Inventory;

use App\Exceptions\InventoryRuleException;
use App\Models\StockBatch;
use App\Models\StockCountLine;
use App\Models\StockCountSession;
use App\Models\StockItem;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;

/**
 * Phase 21 (S14, owner approved) — stock counts with independent approval.
 *
 * The person who created or submitted a count can never approve it. A movement
 * recorded after the snapshot blocks approval until the count is re-reviewed, so
 * an old count can never silently overwrite a legitimate receipt or issue.
 */
class StockCountService
{
    public function __construct(
        private readonly StockLedgerService $ledger,
        private readonly AuditService $audit,
    ) {}

    /**
     * Create a session and snapshot the system quantity for the scope.
     *
     * @param  array<int, int>|null  $itemIds
     */
    public function create(StockLocation $location, ?array $itemIds, User $actor, ?string $scopeNotes = null): StockCountSession
    {
        if (! $location->is_active) {
            throw new InventoryRuleException('The location is inactive.');
        }

        return DB::transaction(function () use ($location, $itemIds, $actor, $scopeNotes): StockCountSession {
            $snapshotMovementId = (int) (StockMovement::query()->max('id') ?? 0);
            $snapshotAt = now();

            $session = StockCountSession::create([
                'reference' => ReferenceGenerator::make('CNT'),
                'stock_location_id' => $location->id,
                'status' => StockCountSession::STATUS_COUNTING,
                'scope_notes' => $scopeNotes,
                'snapshot_at' => $snapshotAt,
                'snapshot_movement_id' => $snapshotMovementId,
                'created_by' => $actor->id,
            ]);

            $items = StockItem::query()
                ->active()
                ->whereHas('locationSettings', fn ($query) => $query
                    ->where('stock_location_id', $location->id)
                    ->where('is_active', true))
                ->when($itemIds !== null && $itemIds !== [], fn ($query) => $query->whereIn('id', $itemIds))
                ->with(['baseUnit', 'batches' => fn ($query) => $query->where('stock_location_id', $location->id)])
                ->orderBy('name')
                ->get();

            if ($items->isEmpty()) {
                throw new InventoryRuleException('There are no stock items configured at this location to count.');
            }

            foreach ($items as $item) {
                if ($item->tracks_batches) {
                    foreach ($item->batches as $batch) {
                        $this->addLine($session, $item, $batch);
                    }

                    continue;
                }

                $this->addLine($session, $item, null);
            }

            if ($session->lines()->count() === 0) {
                throw new InventoryRuleException('There is nothing to count at this location.');
            }

            $this->audit->log($actor, 'inventory.stock_count_created', "Created stock count {$session->reference} at {$location->name}", $session);

            return $session->load('lines.item.baseUnit', 'lines.batch', 'location');
        });
    }

    /**
     * Record physical quantities. Variance is always calculated here, never
     * accepted from the client.
     *
     * @param  array<int, array{line_id:int, physical_quantity:numeric-string|float|int, notes?:string|null}>  $lines
     */
    public function recordCounts(StockCountSession $session, array $lines, User $actor): StockCountSession
    {
        if ($session->status !== StockCountSession::STATUS_COUNTING) {
            throw new InventoryRuleException('Only a count in progress can be updated.');
        }

        DB::transaction(function () use ($session, $lines, $actor): void {
            $byId = $session->lines()->get()->keyBy('id');

            foreach ($lines as $entry) {
                /** @var StockCountLine|null $line */
                $line = $byId->get((int) $entry['line_id']);

                if (! $line) {
                    throw new InventoryRuleException("Count line {$entry['line_id']} does not belong to this session.");
                }

                $physical = Decimal::of($entry['physical_quantity']);

                if (Decimal::isNegative($physical)) {
                    throw new InventoryRuleException('A physical quantity cannot be negative.');
                }

                $line->forceFill([
                    'physical_quantity' => Decimal::quantity($physical),
                    'variance' => Decimal::quantity(Decimal::sub($physical, $line->system_quantity, 3)),
                    'notes' => $entry['notes'] ?? $line->notes,
                    'counted_by' => $actor->id,
                    'counted_at' => now(),
                ])->save();
            }
        });

        return $session->fresh(['lines.item.baseUnit', 'lines.batch']);
    }

    public function submit(StockCountSession $session, User $actor): StockCountSession
    {
        if ($session->status !== StockCountSession::STATUS_COUNTING) {
            throw new InventoryRuleException('Only a count in progress can be submitted.');
        }

        $uncounted = $session->lines()->whereNull('physical_quantity')->count();

        if ($uncounted > 0) {
            throw new InventoryRuleException("{$uncounted} count line(s) still have no physical quantity.");
        }

        $session->forceFill([
            'status' => StockCountSession::STATUS_SUBMITTED,
            'submitted_by' => $actor->id,
            'submitted_at' => now(),
        ])->save();

        $this->audit->log($actor, 'inventory.stock_count_submitted', "Submitted stock count {$session->reference}", $session);

        return $session->fresh(['lines.item.baseUnit', 'lines.batch', 'location']);
    }

    /**
     * Approve a submitted count and post the reconciliation movements.
     */
    public function approve(StockCountSession $session, User $actor, ?string $notes = null): StockCountSession
    {
        if ($session->status !== StockCountSession::STATUS_SUBMITTED) {
            throw new InventoryRuleException('Only a submitted count can be approved.');
        }

        if ((int) $session->created_by === (int) $actor->id || (int) $session->submitted_by === (int) $actor->id) {
            throw new InventoryRuleException('The person who prepared or submitted this count cannot approve it.');
        }

        return DB::transaction(function () use ($session, $actor, $notes): StockCountSession {
            $intervening = $this->interveningMovements($session);

            if ($intervening->isNotEmpty()) {
                throw new InventoryRuleException(
                    'Stock moved after this count was snapshotted. Review or recount before approving; '
                    .'the intervening movements are listed in the response.',
                    ['intervening_movements' => $intervening->map(fn (StockMovement $movement) => [
                        'reference' => $movement->reference,
                        'item_id' => $movement->stock_item_id,
                        'movement_type' => $movement->movement_type,
                        'direction' => $movement->direction,
                        'quantity' => (string) $movement->base_quantity,
                        'created_at' => $movement->created_at?->toIso8601String(),
                    ])->all()]
                );
            }

            $lines = $session->lines()->with(['item.baseUnit', 'batch'])->get();

            foreach ($lines as $line) {
                $variance = Decimal::of($line->variance ?? 0);

                if (Decimal::compare($variance, '0') === 0) {
                    continue;
                }

                $direction = Decimal::compare($variance, '0') > 0
                    ? StockMovement::DIRECTION_IN
                    : StockMovement::DIRECTION_OUT;

                $this->ledger->postWithinTransaction([
                    'item_id' => $line->stock_item_id,
                    'location_id' => $session->stock_location_id,
                    'batch_id' => $line->stock_batch_id,
                    'movement_type' => StockMovement::TYPE_STOCK_COUNT_RECONCILIATION,
                    'direction' => $direction,
                    'quantity' => Decimal::compare($variance, '0') > 0 ? $variance : Decimal::mul($variance, '-1', 3),
                    'unit_id' => $line->unit_id,
                    'reason' => "Stock-count reconciliation {$session->reference}",
                    'source_type' => 'stock_count_session',
                    'source_id' => $session->id,
                    'source_reference' => $session->reference,
                    'idempotency_key' => "stock-count:{$session->id}:line:{$line->id}",
                ], $actor);
            }

            $session->forceFill([
                'status' => StockCountSession::STATUS_APPROVED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'review_notes' => $notes,
            ])->save();

            $this->audit->log(
                $actor,
                'inventory.stock_count_approved',
                "Approved stock count {$session->reference} and posted reconciliation movements",
                $session,
                null,
                ['review_notes' => $notes, 'line_count' => $lines->count()]
            );

            return $session->fresh(['lines.item.baseUnit', 'lines.batch', 'location', 'reviewer:id,name']);
        });
    }

    public function reject(StockCountSession $session, User $actor, string $reason): StockCountSession
    {
        if ($session->status !== StockCountSession::STATUS_SUBMITTED) {
            throw new InventoryRuleException('Only a submitted count can be rejected.');
        }

        if ((int) $session->created_by === (int) $actor->id || (int) $session->submitted_by === (int) $actor->id) {
            throw new InventoryRuleException('The person who prepared or submitted this count cannot review it.');
        }

        $session->forceFill([
            'status' => StockCountSession::STATUS_REJECTED,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'review_notes' => $reason,
        ])->save();

        $this->audit->log($actor, 'inventory.stock_count_rejected', "Rejected stock count {$session->reference}", $session, null, ['reason' => $reason]);

        return $session->fresh(['lines.item.baseUnit', 'lines.batch', 'location', 'reviewer:id,name']);
    }

    /** @return \Illuminate\Support\Collection<int, StockMovement> */
    public function interveningMovements(StockCountSession $session)
    {
        $itemIds = $session->lines()->pluck('stock_item_id')->unique()->all();

        return StockMovement::query()
            ->where('stock_location_id', $session->stock_location_id)
            ->whereIn('stock_item_id', $itemIds)
            ->when($session->snapshot_movement_id !== null, fn ($query) => $query->where('id', '>', $session->snapshot_movement_id))
            ->orderBy('id')
            ->get();
    }

    private function addLine(StockCountSession $session, StockItem $item, ?StockBatch $batch): void
    {
        $systemQuantity = $batch
            ? Decimal::quantity($batch->remaining_quantity)
            : Decimal::quantity((string) $item->balances()
                ->where('stock_location_id', $session->stock_location_id)
                ->sum('quantity'));

        StockCountLine::create([
            'stock_count_session_id' => $session->id,
            'stock_item_id' => $item->id,
            'stock_batch_id' => $batch?->id,
            'batch_key' => $batch?->id ?? 0,
            'system_quantity' => $systemQuantity,
            'unit_id' => $item->base_unit_id,
        ]);
    }
}
