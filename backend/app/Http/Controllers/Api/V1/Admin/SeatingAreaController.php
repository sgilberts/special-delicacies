<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\SeatingArea;
use App\Models\SeatingAreaImage;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Phase 15 (P15.2) — staff management of bookable seating areas.
 */
class SeatingAreaController extends Controller
{
    public function __construct(private readonly AuditService $audit) {}

    public function index(Request $request): JsonResponse
    {
        $query = SeatingArea::query()->with([
            'images',
            'tables' => fn ($table) => $table->orderBy('display_order')->orderBy('table_number'),
        ]);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($inner) use ($search): void {
                $inner->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->has('is_active') && $request->query('is_active') !== '') {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $total = SeatingArea::count();
        $active = SeatingArea::where('is_active', true)->count();

        $areas = $query->orderBy('display_order')->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'data' => $areas->map(fn (SeatingArea $area) => $this->present($area))->values(),
            'stats' => [
                'total' => $total,
                'active' => $active,
                'inactive' => max(0, $total - $active),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:seating_areas,name'],
            'description' => ['nullable', 'string', 'max:2000'],
            'capacity' => ['required', 'integer', 'min:1', 'max:2000'],
            'is_bookable' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);

        $area = SeatingArea::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'capacity' => $validated['capacity'],
            'is_bookable' => $validated['is_bookable'] ?? true,
            'is_active' => $validated['is_active'] ?? true,
            'display_order' => $validated['display_order'] ?? 0,
        ]);

        $this->audit->log($request->user(), 'seating_area.created', 'Seating area created', $area, null, $area->only(['name', 'capacity', 'is_bookable', 'is_active']), $request);

        return response()->json(['success' => true, 'message' => 'Seating area created.', 'data' => $this->present($area->fresh(['images', 'tables']))], 201);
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
            'capacity' => ['sometimes', 'integer', 'min:1', 'max:2000'],
            'is_bookable' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ]);

        $old = $area->only(array_keys($validated));
        $area->update($validated);
        $this->audit->log($request->user(), 'seating_area.updated', 'Seating area updated', $area, $old, $area->only(array_keys($validated)), $request);

        return response()->json(['success' => true, 'message' => 'Seating area updated.', 'data' => $this->present($area->fresh(['images', 'tables']))]);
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

        return response()->json(['success' => true, 'data' => $this->present($area->fresh(['images', 'tables']))]);
    }

    public function storeImages(Request $request, int $id): JsonResponse
    {
        $area = SeatingArea::find($id);
        if (! $area) {
            return response()->json(['success' => false, 'message' => 'Seating area not found.'], 404);
        }

        $request->validate([
            'images' => ['required', 'array', 'max:8'],
            'images.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $nextOrder = (int) $area->images()->max('display_order');
        foreach ($request->file('images', []) as $file) {
            $filename = Str::random(40).'.'.($file->guessExtension() ?? 'jpg');
            $path = $file->storeAs('seating-areas', $filename, 'public');
            $area->images()->create([
                'path' => $path,
                'display_order' => ++$nextOrder,
            ]);
        }

        $this->audit->log($request->user(), 'seating_area.images.uploaded', 'Seating area images uploaded', $area, null, ['count' => count($request->file('images', []))], $request);

        return response()->json(['success' => true, 'message' => 'Images uploaded.', 'data' => $this->present($area->fresh(['images', 'tables']))]);
    }

    public function destroyImage(Request $request, int $id, int $imageId): JsonResponse
    {
        $area = SeatingArea::find($id);
        if (! $area) {
            return response()->json(['success' => false, 'message' => 'Seating area not found.'], 404);
        }

        $image = $area->images()->whereKey($imageId)->first();
        if (! $image) {
            return response()->json(['success' => false, 'message' => 'Image not found.'], 404);
        }

        $path = $image->path;
        $image->delete();
        if ($path && ! str_starts_with($path, 'http')) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($path);
        }
        $this->audit->log($request->user(), 'seating_area.image.deleted', 'Seating area image removed', $area, ['path' => $path], null, $request);

        return response()->json(['success' => true, 'message' => 'Image removed.', 'data' => $this->present($area->fresh(['images', 'tables']))]);
    }

    public function reorderImages(Request $request, int $id): JsonResponse
    {
        $area = SeatingArea::find($id);
        if (! $area) {
            return response()->json(['success' => false, 'message' => 'Seating area not found.'], 404);
        }

        $validated = $request->validate([
            'image_ids' => ['required', 'array', 'min:1'],
            'image_ids.*' => ['integer', 'distinct'],
        ]);

        $owned = $area->images()->pluck('id')->all();
        foreach ($validated['image_ids'] as $index => $imageId) {
            if (! in_array((int) $imageId, $owned, true)) {
                return response()->json(['success' => false, 'message' => 'One of those images does not belong to this seating area.'], 422);
            }
            $area->images()->whereKey($imageId)->update(['display_order' => $index + 1]);
        }

        return response()->json(['success' => true, 'message' => 'Image order updated.', 'data' => $this->present($area->fresh(['images', 'tables']))]);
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

        foreach ($area->images as $image) {
            if (! str_starts_with($image->path, 'http')) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($image->path);
            }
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
            'images' => $area->images->map(fn (SeatingAreaImage $image) => [
                'id' => $image->id,
                'url' => $image->url,
                'display_order' => $image->display_order,
            ])->values(),
            'primary_image_url' => $area->images->first()?->url,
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
