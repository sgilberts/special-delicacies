<?php

namespace App\Http\Controllers\Api\V1\Admin\Inventory;

use App\Http\Controllers\Controller;
use App\Models\StockBatch;
use App\Services\Inventory\InventoryReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 21 — batch and expiry visibility. A batch is always inspected explicitly;
 * nothing is selected automatically for issue (S9).
 */
class StockBatchController extends Controller
{
    public function __construct(private readonly InventoryReportService $reports) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['success' => true] + $this->reports->batches($request->query()));
    }

    public function show(int $id): JsonResponse
    {
        $batch = StockBatch::query()
            ->with([
                'item:id,sku,name,tracks_batches,tracks_expiry',
                'location:id,name',
                'supplier:id,name',
                'movements' => fn ($query) => $query->with(['unit:id,code', 'actor:id,name'])->orderByDesc('id')->limit(50),
            ])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $batch->id,
                'batch_reference' => $batch->batch_reference,
                'item' => $batch->item ? ['id' => $batch->item->id, 'sku' => $batch->item->sku, 'name' => $batch->item->name] : null,
                'location' => $batch->location?->name,
                'supplier' => $batch->supplier?->name,
                'received_quantity' => (string) $batch->received_quantity,
                'remaining_quantity' => (string) $batch->remaining_quantity,
                'received_at' => $batch->received_at?->toDateString(),
                'expiry_date' => $batch->expiry_date?->toDateString(),
                'expired' => $batch->isExpired(),
                'movements' => $batch->movements->map(fn ($movement) => [
                    'reference' => $movement->reference,
                    'movement_type' => $movement->movement_type,
                    'direction' => $movement->direction,
                    'quantity' => (string) $movement->quantity,
                    'unit' => $movement->unit?->code,
                    'actor' => $movement->actor?->name,
                    'reason' => $movement->reason,
                    'occurred_at' => $movement->occurred_at?->toIso8601String(),
                ])->all(),
            ],
        ]);
    }
}
