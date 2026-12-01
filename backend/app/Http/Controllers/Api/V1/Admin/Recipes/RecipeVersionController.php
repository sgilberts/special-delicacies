<?php

namespace App\Http\Controllers\Api\V1\Admin\Recipes;

use App\Http\Controllers\Controller;
use App\Models\Recipe;
use App\Models\RecipeCostSnapshot;
use App\Models\RecipeVersion;
use App\Services\Recipes\RecipePresenter;
use App\Services\Recipes\RecipeVersionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 22 — version editing, the submit/approve/reject workflow and the
 * approval cost snapshot. Approved versions are immutable (R3/R4).
 */
class RecipeVersionController extends Controller
{
    public function __construct(
        private readonly RecipeVersionService $versions,
        private readonly RecipePresenter $presenter,
    ) {}

    public function update(Request $request, int $id): JsonResponse
    {
        $version = RecipeVersion::query()->with('recipe')->findOrFail($id);

        if ($version->recipe->status === Recipe::STATUS_ARCHIVED) {
            return response()->json(['success' => false, 'message' => 'This recipe is archived and cannot be changed.'], 422);
        }

        $validated = $request->validate([
            'yield_quantity' => ['nullable', 'numeric', 'gt:0'],
            'yield_unit_id' => ['nullable', 'exists:stock_units,id'],
            'portion_count' => ['nullable', 'integer', 'min:1'],
            'preparation_minutes' => ['nullable', 'integer', 'min:0'],
            'cooking_minutes' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'contains_allergens' => ['sometimes', 'array'],
            'contains_allergens.*' => ['string', Rule::in(RecipeVersion::ALLERGENS)],
            'allergens_verified' => ['sometimes', 'boolean'],
            'dietary_tags' => ['sometimes', 'array'],
            'dietary_tags.*' => ['string', Rule::in(RecipeVersion::DIETARY_TAGS)],
            'vegetarian_status' => ['sometimes', Rule::in(RecipeVersion::TRI_STATES)],
            'vegan_status' => ['sometimes', Rule::in(RecipeVersion::TRI_STATES)],
            'handling_notes' => ['nullable', 'string', 'max:5000'],
            'ingredients' => ['sometimes', 'array'],
            'ingredients.*.stock_item_id' => ['required_with:ingredients', 'exists:stock_items,id'],
            'ingredients.*.quantity' => ['required_with:ingredients', 'numeric', 'gt:0'],
            'ingredients.*.unit_id' => ['required_with:ingredients', 'exists:stock_units,id'],
            'ingredients.*.preparation_note' => ['nullable', 'string', 'max:500'],
            'ingredients.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'steps' => ['sometimes', 'array'],
            'steps.*.instruction' => ['required_with:steps', 'string', 'max:2000'],
        ]);

        $version = $this->versions->saveDraft($version, $request->user(), $validated);

        return response()->json([
            'success' => true,
            'message' => 'Draft version saved.',
            'data' => $this->presenter->version($version->load($this->relations())),
        ]);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        $version = RecipeVersion::query()->with('recipe')->findOrFail($id);
        $version = $this->versions->submit($version, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Version submitted for approval.',
            'data' => $this->presenter->version($version->load($this->relations())),
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        $version = RecipeVersion::query()->with('recipe')->findOrFail($id);
        $version = $this->versions->approve($version, $request->user(), $validated['note'] ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Version approved. It is now the current version and its estimated cost is frozen.',
            'data' => $this->presenter->version($version->load($this->relations())),
        ]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $version = RecipeVersion::query()->with('recipe')->findOrFail($id);
        $version = $this->versions->reject($version, $request->user(), $validated['reason']);

        return response()->json([
            'success' => true,
            'message' => 'Version rejected and returned to its author.',
            'data' => $this->presenter->version($version->load($this->relations())),
        ]);
    }

    public function cost(int $id): JsonResponse
    {
        $version = RecipeVersion::query()->findOrFail($id);

        $snapshot = RecipeCostSnapshot::query()
            ->where('recipe_version_id', $version->id)
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'success' => true,
            'data' => $snapshot ? $this->presenter->snapshot($snapshot) : null,
        ]);
    }

    private function relations(): array
    {
        return [
            'ingredients.item.baseUnit', 'ingredients.unit', 'steps', 'approvals.actor:id,name', 'yieldUnit:id,code',
            'author:id,name', 'submitter:id,name', 'approver:id,name', 'rejecter:id,name',
        ];
    }
}
