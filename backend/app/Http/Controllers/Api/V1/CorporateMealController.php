<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CorporateMealOrder;
use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\WeeklyMenu;
use App\Services\CorporateMealOrderService;
use App\Services\CorporateOrderPresenter;
use App\Services\CorporateQuotationService;
use App\Services\OrganisationAuthorization;
use App\Services\WeeklyMenuPresenter;
use App\Services\WeeklyMenuService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Phase 13 — corporate customer area: weekly menus, weekly meal orders,
 * approval decisions and order history. Every lookup is organisation-scoped;
 * frontend hiding is never the protection.
 */
class CorporateMealController extends Controller
{
    public function __construct(
        private readonly WeeklyMenuService $menus,
        private readonly WeeklyMenuPresenter $menuPresenter,
        private readonly CorporateMealOrderService $orders,
        private readonly CorporateOrderPresenter $orderPresenter,
        private readonly OrganisationAuthorization $authorization,
        private readonly CorporateQuotationService $quotations,
    ) {}

    /** Dashboard: the organisations this representative may act for. */
    public function dashboard(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();

        $memberships = $customer->organisationMemberships()
            ->where('status', OrganisationMembership::STATUS_ACTIVE)
            ->with('organisation')
            ->get()
            ->filter(fn (OrganisationMembership $membership) => $membership->organisation !== null
                && $membership->organisation->type === Organisation::TYPE_CORPORATE);

        $organisations = $memberships->map(function (OrganisationMembership $membership) use ($customer): array {
            $organisation = $membership->organisation;
            $canView = $this->authorization->allows($customer, $organisation, 'weekly_menus.view');
            $canPlace = $this->authorization->allows($customer, $organisation, 'orders.place');
            $canApprove = $this->authorization->allows($customer, $organisation, 'orders.approve');
            $canViewOrders = $this->authorization->allows($customer, $organisation, 'orders.view');

            return [
                'id' => $organisation->id,
                'reference' => $organisation->reference,
                'name' => $organisation->name,
                'type' => $organisation->type,
                'status' => $organisation->status,
                'role' => $membership->role,
                'requires_order_approval' => (bool) $organisation->requires_order_approval,
                'abilities' => [
                    'view_menus' => $canView,
                    'place_orders' => $canPlace,
                    'approve_orders' => $canApprove,
                    'view_orders' => $canViewOrders,
                ],
                'pending_approvals' => $canApprove
                    ? CorporateMealOrder::query()->forOrganisation($organisation->id)
                        ->where('status', CorporateMealOrder::STATUS_PENDING_APPROVAL)
                        ->where('submitted_by_customer_id', '!=', $customer->id)
                        ->count()
                    : 0,
                'open_orders' => $canViewOrders
                    ? CorporateMealOrder::query()->forOrganisation($organisation->id)->whereIn('status', [
                        CorporateMealOrder::STATUS_PENDING_APPROVAL, CorporateMealOrder::STATUS_APPROVED,
                    ])->count()
                    : 0,
            ];
        })->values();

        return response()->json(['success' => true, 'data' => $organisations]);
    }

    public function weeklyMenus(Request $request, Organisation $organisation): JsonResponse
    {
        $menus = $this->menus->availableFor($organisation);

        return response()->json([
            'success' => true,
            'data' => $menus->map(fn (WeeklyMenu $menu) => $this->menuPresenter->present($menu, 'customer'))->values(),
        ]);
    }

    public function weeklyMenu(Request $request, Organisation $organisation, string $weeklyMenu): JsonResponse
    {
        $menu = $this->findMenu($organisation, $weeklyMenu);

        return response()->json(['success' => true, 'data' => $this->menuPresenter->present($menu, 'customer')]);
    }

    public function index(Request $request, Organisation $organisation): JsonResponse
    {
        $query = CorporateMealOrder::query()
            ->forOrganisation($organisation->id)
            ->with(['days.items', 'weeklyMenu:id,title,week_start,week_end', 'organisation:id,name,reference,status,type,owner_customer_id', 'order', 'invoice', 'submitter:id,name', 'approver:id,name', 'events', 'assignedStaff:id,name']);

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
            'data' => $rows->getCollection()->map(fn (CorporateMealOrder $order) => $this->orderPresenter->present($order, 'customer', $request->user()))->values(),
            'meta' => [
                'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(), 'total' => $rows->total(),
            ],
        ]);
    }

    public function store(Request $request, Organisation $organisation): JsonResponse
    {
        $validator = Validator::make($request->all(), CorporateMealOrderService::rules());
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
        $order = $this->findOrder($organisation, $reference);

        try {
            $updated = $this->orders->cancel($request->user(), $order, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Order cancelled.', 'data' => $this->orderPresenter->present($updated, 'customer', $request->user())]);
    }

    /**
     * Optional bespoke quotation: the authorised representative accepts,
     * rejects or requests a revision (decline with a reason).
     */
    public function respondQuotation(Request $request, Organisation $organisation, string $reference): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:accept,decline'],
            'reason' => ['required_if:action,decline', 'nullable', 'string', 'min:3', 'max:500'],
        ]);

        $order = $this->findOrder($organisation, $reference);

        try {
            $quotation = $this->quotations->respond(
                $request->user(), $order, (string) $validated['action'], $validated['reason'] ?? null, $request,
            );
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

    private function findOrder(Organisation $organisation, string $reference): CorporateMealOrder
    {
        $order = CorporateMealOrder::query()
            ->forOrganisation($organisation->id)
            ->where(fn ($query) => $query->where('reference', $reference)->orWhere('id', ctype_digit($reference) ? (int) $reference : 0))
            ->first();

        if (! $order) {
            abort(404, 'Corporate order not found.');
        }

        return $order;
    }
}
