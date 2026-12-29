<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Concerns\SortsListings;
use App\Http\Controllers\Controller;
use App\Models\CateringOrderDetail;
use App\Models\CateringRequest;
use App\Models\CommercialDocument;
use App\Models\User;
use App\Services\CateringClarificationService;
use App\Services\CateringFulfilmentService;
use App\Services\CateringOrderService;
use App\Services\CateringPresenter;
use App\Services\CateringQuotationService;
use App\Services\CateringRequestService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Phase 12 — staff catering request management, quotation workflow, order
 * confirmation, production planning, fulfilment and reporting.
 */
class CateringController extends Controller
{
    use SortsListings;

    public function __construct(
        private readonly CateringRequestService $requests,
        private readonly CateringQuotationService $quotations,
        private readonly CateringOrderService $orders,
        private readonly CateringFulfilmentService $fulfilment,
        private readonly CateringPresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = CateringRequest::query()->with(['items', 'quotation', 'invoice', 'order', 'detail', 'customer:id,name', 'organisation:id,name,reference', 'assignedStaff:id,name']);

        if ($request->filled('status')) $query->where('status', $request->query('status'));
        if ($request->filled('request_type')) $query->where('request_type', $request->query('request_type'));
        if ($request->filled('assigned_staff_id')) $query->where('assigned_staff_id', $request->query('assigned_staff_id'));
        if ($request->filled('event_from')) $query->whereDate('event_date', '>=', $request->query('event_from'));
        if ($request->filled('event_to')) $query->whereDate('event_date', '<=', $request->query('event_to'));
        if ($request->filled('search')) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $request->query('search')).'%';
            $query->where(function ($search) use ($term) {
                $search->where('reference', 'like', $term)
                    ->orWhere('event_name', 'like', $term)
                    ->orWhere('contact_name', 'like', $term)
                    ->orWhere('contact_email', 'like', $term)
                    ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', $term)->orWhere('email', 'like', $term))
                    ->orWhereHas('organisation', fn ($organisation) => $organisation->where('name', 'like', $term)->orWhere('reference', 'like', $term));
            });
        }

        $this->applySort($query, $request, [
            'reference' => 'reference',
            'contact' => 'contact_name',
            'schedule' => 'event_date',
            'request_type' => 'request_type',
            'status' => 'status',
        ], 'id');

        $rows = $query->paginate(max(1, min((int) $request->query('per_page', 20), 100)));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (CateringRequest $catering) => $this->presenter->present($catering, 'staff')),
            'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()],
        ]);
    }

    public function show(CateringRequest $cateringRequest): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->presenter->present($cateringRequest, 'staff')]);
    }

    public function staff(): JsonResponse
    {
        $staff = User::query()->where('is_active', true)->with('roles:id,name,slug')->orderBy('name')->get(['id', 'name', 'email'])
            ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'roles' => $user->roles->pluck('name')->values()]);

        return response()->json(['success' => true, 'data' => $staff]);
    }

    public function review(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        return $this->transition($request, $cateringRequest, 'review');
    }

    public function clarify(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        return $this->transition($request, $cateringRequest, 'clarify');
    }

    /** A further staff message in the clarification conversation. */
    public function clarificationReply(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        $validated = $request->validate(['message' => ['required', 'string', 'min:2', 'max:3000']]);

        try {
            app(CateringClarificationService::class)->postStaffMessage(
                $request->user(),
                $cateringRequest,
                $validated['message'],
                $request,
            );
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($cateringRequest->fresh(), 'staff')]);
    }

    public function decline(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        return $this->transition($request, $cateringRequest, 'decline');
    }

    public function internal(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        $validated = $request->validate([
            'internal_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'assigned_staff_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
        ]);
        try {
            $updated = $this->requests->updateInternal($request->user(), $cateringRequest, $validated, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($updated, 'staff')]);
    }

    public function linkCustomer(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        $validated = $request->validate(['email' => ['required', 'email', 'max:255']]);
        try {
            $updated = $this->requests->linkCustomer($request->user(), $cateringRequest, $validated['email'], $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($updated, 'staff')]);
    }

    public function prepareQuotation(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'expiry_date' => ['nullable', 'date', 'after_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'internal_notes' => ['nullable', 'string', 'max:5000'],
            'terms' => ['nullable', 'string', 'max:5000'],
            'discount_amount' => ['nullable', 'numeric', 'min:0', 'max:1000000000', 'decimal:0,2'],
            'discount_description' => ['nullable', 'string', 'max:255'],
            'lines' => ['nullable', 'array', 'max:80'],
            'lines.*.menu_item_id' => ['nullable', 'integer', 'exists:menu_items,id'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.detail' => ['nullable', 'string', 'max:1000'],
            'lines.*.quantity' => ['required_with:lines', 'numeric', 'gt:0', 'max:100000'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:1000000000', 'decimal:0,2'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $document = $this->quotations->prepare($request->user(), $cateringRequest, $validator->validated(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($cateringRequest->fresh(), 'staff'), 'document' => $document->document_number], 201);
    }

    public function issueQuotation(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        try {
            $this->quotations->issue($request->user(), $cateringRequest, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($cateringRequest->fresh(), 'staff')]);
    }

    public function issueInvoice(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        try {
            $this->quotations->issueInvoice($request->user(), $cateringRequest, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($cateringRequest->fresh(), 'staff')]);
    }

    public function updateSchedule(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'schedules' => ['required', 'array', 'min:1', 'max:24'],
            'schedules.*.kind' => ['nullable', 'in:deposit,instalment,balance'],
            'schedules.*.due_date' => ['nullable', 'date_format:Y-m-d'],
            'schedules.*.amount' => ['nullable', 'numeric', 'min:0', 'max:1000000000', 'decimal:0,2'],
            'schedules.*.percentage' => ['nullable', 'numeric', 'gt:0', 'max:100', 'decimal:0,4'],
            'schedules.*.notes' => ['nullable', 'string', 'max:255'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $summary = $this->quotations->schedule($request->user(), $cateringRequest, $validator->validated()['schedules'], $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $summary]);
    }

    public function readiness(CateringRequest $cateringRequest): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->orders->readiness($cateringRequest)]);
    }

    public function confirm(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        try {
            $order = $this->orders->confirm($request->user(), $cateringRequest, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Catering order confirmed.', 'data' => [
            'order_number' => $order->order_number,
            'status' => $order->status,
            'request' => $this->presenter->present($cateringRequest->fresh(), 'staff'),
        ]]);
    }

    public function cancel(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        try {
            $updated = $this->fulfilment->cancel($request->user(), $cateringRequest, $validated['reason'], $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($updated, 'staff')]);
    }

    public function production(Request $request): JsonResponse
    {
        $query = CateringRequest::query()
            ->with(['items', 'detail', 'customer:id,name', 'organisation:id,name,reference', 'assignedStaff:id,name'])
            ->whereNotNull('order_id')
            ->whereIn('status', [CateringRequest::STATUS_CONFIRMED, CateringRequest::STATUS_IN_PROGRESS]);

        if ($request->filled('stage')) {
            $stage = (string) $request->query('stage');
            $query->whereHas('detail', fn ($detail) => $detail->where('stage', $stage));
        }
        if ($request->filled('event_from')) $query->whereDate('event_date', '>=', $request->query('event_from'));
        if ($request->filled('event_to')) $query->whereDate('event_date', '<=', $request->query('event_to'));

        $rows = $query->orderBy('event_date')->orderBy('service_time')->paginate(max(1, min((int) $request->query('per_page', 30), 100)));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (CateringRequest $catering) => [
                'reference' => $catering->reference,
                'id' => $catering->id,
                'event_name' => $catering->event_name,
                'event_date' => $catering->event_date?->toDateString(),
                'service_time' => $catering->service_time,
                'guest_count' => $catering->guest_count,
                'fulfilment_method' => $catering->fulfilment_method,
                'venue_name' => $catering->venue_name,
                'venue_address' => $catering->venue_address,
                'status' => $catering->status,
                'customer' => $catering->customer?->name,
                'organisation' => $catering->organisation?->name,
                'assigned_staff' => $catering->assignedStaff?->name,
                'items' => $catering->items->map(fn ($item) => [
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'notes' => $item->notes,
                    'special_instructions' => $item->special_instructions,
                ])->values(),
                'stage' => $catering->detail?->stage,
                'prep_notes' => $catering->detail?->prep_notes,
                'dispatch_notes' => $catering->detail?->dispatch_notes,
                'next_stages' => $catering->detail ? (CateringOrderDetail::TRANSITIONS[$catering->detail->stage] ?? []) : [],
            ])->values(),
            'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()],
        ]);
    }

    public function updatePlanning(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        $validated = $request->validate([
            'prep_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'assigned_staff_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'dispatch_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        try {
            $this->fulfilment->updatePlanning($request->user(), $cateringRequest, $validated, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($cateringRequest->fresh(), 'staff')]);
    }

    public function advance(Request $request, CateringRequest $cateringRequest): JsonResponse
    {
        $validated = $request->validate([
            'stage' => ['required', Rule::in(array_keys(CateringOrderDetail::TRANSITIONS))],
            'dispatch_notes' => ['nullable', 'string', 'max:2000'],
        ]);
        try {
            $detail = $this->fulfilment->advance($request->user(), $cateringRequest, $validated['stage'], $validated, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($cateringRequest->fresh(), 'staff'), 'stage' => $detail->stage]);
    }

    public function summary(): JsonResponse
    {
        $counts = CateringRequest::query()
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $invoiceIds = CommercialDocument::query()
            ->whereNotNull('catering_request_id')
            ->where('document_type', CommercialDocument::TYPE_INVOICE)
            ->pluck('id');

        $allocated = (float) DB::table('payment_allocations as pa')
            ->leftJoin('payment_allocation_reversals as pr', 'pr.payment_allocation_id', '=', 'pa.id')
            ->whereIn('pa.commercial_document_id', $invoiceIds)
            ->whereNull('pr.id')
            ->sum('pa.amount');
        $creditApplied = (float) DB::table('customer_credit_ledger_entries')
            ->whereIn('commercial_document_id', $invoiceIds)
            ->where('entry_type', 'application')
            ->sum('amount');

        return response()->json(['success' => true, 'data' => [
            'counts' => [
                'new_enquiries' => (int) ($counts[CateringRequest::STATUS_RECEIVED] ?? 0),
                'awaiting_review' => (int) ($counts[CateringRequest::STATUS_UNDER_REVIEW] ?? 0),
                'awaiting_clarification' => (int) ($counts[CateringRequest::STATUS_AWAITING_CLARIFICATION] ?? 0),
                'quotations_awaiting_approval' => (int) ($counts[CateringRequest::STATUS_QUOTATION_ISSUED] ?? 0),
                'approved_awaiting_payment' => (int) ($counts[CateringRequest::STATUS_AWAITING_PAYMENT] ?? 0),
                'confirmed_orders' => (int) ($counts[CateringRequest::STATUS_CONFIRMED] ?? 0),
                'in_progress' => (int) ($counts[CateringRequest::STATUS_IN_PROGRESS] ?? 0),
                'completed' => (int) ($counts[CateringRequest::STATUS_COMPLETED] ?? 0),
                'declined' => (int) ($counts[CateringRequest::STATUS_DECLINED] ?? 0),
                'cancelled' => (int) ($counts[CateringRequest::STATUS_CANCELLED] ?? 0),
            ],
            'upcoming_events' => CateringRequest::query()
                ->with(['customer:id,name', 'organisation:id,name'])
                ->open()
                ->whereDate('event_date', '>=', today())
                ->orderBy('event_date')
                ->limit(10)
                ->get()
                ->map(fn (CateringRequest $catering) => [
                    'reference' => $catering->reference,
                    'event_name' => $catering->event_name,
                    'event_date' => $catering->event_date?->toDateString(),
                    'service_time' => $catering->service_time,
                    'guest_count' => $catering->guest_count,
                    'status' => $catering->status,
                    'customer' => $catering->customer?->name ?? $catering->organisation?->name,
                ])->values(),
            'production_queue' => CateringRequest::query()
                ->with('detail')
                ->whereNotNull('order_id')
                ->whereIn('status', [CateringRequest::STATUS_CONFIRMED, CateringRequest::STATUS_IN_PROGRESS])
                ->orderBy('event_date')
                ->limit(20)
                ->get()
                ->map(fn (CateringRequest $catering) => [
                    'reference' => $catering->reference,
                    'event_name' => $catering->event_name,
                    'event_date' => $catering->event_date?->toDateString(),
                    'stage' => $catering->detail?->stage,
                ])->values(),
            'verified_settled_amount' => number_format($allocated + $creditApplied, 2, '.', ''),
            'currency' => 'GHS',
        ]]);
    }

    private function transition(Request $request, CateringRequest $cateringRequest, string $action): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        try {
            $updated = $this->requests->transition($request->user(), $cateringRequest, $action, $validated, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($updated, 'staff')]);
    }
}
