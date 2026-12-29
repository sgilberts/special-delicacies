<?php

namespace App\Http\Controllers\Api\V1\Admin\Procurement;

use App\Http\Controllers\Concerns\SortsListings;
use App\Http\Controllers\Controller;
use App\Models\PurchaseRequisition;
use App\Services\Procurement\PurchaseRequisitionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 21 (P1/P2) — requisitions. The approval route is separate and the
 * service refuses self-approval even for a super administrator.
 */
class PurchaseRequisitionController extends Controller
{
    use SortsListings;

    public function __construct(private readonly PurchaseRequisitionService $requisitions) {}

    public function index(Request $request): JsonResponse
    {
        $query = PurchaseRequisition::query()
            ->with(['requester:id,name', 'reviewer:id,name', 'location:id,name', 'lines.item:id,sku,name', 'lines.unit:id,code'])
            ->withCount('lines');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->query('mine') === '1') {
            $query->where('requested_by', $request->user()->id);
        }

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->query('search')).'%';
            $query->where(fn ($inner) => $inner->where('reference', 'like', $term)->orWhere('reason', 'like', $term));
        }

        $this->applySort($query, $request, [
            'reference' => 'reference',
            'status' => 'status',
            'reason' => 'reason',
            'required_date' => 'required_date',
            'lines_count' => 'lines_count',
        ], 'id');

        $page = $query->paginate(max(1, min($request->integer('per_page', 25), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (PurchaseRequisition $requisition) => $this->present($requisition))->all(),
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
        $validated = $this->validateRequisition($request);
        $requisition = $this->requisitions->create($request->user(), $validated);

        return response()->json(['success' => true, 'message' => 'Requisition created as a draft.', 'data' => $this->present($requisition)], 201);
    }

    public function show(int $id): JsonResponse
    {
        $requisition = PurchaseRequisition::query()
            ->with(['requester:id,name', 'reviewer:id,name', 'location:id,name', 'lines.item:id,sku,name', 'lines.unit:id,code', 'lines.preferredSupplier:id,name', 'events.actor:id,name'])
            ->withCount('lines')
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->present($requisition) + [
                'events' => $requisition->events->map(fn ($event) => [
                    'action' => $event->action,
                    'actor' => $event->actor?->name,
                    'notes' => $event->notes,
                    'at' => $event->created_at?->toIso8601String(),
                ])->all(),
            ],
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $requisition = PurchaseRequisition::query()->findOrFail($id);
        $validated = $this->validateRequisition($request, true);
        $requisition = $this->requisitions->update($requisition, $request->user(), $validated);

        return response()->json(['success' => true, 'message' => 'Requisition updated.', 'data' => $this->present($requisition)]);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        $requisition = $this->requisitions->submit(PurchaseRequisition::query()->findOrFail($id), $request->user());

        return response()->json(['success' => true, 'message' => 'Requisition submitted for independent approval.', 'data' => $this->present($requisition)]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['review_notes' => ['nullable', 'string', 'max:500']]);

        $requisition = $this->requisitions->approve(
            PurchaseRequisition::query()->findOrFail($id),
            $request->user(),
            $validated['review_notes'] ?? null,
        );

        return response()->json(['success' => true, 'message' => 'Requisition approved.', 'data' => $this->present($requisition)]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['review_notes' => ['required', 'string', 'min:3', 'max:500']]);

        $requisition = $this->requisitions->reject(
            PurchaseRequisition::query()->findOrFail($id),
            $request->user(),
            $validated['review_notes'],
        );

        return response()->json(['success' => true, 'message' => 'Requisition rejected. The record is preserved.', 'data' => $this->present($requisition)]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        $requisition = $this->requisitions->cancel(
            PurchaseRequisition::query()->findOrFail($id),
            $request->user(),
            $validated['reason'],
        );

        return response()->json(['success' => true, 'message' => 'Requisition cancelled. The record is preserved.', 'data' => $this->present($requisition)]);
    }

    private function validateRequisition(Request $request, bool $partial = false): array
    {
        return $request->validate([
            'requesting_location_id' => ['nullable', 'exists:stock_locations,id'],
            'reason' => [$partial ? 'sometimes' : 'required', 'string', 'min:3', 'max:500'],
            'required_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'lines' => [$partial ? 'sometimes' : 'required', 'array', 'min:1'],
            'lines.*.stock_item_id' => ['required_with:lines', 'exists:stock_items,id'],
            'lines.*.quantity' => ['required_with:lines', 'numeric', 'gt:0'],
            'lines.*.unit_id' => ['required_with:lines', 'exists:stock_units,id'],
            'lines.*.preferred_supplier_id' => ['nullable', 'exists:suppliers,id'],
            'lines.*.notes' => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function present(PurchaseRequisition $requisition): array
    {
        return [
            'id' => $requisition->id,
            'reference' => $requisition->reference,
            'status' => $requisition->status,
            'reason' => $requisition->reason,
            'required_date' => $requisition->required_date?->toDateString(),
            'notes' => $requisition->notes,
            'location' => $requisition->location?->name,
            'requesting_location_id' => $requisition->requesting_location_id,
            'requester' => $requisition->requester?->name,
            'requested_by' => $requisition->requested_by,
            'reviewer' => $requisition->reviewer?->name,
            'reviewed_at' => $requisition->reviewed_at?->toIso8601String(),
            'review_notes' => $requisition->review_notes,
            'submitted_at' => $requisition->submitted_at?->toIso8601String(),
            'created_at' => $requisition->created_at?->toIso8601String(),
            'lines_count' => $requisition->lines_count ?? $requisition->lines->count(),
            'lines' => $requisition->relationLoaded('lines')
                ? $requisition->lines->map(fn ($line) => [
                    'id' => $line->id,
                    'stock_item_id' => $line->stock_item_id,
                    'item' => $line->item?->name,
                    'sku' => $line->item?->sku,
                    'quantity' => (string) $line->quantity,
                    'unit_id' => $line->unit_id,
                    'unit' => $line->unit?->code,
                    'preferred_supplier_id' => $line->preferred_supplier_id,
                    'preferred_supplier' => $line->preferredSupplier?->name,
                    'notes' => $line->notes,
                ])->all()
                : [],
        ];
    }
}
