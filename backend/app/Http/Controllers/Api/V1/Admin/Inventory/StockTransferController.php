<?php

namespace App\Http\Controllers\Api\V1\Admin\Inventory;

use App\Http\Controllers\Concerns\SortsListings;
use App\Http\Controllers\Controller;
use App\Models\StockBatch;
use App\Models\StockItem;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockUnit;
use App\Services\Inventory\StockTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 21 (T1) — atomic stock transfers. Both movements share one reference and
 * commit together.
 */
class StockTransferController extends Controller
{
    use SortsListings;

    public function __construct(private readonly StockTransferService $transfers) {}

    public function index(Request $request): JsonResponse
    {
        $query = StockMovement::query()
            ->with(['item:id,sku,name', 'location:id,name', 'unit:id,code', 'actor:id,name'])
            ->where('movement_type', StockMovement::TYPE_TRANSFER_OUT);

        if ($request->filled('item_id')) {
            $query->where('stock_item_id', $request->integer('item_id'));
        }

        $this->applySort($query, $request, [
            'reference' => 'source_reference',
            'quantity' => 'quantity',
            'transferred_at' => 'occurred_at',
        ], 'id');

        $page = $query->paginate(max(1, min($request->integer('per_page', 25), 100)));

        $rows = collect($page->items())->map(function (StockMovement $out) {
            $in = StockMovement::query()
                ->with('location:id,name')
                ->where('source_reference', $out->source_reference)
                ->where('movement_type', StockMovement::TYPE_TRANSFER_IN)
                ->first();

            return [
                'reference' => $out->source_reference,
                'item' => $out->item ? ['sku' => $out->item->sku, 'name' => $out->item->name] : null,
                'from' => $out->location?->name,
                'to' => $in?->location?->name,
                'quantity' => (string) $out->quantity,
                'unit' => $out->unit?->code,
                'batch' => $out->batch?->batch_reference,
                'actor' => $out->actor?->name,
                'reason' => $out->reason,
                'transferred_at' => $out->occurred_at?->toIso8601String(),
                'atomic' => $in !== null,
            ];
        })->all();

        return response()->json([
            'success' => true,
            'data' => $rows,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'stock_item_id' => ['required', 'exists:stock_items,id'],
            'source_location_id' => ['required', 'exists:stock_locations,id'],
            'destination_location_id' => ['required', 'exists:stock_locations,id', 'different:source_location_id'],
            'stock_batch_id' => ['nullable', 'exists:stock_batches,id'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'unit_id' => ['required', 'exists:stock_units,id'],
            'reason' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ]);

        $result = $this->transfers->transfer(
            StockItem::query()->findOrFail($validated['stock_item_id']),
            StockLocation::query()->findOrFail($validated['source_location_id']),
            StockLocation::query()->findOrFail($validated['destination_location_id']),
            $validated['quantity'],
            StockUnit::query()->findOrFail($validated['unit_id']),
            ! empty($validated['stock_batch_id']) ? StockBatch::query()->find($validated['stock_batch_id']) : null,
            $request->user(),
            $validated['reason'] ?? null,
            $validated['idempotency_key'] ?? null,
        );

        return response()->json([
            'success' => true,
            'message' => 'Stock transferred. Both movements were committed together.',
            'data' => [
                'reference' => $result['reference'],
                'out_movement' => $result['out']->reference,
                'in_movement' => $result['in']->reference,
                'quantity' => (string) $result['out']->quantity,
                'unit' => $result['out']->unit?->code,
            ],
        ], 201);
    }
}
