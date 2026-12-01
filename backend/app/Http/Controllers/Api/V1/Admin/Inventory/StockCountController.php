<?php

namespace App\Http\Controllers\Api\V1\Admin\Inventory;

use App\Http\Controllers\Controller;
use App\Models\StockCountSession;
use App\Models\StockLocation;
use App\Services\Inventory\InventoryReportService;
use App\Services\Inventory\StockCountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 21 (S14) — count creation, counting, submission and independent review.
 */
class StockCountController extends Controller
{
    public function __construct(
        private readonly StockCountService $counts,
        private readonly InventoryReportService $reports,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['success' => true] + $this->reports->stockCounts($request->query()));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'stock_location_id' => ['required', 'exists:stock_locations,id'],
            'item_ids' => ['nullable', 'array'],
            'item_ids.*' => ['integer', 'exists:stock_items,id'],
            'scope_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $session = $this->counts->create(
            StockLocation::query()->findOrFail($validated['stock_location_id']),
            $validated['item_ids'] ?? null,
            $request->user(),
            $validated['scope_notes'] ?? null,
        );

        return response()->json([
            'success' => true,
            'message' => 'Stock count created. The system quantity was snapshotted.',
            'data' => $this->present($session),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $session = StockCountSession::query()
            ->with(['location:id,name', 'creator:id,name', 'submitter:id,name', 'reviewer:id,name', 'lines.item:id,sku,name,base_unit_id', 'lines.item.baseUnit:id,code', 'lines.batch:id,batch_reference,expiry_date'])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->present($session) + [
                'intervening_movements' => $session->status === StockCountSession::STATUS_SUBMITTED
                    ? $this->counts->interveningMovements($session)->map(fn ($movement) => [
                        'reference' => $movement->reference,
                        'item_id' => $movement->stock_item_id,
                        'movement_type' => $movement->movement_type,
                        'quantity' => (string) $movement->base_quantity,
                        'created_at' => $movement->created_at?->toIso8601String(),
                    ])->all()
                    : [],
            ],
        ]);
    }

    public function record(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.line_id' => ['required', 'integer'],
            'lines.*.physical_quantity' => ['required', 'numeric', 'min:0'],
            'lines.*.notes' => ['nullable', 'string', 'max:500'],
        ]);

        $session = $this->counts->recordCounts(
            StockCountSession::query()->findOrFail($id),
            $validated['lines'],
            $request->user(),
        );

        return response()->json(['success' => true, 'message' => 'Physical quantities recorded.', 'data' => $this->present($session)]);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        $session = $this->counts->submit(StockCountSession::query()->findOrFail($id), $request->user());

        return response()->json(['success' => true, 'message' => 'Stock count submitted for independent review.', 'data' => $this->present($session)]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['review_notes' => ['nullable', 'string', 'max:500']]);

        $session = $this->counts->approve(
            StockCountSession::query()->findOrFail($id),
            $request->user(),
            $validated['review_notes'] ?? null,
        );

        return response()->json(['success' => true, 'message' => 'Stock count approved. Reconciliation movements were posted.', 'data' => $this->present($session)]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['review_notes' => ['required', 'string', 'min:3', 'max:500']]);

        $session = $this->counts->reject(
            StockCountSession::query()->findOrFail($id),
            $request->user(),
            $validated['review_notes'],
        );

        return response()->json(['success' => true, 'message' => 'Stock count rejected. The count is preserved.', 'data' => $this->present($session)]);
    }

    private function present(StockCountSession $session): array
    {
        $session->loadMissing(['location:id,name', 'creator:id,name', 'submitter:id,name', 'reviewer:id,name']);

        return [
            'id' => $session->id,
            'reference' => $session->reference,
            'location' => $session->location?->name,
            'status' => $session->status,
            'scope_notes' => $session->scope_notes,
            'snapshot_at' => $session->snapshot_at?->toIso8601String(),
            'counter' => $session->submitter?->name ?? $session->creator?->name,
            'created_by' => $session->creator?->name,
            'submitted_by' => $session->submitter?->name,
            'reviewer' => $session->reviewer?->name,
            'reviewed_at' => $session->reviewed_at?->toIso8601String(),
            'review_notes' => $session->review_notes,
            'lines' => $session->relationLoaded('lines')
                ? $session->lines->map(fn ($line) => [
                    'id' => $line->id,
                    'item_id' => $line->stock_item_id,
                    'item' => $line->item?->name,
                    'sku' => $line->item?->sku,
                    'batch' => $line->batch?->batch_reference,
                    'batch_id' => $line->stock_batch_id,
                    'expiry_date' => $line->batch?->expiry_date?->toDateString(),
                    'unit' => $line->item?->baseUnit?->code,
                    'system_quantity' => (string) $line->system_quantity,
                    'physical_quantity' => $line->physical_quantity === null ? null : (string) $line->physical_quantity,
                    'variance' => $line->variance === null ? null : (string) $line->variance,
                    'notes' => $line->notes,
                    'counted_at' => $line->counted_at?->toIso8601String(),
                ])->all()
                : [],
        ];
    }
}
