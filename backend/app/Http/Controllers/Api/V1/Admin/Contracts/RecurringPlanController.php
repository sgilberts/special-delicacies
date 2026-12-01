<?php

namespace App\Http\Controllers\Api\V1\Admin\Contracts;

use App\Http\Controllers\Controller;
use App\Models\RecurringServicePlan;
use App\Models\ServiceContract;
use App\Services\Contracts\RecurringPlanService;
use App\Services\Contracts\RecurringScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Phase 26 — recurring meal plans inside a contract. */
class RecurringPlanController extends Controller
{
    use ContractResponses;

    public function __construct(
        private readonly RecurringPlanService $plans,
        private readonly RecurringScheduleService $schedule,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->paginated($this->plans->list($request->query()));
    }

    /** Plans belonging to one contract. */
    public function forContract(Request $request, ServiceContract $contract): JsonResponse
    {
        return $this->paginated($this->plans->list($request->query() + ['contract_id' => $contract->id]));
    }

    public function store(Request $request, ServiceContract $contract): JsonResponse
    {
        $validated = $request->validate($this->rules());

        $plan = $this->plans->create($request->user(), $contract, $validated);

        return response()->json(['success' => true, 'data' => $this->plans->present($plan)], 201);
    }

    public function show(RecurringServicePlan $plan): JsonResponse
    {
        return $this->ok(['data' => $this->plans->detail($plan)]);
    }

    public function update(Request $request, RecurringServicePlan $plan): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'meal_type' => ['sometimes', Rule::in(RecurringServicePlan::MEAL_TYPES)],
            'menu_item_id' => ['sometimes', 'nullable', 'integer', 'exists:menu_items,id'],
            'menu_name' => ['sometimes', 'string', 'max:160'],
            'dietary_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'unit_price' => ['sometimes', 'numeric', 'min:0', 'max:999999'],
            'default_quantity' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'min_quantity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'max_quantity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'frequency' => ['sometimes', Rule::in(RecurringServicePlan::FREQUENCIES)],
            'service_days' => ['sometimes', 'array'],
            'explicit_dates' => ['sometimes', 'array'],
            'excluded_dates' => ['sometimes', 'array'],
            'start_date' => ['sometimes', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date'],
            'confirmation_cutoff_hours' => ['sometimes', 'integer', 'min:0', 'max:720'],
            'billing_frequency' => ['sometimes', 'nullable', Rule::in(ServiceContract::BILLING_FREQUENCIES)],
            'service_contract_location_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $updated = $this->plans->update($request->user(), $plan, $validated);

        return $this->ok(['data' => $this->plans->present($updated)]);
    }

    public function activate(Request $request, RecurringServicePlan $plan): JsonResponse
    {
        $updated = $this->plans->transition($request->user(), $plan, RecurringServicePlan::STATUS_ACTIVE);

        return $this->ok(['data' => $this->plans->present($updated)]);
    }

    public function pause(Request $request, RecurringServicePlan $plan): JsonResponse
    {
        $updated = $this->plans->transition($request->user(), $plan, RecurringServicePlan::STATUS_PAUSED);

        return $this->ok(['data' => $this->plans->present($updated)]);
    }

    public function resume(Request $request, RecurringServicePlan $plan): JsonResponse
    {
        $updated = $this->plans->transition($request->user(), $plan, RecurringServicePlan::STATUS_ACTIVE);

        return $this->ok(['data' => $this->plans->present($updated)]);
    }

    public function complete(Request $request, RecurringServicePlan $plan): JsonResponse
    {
        $updated = $this->plans->transition($request->user(), $plan, RecurringServicePlan::STATUS_COMPLETED);

        return $this->ok(['data' => $this->plans->present($updated)]);
    }

    public function terminate(Request $request, RecurringServicePlan $plan): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $updated = $this->plans->transition($request->user(), $plan, RecurringServicePlan::STATUS_TERMINATED, $validated);

        return $this->ok(['data' => $this->plans->present($updated)]);
    }

    /** Generate the rolling window of scheduled occurrences for this plan. */
    public function generate(Request $request, RecurringServicePlan $plan): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $result = $this->schedule->generate(
            $request->user(),
            $plan,
            $validated['from'] ?? null,
            $validated['to'] ?? null,
        );

        return $this->ok(['data' => $result]);
    }

    public function occurrences(Request $request, RecurringServicePlan $plan): JsonResponse
    {
        return $this->paginated($this->schedule->occurrences($request->query() + [
            'plan_id' => $plan->id,
        ]));
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'meal_type' => ['required', Rule::in(RecurringServicePlan::MEAL_TYPES)],
            'menu_item_id' => ['nullable', 'integer', 'exists:menu_items,id'],
            'menu_name' => ['required', 'string', 'max:160'],
            'dietary_notes' => ['nullable', 'string', 'max:2000'],
            'unit_price' => ['required', 'numeric', 'min:0', 'max:999999'],
            'default_quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'min_quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'frequency' => ['required', Rule::in(RecurringServicePlan::FREQUENCIES)],
            'service_days' => ['nullable', 'array'],
            'service_days.*' => ['integer', 'min:1', 'max:7'],
            'explicit_dates' => ['nullable', 'array'],
            'excluded_dates' => ['nullable', 'array'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'confirmation_cutoff_hours' => ['nullable', 'integer', 'min:0', 'max:720'],
            'billing_frequency' => ['nullable', Rule::in(ServiceContract::BILLING_FREQUENCIES)],
            'service_contract_location_id' => ['nullable', 'integer'],
        ];
    }
}
