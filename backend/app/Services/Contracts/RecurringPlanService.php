<?php

namespace App\Services\Contracts;

use App\Exceptions\ContractRuleException;
use App\Models\MenuItem;
use App\Models\RecurringServiceOccurrence;
use App\Models\RecurringServicePlan;
use App\Models\ServiceContract;
use App\Models\ServiceContractLocation;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 26 — recurring meal plans.
 *
 * A plan is always owned by a contract. It defines the meal, the agreed price,
 * the schedule and the quantity rules; the occurrences it produces are created
 * by RecurringScheduleService.
 */
class RecurringPlanService
{
    use SortsContractListings;

    public function __construct(private readonly AuditService $audit) {}

    /** @param array<string, mixed> $filters */
    public function list(array $filters = []): LengthAwarePaginator
    {
        $query = RecurringServicePlan::query()
            ->with(['contract:id,reference,status,currency', 'location:id,label'])
            ->withCount(['occurrences as upcoming_occurrences_count' => fn ($occurrence) => $occurrence
                ->whereDate('service_date', '>=', today())
                ->where('operational_status', '!=', RecurringServiceOccurrence::OPERATIONAL_CANCELLED)]);

        if (filled($filters['contract_id'] ?? null)) {
            $query->where('service_contract_id', (int) $filters['contract_id']);
        }

        if (filled($filters['organisation_id'] ?? null)) {
            $query->where('organisation_id', (int) $filters['organisation_id']);
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $filters['search']).'%';
            $query->where(fn ($search) => $search
                ->where('reference', 'like', $term)
                ->orWhere('name', 'like', $term)
                ->orWhere('menu_name', 'like', $term)
                ->orWhere('meal_type', 'like', $term));
        }

        if (! $this->applyRequestedSort($query, $filters, [
            'plan' => 'name',
            'meal' => 'meal_type',
            'price' => 'unit_price',
            'quantity' => 'default_quantity',
            'schedule' => 'frequency',
            'status' => 'status',
        ])) {
            $query->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'paused' THEN 1 ELSE 2 END")
                ->orderByDesc('id');
        }

        return $query
            ->paginate(max(1, min((int) ($filters['per_page'] ?? 25), 100)))
            ->through(fn (RecurringServicePlan $plan): array => $this->present($plan));
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, ServiceContract $contract, array $data): RecurringServicePlan
    {
        if (in_array($contract->status, [ServiceContract::STATUS_TERMINATED, ServiceContract::STATUS_EXPIRED], true)) {
            throw new ContractRuleException('A closed contract cannot receive a new recurring plan.');
        }

        $location = $this->resolveLocation($contract, $data['service_contract_location_id'] ?? null);
        $this->assertMenu($data['menu_item_id'] ?? null);
        $this->assertQuantities($data);
        $this->assertPlanDates($contract, $data['start_date'], $data['end_date'] ?? null);

        return DB::transaction(function () use ($actor, $contract, $data, $location): RecurringServicePlan {
            $plan = RecurringServicePlan::create([
                'reference' => ReferenceSequence::next(RecurringServicePlan::class, 'reference', 'RSP-'),
                'service_contract_id' => $contract->id,
                'organisation_id' => $contract->organisation_id,
                'service_contract_location_id' => $location?->id,
                'name' => trim((string) $data['name']),
                'meal_type' => (string) $data['meal_type'],
                'menu_item_id' => $data['menu_item_id'] ?? null,
                'menu_name' => trim((string) $data['menu_name']),
                'dietary_notes' => $this->clean($data['dietary_notes'] ?? null),
                'unit_price' => number_format((float) $data['unit_price'], 2, '.', ''),
                'default_quantity' => (int) $data['default_quantity'],
                'min_quantity' => $data['min_quantity'] ?? null,
                'max_quantity' => $data['max_quantity'] ?? null,
                'frequency' => (string) ($data['frequency'] ?? RecurringServicePlan::FREQ_WEEKLY),
                'service_days' => $this->normaliseDays($data),
                'excluded_dates' => $this->normaliseDates($data['excluded_dates'] ?? []),
                'start_date' => (string) $data['start_date'],
                'end_date' => $data['end_date'] ?? null,
                'confirmation_cutoff_hours' => (int) ($data['confirmation_cutoff_hours'] ?? 48),
                'billing_frequency' => $data['billing_frequency'] ?? null,
                'status' => RecurringServicePlan::STATUS_DRAFT,
                'version' => 1,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->recordEvent($actor, $plan, 'created', null, RecurringServicePlan::STATUS_DRAFT, null, [
                'contract' => $contract->reference,
            ]);

            return $plan->refresh();
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, RecurringServicePlan $plan, array $data): RecurringServicePlan
    {
        if ($plan->status !== RecurringServicePlan::STATUS_DRAFT) {
            throw new ContractRuleException('Only a draft plan can be edited. Use a contract amendment for an active plan.');
        }

        $this->assertQuantities($data + [
            'default_quantity' => $plan->default_quantity,
            'min_quantity' => $plan->min_quantity,
            'max_quantity' => $plan->max_quantity,
        ]);
        $this->assertPlanDates($plan->contract, $data['start_date'] ?? $plan->start_date?->toDateString(), $data['end_date'] ?? $plan->end_date?->toDateString());

        if (array_key_exists('menu_item_id', $data)) {
            $this->assertMenu($data['menu_item_id']);
        }

        return DB::transaction(function () use ($actor, $plan, $data): RecurringServicePlan {
            $changes = [];

            foreach (['name', 'meal_type', 'menu_name', 'menu_item_id'] as $field) {
                if (array_key_exists($field, $data) && $data[$field] !== null) {
                    $changes[$field] = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                }
            }

            foreach (['dietary_notes', 'billing_frequency'] as $field) {
                if (array_key_exists($field, $data)) {
                    $changes[$field] = $this->clean($data[$field]);
                }
            }

            if (array_key_exists('unit_price', $data)) {
                $changes['unit_price'] = number_format((float) $data['unit_price'], 2, '.', '');
            }

            foreach (['default_quantity', 'min_quantity', 'max_quantity', 'confirmation_cutoff_hours'] as $field) {
                if (array_key_exists($field, $data)) {
                    $changes[$field] = $data[$field];
                }
            }

            if (array_key_exists('frequency', $data)) {
                $changes['frequency'] = (string) $data['frequency'];
            }

            if (array_key_exists('service_days', $data) || array_key_exists('explicit_dates', $data)) {
                $changes['service_days'] = $this->normaliseDays($data + ['service_days' => $plan->service_days]);
            }

            if (array_key_exists('excluded_dates', $data)) {
                $changes['excluded_dates'] = $this->normaliseDates($data['excluded_dates']);
            }

            if (array_key_exists('service_contract_location_id', $data)) {
                $changes['service_contract_location_id'] = $this->resolveLocation($plan->contract, $data['service_contract_location_id'])?->id;
            }

            if (array_key_exists('start_date', $data)) {
                $changes['start_date'] = $data['start_date'];
            }

            if (array_key_exists('end_date', $data)) {
                $changes['end_date'] = $data['end_date'];
            }

            if ($changes === []) {
                throw new ContractRuleException('No supported plan field was supplied.');
            }

            $changes['updated_by'] = $actor->id;
            $plan->fill($changes)->save();

            $this->recordEvent($actor, $plan, 'updated', $plan->status, $plan->status, null, ['changes' => array_keys($changes)]);

            return $plan->refresh();
        });
    }

    /** @param array<string, mixed> $context */
    public function transition(User $actor, RecurringServicePlan $plan, string $target, array $context = []): RecurringServicePlan
    {
        if (! $plan->canTransitionTo($target)) {
            throw new ContractRuleException("A {$plan->status} plan cannot become {$target}.");
        }

        if ($target === RecurringServicePlan::STATUS_ACTIVE && ! $plan->contract->isServiceable()) {
            throw new ContractRuleException('The contract must be active before one of its plans can be activated.');
        }

        return DB::transaction(function () use ($actor, $plan, $target, $context): RecurringServicePlan {
            $from = $plan->status;
            $changes = ['status' => $target, 'updated_by' => $actor->id];

            switch ($target) {
                case RecurringServicePlan::STATUS_ACTIVE:
                    $changes['activated_at'] = $plan->activated_at ?? now();
                    $changes['paused_at'] = null;
                    break;
                case RecurringServicePlan::STATUS_PAUSED:
                    $changes['paused_at'] = now();
                    break;
                case RecurringServicePlan::STATUS_COMPLETED:
                    $changes['completed_at'] = now();
                    break;
                case RecurringServicePlan::STATUS_TERMINATED:
                    $reason = $this->clean($context['reason'] ?? null);
                    if (! $reason) {
                        throw new ContractRuleException('A termination reason is required.');
                    }
                    $changes['terminated_at'] = now();
                    $changes['termination_reason'] = $reason;
                    break;
            }

            $plan->forceFill($changes)->save();

            $this->recordEvent($actor, $plan, 'status_'.$target, $from, $target, $context['reason'] ?? null);

            return $plan->refresh();
        });
    }

    /** @return array<string, mixed> */
    public function present(RecurringServicePlan $plan): array
    {
        $plan->loadMissing(['contract:id,reference,status,currency', 'location:id,label']);

        return [
            'id' => $plan->id,
            'reference' => $plan->reference,
            'name' => $plan->name,
            'status' => $plan->status,
            'contract' => [
                'id' => $plan->contract?->id,
                'reference' => $plan->contract?->reference,
                'status' => $plan->contract?->status,
            ],
            'organisation_id' => $plan->organisation_id,
            'location' => $plan->location?->label,
            'meal_type' => $plan->meal_type,
            'menu_name' => $plan->menu_name,
            'menu_item_id' => $plan->menu_item_id,
            'dietary_notes' => $plan->dietary_notes,
            'unit_price' => $plan->unit_price,
            'currency' => $plan->contract?->currency ?? 'GHS',
            'default_quantity' => $plan->default_quantity,
            'min_quantity' => $plan->min_quantity,
            'max_quantity' => $plan->max_quantity,
            'frequency' => $plan->frequency,
            'service_days' => $plan->service_days,
            'excluded_dates' => $plan->excluded_dates,
            'start_date' => $plan->start_date?->toDateString(),
            'end_date' => $plan->end_date?->toDateString(),
            'confirmation_cutoff_hours' => $plan->confirmation_cutoff_hours,
            'billing_frequency' => $plan->billing_frequency,
            'version' => $plan->version,
            'upcoming_occurrences_count' => $plan->upcoming_occurrences_count ?? null,
        ];
    }

    /** @return array<string, mixed> */
    public function detail(RecurringServicePlan $plan): array
    {
        return [
            'plan' => $this->present($plan),
            'events' => $plan->events()->with('user:id,name')->orderByDesc('id')->limit(40)->get()->map(fn ($event): array => [
                'id' => $event->id,
                'action' => $event->action,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'reason' => $event->reason,
                'metadata' => $event->metadata,
                'actor' => $event->user?->name ?? 'System',
                'created_at' => $event->created_at,
            ])->values(),
        ];
    }

    private function resolveLocation(ServiceContract $contract, mixed $locationId): ?ServiceContractLocation
    {
        if ($locationId === null || $locationId === '') {
            return null;
        }

        $location = $contract->locations()->whereKey((int) $locationId)->first();

        if (! $location) {
            throw new ContractRuleException('The selected service location does not belong to this contract.');
        }

        return $location;
    }

    private function assertMenu(mixed $menuItemId): void
    {
        if ($menuItemId === null || $menuItemId === '') {
            return;
        }

        $item = MenuItem::query()->find((int) $menuItemId);

        if (! $item) {
            throw new ContractRuleException('The selected menu item does not exist.');
        }

        if (! $item->is_available) {
            throw new ContractRuleException("Menu item '{$item->name}' is currently unavailable.");
        }
    }

    /** @param array<string, mixed> $data */
    private function assertQuantities(array $data): void
    {
        $default = (int) ($data['default_quantity'] ?? 0);
        $min = $data['min_quantity'] ?? null;
        $max = $data['max_quantity'] ?? null;

        if ($default < 1) {
            throw new ContractRuleException('A plan needs a default quantity of at least one meal.');
        }

        if ($min !== null && (int) $min < 1) {
            throw new ContractRuleException('A minimum quantity cannot be below one.');
        }

        if ($max !== null && (int) $max < 1) {
            throw new ContractRuleException('A maximum quantity cannot be below one.');
        }

        if ($min !== null && $max !== null && (int) $min > (int) $max) {
            throw new ContractRuleException('The minimum quantity cannot exceed the maximum quantity.');
        }

        if ($min !== null && $default < (int) $min) {
            throw new ContractRuleException('The default quantity cannot be below the plan minimum.');
        }

        if ($max !== null && $default > (int) $max) {
            throw new ContractRuleException('The default quantity cannot exceed the plan maximum.');
        }
    }

    private function assertPlanDates(ServiceContract $contract, mixed $start, mixed $end): void
    {
        if (! $start) {
            throw new ContractRuleException('A plan start date is required.');
        }

        $startDate = Carbon::parse((string) $start)->startOfDay();

        if ($contract->start_date && $startDate->lt($contract->start_date->copy()->startOfDay())) {
            throw new ContractRuleException('A plan cannot start before its contract.');
        }

        if ($contract->end_date && $startDate->gt($contract->end_date->copy()->endOfDay())) {
            throw new ContractRuleException('A plan cannot start after its contract has ended.');
        }

        if ($end && Carbon::parse((string) $end)->lt($startDate)) {
            throw new ContractRuleException('A plan cannot end before it starts.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, int|string>
     */
    private function normaliseDays(array $data): array
    {
        $frequency = (string) ($data['frequency'] ?? RecurringServicePlan::FREQ_WEEKLY);

        if ($frequency === RecurringServicePlan::FREQ_EXPLICIT) {
            return $this->normaliseDates($data['explicit_dates'] ?? $data['service_days'] ?? []);
        }

        if (in_array($frequency, [RecurringServicePlan::FREQ_DAILY, RecurringServicePlan::FREQ_MONTHLY], true)) {
            return [];
        }

        $days = array_map('intval', $data['service_days'] ?? []);

        if ($frequency === RecurringServicePlan::FREQ_WEEKDAYS && $days === []) {
            $days = [1, 2, 3, 4, 5];
        }

        $days = array_values(array_unique(array_filter($days, fn (int $day): bool => $day >= 1 && $day <= 7)));
        sort($days);

        if ($days === []) {
            throw new ContractRuleException('Select at least one service day for this schedule.');
        }

        return $days;
    }

    /**
     * @param  mixed  $dates
     * @return array<int, string>
     */
    private function normaliseDates(mixed $dates): array
    {
        if (! is_array($dates)) {
            return [];
        }

        $normalised = [];
        foreach ($dates as $date) {
            if (! $date) {
                continue;
            }
            try {
                $normalised[] = Carbon::parse((string) $date)->toDateString();
            } catch (\Throwable) {
                continue;
            }
        }

        $normalised = array_values(array_unique($normalised));
        sort($normalised);

        return $normalised;
    }

    /** @param array<string, mixed>|null $metadata */
    private function recordEvent(
        User $actor,
        RecurringServicePlan $plan,
        string $action,
        ?string $from,
        ?string $to,
        ?string $reason,
        ?array $metadata = null,
    ): void {
        $plan->events()->create([
            'actor_type' => 'staff',
            'user_id' => $actor->id,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'metadata' => $metadata,
            'reason' => $this->clean($reason),
        ]);

        $this->audit->log(
            $actor,
            'recurring_plan.'.$action,
            "Recurring plan {$plan->reference} {$action}.",
            $plan,
            $from !== null ? ['status' => $from] : null,
            ['status' => $to] + ($metadata ?? []),
        );
    }

    private function clean(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
