<?php

namespace App\Http\Controllers\Api\V1\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\FinancialCategory;
use App\Services\Finance\FinancialCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 25 — income and expense category administration.
 *
 * Categories are owner-defined: none are seeded. A category is deactivated
 * rather than deleted, and every change is recorded with the acting user.
 */
class FinancialCategoryController extends Controller
{
    use FinanceResponses;

    public function __construct(private readonly FinancialCategoryService $categories) {}

    public function index(Request $request): JsonResponse
    {
        return $this->paginated($this->categories->list($request->query(), $this->requestedSort($request, FinancialCategoryService::SORTS)), [
            'definitions' => [
                'income_category' => 'A classification for income activity. A category does not reclassify any historical receipt.',
                'expense_category' => 'A classification for expense activity. No expense record exists in Phase 25.',
                'deactivation' => 'Categories are deactivated, never deleted, so historical classification stays readable.',
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_type' => ['required', Rule::in(FinancialCategory::TYPES)],
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]*$/'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->authoriseType($request, (string) $validated['category_type']);

        $category = $this->categories->create($request->user(), $validated);

        return response()->json(['success' => true, 'data' => $category], 201);
    }

    public function show(FinancialCategory $category): JsonResponse
    {
        return $this->ok(['data' => $this->categories->history($category)]);
    }

    public function update(Request $request, FinancialCategory $category): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['sometimes', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]*$/'],
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->authoriseType($request, $category->category_type);

        $updated = $this->categories->update($request->user(), $category, $validated);

        return $this->ok(['data' => $updated]);
    }

    public function setActive(Request $request, FinancialCategory $category): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->authoriseType($request, $category->category_type);

        $updated = $this->categories->setActive(
            $request->user(),
            $category,
            (bool) $validated['is_active'],
            $validated['reason'] ?? null,
        );

        return $this->ok(['data' => $updated]);
    }

    /**
     * Income and expense categories are managed under separate permissions. The
     * route middleware only proves one of the two is held, so the category's own
     * type is checked here — a direct API call cannot cross the boundary.
     */
    private function authoriseType(Request $request, string $type): void
    {
        $slug = $type === FinancialCategory::TYPE_INCOME
            ? 'financials.categories.income.manage'
            : 'financials.categories.expense.manage';

        abort_unless($request->user()->hasPermission($slug), 403, "You do not have permission to manage {$type} categories.");
    }
}
