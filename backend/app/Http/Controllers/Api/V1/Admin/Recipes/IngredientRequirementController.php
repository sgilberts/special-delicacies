<?php

namespace App\Http\Controllers\Api\V1\Admin\Recipes;

use App\Http\Controllers\Concerns\SortsListings;
use App\Http\Controllers\Controller;
use App\Models\IngredientRequirementRun;
use App\Models\StockLocation;
use App\Services\Recipes\IngredientRequirementService;
use App\Services\Recipes\RecipePresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 22 — ingredient requirement runs.
 *
 * A calculation is a read-only projection over confirmed work; it never posts a
 * stock movement (R11/R18).
 */
class IngredientRequirementController extends Controller
{
    use SortsListings;

    public function __construct(
        private readonly IngredientRequirementService $requirements,
        private readonly RecipePresenter $presenter,
    ) {}

    public function catalogue(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'locations' => StockLocation::query()->where('is_active', true)
                    ->orderBy('name')->get(['id', 'code', 'name']),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = IngredientRequirementRun::query()->with('requester:id,name');

        $this->applySort($query, $request, [
            'reference' => 'reference',
            'created_at' => 'created_at',
            'window_from' => 'window_from',
        ], 'id', 'desc');

        $page = $query->paginate(max(1, min($request->integer('per_page', 20), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (IngredientRequirementRun $run) => $this->presenter->requirementRun($run))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $run = IngredientRequirementRun::query()
            ->with([
                'requester:id,name',
                'lines.item.baseUnit',
                'lines.location:id,name',
            ])
            ->findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->presenter->requirementRun($run, true)]);
    }

    public function calculate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'location_id' => ['nullable', 'exists:stock_locations,id'],
        ]);

        $run = $this->requirements->calculate(
            $request->user(),
            $validated['from'] ?? null,
            $validated['to'] ?? null,
            isset($validated['location_id']) ? (int) $validated['location_id'] : null,
        );

        return response()->json([
            'success' => true,
            'message' => 'Ingredient requirements calculated.',
            'data' => $this->presenter->requirementRun($run->load('requester:id,name'), true),
        ], 201);
    }
}
