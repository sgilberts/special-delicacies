<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\SchoolMealOrder;
use App\Models\User;
use App\Services\SchoolMealOrderService;
use App\Services\SchoolOrderPresenter;
use App\Services\SchoolProductionService;
use App\Services\SchoolQuotationService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Phase 14 (P14.5–P14.7) — staff school weekly meal workspace and the kitchen
 * production sheet. Internal notes are only returned through these staff
 * endpoints, never the school API.
 */
class SchoolOrderController extends Controller
{
    public function __construct(
        private readonly SchoolMealOrderService $orders,
        private readonly SchoolOrderPresenter $presenter,
        private readonly SchoolQuotationService $quotations,
        private readonly SchoolProductionService $production,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = SchoolMealOrder::query()->with([
            'organisation:id,name,reference,status,type,owner_customer_id', 'weeklyMenu:id,title,week_start,week_end',
            'submitter:id,name', 'approver:id,name', 'order', 'invoice', 'quotation',
            'days.items.dietaryInstructions.student', 'days.items.mealGroup', 'days.items.student',
            'days.deliveryZone', 'days.deliveryLocation', 'events', 'assignedStaff:id,name',
        ]);

        if ($request->filled('organisation_id')) {
            $query->where('organisation_id', (int) $request->query('organisation_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('assigned_staff_id')) {
            $query->where('assigned_staff_id', (int) $request->query('assigned_staff_id'));
        }
        if ($request->filled('service_date')) {
            $query->whereHas('days', fn ($days) => $days->whereDate('service_date', $request->query('service_date')));
        }

        $rows = $query->latest('id')->paginate(max(1, min((int) $request->query('per_page', 20), 100)));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (SchoolMealOrder $order) => $this->presenter->present($order, 'staff'))->values(),
            'meta' => [
                'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(), 'total' => $rows->total(),
            ],
        ]);
    }

    public function show(SchoolMealOrder $schoolOrder): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->presenter->present($schoolOrder, 'staff')]);
    }

    public function staff(): JsonResponse
    {
        $staff = User::query()->where('is_active', true)->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email])
            ->values();

        return response()->json(['success' => true, 'data' => $staff]);
    }

    public function updateInternal(Request $request, SchoolMealOrder $schoolOrder): JsonResponse
    {
        $validator = validator($request->all(), [
            'internal_notes' => ['nullable', 'string', 'max:3000'],
            'assigned_staff_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $updated = $this->orders->updateInternal($request->user(), $schoolOrder, $validator->validated(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'School order updated.', 'data' => $this->presenter->present($updated, 'staff')]);
    }

    /** Update the dispatch status of one actual delivery occurrence. */
    public function updateOccurrence(Request $request, SchoolMealOrder $schoolOrder, int $day): JsonResponse
    {
        $validator = validator($request->all(), [
            'status' => ['required', 'in:'.implode(',', \App\Models\SchoolMealOrderDay::STATUSES)],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $updated = $this->orders->updateOccurrenceStatus($request->user(), $schoolOrder, $day, $validator->validated()['status'], $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Delivery occurrence updated.',
            'data' => $this->presenter->present($schoolOrder->fresh(), 'staff'),
            'occurrence' => ['day_id' => $updated->id, 'status' => $updated->status],
        ]);
    }

    public function issueInvoice(Request $request, SchoolMealOrder $schoolOrder): JsonResponse
    {
        try {
            $invoice = $this->orders->issueInvoice($request->user(), $schoolOrder, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Invoice issued.',
            'data' => $this->presenter->present($schoolOrder->fresh(), 'staff'),
            'invoice' => ['id' => $invoice->id, 'document_number' => $invoice->document_number, 'total' => (string) $invoice->total],
        ], 201);
    }

    public function syncPayment(SchoolMealOrder $schoolOrder): JsonResponse
    {
        $updated = $this->orders->syncPaymentStatus($schoolOrder);

        return response()->json(['success' => true, 'message' => 'Payment status refreshed from verified allocations.', 'data' => $this->presenter->present($updated, 'staff')]);
    }

    /** Optional bespoke quotation: prepare or re-prepare the draft/revision. */
    public function prepareQuotation(Request $request, SchoolMealOrder $schoolOrder): JsonResponse
    {
        $validator = validator($request->all(), [
            'expiry_date' => ['nullable', 'date', 'after_or_equal:today'],
            'terms' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'discount_amount' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'discount_description' => ['nullable', 'string', 'max:200'],
            'lines' => ['nullable', 'array', 'min:1', 'max:100'],
            'lines.*.menu_item_id' => ['nullable', 'integer', 'exists:menu_items,id'],
            'lines.*.description' => ['required_with:lines', 'string', 'max:200'],
            'lines.*.detail' => ['nullable', 'string', 'max:500'],
            'lines.*.quantity' => ['required_with:lines', 'integer', 'min:1', 'max:100000'],
            'lines.*.unit_price' => ['required_with:lines', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $quotation = $this->quotations->prepare($request->user(), $schoolOrder, $validator->validated(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Quotation prepared.',
            'data' => $this->presenter->present($schoolOrder->fresh(), 'staff'),
            'quotation' => ['id' => $quotation->id, 'document_number' => $quotation->document_number, 'status' => $quotation->status, 'revision' => (int) $quotation->school_revision, 'total' => (string) $quotation->total],
        ], 201);
    }

    public function issueQuotation(Request $request, SchoolMealOrder $schoolOrder): JsonResponse
    {
        try {
            $quotation = $this->quotations->issue($request->user(), $schoolOrder, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Quotation issued.',
            'data' => $this->presenter->present($schoolOrder->fresh(), 'staff'),
            'quotation' => ['id' => $quotation->id, 'document_number' => $quotation->document_number, 'status' => $quotation->status, 'total' => (string) $quotation->total],
        ]);
    }

    public function promoteQuotation(Request $request, SchoolMealOrder $schoolOrder): JsonResponse
    {
        try {
            $invoice = $this->quotations->promote($request->user(), $schoolOrder, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Quotation promoted to an invoice.',
            'data' => $this->presenter->present($schoolOrder->fresh(), 'staff'),
            'invoice' => ['id' => $invoice->id, 'document_number' => $invoice->document_number, 'total' => (string) $invoice->total],
        ], 201);
    }

    /**
     * Kitchen production sheet for one service date. Kitchen staff hold only
     * `school_orders.production.view`, so this returns operational data with no
     * financial figures and no student records beyond the dietary snapshot.
     */
    public function production(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'service_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $date = $validator->validated()['service_date'] ?? Carbon::today()->toDateString();

        return response()->json(['success' => true, 'data' => $this->production->forDate($date)]);
    }
}
