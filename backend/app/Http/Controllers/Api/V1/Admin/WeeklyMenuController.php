<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\MenuItem;
use App\Models\Organisation;
use App\Models\WeeklyMenu;
use App\Services\WeeklyMenuPresenter;
use App\Services\WeeklyMenuService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Phase 13 — staff management of corporate weekly menus. */
class WeeklyMenuController extends Controller
{
    public function __construct(
        private readonly WeeklyMenuService $menus,
        private readonly WeeklyMenuPresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = WeeklyMenu::query()->with(['items', 'organisations:id,name,reference']);

        if ($request->filled('programme')) {
            $query->where('programme', $request->query('programme'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('week_from')) {
            $query->whereDate('week_end', '>=', $request->query('week_from'));
        }
        if ($request->filled('week_to')) {
            $query->whereDate('week_start', '<=', $request->query('week_to'));
        }
        if ($request->filled('search')) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $request->query('search')).'%';
            $query->where(fn ($search) => $search->where('title', 'like', $term)->orWhere('reference', 'like', $term));
        }

        $rows = $query->latest('week_start')->latest('id')->paginate(max(1, min((int) $request->query('per_page', 20), 100)));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (WeeklyMenu $menu) => $this->presenter->present($menu, 'staff'))->values(),
            'meta' => [
                'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(), 'total' => $rows->total(),
            ],
        ]);
    }

    /** Editor lookups: existing menu items, categories and organisations. */
    public function options(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'categories' => $this->menus->categories(),
                'menu_items' => MenuItem::query()->orderBy('sort_order')->orderBy('name')
                    ->get(['id', 'category_id', 'name', 'description', 'price', 'image_path', 'is_available'])
                    ->map(fn (MenuItem $item) => [
                        'id' => $item->id,
                        'category_id' => $item->category_id,
                        'name' => $item->name,
                        'description' => $item->description,
                        'price' => (string) $item->price,
                        'image_path' => $item->image_path,
                        'is_available' => (bool) $item->is_available,
                    ])->values(),
                'organisations' => Organisation::query()->where('status', Organisation::STATUS_ACTIVE)
                    ->orderBy('name')->get(['id', 'name', 'reference', 'type'])->values(),
                // Phase 14 (P14.4): a school menu targets school accounts.
                'schools' => Organisation::query()->where('status', Organisation::STATUS_ACTIVE)
                    ->where('type', Organisation::TYPE_SCHOOL)
                    ->orderBy('name')->get(['id', 'name', 'reference', 'type'])->values(),
                'programmes' => WeeklyMenu::PROGRAMMES,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), WeeklyMenuService::rules());
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $menu = $this->menus->create($request->user(), $validator->validated(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Weekly menu created.', 'data' => $this->presenter->present($menu, 'staff')], 201);
    }

    public function show(WeeklyMenu $weeklyMenu): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->presenter->present($weeklyMenu, 'staff')]);
    }

    public function update(Request $request, WeeklyMenu $weeklyMenu): JsonResponse
    {
        $validator = Validator::make($request->all(), WeeklyMenuService::rules());
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $menu = $this->menus->update($request->user(), $weeklyMenu, $validator->validated(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Weekly menu updated.', 'data' => $this->presenter->present($menu, 'staff')]);
    }

    public function publish(Request $request, WeeklyMenu $weeklyMenu): JsonResponse
    {
        return $this->transition(fn () => $this->menus->publish($request->user(), $weeklyMenu, $request), 'Weekly menu published.');
    }

    public function unpublish(Request $request, WeeklyMenu $weeklyMenu): JsonResponse
    {
        return $this->transition(fn () => $this->menus->unpublish($request->user(), $weeklyMenu, $request), 'Weekly menu unpublished.');
    }

    public function archive(Request $request, WeeklyMenu $weeklyMenu): JsonResponse
    {
        return $this->transition(fn () => $this->menus->archive($request->user(), $weeklyMenu, $request), 'Weekly menu archived.');
    }

    public function destroy(Request $request, WeeklyMenu $weeklyMenu): JsonResponse
    {
        try {
            $this->menus->delete($request->user(), $weeklyMenu, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Weekly menu deleted.']);
    }

    private function transition(callable $action, string $message): JsonResponse
    {
        try {
            $menu = $action();
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => $message, 'data' => $this->presenter->present($menu, 'staff')]);
    }
}
