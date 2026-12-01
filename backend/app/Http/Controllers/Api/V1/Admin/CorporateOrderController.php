<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\CorporateMealOrder;
use App\Models\User;
use App\Services\CorporateMealOrderService;
use App\Services\CorporateOrderPresenter;
use App\Services\CorporateQuotationService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 13 — staff corporate weekly meal workspace. Internal notes are only
 * returned through these staff endpoints, never the customer API.
 */
class CorporateOrderController extends Controller
{
    public function __construct(
        private readonly CorporateMealOrderService $orders,
        private readonly CorporateOrderPresenter $presenter,
        private readonly CorporateQuotationService $quotations,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = CorporateMealOrder::query()->with([
            'organisation:id,name,reference,status,type,owner_customer_id', 'weeklyMenu:id,title,week_start,week_end',
            'submitter:id,name', 'approver:id,name', 'order', 'invoice', 'quotation',
            'days.items', 'events', 'assignedStaff:id,name',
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
        if ($request->filled('service_from')) {
            $query->whereHas('days', fn ($days) => $days->whereDate('service_date', '>=', $request->query('service_from')));
        }
        if ($request->filled('service_to')) {
            $query->whereHas('days', fn ($days) => $days->whereDate('service_date', '<=', $request->query('service_to')));
        }
        if ($request->filled('search')) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $request->query('search')).'%';
            $query->where(function ($search) use ($term): void {
                $search->where('reference', 'like', $term)
                    ->orWhere('contact_name', 'like', $term)
                    ->orWhere('contact_email', 'like', $term)
                    ->orWhereHas('organisation', fn ($organisation) => $organisation->where('name', 'like', $term)->orWhere('reference', 'like', $term));
            });
        }

        $rows = $query->latest('id')->paginate(max(1, min((int) $request->query('per_page', 20), 100)));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (CorporateMealOrder $order) => $this->presenter->present($order, 'staff'))->values(),
            'meta' => [
                'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(), 'total' => $rows->total(),
            ],
        ]);
    }

    public function show(CorporateMealOrder $corporateOrder): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->presenter->present($corporateOrder, 'staff')]);
    }

    public function staff(): JsonResponse
    {
        $staff = User::query()->where('is_active', true)->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email])
            ->values();

        return response()->json(['success' => true, 'data' => $staff]);
    }

    public function updateInternal(Request $request, CorporateMealOrder $corporateOrder): JsonResponse
    {
        $validator = validator($request->all(), [
            'internal_notes' => ['nullable', 'string', 'max:3000'],
            'assigned_staff_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $updated = $this->orders->updateInternal($request->user(), $corporateOrder, $validator->validated(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Corporate order updated.', 'data' => $this->presenter->present($updated, 'staff')]);
    }

    public function issueInvoice(Request $request, CorporateMealOrder $corporateOrder): JsonResponse
    {
        try {
            $invoice = $this->orders->issueInvoice($request->user(), $corporateOrder, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Invoice issued.',
            'data' => $this->presenter->present($corporateOrder->fresh(), 'staff'),
            'invoice' => ['id' => $invoice->id, 'document_number' => $invoice->document_number, 'total' => (string) $invoice->total],
        ], 201);
    }

    public function syncPayment(CorporateMealOrder $corporateOrder): JsonResponse
    {
        $updated = $this->orders->syncPaymentStatus($corporateOrder);

        return response()->json(['success' => true, 'message' => 'Payment status refreshed from verified allocations.', 'data' => $this->presenter->present($updated, 'staff')]);
    }

    /** Optional bespoke quotation: prepare or re-prepare the draft/revision. */
    public function prepareQuotation(Request $request, CorporateMealOrder $corporateOrder): JsonResponse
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
            $quotation = $this->quotations->prepare($request->user(), $corporateOrder, $validator->validated(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Quotation prepared.',
            'data' => $this->presenter->present($corporateOrder->fresh(), 'staff'),
            'quotation' => ['id' => $quotation->id, 'document_number' => $quotation->document_number, 'status' => $quotation->status, 'revision' => (int) $quotation->corporate_revision, 'total' => (string) $quotation->total],
        ], 201);
    }

    public function issueQuotation(Request $request, CorporateMealOrder $corporateOrder): JsonResponse
    {
        try {
            $quotation = $this->quotations->issue($request->user(), $corporateOrder, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Quotation issued.',
            'data' => $this->presenter->present($corporateOrder->fresh(), 'staff'),
            'quotation' => ['id' => $quotation->id, 'document_number' => $quotation->document_number, 'status' => $quotation->status, 'revision' => (int) $quotation->corporate_revision, 'total' => (string) $quotation->total],
        ]);
    }

    public function promoteQuotation(Request $request, CorporateMealOrder $corporateOrder): JsonResponse
    {
        try {
            $invoice = $this->quotations->promote($request->user(), $corporateOrder, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Quotation promoted to an invoice.',
            'data' => $this->presenter->present($corporateOrder->fresh(), 'staff'),
            'invoice' => ['id' => $invoice->id, 'document_number' => $invoice->document_number, 'total' => (string) $invoice->total],
        ], 201);
    }
}
