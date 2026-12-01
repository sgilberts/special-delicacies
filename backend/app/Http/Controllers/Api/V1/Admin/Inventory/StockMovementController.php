<?php

namespace App\Http\Controllers\Api\V1\Admin\Inventory;

use App\Exceptions\InventoryRuleException;
use App\Http\Controllers\Controller;
use App\Models\StockBatch;
use App\Models\StockItem;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Services\Inventory\InventoryReportService;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 21 — the stock operations that post to the ledger.
 *
 * Opening balances, issues, adjustments, wastage and spoilage all create
 * movements. None of them edits a balance directly, and none of them touches an
 * existing movement.
 */
class StockMovementController extends Controller
{
    public function __construct(
        private readonly StockLedgerService $ledger,
        private readonly InventoryReportService $reports,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['success' => true] + $this->reports->movements($request->query()));
    }

    public function storeOpeningBalance(Request $request): JsonResponse
    {
        $validated = $this->validateOperation($request, true);

        $movement = DB::transaction(function () use ($request, $validated): StockMovement {
            $item = StockItem::query()->findOrFail($validated['stock_item_id']);
            $location = StockLocation::query()->findOrFail($validated['stock_location_id']);
            $batch = $this->resolveBatch($item, $location, $validated);

            $movement = $this->ledger->post([
                'item_id' => $item->id,
                'location_id' => $location->id,
                'batch_id' => $batch?->id,
                'movement_type' => StockMovement::TYPE_OPENING_BALANCE,
                'quantity' => $validated['quantity'],
                'unit_id' => $validated['unit_id'],
                'reason' => $validated['reason'],
                'source_reference' => $validated['source_reference'] ?? null,
                'occurred_at' => $validated['occurred_at'] ?? null,
                'idempotency_key' => $validated['idempotency_key'] ?? null,
            ], $request->user());

            if ($batch) {
                $batch->forceFill([
                    'received_quantity' => \App\Services\Inventory\Decimal::add($batch->received_quantity, $movement->base_quantity, 3),
                ])->save();
            }

            return $movement;
        });

        return $this->movementResponse($movement, 'Opening balance recorded.');
    }

    public function storeIssue(Request $request): JsonResponse
    {
        $validated = $this->validateOperation($request);

        $movement = $this->ledger->post([
            'item_id' => $validated['stock_item_id'],
            'location_id' => $validated['stock_location_id'],
            'batch_id' => $validated['stock_batch_id'] ?? null,
            'movement_type' => StockMovement::TYPE_MANUAL_ISSUE,
            'quantity' => $validated['quantity'],
            'unit_id' => $validated['unit_id'],
            'reason' => $validated['reason'],
            'source_reference' => $validated['source_reference'] ?? null,
            'occurred_at' => $validated['occurred_at'] ?? null,
            'idempotency_key' => $validated['idempotency_key'] ?? null,
        ], $request->user());

        return $this->movementResponse($movement, 'Stock issued.');
    }

    public function storeAdjustment(Request $request): JsonResponse
    {
        $validated = $this->validateOperation($request);
        $validated += $request->validate([
            'direction' => ['required', 'in:increase,decrease'],
        ]);

        $movement = $this->ledger->post([
            'item_id' => $validated['stock_item_id'],
            'location_id' => $validated['stock_location_id'],
            'batch_id' => $validated['stock_batch_id'] ?? null,
            'movement_type' => $validated['direction'] === 'increase'
                ? StockMovement::TYPE_ADJUSTMENT_INCREASE
                : StockMovement::TYPE_ADJUSTMENT_DECREASE,
            'quantity' => $validated['quantity'],
            'unit_id' => $validated['unit_id'],
            'reason' => $validated['reason'],
            'source_reference' => $validated['source_reference'] ?? null,
            'occurred_at' => $validated['occurred_at'] ?? null,
            'idempotency_key' => $validated['idempotency_key'] ?? null,
        ], $request->user());

        return $this->movementResponse($movement, 'Stock adjustment recorded.');
    }

    public function storeWastage(Request $request): JsonResponse
    {
        $validated = $this->validateOperation($request);
        $validated += $request->validate([
            'classification' => ['required', 'in:wastage,spoilage'],
        ]);

        $movement = $this->ledger->post([
            'item_id' => $validated['stock_item_id'],
            'location_id' => $validated['stock_location_id'],
            'batch_id' => $validated['stock_batch_id'] ?? null,
            'movement_type' => $validated['classification'] === 'spoilage'
                ? StockMovement::TYPE_SPOILAGE
                : StockMovement::TYPE_WASTAGE,
            'quantity' => $validated['quantity'],
            'unit_id' => $validated['unit_id'],
            'reason' => $validated['reason'],
            'source_reference' => $validated['source_reference'] ?? null,
            'occurred_at' => $validated['occurred_at'] ?? null,
            'idempotency_key' => $validated['idempotency_key'] ?? null,
        ], $request->user());

        return $this->movementResponse($movement, 'Wastage recorded.');
    }

    private function validateOperation(Request $request, bool $allowNewBatch = false): array
    {
        return $request->validate([
            'stock_item_id' => ['required', 'exists:stock_items,id'],
            'stock_location_id' => ['required', 'exists:stock_locations,id'],
            'stock_batch_id' => ['nullable', 'exists:stock_batches,id'],
            'batch_reference' => [$allowNewBatch ? 'nullable' : 'prohibited', 'string', 'max:80'],
            'expiry_date' => [$allowNewBatch ? 'nullable' : 'prohibited', 'date'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'unit_id' => ['required', 'exists:stock_units,id'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'source_reference' => ['nullable', 'string', 'max:80'],
            'occurred_at' => ['nullable', 'date'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ]);
    }

    private function resolveBatch(StockItem $item, StockLocation $location, array $validated): ?StockBatch
    {
        if (! $item->tracks_batches) {
            return null;
        }

        if (! empty($validated['stock_batch_id'])) {
            /** @var StockBatch|null $batch */
            $batch = StockBatch::query()->find($validated['stock_batch_id']);

            if (! $batch || (int) $batch->stock_item_id !== (int) $item->id || (int) $batch->stock_location_id !== (int) $location->id) {
                throw new InventoryRuleException('The selected batch does not belong to this item and location.');
            }

            return $batch;
        }

        if (blank($validated['batch_reference'] ?? null)) {
            throw new InventoryRuleException("{$item->name} is batch tracked. Select a batch or supply a batch reference.");
        }

        return StockBatch::query()->firstOrCreate(
            [
                'stock_item_id' => $item->id,
                'stock_location_id' => $location->id,
                'batch_reference' => trim((string) $validated['batch_reference']),
            ],
            [
                'received_quantity' => 0,
                'remaining_quantity' => 0,
                'received_at' => now()->toDateString(),
                'expiry_date' => $validated['expiry_date'] ?? null,
                'status' => StockBatch::STATUS_ACCEPTED,
            ]
        );
    }

    private function movementResponse(StockMovement $movement, string $message): JsonResponse
    {
        $movement->load(['item:id,sku,name', 'location:id,name', 'unit:id,code', 'batch:id,batch_reference']);

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => [
                'reference' => $movement->reference,
                'movement_type' => $movement->movement_type,
                'direction' => $movement->direction,
                'quantity' => (string) $movement->quantity,
                'base_quantity' => (string) $movement->base_quantity,
                'unit' => $movement->unit?->code,
                'item' => $movement->item?->name,
                'sku' => $movement->item?->sku,
                'location' => $movement->location?->name,
                'batch' => $movement->batch?->batch_reference,
                'occurred_at' => $movement->occurred_at?->toIso8601String(),
                'balance_after' => $this->ledger->balanceFor((int) $movement->stock_item_id, (int) $movement->stock_location_id),
            ],
        ], 201);
    }
}
