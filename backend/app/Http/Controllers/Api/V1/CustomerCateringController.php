<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CateringRequest;
use App\Models\Customer;
use App\Models\OrganisationMembership;
use App\Services\CateringClarificationService;
use App\Services\CateringPresenter;
use App\Services\CateringQuotationService;
use App\Services\CateringRequestService;
use App\Services\OrganisationAuthorization;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Phase 12 — customer-facing catering requests, quotation approval and tracking.
 */
class CustomerCateringController extends Controller
{
    public function __construct(
        private readonly CateringRequestService $requests,
        private readonly CateringQuotationService $quotations,
        private readonly CateringPresenter $presenter,
        private readonly OrganisationAuthorization $organisations,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $query = $this->visibleQuery($customer)->with(['items', 'quotation.lines', 'invoice.paymentSchedules', 'order', 'detail', 'organisation:id,name,reference']);
        if ($request->filled('status')) $query->where('status', $request->query('status'));
        if ($request->filled('event_from')) $query->whereDate('event_date', '>=', $request->query('event_from'));
        if ($request->filled('event_to')) $query->whereDate('event_date', '<=', $request->query('event_to'));

        $rows = $query->latest('id')->paginate(max(1, min((int) $request->query('per_page', 20), 50)));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (CateringRequest $catering) => $this->presenter->present($catering, 'customer')),
            'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), CateringRequestService::rules());
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $result = $this->requests->create($validator->validated(), $request->user(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Catering request received.', 'data' => [
            'reference' => $result['request']->reference,
            'status' => $result['request']->status,
        ]], 201);
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        $catering = $this->findVisible($request->user(), $reference);

        return response()->json(['success' => true, 'data' => $this->presenter->present($catering, 'customer')]);
    }

    public function approve(Request $request, string $reference): JsonResponse
    {
        return $this->respond($request, $reference, 'accept');
    }

    public function decline(Request $request, string $reference): JsonResponse
    {
        return $this->respond($request, $reference, 'decline');
    }

    /** The customer's answer to a restaurant clarification. */
    public function reply(Request $request, string $reference): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $catering = $this->findVisible($customer, $reference);
        $validated = $request->validate(['message' => ['required', 'string', 'min:2', 'max:3000']]);

        if (in_array($catering->status, [
            CateringRequest::STATUS_DECLINED,
            CateringRequest::STATUS_CANCELLED,
            CateringRequest::STATUS_COMPLETED,
        ], true)) {
            return response()->json(['success' => false, 'message' => 'This request is closed and can no longer receive replies.'], 409);
        }

        app(CateringClarificationService::class)->postCustomerReply($customer, $catering, $validated['message'], $request);

        return response()->json([
            'success' => true,
            'message' => 'Your reply has been sent to the restaurant.',
            'data' => $this->presenter->present($catering->fresh(), 'customer'),
        ]);
    }

    private function respond(Request $request, string $reference, string $action): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $catering = $this->findVisible($customer, $reference);
        $validated = $request->validate(['comment' => ['nullable', 'string', 'max:1000']]);

        try {
            $updated = $this->quotations->respond($customer, $catering, $action, $validated['comment'] ?? null, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($updated, 'customer')]);
    }

    private function findVisible(Customer $customer, string $reference): CateringRequest
    {
        $catering = $this->visibleQuery($customer)->where('reference', $reference)->first();
        abort_if(! $catering, 404, 'Catering request not found.');

        return $catering;
    }

    private function visibleQuery(Customer $customer)
    {
        $organisationIds = $customer->organisationMemberships()
            ->where('status', OrganisationMembership::STATUS_ACTIVE)
            ->with('organisation')
            ->get()
            ->filter(fn (OrganisationMembership $membership) => $membership->organisation
                && $this->organisations->allows($customer, $membership->organisation, 'orders.view'))
            ->pluck('organisation_id')
            ->all();

        return CateringRequest::query()->where(function ($query) use ($customer, $organisationIds) {
            $query->where('customer_id', $customer->id);
            if ($organisationIds !== []) {
                $query->orWhereIn('organisation_id', $organisationIds);
            }
        });
    }
}
