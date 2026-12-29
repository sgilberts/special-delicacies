<?php

namespace App\Http\Controllers\Api\V1\Admin\Recipes;

use App\Http\Controllers\Concerns\SortsListings;
use App\Http\Controllers\Controller;
use App\Models\MenuItem;
use App\Models\Recipe;
use App\Models\RecipeCategory;
use App\Models\RecipeCostSnapshot;
use App\Models\RecipeVersion;
use App\Models\StockItem;
use App\Models\StockLocation;
use App\Models\StockUnit;
use App\Services\Recipes\RecipeCostingService;
use App\Services\Recipes\RecipePresenter;
use App\Services\Recipes\RecipeService;
use App\Services\Recipes\RecipeVersionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 22 — the recipe register.
 *
 * Cost figures are only returned to a caller holding `recipes.view_costs`; the
 * dedicated cost endpoints are also gated by route middleware.
 */
class RecipeController extends Controller
{
    use SortsListings;

    public function __construct(
        private readonly RecipeService $recipes,
        private readonly RecipeVersionService $versions,
        private readonly RecipeCostingService $costing,
        private readonly RecipePresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Recipe::query()
            ->with([
                'category:id,name',
                'menuItem:id,name,price',
                'currentVersion' => fn ($relation) => $relation->withCount('ingredients'),
            ])
            ->withCount('versions');

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->query('search')).'%';
            $query->where(fn ($inner) => $inner->where('name', 'like', $term)->orWhere('reference', 'like', $term));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('category_id')) {
            $query->where('recipe_category_id', $request->integer('category_id'));
        }

        if ($request->query('active') === 'true') {
            $query->active();
        }

        if ($request->query('include_archived') !== 'true') {
            $query->notArchived();
        }

        $this->applySort($query, $request, [
            'name' => 'name',
            'status' => 'status',
        ], 'name', 'asc');

        $page = $query->paginate(max(1, min($request->integer('per_page', 25), 100)));
        $showCost = $request->user()->hasPermission('recipes.view_costs');

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (Recipe $recipe) => $this->presenter->recipe($recipe, $showCost))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Everything the recipe screens need, gated on recipe permissions rather
     * than on the inventory or menu modules.
     */
    public function catalogue(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'categories' => RecipeCategory::query()->active()->orderBy('sort_order')->orderBy('name')
                    ->get(['id', 'name']),
                'menu_items' => MenuItem::query()->orderBy('name')->get(['id', 'name', 'price']),
                'stock_items' => StockItem::query()->active()
                    ->with('baseUnit:id,code')
                    ->orderBy('name')
                    ->get()
                    ->map(fn (StockItem $item) => [
                        'id' => $item->id,
                        'sku' => $item->sku,
                        'name' => $item->name,
                        'base_unit' => $item->baseUnit?->code,
                        'tracks_batches' => $item->tracks_batches,
                    ])->all(),
                'units' => StockUnit::query()->where('is_active', true)
                    ->orderBy('dimension')->orderBy('name')
                    ->get(['id', 'code', 'name', 'dimension', 'factor_to_base']),
                'locations' => StockLocation::query()->where('is_active', true)
                    ->orderBy('name')->get(['id', 'code', 'name']),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $recipe = Recipe::query()
            ->with([
                'category:id,name',
                'menuItem:id,name,price',
                'currentVersion' => fn ($relation) => $relation
                    ->with(['ingredients.item.baseUnit', 'ingredients.unit', 'steps', 'approvals.actor:id,name', 'yieldUnit:id,code']),
                'versions' => fn ($relation) => $relation->withCount('ingredients'),
            ])
            ->withCount('versions')
            ->findOrFail($id);

        $showCost = $request->user()->hasPermission('recipes.view_costs');
        $data = $this->presenter->recipe($recipe, $showCost);

        $data['versions'] = $recipe->versions->map(fn (RecipeVersion $version) => [
            'id' => $version->id,
            'version_number' => $version->version_number,
            'status' => $version->status,
            'status_label' => RecipeVersion::STATUS_LABELS[$version->status] ?? $version->status,
            'portion_count' => $version->portion_count,
            'yield_quantity' => $version->yield_quantity === null ? null : (string) $version->yield_quantity,
            'ingredients_count' => $version->ingredients_count,
            'approved_at' => $version->approved_at?->toIso8601String(),
            'rejection_reason' => $version->rejection_reason,
        ])->all();

        $data['current_version'] = $recipe->currentVersion
            ? $this->presenter->version($recipe->currentVersion)
            : null;

        $latest = $recipe->versions->first();
        $data['latest_version'] = $latest
            ? $this->presenter->version($latest->load([
                'ingredients.item.baseUnit', 'ingredients.unit', 'steps', 'approvals.actor:id,name', 'yieldUnit:id,code',
                'author:id,name', 'submitter:id,name', 'approver:id,name', 'rejecter:id,name',
            ]))
            : null;

        if ($showCost) {
            $data['current_cost'] = $this->costing->current($recipe);
            $data['approved_snapshot'] = $this->latestSnapshot($recipe->current_version_id);
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'recipe_category_id' => ['required', 'exists:recipe_categories,id'],
            'menu_item_id' => ['nullable', 'exists:menu_items,id'],
            'description' => ['nullable', 'string', 'max:5000'],
        ]);

        $recipe = $this->recipes->create($request->user(), $validated);

        return response()->json([
            'success' => true,
            'message' => 'Recipe created with draft version v1.',
            'data' => $this->presenter->recipe(
                $recipe->load('category', 'menuItem', 'currentVersion'),
                $request->user()->hasPermission('recipes.view_costs')
            ),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $recipe = Recipe::query()->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'recipe_category_id' => ['sometimes', 'exists:recipe_categories,id'],
            'menu_item_id' => ['nullable', 'exists:menu_items,id'],
            'description' => ['nullable', 'string', 'max:5000'],
        ]);

        $recipe = $this->recipes->update($recipe, $request->user(), $validated);

        return response()->json([
            'success' => true,
            'message' => 'Recipe updated.',
            'data' => $this->presenter->recipe(
                $recipe->load('category', 'menuItem', 'currentVersion'),
                $request->user()->hasPermission('recipes.view_costs')
            ),
        ]);
    }

    public function archive(Request $request, int $id): JsonResponse
    {
        $recipe = Recipe::query()->findOrFail($id);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $recipe = $this->recipes->archive($recipe, $request->user(), $validated['reason'] ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Recipe archived. Its history remains readable.',
            'data' => $this->presenter->recipe($recipe->load('category', 'menuItem', 'currentVersion'), false),
        ]);
    }

    public function openVersion(Request $request, int $id): JsonResponse
    {
        $recipe = Recipe::query()->findOrFail($id);
        $version = $this->versions->editableVersion($recipe, $request->user());

        return response()->json([
            'success' => true,
            'message' => "Version v{$version->version_number} is open for editing.",
            'data' => $this->presenter->version($version->load([
                'ingredients.item.baseUnit', 'ingredients.unit', 'steps', 'approvals.actor:id,name', 'yieldUnit:id,code',
                'author:id,name', 'submitter:id,name', 'approver:id,name', 'rejecter:id,name',
            ])),
        ], 201);
    }

    public function currentCost(int $id): JsonResponse
    {
        $recipe = Recipe::query()->with('currentVersion')->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => [
                'estimate' => $this->costing->current($recipe),
                'approved_snapshot' => $this->latestSnapshot($recipe->current_version_id),
            ],
        ]);
    }

    public function recalculateCost(Request $request, int $id): JsonResponse
    {
        $recipe = Recipe::query()->with(['currentVersion', 'versions'])->findOrFail($id);
        $version = $recipe->currentVersion ?? $recipe->versions->first();

        if (! $version) {
            return response()->json(['success' => false, 'message' => 'This recipe has no version to cost.'], 422);
        }

        $snapshot = $this->costing->snapshot($version, $request->user(), RecipeCostSnapshot::REASON_RECALCULATION);

        return response()->json([
            'success' => true,
            'message' => 'Estimated cost recalculated.',
            'data' => $this->presenter->snapshot($snapshot),
        ]);
    }

    private function latestSnapshot(?int $versionId): ?array
    {
        if ($versionId === null) {
            return null;
        }

        $snapshot = RecipeCostSnapshot::query()
            ->where('recipe_version_id', $versionId)
            ->orderByDesc('id')
            ->first();

        return $snapshot ? $this->presenter->snapshot($snapshot) : null;
    }
}
