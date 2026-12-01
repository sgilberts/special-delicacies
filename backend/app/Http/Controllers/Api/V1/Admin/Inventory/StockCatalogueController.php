<?php

namespace App\Http\Controllers\Api\V1\Admin\Inventory;

use App\Http\Controllers\Controller;
use App\Models\StockCategory;
use App\Models\StockItem;
use App\Models\StockLocation;
use App\Models\StockUnit;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Phase 21 — the controlled catalogue: units, categories and locations.
 *
 * A location is deactivated, never hard deleted, once it holds history. Only the
 * approved initial records are seeded; everything else is an explicit
 * administrative action.
 */
class StockCatalogueController extends Controller
{
    public function __construct(private readonly AuditService $audit) {}

    public function units(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => StockUnit::query()->orderBy('dimension')->orderBy('name')->get()->map(fn (StockUnit $unit) => [
                'id' => $unit->id,
                'code' => $unit->code,
                'name' => $unit->name,
                'dimension' => $unit->dimension,
                'factor_to_base' => $unit->factor_to_base,
                'is_active' => $unit->is_active,
            ])->all(),
        ]);
    }

    public function categories(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => StockCategory::query()
                ->withCount('items')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get()
                ->map(fn (StockCategory $category) => [
                    'id' => $category->id,
                    'slug' => $category->slug,
                    'name' => $category->name,
                    'description' => $category->description,
                    'is_active' => $category->is_active,
                    'items_count' => $category->items_count,
                ])->all(),
        ]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $category = StockCategory::create([
            'slug' => Str::slug($validated['name']).'-'.Str::lower(Str::random(4)),
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
            'sort_order' => (int) StockCategory::query()->max('sort_order') + 10,
        ]);

        $this->audit->log($request->user(), 'inventory.category_created', "Created stock category {$category->name}", $category);

        return response()->json(['success' => true, 'message' => 'Stock category created.', 'data' => $category], 201);
    }

    public function updateCategory(Request $request, int $id): JsonResponse
    {
        $category = StockCategory::query()->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $category->fill($validated)->save();
        $this->audit->log($request->user(), 'inventory.category_updated', "Updated stock category {$category->name}", $category);

        return response()->json(['success' => true, 'message' => 'Stock category updated.', 'data' => $category]);
    }

    public function locations(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => StockLocation::query()
                ->withCount(['balances', 'movements'])
                ->orderBy('name')
                ->get()
                ->map(fn (StockLocation $location) => [
                    'id' => $location->id,
                    'code' => $location->code,
                    'name' => $location->name,
                    'description' => $location->description,
                    'is_active' => $location->is_active,
                    'balances_count' => $location->balances_count,
                    'movements_count' => $location->movements_count,
                ])->all(),
        ]);
    }

    public function storeLocation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', 'unique:stock_locations,code'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $location = StockLocation::create([
            'code' => Str::slug($validated['code']),
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        $this->audit->log($request->user(), 'inventory.location_created', "Created stock location {$location->name}", $location);

        return response()->json(['success' => true, 'message' => 'Stock location created.', 'data' => $location], 201);
    }

    public function updateLocation(Request $request, int $id): JsonResponse
    {
        $location = StockLocation::query()->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $location->fill($validated)->save();
        $this->audit->log($request->user(), 'inventory.location_updated', "Updated stock location {$location->name}", $location);

        return response()->json(['success' => true, 'message' => 'Stock location updated.', 'data' => $location]);
    }

    /**
     * Deactivate a location. Historical movements and balances stay intact, which
     * is why this is the only removal path.
     */
    public function deactivateLocation(Request $request, int $id): JsonResponse
    {
        $location = StockLocation::query()->findOrFail($id);

        $location->forceFill(['is_active' => false])->save();
        $this->audit->log($request->user(), 'inventory.location_deactivated', "Deactivated stock location {$location->name}", $location);

        return response()->json(['success' => true, 'message' => 'Stock location deactivated. Its history is preserved.']);
    }

    public function itemsForSelection(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => StockItem::query()
                ->active()
                ->with(['baseUnit:id,code', 'category:id,name'])
                ->orderBy('name')
                ->get()
                ->map(fn (StockItem $item) => [
                    'id' => $item->id,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'base_unit' => $item->baseUnit?->code,
                    'category' => $item->category?->name,
                    'tracks_batches' => $item->tracks_batches,
                    'tracks_expiry' => $item->tracks_expiry,
                ])->all(),
        ]);
    }
}
