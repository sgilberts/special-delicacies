<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\SeatingArea;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 15 (P15.2) — staff management of bookable seating areas.
 */
class SeatingAreaController extends Controller
{
    public function __construct(private readonly AuditService $audit) {}

    public function index(Request $request): JsonResponse
    {
        $query = SeatingArea::query()->with(['tables' => fn ($table) => $table->orderBy('display_order')->orderBy('table_number')]);

        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $areas = $query->orderBy('display_order')->orderBy('name')->get();

        return response()->json(['success' => true, 'data' => $areas->map(fn (SeatingArea $area) => $this->present($area))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:seating_areas,name'],
            'description' => ['nullable', 'string', 'max:2000'],
            'capacity' => ['nullable', 'integer', 'min:0', 'max:2000'],
            'is_bookable' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);

        $area = SeatingArea::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'capacity' => $validated['capacity'] ?? 0,
            'is_bookable' => $validated['is_bookable'] ?? true,
            'is_active' => $validated['is_active'] ?? true,
            'display_order' => $validated['display_order'] ?? 0,
        ]);

        $this->audit->log($request->user(), 'seating_area.created', 'Seating area created', $area, null, $area->only(['name', 'capacity', 'is_bookable', 'is_active']), $request);

        return response()->json(['success' => true, 'message' => 'Seating area created.', 'data' => $this->present($area->fresh('tables'))], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $area = SeatingArea::find($id);
        if (! $area) {
            return response()->json(['success' => false, 'message' => 'Seating area not found.'], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120', 'unique:seating_areas,name,'.$area->id],
            'description' => ['nullable', 'string', 'max:2000'],
            'capacity' => ['sometimes', 'integer', 'min:0', 'max:2000'],
            'is_bookable' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ]);

        $old = $area->only(array_keys($validated));
        $area->update($validated);
        $this->audit->log($request->user(), 'seating_area.updated', 'Seating area updated', $area, $old, $area->only(array_keys($validated)), $request);

        return response()->json(['success' => true, 'message' => 'Seating area updated.', 'data' => $this->present($area->fresh('tables'))]);
    }

    public function toggleStatus(Request $request, int $id): JsonResponse
    {
        $area = SeatingArea::find($id);
        if (! $area) {
            return response()->json(['success' => false, 'message' => 'Seating area not found.'], 404);
        }

        $old = $area->is_active;
        $area->update(['is_active' => ! $area->is_active]);
        $this->audit->log($request->user(), 'seating_area.status', 'Seating area status changed', $area, ['is_active' => $old], ['is_active' => $area->is_active], $request);

        return response()->json(['success' => true, 'data' => $this->present($area->fresh('tables'))]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $area = SeatingArea::find($id);
        if (! $area) {
            return response()->json(['success' => false, 'message' => 'Seating area not found.'], 404);
        }
        if ($area->tables()->exists() || $area->allocations()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'This seating area has tables or reservation history. Deactivate it instead.',
            ], 422);
        }

        $area->delete();
        $this->audit->log($request->user(), 'seating_area.deleted', 'Seating area deleted', null, ['name' => $area->name], null, $request);

        return response()->json(['success' => true, 'message' => 'Seating area deleted.']);
    }

    private function present(SeatingArea $area): array
    {
        return [
            'id' => $area->id,
            'name' => $area->name,
            'description' => $area->description,
            'capacity' => $area->capacity,
            'is_bookable' => $area->is_bookable,
            'is_active' => $area->is_active,
            'display_order' => $area->display_order,
            'tables_count' => $area->tables->count(),
            'tables' => $area->tables->map(fn ($table) => [
                'id' => $table->id,
                'table_number' => $table->table_number,
                'display_name' => $table->display_name,
                'capacity' => $table->capacity,
                'booking_eligible' => $table->booking_eligible,
                'is_active' => $table->is_active,
            ])->values(),
        ];
    }
}
