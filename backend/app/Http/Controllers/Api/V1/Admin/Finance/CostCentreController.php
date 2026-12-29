<?php

namespace App\Http\Controllers\Api\V1\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\CostCentre;
use App\Services\Finance\CostCentreService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 25 — cost-centre registry.
 *
 * No cost centre is seeded and no transaction is attributed to one. The
 * structure is the owner's decision (D25-12).
 */
class CostCentreController extends Controller
{
    use FinanceResponses;

    public function __construct(private readonly CostCentreService $centres) {}

    public function index(Request $request): JsonResponse
    {
        return $this->paginated($this->centres->list($request->query(), $this->requestedSort($request, CostCentreService::SORTS)), [
            'definitions' => [
                'cost_centre' => 'A configurable unit for attributing financial activity. Phase 25 records the structure only.',
                'attribution' => 'No income or expense is attributed to a cost centre yet: that needs an approved attribution rule (D25-12).',
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]*$/'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $centre = $this->centres->create($request->user(), $validated);

        return response()->json(['success' => true, 'data' => $centre], 201);
    }

    public function show(CostCentre $costCentre): JsonResponse
    {
        return $this->ok(['data' => $this->centres->history($costCentre)]);
    }

    public function update(Request $request, CostCentre $costCentre): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['sometimes', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]*$/'],
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->ok(['data' => $this->centres->update($request->user(), $costCentre, $validated)]);
    }

    public function setActive(Request $request, CostCentre $costCentre): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->ok(['data' => $this->centres->setActive(
            $request->user(),
            $costCentre,
            (bool) $validated['is_active'],
            $validated['reason'] ?? null,
        )]);
    }
}
