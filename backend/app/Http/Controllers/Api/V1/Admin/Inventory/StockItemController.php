<?php

namespace App\Http\Controllers\Api\V1\Admin\Inventory;

use App\Exceptions\InventoryRuleException;
use App\Http\Controllers\Concerns\SortsListings;
use App\Http\Controllers\Controller;
use App\Models\StockItem;
use App\Models\StockLocation;
use App\Models\StockUnit;
use App\Models\StockUnitConversion;
use App\Services\AuditService;
use App\Services\Inventory\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Phase 21 — stock item administration (S2/S3/S4/S10/S11).
 *
 * Item codes are unique, a menu item is never assumed to be a stock item, and a
 * conversion is only accepted when it is mathematically consistent and not in
 * conflict with the global same-dimension factor.
 */
class StockItemController extends Controller
{
    use SortsListings;

    public function __construct(private readonly AuditService $audit) {}

    public function index(Request $request): JsonResponse
    {
        $query = StockItem::query()
            ->with(['category:id,name', 'baseUnit:id,code,name', 'locationSettings.location:id,name'])
            ->withCount('movements');

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->query('search')).'%';
            $query->where(fn ($inner) => $inner->where('name', 'like', $term)->orWhere('sku', 'like', $term));
        }

        if ($request->filled('category_id')) {
            $query->where('stock_category_id', $request->integer('category_id'));
        }

        if ($request->filled('location_id')) {
            $locationId = $request->integer('location_id');
            $query->whereHas('locationSettings', fn ($setting) => $setting->where('stock_location_id', $locationId)->where('is_active', true));
        }

        if ($request->filled('status')) {
            $query->where('is_active', $request->query('status') === 'active');
        }

        $this->applySort($query, $request, [
            'sku' => 'sku',
            'item' => 'name',
            'minimum' => 'minimum_stock_quantity',
            'status' => 'is_active',
        ], 'name', 'asc');

        $page = $query->paginate(max(1, min($request->integer('per_page', 25), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (StockItem $item) => $this->present($item))->all(),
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
        $validated = $request->validate($this->rules());

        $item = DB::transaction(function () use ($request, $validated): StockItem {
            $item = StockItem::create([
                'sku' => strtoupper(trim($validated['sku'])),
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'stock_category_id' => $validated['stock_category_id'],
                'base_unit_id' => $validated['base_unit_id'],
                'tracks_batches' => $validated['tracks_batches'] ?? false,
                'tracks_expiry' => $validated['tracks_expiry'] ?? false,
                'minimum_stock_quantity' => $validated['minimum_stock_quantity'] ?? null,
                'menu_item_id' => $validated['menu_item_id'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
                'created_by' => $request->user()->id,
            ]);

            $this->syncLocations($item, $validated['locations'] ?? null);
            $this->syncConversions($item, $validated['conversions'] ?? []);

            $this->audit->log($request->user(), 'inventory.item_created', "Created stock item {$item->sku}", $item, null, [
                'sku' => $item->sku,
                'name' => $item->name,
                'base_unit_id' => $item->base_unit_id,
            ]);

            return $item;
        });

        return response()->json([
            'success' => true,
            'message' => 'Stock item created.',
            'data' => $this->present($item->load('category', 'baseUnit', 'locationSettings.location', 'conversions')),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $item = StockItem::query()
            ->with([
                'category:id,name',
                'baseUnit:id,code,name',
                'locationSettings.location:id,name,is_active',
                'conversions.fromUnit:id,code,name',
                'conversions.toUnit:id,code,name',
                'balances.location:id,name',
                'batches' => fn ($query) => $query->orderBy('expiry_date'),
                'movements' => fn ($query) => $query->with(['location:id,name', 'unit:id,code', 'actor:id,name'])->orderByDesc('id')->limit(25),
            ])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->present($item) + [
                'description' => $item->description,
                'notes' => $item->notes,
                'menu_item_id' => $item->menu_item_id,
                'created_at' => $item->created_at?->toIso8601String(),
                'conversions' => $item->conversions->map(fn (StockUnitConversion $conversion) => [
                    'id' => $conversion->id,
                    'from_unit_id' => $conversion->from_unit_id,
                    'from_unit' => $conversion->fromUnit?->code,
                    'to_unit_id' => $conversion->to_unit_id,
                    'to_unit' => $conversion->toUnit?->code,
                    'factor' => (string) $conversion->factor,
                ])->all(),
                'balances' => $item->balances->map(fn ($balance) => [
                    'location' => $balance->location?->name,
                    'batch_id' => $balance->stock_batch_id,
                    'quantity' => (string) $balance->quantity,
                    'last_movement_at' => $balance->last_movement_at?->toIso8601String(),
                ])->all(),
                'batches' => $item->batches->map(fn ($batch) => [
                    'id' => $batch->id,
                    'batch_reference' => $batch->batch_reference,
                    'location_id' => $batch->stock_location_id,
                    'received_quantity' => (string) $batch->received_quantity,
                    'remaining_quantity' => (string) $batch->remaining_quantity,
                    'expiry_date' => $batch->expiry_date?->toDateString(),
                    'received_at' => $batch->received_at?->toDateString(),
                ])->all(),
                'recent_movements' => $item->movements->map(fn ($movement) => [
                    'reference' => $movement->reference,
                    'location' => $movement->location?->name,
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

    public function update(Request $request, int $id): JsonResponse
    {
        $item = StockItem::query()->findOrFail($id);
        $validated = $request->validate($this->rules($item));

        if (isset($validated['base_unit_id']) && (int) $validated['base_unit_id'] !== (int) $item->base_unit_id
            && $item->movements()->exists()) {
            throw new InventoryRuleException(
                'The base unit cannot change once movements exist. Historical movements keep the unit they were posted in.'
            );
        }

        DB::transaction(function () use ($request, $item, $validated): void {
            $old = $item->only(['sku', 'name', 'minimum_stock_quantity', 'tracks_batches', 'tracks_expiry', 'is_active']);

            $item->fill(array_filter([
                'sku' => isset($validated['sku']) ? strtoupper(trim($validated['sku'])) : null,
                'name' => $validated['name'] ?? null,
                'description' => $validated['description'] ?? null,
                'stock_category_id' => $validated['stock_category_id'] ?? null,
                'base_unit_id' => $validated['base_unit_id'] ?? null,
                'tracks_batches' => $validated['tracks_batches'] ?? null,
                'tracks_expiry' => $validated['tracks_expiry'] ?? null,
                'minimum_stock_quantity' => $validated['minimum_stock_quantity'] ?? null,
                'menu_item_id' => $validated['menu_item_id'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'is_active' => $validated['is_active'] ?? null,
            ], fn ($value) => $value !== null))->save();

            if (array_key_exists('locations', $validated)) {
                $this->syncLocations($item, $validated['locations']);
            }

            if (array_key_exists('conversions', $validated)) {
                $item->conversions()->delete();
                $this->syncConversions($item, $validated['conversions'] ?? []);
            }

            $this->audit->log($request->user(), 'inventory.item_updated', "Updated stock item {$item->sku}", $item, $old, $item->only(array_keys($old)));
        });

        return response()->json([
            'success' => true,
            'message' => 'Stock item updated.',
            'data' => $this->present($item->fresh(['category', 'baseUnit', 'locationSettings.location', 'conversions.fromUnit', 'conversions.toUnit'])),
        ]);
    }

    public function toggleStatus(Request $request, int $id): JsonResponse
    {
        $item = StockItem::query()->findOrFail($id);
        $validated = $request->validate(['is_active' => ['required', 'boolean']]);

        $item->forceFill(['is_active' => $validated['is_active']])->save();
        $this->audit->log($request->user(), 'inventory.item_status_changed', "Set stock item {$item->sku} active=".($validated['is_active'] ? 'true' : 'false'), $item);

        return response()->json(['success' => true, 'message' => 'Stock item status updated.', 'data' => $this->present($item->fresh(['category', 'baseUnit', 'locationSettings.location']))]);
    }

    private function rules(?StockItem $item = null): array
    {
        return [
            'sku' => ['required', 'string', 'max:60', Rule::unique('stock_items', 'sku')->ignore($item?->id)],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string'],
            'stock_category_id' => ['required', 'exists:stock_categories,id'],
            'base_unit_id' => ['required', 'exists:stock_units,id'],
            'tracks_batches' => ['sometimes', 'boolean'],
            'tracks_expiry' => ['sometimes', 'boolean'],
            'minimum_stock_quantity' => ['nullable', 'numeric', 'min:0'],
            'menu_item_id' => ['nullable', 'exists:menu_items,id'],
            'notes' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
            'locations' => ['sometimes', 'array'],
            'locations.*.stock_location_id' => ['required_with:locations', 'exists:stock_locations,id'],
            'locations.*.minimum_stock_quantity' => ['nullable', 'numeric', 'min:0'],
            'conversions' => ['sometimes', 'array'],
            'conversions.*.from_unit_id' => ['required_with:conversions', 'exists:stock_units,id'],
            'conversions.*.to_unit_id' => ['required_with:conversions', 'exists:stock_units,id'],
            'conversions.*.factor' => ['required_with:conversions', 'numeric', 'gt:0'],
        ];
    }

    private function syncLocations(StockItem $item, ?array $locations): void
    {
        if ($locations === null) {
            // Default: every active location accepts a new item until an
            // administrator narrows it.
            $locations = StockLocation::query()->where('is_active', true)->get()
                ->map(fn (StockLocation $location) => ['stock_location_id' => $location->id])
                ->all();
        }

        $item->locationSettings()->delete();

        foreach ($locations as $entry) {
            $item->locationSettings()->create([
                'stock_location_id' => $entry['stock_location_id'],
                'minimum_stock_quantity' => $entry['minimum_stock_quantity'] ?? null,
                'is_active' => true,
            ]);
        }
    }

    private function syncConversions(StockItem $item, array $conversions): void
    {
        $seen = [];

        foreach ($conversions as $conversion) {
            $from = StockUnit::query()->find($conversion['from_unit_id']);
            $to = StockUnit::query()->find($conversion['to_unit_id']);

            if (! $from || ! $to) {
                throw new InventoryRuleException('A conversion references a unit that does not exist.');
            }

            if ((int) $from->id === (int) $to->id) {
                throw new InventoryRuleException('A unit cannot be converted to itself.');
            }

            $factor = Decimal::of($conversion['factor']);

            if (Decimal::compare($factor, '0') <= 0) {
                throw new InventoryRuleException('A conversion factor must be greater than zero.');
            }

            $key = $from->id.':'.$to->id;
            if (isset($seen[$key])) {
                throw new InventoryRuleException("Duplicate conversion from {$from->code} to {$to->code}.");
            }
            $seen[$key] = $factor;

            $inverseKey = $to->id.':'.$from->id;
            if (isset($seen[$inverseKey])) {
                $product = Decimal::mul($factor, $seen[$inverseKey], 6);
                if (Decimal::compare($product, '1') !== 0) {
                    throw new InventoryRuleException(
                        "Conflicting conversions between {$from->code} and {$to->code}: the two factors must multiply to 1."
                    );
                }
            }

            // S4: a same-dimension pair already has an exact global factor. An
            // item-specific value that disagrees would be a conflicting rule.
            if ($from->dimension === $to->dimension && $from->factor_to_base !== null && $to->factor_to_base !== null) {
                $global = Decimal::div($from->factor_to_base, $to->factor_to_base, 6);

                if (Decimal::compare(Decimal::div($factor, $global, 6), '1') !== 0) {
                    throw new InventoryRuleException(
                        "The global conversion {$from->code} → {$to->code} is {$global}; a conflicting item-specific factor cannot be added."
                    );
                }
            }

            $item->conversions()->create([
                'from_unit_id' => $from->id,
                'to_unit_id' => $to->id,
                'factor' => Decimal::round($factor, 6),
            ]);
        }
    }

    private function present(StockItem $item): array
    {
        return [
            'id' => $item->id,
            'sku' => $item->sku,
            'name' => $item->name,
            'category_id' => $item->stock_category_id,
            'category' => $item->category?->name,
            'base_unit_id' => $item->base_unit_id,
            'base_unit' => $item->baseUnit?->code,
            'tracks_batches' => $item->tracks_batches,
            'tracks_expiry' => $item->tracks_expiry,
            'minimum_stock_quantity' => $item->minimum_stock_quantity === null ? null : (string) $item->minimum_stock_quantity,
            'is_active' => $item->is_active,
            'movements_count' => $item->movements_count ?? null,
            'locations' => $item->relationLoaded('locationSettings')
                ? $item->locationSettings->map(fn ($setting) => [
                    'stock_location_id' => $setting->stock_location_id,
                    'name' => $setting->location?->name,
                    'minimum_stock_quantity' => $setting->minimum_stock_quantity === null ? null : (string) $setting->minimum_stock_quantity,
                    'is_active' => $setting->is_active,
                ])->all()
                : [],
        ];
    }
}
