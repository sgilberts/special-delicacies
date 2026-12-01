<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Organisation;
use App\Models\RecurringServiceOccurrence;
use App\Models\ServiceContract;
use App\Services\Contracts\RecurringScheduleService;
use App\Services\OrganisationAuthorization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 26 — organisation representative access to contracts and recurring meals.
 *
 * Every route is scoped by `organisations/{organisation}` and gated by
 * EnsureOrganisationPermission, so one organisation can never read or change
 * another organisation's contracts, quantities or service history.
 */
class OrganisationContractController extends Controller
{
    public function __construct(
        private readonly RecurringScheduleService $schedule,
        private readonly OrganisationAuthorization $authorisation,
    ) {}

    public function index(Request $request, Organisation $organisation): JsonResponse
    {
        $contracts = ServiceContract::query()
            ->where('organisation_id', $organisation->id)
            ->whereIn('status', [
                ServiceContract::STATUS_ACTIVE,
                ServiceContract::STATUS_SUSPENDED,
                ServiceContract::STATUS_EXPIRED,
            ])
            ->with(['plans' => fn ($plan) => $plan->orderBy('id'), 'locations:id,service_contract_id,label,address'])
            ->orderByDesc('start_date')
            ->get();

        $canSeeFinancials = $this->authorisation->allows($request->user(), $organisation, 'financials.view');

        return response()->json([
            'success' => true,
            'data' => $contracts->map(fn (ServiceContract $contract): array => [
                'id' => $contract->id,
                'reference' => $contract->reference,
                'title' => $contract->title,
                'contract_type' => $contract->contract_type,
                'status' => $contract->status,
                'start_date' => $contract->start_date?->toDateString(),
                'end_date' => $contract->end_date?->toDateString(),
                'billing_frequency' => $contract->billing_frequency,
                'payment_terms' => $canSeeFinancials ? $contract->payment_terms : null,
                'payment_terms_days' => $canSeeFinancials ? $contract->payment_terms_days : null,
                'next_scheduled_service' => $contract->occurrences()
                    ->whereDate('service_date', '>=', today())
                    ->whereNotIn('operational_status', [
                        RecurringServiceOccurrence::OPERATIONAL_CANCELLED,
                        RecurringServiceOccurrence::OPERATIONAL_MISSED,
                    ])
                    ->min('service_date'),
                'plans' => $contract->plans->map(fn ($plan): array => [
                    'id' => $plan->id,
                    'reference' => $plan->reference,
                    'name' => $plan->name,
                    'meal_type' => $plan->meal_type,
                    'menu_name' => $plan->menu_name,
                    'status' => $plan->status,
                    'frequency' => $plan->frequency,
                    'service_days' => $plan->service_days,
                    'default_quantity' => $plan->default_quantity,
                ])->values(),
                'locations' => $contract->locations->map(fn ($location): array => [
                    'id' => $location->id,
                    'label' => $location->label,
                    'address' => $location->address,
                ])->values(),
            ])->values(),
            'definitions' => [
                'payment_terms' => 'Payment terms are shown only to representatives with financial access.',
            ],
        ]);
    }

    public function show(Request $request, Organisation $organisation, ServiceContract $contract): JsonResponse
    {
        $this->assertBelongs($organisation, $contract);

        $canSeeFinancials = $this->authorisation->allows($request->user(), $organisation, 'financials.view');

        return response()->json([
            'success' => true,
            'data' => [
                'contract' => [
                    'id' => $contract->id,
                    'reference' => $contract->reference,
                    'title' => $contract->title,
                    'contract_type' => $contract->contract_type,
                    'status' => $contract->status,
                    'start_date' => $contract->start_date?->toDateString(),
                    'end_date' => $contract->end_date?->toDateString(),
                    'billing_frequency' => $contract->billing_frequency,
                    'description' => $contract->description,
                    'service_scope' => $contract->service_scope,
                    'dietary_requirements' => $contract->dietary_requirements,
                    'service_level_commitments' => $contract->service_level_commitments,
                    'payment_terms' => $canSeeFinancials ? $contract->payment_terms : null,
                    'payment_terms_days' => $canSeeFinancials ? $contract->payment_terms_days : null,
                ],
                'plans' => $contract->plans()->orderBy('id')->get()->map(fn ($plan): array => [
                    'id' => $plan->id,
                    'reference' => $plan->reference,
                    'name' => $plan->name,
                    'meal_type' => $plan->meal_type,
                    'menu_name' => $plan->menu_name,
                    'dietary_notes' => $plan->dietary_notes,
                    'frequency' => $plan->frequency,
                    'service_days' => $plan->service_days,
                    'default_quantity' => $plan->default_quantity,
                    'min_quantity' => $plan->min_quantity,
                    'max_quantity' => $plan->max_quantity,
                    'confirmation_cutoff_hours' => $plan->confirmation_cutoff_hours,
                    'status' => $plan->status,
                ])->values(),
                'locations' => $contract->locations()->get()->map(fn ($location): array => [
                    'id' => $location->id,
                    'label' => $location->label,
                    'address' => $location->address,
                ])->values(),
            ],
        ]);
    }

    public function occurrences(Request $request, Organisation $organisation): JsonResponse
    {
        $query = RecurringServiceOccurrence::query()
            ->where('organisation_id', $organisation->id)
            ->with(['plan:id,reference,name', 'location:id,label', 'order:id,order_number,status,payment_status']);

        if (filled($request->query('from'))) {
            $query->whereDate('service_date', '>=', (string) $request->query('from'));
        }

        if (filled($request->query('to'))) {
            $query->whereDate('service_date', '<=', (string) $request->query('to'));
        }

        if (filled($request->query('contract_id'))) {
            $query->where('service_contract_id', (int) $request->query('contract_id'));
        }

        $page = $query->orderBy('service_date')->orderBy('id')
            ->paginate(max(1, min((int) $request->query('per_page', 25), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (RecurringServiceOccurrence $occurrence): array => [
                'id' => $occurrence->id,
                'reference' => $occurrence->reference,
                'service_date' => $occurrence->service_date?->toDateString(),
                'meal_type' => $occurrence->meal_type,
                'menu_name' => $occurrence->menu_name,
                'location' => $occurrence->location?->label,
                'plan' => $occurrence->plan?->name,
                'planned_quantity' => $occurrence->planned_quantity,
                'confirmed_quantity' => $occurrence->confirmed_quantity,
                'confirmation_status' => $occurrence->confirmation_status,
                'confirmation_deadline' => $occurrence->confirmation_deadline,
                'operational_status' => $occurrence->operational_status,
                'order' => $occurrence->order ? [
                    'order_number' => $occurrence->order->order_number,
                    'status' => $occurrence->order->status,
                ] : null,
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function confirmQuantity(Request $request, Organisation $organisation, RecurringServiceOccurrence $occurrence): JsonResponse
    {
        if ((int) $occurrence->organisation_id !== (int) $organisation->id) {
            abort(404);
        }

        $validated = $request->validate([
            'confirmed_quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var Customer $customer */
        $customer = $request->user();

        $updated = $this->schedule->confirmQuantity(
            $customer,
            $occurrence,
            (int) $validated['confirmed_quantity'],
            $validated['reason'] ?? null,
        );

        return response()->json([
            'success' => true,
            'data' => $this->schedule->present($updated->load(['plan', 'location', 'order'])),
        ]);
    }

    private function assertBelongs(Organisation $organisation, ServiceContract $contract): void
    {
        abort_unless((int) $contract->organisation_id === (int) $organisation->id, 404);
    }
}
