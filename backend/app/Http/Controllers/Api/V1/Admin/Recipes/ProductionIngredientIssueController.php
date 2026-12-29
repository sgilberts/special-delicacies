<?php

namespace App\Http\Controllers\Api\V1\Admin\Recipes;

use App\Http\Controllers\Concerns\SortsListings;
use App\Http\Controllers\Controller;
use App\Models\ProductionIngredientIssue;
use App\Models\ProductionJob;
use App\Models\Recipe;
use App\Models\StockBatch;
use App\Models\StockLocation;
use App\Models\StockUnit;
use App\Services\Procurement\DemandPlanningService;
use App\Services\Recipes\ProductionIngredientIssueService;
use App\Services\Recipes\RecipePresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 22 — manual ingredient issues to production jobs (R12/R13). */
class ProductionIngredientIssueController extends Controller
{
    use SortsListings;

    public function __construct(
        private readonly ProductionIngredientIssueService $issues,
        private readonly RecipePresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = ProductionIngredientIssue::query()
            ->with(['job:id,reference,status', 'item.baseUnit', 'location:id,name', 'batch:id,batch_reference', 'unit:id,code', 'movement:id,reference', 'issuer:id,name', 'version:id,version_number']);

        if ($request->filled('production_job_id')) {
            $query->where('production_job_id', $request->integer('production_job_id'));
        }

        $this->applySort($query, $request, [
            'base_quantity' => 'base_quantity',
            'created_at' => 'created_at',
        ], 'id', 'desc');

        $page = $query->paginate(max(1, min($request->integer('per_page', 25), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (ProductionIngredientIssue $issue) => $this->presenter->issue($issue))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** Accepted production jobs and approved recipes for the issue form. */
    public function catalogue(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'jobs' => ProductionJob::query()
                    ->whereIn('status', DemandPlanningService::APPROVED_PRODUCTION_STATUSES)
                    ->with('items:id,production_job_id,item_name,quantity')
                    ->orderByDesc('id')
                    ->limit(100)
                    ->get()
                    ->map(fn (ProductionJob $job) => [
                        'id' => $job->id,
                        'reference' => $job->reference,
                        'status' => $job->status,
                        'source_reference' => $job->source_reference,
                        'fulfilment_date' => $job->fulfilment_date?->toDateString(),
                        'items' => $job->items->map(fn ($item) => [
                            'id' => $item->id,
                            'item_name' => $item->item_name,
                            'quantity' => (int) $item->quantity,
                        ])->all(),
                    ])->all(),
                'recipes' => Recipe::query()
                    ->notArchived()
                    ->whereNotNull('current_version_id')
                    ->with(['currentVersion.ingredients.item.baseUnit', 'currentVersion.ingredients.unit', 'menuItem:id,name'])
                    ->orderBy('name')
                    ->get()
                    ->map(fn (Recipe $recipe) => [
                        'id' => $recipe->id,
                        'reference' => $recipe->reference,
                        'name' => $recipe->name,
                        'menu_item' => $recipe->menuItem?->only(['id', 'name']),
                        'version' => $recipe->currentVersion ? [
                            'id' => $recipe->currentVersion->id,
                            'version_number' => $recipe->currentVersion->version_number,
                            'portion_count' => $recipe->currentVersion->portion_count,
                            'ingredients' => $recipe->currentVersion->ingredients->map(fn ($ingredient) => [
                                'stock_item_id' => $ingredient->stock_item_id,
                                'name' => $ingredient->item?->name,
                                'base_unit' => $ingredient->item?->baseUnit?->code,
                                'base_unit_id' => $ingredient->item?->base_unit_id,
                                'tracks_batches' => (bool) $ingredient->item?->tracks_batches,
                                'quantity' => (string) $ingredient->quantity,
                                'unit' => $ingredient->unit?->code,
                                'unit_id' => $ingredient->unit_id,
                                'base_quantity' => (string) $ingredient->base_quantity,
                            ])->all(),
                        ] : null,
                    ])->all(),
                'locations' => StockLocation::query()->where('is_active', true)
                    ->orderBy('name')->get(['id', 'code', 'name']),
                'units' => StockUnit::query()->where('is_active', true)
                    ->orderBy('dimension')->orderBy('name')->get(['id', 'code', 'name', 'dimension']),
            ],
        ]);
    }

    /** Batches available for one item and location, for the issue form. */
    public function batches(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'stock_item_id' => ['required', 'exists:stock_items,id'],
            'stock_location_id' => ['required', 'exists:stock_locations,id'],
        ]);

        return response()->json([
            'success' => true,
            'data' => StockBatch::query()
                ->where('stock_item_id', $validated['stock_item_id'])
                ->where('stock_location_id', $validated['stock_location_id'])
                ->where('status', StockBatch::STATUS_ACCEPTED)
                ->where('remaining_quantity', '>', 0)
                ->orderBy('expiry_date')
                ->get(['id', 'batch_reference', 'remaining_quantity', 'expiry_date'])
                ->map(fn (StockBatch $batch) => [
                    'id' => $batch->id,
                    'batch_reference' => $batch->batch_reference,
                    'remaining_quantity' => (string) $batch->remaining_quantity,
                    'expiry_date' => $batch->expiry_date?->toDateString(),
                ])->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'production_job_id' => ['required', 'exists:production_jobs,id'],
            'recipe_version_id' => ['required', 'exists:recipe_versions,id'],
            'stock_item_id' => ['required', 'exists:stock_items,id'],
            'stock_location_id' => ['required', 'exists:stock_locations,id'],
            'stock_batch_id' => ['nullable', 'exists:stock_batches,id'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'unit_id' => ['required', 'exists:stock_units,id'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ]);

        $issue = $this->issues->issue($request->user(), $validated);

        return response()->json([
            'success' => true,
            'message' => 'Ingredient issued through the stock ledger.',
            'data' => $this->presenter->issue($issue->load(['job:id,reference,status', 'item.baseUnit', 'location:id,name', 'batch:id,batch_reference', 'unit:id,code', 'movement:id,reference', 'issuer:id,name', 'version:id,version_number'])),
        ], 201);
    }
}
