<?php

namespace App\Http\Controllers\Api\V1\Admin\Contracts;

use App\Http\Controllers\Controller;
use App\Models\RecurringServiceOccurrence;
use App\Services\Contracts\OccurrenceOrderService;
use App\Services\Contracts\RecurringScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 26 — scheduled service occurrences, quantity confirmation and order generation. */
class RecurringOccurrenceController extends Controller
{
    use ContractResponses;

    public function __construct(
        private readonly RecurringScheduleService $schedule,
        private readonly OccurrenceOrderService $orders,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->paginated($this->schedule->occurrences($request->query()), [
            'definitions' => [
                'operational_status' => 'Generation state only. Fulfilment progress comes from the linked order and kitchen production job; Phase 26 does not create a second fulfilment status.',
                'confirmation_deadline' => 'The plan cut-off applied to this service date. A change after the cut-off requires operations approval.',
            ],
        ]);
    }

    public function show(RecurringServiceOccurrence $occurrence): JsonResponse
    {
        $occurrence->load(['plan:id,reference,name,min_quantity,max_quantity', 'contract:id,reference,title', 'organisation:id,name', 'location:id,label', 'order:id,order_number,status,payment_status,total']);

        return $this->ok([
            'data' => $this->schedule->present($occurrence) + [
                'events' => $occurrence->events()->with('user:id,name')->orderByDesc('id')->limit(40)->get()->map(fn ($event): array => [
                    'id' => $event->id,
                    'action' => $event->action,
                    'from_status' => $event->from_status,
                    'to_status' => $event->to_status,
                    'reason' => $event->reason,
                    'metadata' => $event->metadata,
                    'actor' => $event->user?->name ?? ($event->actor_type === 'customer' ? 'Organisation representative' : 'System'),
                    'created_at' => $event->created_at,
                ])->values(),
            ],
        ]);
    }

    public function confirm(Request $request, RecurringServiceOccurrence $occurrence): JsonResponse
    {
        $validated = $request->validate([
            'confirmed_quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'reason' => ['nullable', 'string', 'max:500'],
            'allow_late' => ['sometimes', 'boolean'],
        ]);

        $allowLate = (bool) ($validated['allow_late'] ?? false)
            && $request->user()->hasPermission('recurring_meals.manage');

        $updated = $this->schedule->confirmQuantity(
            $request->user(),
            $occurrence,
            (int) $validated['confirmed_quantity'],
            $validated['reason'] ?? null,
            $allowLate,
        );

        return $this->ok(['data' => $this->schedule->present($updated)]);
    }

    public function cancel(Request $request, RecurringServiceOccurrence $occurrence): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $updated = $this->schedule->cancel($request->user(), $occurrence, $validated['reason']);

        return $this->ok(['data' => $this->schedule->present($updated)]);
    }

    /** Convert one confirmed occurrence into an ordinary order. Idempotent. */
    public function generateOrder(Request $request, RecurringServiceOccurrence $occurrence): JsonResponse
    {
        $result = $this->orders->generateForOccurrence($request->user(), $occurrence);

        return $this->ok([
            'data' => $this->schedule->present($occurrence->fresh(['plan', 'contract', 'organisation', 'location', 'order'])),
            'created' => $result['created'],
            'order' => [
                'id' => $result['order']->id,
                'order_number' => $result['order']->order_number,
                'status' => $result['order']->status,
                'total' => $result['order']->total,
            ],
        ]);
    }

    /** Generate orders for every confirmed occurrence on a service date. */
    public function generateForDate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'service_date' => ['required', 'date'],
            'contract_id' => ['nullable', 'integer', 'exists:service_contracts,id'],
        ]);

        $result = $this->orders->generateForDate(
            $request->user(),
            $validated['service_date'],
            isset($validated['contract_id']) ? (int) $validated['contract_id'] : null,
        );

        return $this->ok(['data' => $result]);
    }
}
