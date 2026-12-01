<?php

namespace App\Http\Controllers\Api\V1\Admin\Contracts;

use App\Http\Controllers\Controller;
use App\Models\ServiceContract;
use App\Models\ServiceContractAmendment;
use App\Services\Contracts\ServiceContractService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 26 — contract register, lifecycle and amendments.
 *
 * Route middleware proves the caller holds the relevant permission; the service
 * enforces the lifecycle and approval rules that middleware cannot express.
 */
class ServiceContractController extends Controller
{
    use ContractResponses;

    public function __construct(private readonly ServiceContractService $contracts) {}

    public function index(Request $request): JsonResponse
    {
        $this->authoriseView($request);

        return $this->paginated($this->contracts->list($request->query()), [
            'definitions' => [
                'contract_value' => 'The agreed contract value recorded on the agreement, where one was stated. It is not derived from invoices.',
                'next_scheduled_service' => 'The earliest future service occurrence that has not been cancelled or missed.',
                'billing' => 'Billing frequency is recorded on the contract. Phase 26 does not raise invoices automatically; they are issued through the existing commercial-document workflow.',
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());

        $contract = $this->contracts->create($request->user(), $validated);

        return response()->json([
            'success' => true,
            'data' => $this->contracts->presentRow($contract),
        ], 201);
    }

    /** Active organisations a contract can be created for. */
    public function organisations(): JsonResponse
    {
        return $this->ok([
            'data' => \App\Models\Organisation::query()
                ->where('status', \App\Models\Organisation::STATUS_ACTIVE)
                ->orderBy('name')
                ->get(['id', 'reference', 'name', 'type'])
                ->map(fn ($organisation): array => [
                    'id' => $organisation->id,
                    'reference' => $organisation->reference,
                    'name' => $organisation->name,
                    'type' => $organisation->type,
                ])->values(),
        ]);
    }

    public function show(Request $request, ServiceContract $contract): JsonResponse
    {
        $this->authoriseView($request);

        return $this->ok([
            'data' => $this->contracts->detail(
                $contract,
                $request->user()->hasPermission('financials.receivables.view'),
            ),
        ]);
    }

    public function update(Request $request, ServiceContract $contract): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:160'],
            'contract_type' => ['sometimes', Rule::in(ServiceContract::TYPES)],
            'start_date' => ['sometimes', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date'],
            'billing_frequency' => ['sometimes', Rule::in(ServiceContract::BILLING_FREQUENCIES)],
            'price_basis' => ['sometimes', Rule::in(ServiceContract::PRICE_BASES)],
            'currency' => ['sometimes', 'string', 'size:3'],
            'contract_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999999'],
            'payment_terms_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
            'payment_terms' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'service_scope' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'dietary_requirements' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'service_level_commitments' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'auto_renew' => ['sometimes', 'boolean'],
            'renewal_notice_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:180'],
            'primary_contact_name' => ['sometimes', 'string', 'max:120'],
            'primary_contact_phone' => ['sometimes', 'string', 'max:30'],
            'primary_contact_email' => ['sometimes', 'nullable', 'email', 'max:180'],
            'locations' => ['sometimes', 'array', 'max:20'],
            'locations.*.label' => ['required_with:locations', 'string', 'max:120'],
            'locations.*.address' => ['nullable', 'string', 'max:500'],
            'locations.*.contact_name' => ['nullable', 'string', 'max:120'],
            'locations.*.contact_phone' => ['nullable', 'string', 'max:30'],
            'locations.*.delivery_zone_id' => ['nullable', 'integer', 'exists:delivery_zones,id'],
            'locations.*.school_delivery_location_id' => ['nullable', 'integer', 'exists:school_delivery_locations,id'],
            'locations.*.is_primary' => ['sometimes', 'boolean'],
        ]);

        $updated = $this->contracts->update($request->user(), $contract, $validated);

        return $this->ok(['data' => $this->contracts->presentRow($updated)]);
    }

    public function submit(Request $request, ServiceContract $contract): JsonResponse
    {
        $updated = $this->contracts->transition($request->user(), $contract, ServiceContract::STATUS_SUBMITTED);

        return $this->ok(['data' => $this->contracts->presentRow($updated)]);
    }

    public function approve(Request $request, ServiceContract $contract): JsonResponse
    {
        $updated = $this->contracts->transition($request->user(), $contract, ServiceContract::STATUS_APPROVED);

        return $this->ok(['data' => $this->contracts->presentRow($updated)]);
    }

    public function activate(Request $request, ServiceContract $contract): JsonResponse
    {
        $updated = $this->contracts->transition($request->user(), $contract, ServiceContract::STATUS_ACTIVE);

        return $this->ok(['data' => $this->contracts->presentRow($updated)]);
    }

    public function suspend(Request $request, ServiceContract $contract): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $updated = $this->contracts->transition($request->user(), $contract, ServiceContract::STATUS_SUSPENDED, $validated);

        return $this->ok(['data' => $this->contracts->presentRow($updated)]);
    }

    public function resume(Request $request, ServiceContract $contract): JsonResponse
    {
        $updated = $this->contracts->transition($request->user(), $contract, ServiceContract::STATUS_ACTIVE);

        return $this->ok(['data' => $this->contracts->presentRow($updated)]);
    }

    public function expire(Request $request, ServiceContract $contract): JsonResponse
    {
        $updated = $this->contracts->transition($request->user(), $contract, ServiceContract::STATUS_EXPIRED);

        return $this->ok(['data' => $this->contracts->presentRow($updated)]);
    }

    public function terminate(Request $request, ServiceContract $contract): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $updated = $this->contracts->transition($request->user(), $contract, ServiceContract::STATUS_TERMINATED, $validated);

        return $this->ok(['data' => $this->contracts->presentRow($updated)]);
    }

    public function renew(Request $request, ServiceContract $contract): JsonResponse
    {
        $validated = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'contract_value' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
        ]);

        $renewal = $this->contracts->renew($request->user(), $contract, $validated);

        return response()->json([
            'success' => true,
            'data' => $this->contracts->presentRow($renewal),
        ], 201);
    }

    public function storeAmendment(Request $request, ServiceContract $contract): JsonResponse
    {
        $validated = $request->validate([
            'summary' => ['required', 'string', 'max:255'],
            'effective_date' => ['required', 'date'],
            'changes' => ['required', 'array'],
            'changes.title' => ['sometimes', 'string', 'max:160'],
            'changes.end_date' => ['sometimes', 'nullable', 'date'],
            'changes.payment_terms_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
            'changes.payment_terms' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'changes.contract_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999999'],
            'changes.service_scope' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'changes.dietary_requirements' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'changes.service_level_commitments' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'changes.billing_frequency' => ['sometimes', Rule::in(ServiceContract::BILLING_FREQUENCIES)],
            'changes.plans' => ['sometimes', 'array', 'max:20'],
            'changes.plans.*.plan_id' => ['required_with:changes.plans', 'integer'],
            'changes.plans.*.unit_price' => ['sometimes', 'numeric', 'min:0', 'max:999999'],
            'changes.plans.*.default_quantity' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'changes.plans.*.min_quantity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'changes.plans.*.max_quantity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'changes.plans.*.service_days' => ['sometimes', 'array'],
            'changes.plans.*.menu_name' => ['sometimes', 'string', 'max:160'],
            'changes.plans.*.dietary_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $amendment = $this->contracts->proposeAmendment($request->user(), $contract, $validated);

        return response()->json([
            'success' => true,
            'data' => $this->presentAmendment($amendment),
        ], 201);
    }

    public function approveAmendment(Request $request, ServiceContract $contract, ServiceContractAmendment $amendment): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $decided = $this->contracts->decideAmendment($request->user(), $contract, $amendment, true, $validated['reason'] ?? null);

        return $this->ok(['data' => $this->presentAmendment($decided)]);
    }

    public function rejectAmendment(Request $request, ServiceContract $contract, ServiceContractAmendment $amendment): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $decided = $this->contracts->decideAmendment($request->user(), $contract, $amendment, false, $validated['reason']);

        return $this->ok(['data' => $this->presentAmendment($decided)]);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:160'],
            'contract_type' => ['required', Rule::in(ServiceContract::TYPES)],
            'organisation_id' => ['required', 'integer', 'exists:organisations,id'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'billing_frequency' => ['nullable', Rule::in(ServiceContract::BILLING_FREQUENCIES)],
            'price_basis' => ['nullable', Rule::in(ServiceContract::PRICE_BASES)],
            'currency' => ['nullable', 'string', 'size:3'],
            'contract_value' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'payment_terms' => ['nullable', 'string', 'max:2000'],
            'description' => ['nullable', 'string', 'max:2000'],
            'service_scope' => ['nullable', 'string', 'max:2000'],
            'dietary_requirements' => ['nullable', 'string', 'max:2000'],
            'service_level_commitments' => ['nullable', 'string', 'max:2000'],
            'auto_renew' => ['sometimes', 'boolean'],
            'renewal_notice_days' => ['nullable', 'integer', 'min:0', 'max:180'],
            'primary_contact_name' => ['required', 'string', 'max:120'],
            'primary_contact_phone' => ['required', 'string', 'max:30'],
            'primary_contact_email' => ['nullable', 'email', 'max:180'],
            'locations' => ['nullable', 'array', 'max:20'],
            'locations.*.label' => ['required_with:locations', 'string', 'max:120'],
            'locations.*.address' => ['nullable', 'string', 'max:500'],
            'locations.*.contact_name' => ['nullable', 'string', 'max:120'],
            'locations.*.contact_phone' => ['nullable', 'string', 'max:30'],
            'locations.*.delivery_zone_id' => ['nullable', 'integer', 'exists:delivery_zones,id'],
            'locations.*.school_delivery_location_id' => ['nullable', 'integer', 'exists:school_delivery_locations,id'],
            'locations.*.is_primary' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function presentAmendment(ServiceContractAmendment $amendment): array
    {
        return [
            'id' => $amendment->id,
            'version' => $amendment->version,
            'status' => $amendment->status,
            'summary' => $amendment->summary,
            'changes' => $amendment->changes,
            'effective_date' => $amendment->effective_date?->toDateString(),
            'proposed_at' => $amendment->proposed_at,
            'approved_at' => $amendment->approved_at,
            'decision_reason' => $amendment->decision_reason,
        ];
    }

    private function authoriseView(Request $request): void
    {
        abort_unless($request->user()->hasPermission('contracts.view'), 403, 'You do not have permission to view service contracts.');
    }
}
