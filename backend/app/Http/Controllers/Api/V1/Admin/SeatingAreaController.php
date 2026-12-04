<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\RestaurantSetting;
use App\Models\SeatingArea;
use App\Services\AuditService;
use App\Services\ReservationSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Phase 15 (P15.2) — staff management of bookable seating areas.
 *
 * Phase 28 adds customer-facing imagery and the persisted whole-venue
 * configuration. Images live on the existing public media disk; the database
 * only stores the relative path.
 */
class SeatingAreaController extends Controller
{
    private const IMAGE_RULES = ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];

    public function __construct(
        private readonly AuditService $audit,
        private readonly ReservationSettings $settings,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = SeatingArea::query()->with(['tables' => fn ($table) => $table->orderBy('display_order')->orderBy('table_number')]);

        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(fn ($builder) => $builder
                ->where('name', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%"));
        }

        $areas = $query->orderBy('display_order')->orderBy('name')->get();

        $counts = [
            'total' => SeatingArea::query()->count(),
            'active' => SeatingArea::query()->where('is_active', true)->count(),
            'inactive' => SeatingArea::query()->where('is_active', false)->count(),
        ];

        return response()->json([
            'success' => true,
            'data' => $areas->map(fn (SeatingArea $area) => $this->present($area))->values(),
            'meta' => ['counts' => $counts],
        ]);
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
            'image' => self::IMAGE_RULES,
        ]);

        $area = SeatingArea::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'capacity' => $validated['capacity'] ?? 0,
            'is_bookable' => $validated['is_bookable'] ?? true,
            'is_active' => $validated['is_active'] ?? true,
            'display_order' => $validated['display_order'] ?? 0,
        ]);

        if ($request->hasFile('image')) {
            $area->forceFill(['image_path' => $request->file('image')->store('seating-areas', 'public')])->save();
        }

        $this->audit->log($request->user(), 'seating_area.created', 'Seating area created', $area, null, $area->only(['name', 'capacity', 'is_bookable', 'is_active', 'image_path']), $request);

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
            'image' => self::IMAGE_RULES,
        ]);

        $old = $area->only(array_keys($validated));
        $area->update($validated);

        if ($request->hasFile('image')) {
            $previous = $area->image_path;
            $area->forceFill(['image_path' => $request->file('image')->store('seating-areas', 'public')])->save();
            if ($previous && $previous !== $area->image_path) {
                Storage::disk('public')->delete($previous);
            }
        }

        $this->audit->log($request->user(), 'seating_area.updated', 'Seating area updated', $area, $old, $area->only(array_keys($validated)), $request);

        return response()->json(['success' => true, 'message' => 'Seating area updated.', 'data' => $this->present($area->fresh('tables'))]);
    }

    public function destroyImage(Request $request, int $id): JsonResponse
    {
        $area = SeatingArea::find($id);
        if (! $area) {
            return response()->json(['success' => false, 'message' => 'Seating area not found.'], 404);
        }
        if (! $area->image_path) {
            return response()->json(['success' => false, 'message' => 'This seating area has no image.'], 422);
        }

        $removed = $area->image_path;
        $area->forceFill(['image_path' => null])->save();
        Storage::disk('public')->delete($removed);
        $this->audit->log($request->user(), 'seating_area.image.removed', 'Seating area image removed', $area, ['image_path' => $removed], null, $request);

        return response()->json(['success' => true, 'message' => 'Image removed.', 'data' => $this->present($area->fresh('tables'))]);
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

        $name = $area->name;
        $imagePath = $area->image_path;
        $area->delete();
        if ($imagePath) {
            Storage::disk('public')->delete($imagePath);
        }
        $this->audit->log($request->user(), 'seating_area.deleted', 'Seating area deleted', null, ['name' => $name], null, $request);

        return response()->json(['success' => true, 'message' => 'Seating area deleted.']);
    }

    /** Persisted whole-venue configuration used by the public venue booking tab. */
    public function venueSettings(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->settings->venue()]);
    }

    public function updateVenueSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            ReservationSettings::KEY_VENUE_NAME => ['sometimes', 'string', 'max:120'],
            ReservationSettings::KEY_VENUE_DESCRIPTION => ['nullable', 'string', 'max:2000'],
            ReservationSettings::KEY_VENUE_CAPACITY => ['sometimes', 'integer', 'min:0', 'max:5000'],
            ReservationSettings::KEY_VENUE_BOOKING_ENABLED => ['sometimes', 'boolean'],
        ]);

        $old = [];
        $new = [];
        foreach ($validated as $key => $value) {
            $old[$key] = RestaurantSetting::getValue($key);
            RestaurantSetting::setValue($key, is_bool($value) ? ($value ? '1' : '0') : (string) $value, ReservationSettings::GROUP);
            $new[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        }

        if ($request->hasFile('image')) {
            $request->validate(['image' => self::IMAGE_RULES]);
            $previous = RestaurantSetting::getValue(ReservationSettings::KEY_VENUE_IMAGE_PATH);
            $path = $request->file('image')->store('venue', 'public');
            RestaurantSetting::setValue(ReservationSettings::KEY_VENUE_IMAGE_PATH, $path, ReservationSettings::GROUP);
            if ($previous) {
                Storage::disk('public')->delete($previous);
            }
            $old[ReservationSettings::KEY_VENUE_IMAGE_PATH] = $previous;
            $new[ReservationSettings::KEY_VENUE_IMAGE_PATH] = $path;
        }

        $this->audit->log($request->user(), 'venue.settings.updated', 'Whole-venue booking configuration updated', null, $old, $new, $request);

        return response()->json(['success' => true, 'message' => 'Venue configuration saved.', 'data' => $this->settings->venue()]);
    }

    private function present(SeatingArea $area): array
    {
        return [
            'id' => $area->id,
            'name' => $area->name,
            'description' => $area->description,
            'image_url' => $area->imageUrl(),
            'capacity' => $area->capacity,
            'is_bookable' => $area->is_bookable,
            'is_active' => $area->is_active,
            'display_order' => $area->display_order,
            'tables_count' => $area->relationLoaded('tables') ? $area->tables->count() : $area->tables()->count(),
            'tables' => $area->relationLoaded('tables')
                ? $area->tables->map(fn ($table) => [
                    'id' => $table->id,
                    'table_number' => $table->table_number,
                    'display_name' => $table->display_name ?: 'Table '.$table->table_number,
                    'capacity' => $table->capacity,
                    'is_active' => (bool) $table->is_active,
                ])->values()
                : [],
        ];
    }
}
