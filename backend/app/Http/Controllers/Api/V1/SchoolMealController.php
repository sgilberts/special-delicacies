<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Organisation;
use App\Models\SchoolMealOrder;
use App\Models\WeeklyMenu;
use App\Services\OrganisationAuthorization;
use App\Services\SchoolMealOrderService;
use App\Services\SchoolOrderPresenter;
use App\Services\SchoolQuotationService;
use App\Services\WeeklyMenuPresenter;
use App\Services\WeeklyMenuService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Phase 14 (P14.4/P14.5) — school customer area: weekly menus, meal orders,
 * approval decisions, delivery occurrences and order history.
 *
 * Every lookup is school-scoped. A representative of one school can never read
 * or change another school's menu, order or allocation: the organisation comes
 * from the route and is resolved by EnsureOrganisationPermission, and each
 * query filters on it. Frontend hiding is never the protection.
 */
class SchoolMealController extends Controller
{
    public function __construct(
        private readonly WeeklyMenuService $menus,
        private readonly WeeklyMenuPresenter $menuPresenter,
        private readonly SchoolMealOrderService $orders,
        private readonly SchoolOrderPresenter $orderPresenter,
        private readonly OrganisationAuthorization $authorization,
        private readonly SchoolQuotationService $quotations,
    ) {}

    public function weeklyMenus(Request $request, Organisation $organisation): JsonResponse
    {
        abort_unless($organisation->isSchool(), 404);

        $menus = $this->menus->availableFor($organisation);

        return response()->json([
            'success' => true,
            'data' => $menus->map(fn (WeeklyMenu $menu) => $this->menuPresenter->present($menu, 'customer'))->values(),
        ]);
    }

    public function weeklyMenu(Request $request, Organisation $organisation, string $weeklyMenu): JsonResponse
    {
        abort_unless($organisation->isSchool(), 404);

        $menu = $this->findMenu($organisation, $weeklyMenu);

        return response()->json(['success' => true, 'data' => $this->menuPresenter->present($menu, 'customer')]);
    }

    public function index(Request $request, Organisation $organisation): JsonResponse
    {
        abort_unless($organisation->isSchool(), 404);

        $query = SchoolMealOrder::query()
            ->forOrganisation($organisation->id)
            ->with([
                'days.items.dietaryInstructions.student', 'days.items.mealGroup', 'days.items.student',
                'days.deliveryZone', 'days.deliveryLocation',
                'weeklyMenu:id,title,week_start,week_end', 'organisation:id,name,reference,status,type,owner_customer_id',
                'order', 'invoice', 'submitter:id,name', 'approver:id,name', 'events', 'assignedStaff:id,name',
            ]);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('service_from')) {
            $query->whereHas('days', fn ($days) => $days->whereDate('service_date', '>=', $request->query('service_from')));
        }
        if ($request->filled('service_to')) {
            $query->whereHas('days', fn ($days) => $days->whereDate('service_date', '<=', $request->query('service_to')));
        }

        $rows = $query->latest('id')->paginate(max(1, min((int) $request->query('per_page', 20), 50)));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (SchoolMealOrder $order) => $this->orderPresenter->present($order, 'customer', $request->user()))->values(),
            'meta' => [
                'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(), 'total' => $rows->total(),
            ],
        ]);
    }

    public function store(Request $request, Organisation $organisation): JsonResponse
    {
        abort_unless($organisation->isSchool(), 404);

        $validator = Validator::make($request->all(), SchoolMealOrderService::rules());
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $order = $this->orders->create($request->user(), $organisation->id, $validator->validated(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => $order->isPendingApproval() ? 'Order submitted for approval.' : 'Order submitted.',
            'data' => $this->orderPresenter->present($order, 'customer', $request->user()),
        ], 201);
    }

    public function show(Request $request, Organisation $organisation, string $reference): JsonResponse
    {
        abort_unless($organisation->isSchool(), 404);

        $order = $this->findOrder($organisation, $reference);

        return response()->json(['success' => true, 'data' => $this->orderPresenter->present($order, 'customer', $request->user())]);
    }

    public function approve(Request $request, Organisation $organisation, string $reference): JsonResponse
    {
        return $this->decide($request, $organisation, $reference, 'approve');
    }

    public function reject(Request $request, Organisation $organisation, string $reference): JsonResponse
    {
        return $this->decide($request, $organisation, $reference, 'reject');
    }

    public function cancel(Request $request, Organisation $organisation, string $reference): JsonResponse
    {
        abort_unless($organisation->isSchool(), 404);
        $order = $this->findOrder($organisation, $reference);

        try {
            $updated = $this->orders->cancel($request->user(), $order, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Order cancelled.',
            'data' => $this->orderPresenter->present($updated, 'customer', $request->user()),
        ]);
    }

    /** Authorised representative accepts, declines or requests a revision. */
    public function respondQuotation(Request $request, Organisation $organisation, string $reference): JsonResponse
    {
        abort_unless($organisation->isSchool(), 404);
        $order = $this->findOrder($organisation, $reference);

        $validator = Validator::make($request->all(), [
            'action' => ['required', 'in:accept,decline'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $validated = $validator->validated();

        try {
            $quotation = $this->quotations->respond($request->user(), $order, $validated['action'], $validated['reason'] ?? null, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => $validated['action'] === 'accept' ? 'Quotation accepted.' : 'Quotation rejected.',
            'quotation' => ['id' => $quotation->id, 'document_number' => $quotation->document_number, 'status' => $quotation->status, 'total' => (string) $quotation->total],
            'data' => $this->orderPresenter->present($order->fresh(), 'customer', $request->user()),
        ]);
    }

    private function decide(Request $request, Organisation $organisation, string $reference, string $action): JsonResponse
    {
        abort_unless($organisation->isSchool(), 404);
        $order = $this->findOrder($organisation, $reference);

        try {
            $updated = $action === 'approve'
                ? $this->orders->approve($request->user(), $order, $request)
                : $this->orders->reject($request->user(), $order, (string) $request->input('reason', ''), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => $action === 'approve' ? 'Order approved.' : 'Order rejected.',
            'data' => $this->orderPresenter->present($updated, 'customer', $request->user()),
        ]);
    }

    private function findMenu(Organisation $organisation, string $identifier): WeeklyMenu
    {
        $menu = WeeklyMenu::query()
            ->where(fn ($query) => $query->where('id', ctype_digit($identifier) ? (int) $identifier : 0)->orWhere('reference', $identifier))
            ->first();

        if (! $menu || ! $menu->isAvailableTo($organisation)) {
            abort(404, 'Weekly menu not found.');
        }

        return $menu;
    }

    private function findOrder(Organisation $organisation, string $reference): SchoolMealOrder
    {
        $order = SchoolMealOrder::query()
            ->forOrganisation($organisation->id)
            ->where(fn ($query) => $query->where('reference', $reference)->orWhere('id', ctype_digit($reference) ? (int) $reference : 0))
            ->first();

        if (! $order) {
            abort(404, 'School order not found.');
        }

        return $order;
    }
}
