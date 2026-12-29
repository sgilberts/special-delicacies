<?php

namespace App\Services\Contracts;

use App\Exceptions\ContractRuleException;
use App\Models\Customer;
use App\Models\RecurringServiceOccurrence;
use App\Models\RecurringServicePlan;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 26 — recurring schedule engine.
 *
 * Occurrence generation is idempotent by construction: every occurrence has a
 * deterministic `occurrence_key` backed by a unique index, so a repeated or
 * concurrent scheduler run can never create the same service event twice.
 */
class RecurringScheduleService
{
    use SortsContractListings;

    /** D26-14 safe default: a rolling 14-day generation window. */
    public const DEFAULT_WINDOW_DAYS = 14;

    public function __construct(private readonly AuditService $audit) {}

    /**
     * Generate the occurrences that fall inside the requested window.
     *
     * @return array{created: int, skipped: int, window: array{from: string, to: string}}
     */
    public function generate(User $actor, RecurringServicePlan $plan, ?string $from = null, ?string $to = null): array
    {
        $plan->loadMissing('contract');

        if ($plan->status !== RecurringServicePlan::STATUS_ACTIVE) {
            throw new ContractRuleException('Only an active plan can generate service occurrences.');
        }

        if (! $plan->contract?->isServiceable()) {
            throw new ContractRuleException('The contract must be active to generate service occurrences.');
        }

        $windowStart = $from ? Carbon::parse($from)->startOfDay() : today();
        $windowEnd = $to ? Carbon::parse($to)->startOfDay() : $windowStart->copy()->addDays(self::DEFAULT_WINDOW_DAYS - 1);

        if ($windowEnd->lt($windowStart)) {
            throw new ContractRuleException('The generation window ends before it starts.');
        }

        if ($windowEnd->diffInDays($windowStart) > 92) {
            throw new ContractRuleException('A generation window cannot exceed 92 days.');
        }

        if ($windowStart->lt(today())) {
            $windowStart = today();
        }

        $planStart = $plan->start_date->copy()->startOfDay();
        if ($windowStart->lt($planStart)) {
            $windowStart = $planStart;
        }

        if ($plan->end_date && $windowEnd->gt($plan->end_date->copy()->endOfDay())) {
            $windowEnd = $plan->end_date->copy()->endOfDay();
        }

        if ($plan->contract?->end_date && $windowEnd->gt($plan->contract->end_date->copy()->endOfDay())) {
            $windowEnd = $plan->contract->end_date->copy()->endOfDay();
        }

        if ($windowEnd->lt($windowStart)) {
            return ['created' => 0, 'skipped' => 0, 'window' => [
                'from' => $windowStart->toDateString(), 'to' => $windowEnd->toDateString(),
            ]];
        }

        $created = 0;
        $skipped = 0;

        foreach (CarbonPeriod::create($windowStart, '1 day', $windowEnd) as $date) {
            if (! $this->dateMatches($plan, $date)) {
                continue;
            }

            $key = self::occurrenceKey($plan, $date);

            try {
                $occurrence = DB::transaction(function () use ($plan, $date, $key, $actor): ?RecurringServiceOccurrence {
                    $existing = RecurringServiceOccurrence::query()->where('occurrence_key', $key)->lockForUpdate()->first();
                    if ($existing) {
                        return null;
                    }

                    $occurrence = RecurringServiceOccurrence::create([
                        'reference' => ReferenceSequence::next(RecurringServiceOccurrence::class, 'reference', 'OCC-'),
                        'occurrence_key' => $key,
                        'service_contract_id' => $plan->service_contract_id,
                        'recurring_service_plan_id' => $plan->id,
                        'organisation_id' => $plan->organisation_id,
                        'service_contract_location_id' => $plan->service_contract_location_id,
                        'service_date' => $date->toDateString(),
                        'meal_type' => $plan->meal_type,
                        'menu_item_id' => $plan->menu_item_id,
                        'menu_name' => $plan->menu_name,
                        'planned_quantity' => $plan->default_quantity,
                        'unit_price' => $plan->unit_price,
                        'price_version' => $plan->version,
                        'currency' => $plan->contract?->currency ?? 'GHS',
                        'confirmation_status' => RecurringServiceOccurrence::CONFIRMATION_PENDING,
                        'confirmation_deadline' => $date->copy()->startOfDay()->subHours((int) $plan->confirmation_cutoff_hours),
                        'operational_status' => RecurringServiceOccurrence::OPERATIONAL_SCHEDULED,
                    ]);

                    $occurrence->events()->create([
                        'actor_type' => 'staff',
                        'user_id' => $actor->id,
                        'action' => 'generated',
                        'from_status' => null,
                        'to_status' => RecurringServiceOccurrence::OPERATIONAL_SCHEDULED,
                        'metadata' => [
                            'plan' => $plan->reference,
                            'price_version' => $plan->version,
                            'planned_quantity' => $plan->default_quantity,
                        ],
                    ]);

                    return $occurrence;
                });
            } catch (QueryException $exception) {
                // A concurrent generator won the unique occurrence_key race.
                if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                    $skipped++;

                    continue;
                }

                throw $exception;
            }

            if ($occurrence) {
                $created++;
            } else {
                $skipped++;
            }
        }

        $this->audit->log($actor, 'recurring_plan.generated', "Recurring plan {$plan->reference} generated {$created} occurrence(s).", $plan, null, [
            'created' => $created,
            'skipped' => $skipped,
            'from' => $windowStart->toDateString(),
            'to' => $windowEnd->toDateString(),
        ]);

        return [
            'created' => $created,
            'skipped' => $skipped,
            'window' => ['from' => $windowStart->toDateString(), 'to' => $windowEnd->toDateString()],
        ];
    }

    /** @param array<string, mixed> $filters */
    public function occurrences(array $filters = []): LengthAwarePaginator
    {
        $query = RecurringServiceOccurrence::query()
            ->with([
                'plan:id,reference,name,min_quantity,max_quantity',
                'contract:id,reference,title,status',
                'organisation:id,name,reference',
                'location:id,label',
                'order:id,order_number,status,payment_status,total',
            ]);

        if (filled($filters['contract_id'] ?? null)) {
            $query->where('service_contract_id', (int) $filters['contract_id']);
        }

        if (filled($filters['plan_id'] ?? null)) {
            $query->where('recurring_service_plan_id', (int) $filters['plan_id']);
        }

        if (filled($filters['organisation_id'] ?? null)) {
            $query->where('organisation_id', (int) $filters['organisation_id']);
        }

        if (filled($filters['date'] ?? null)) {
            $query->whereDate('service_date', (string) $filters['date']);
        }

        if (filled($filters['from'] ?? null)) {
            $query->whereDate('service_date', '>=', (string) $filters['from']);
        }

        if (filled($filters['to'] ?? null)) {
            $query->whereDate('service_date', '<=', (string) $filters['to']);
        }

        if (filled($filters['confirmation_status'] ?? null)) {
            $query->where('confirmation_status', (string) $filters['confirmation_status']);
        }

        if (filled($filters['operational_status'] ?? null)) {
            $query->where('operational_status', (string) $filters['operational_status']);
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $filters['search']).'%';
            $query->where(fn ($search) => $search
                ->where('reference', 'like', $term)
                ->orWhere('menu_name', 'like', $term)
                ->orWhere('meal_type', 'like', $term));
        }

        if (! $this->applyRequestedSort($query, $filters, [
            'service_date' => 'service_date',
            'meal' => 'meal_type',
            'planned' => 'planned_quantity',
            'confirmed' => 'confirmed_quantity',
            'status' => 'confirmation_status',
            'generation' => 'operational_status',
        ])) {
            $query->orderBy('service_date')->orderBy('id');
        }

        return $query
            ->paginate(max(1, min((int) ($filters['per_page'] ?? 25), 100)))
            ->through(fn (RecurringServiceOccurrence $occurrence): array => $this->present($occurrence));
    }

    /**
     * Confirm the quantity for one occurrence. A previously confirmed quantity
     * is never overwritten silently: the change is written to the event history.
     */
    public function confirmQuantity(
        User|Customer $actor,
        RecurringServiceOccurrence $occurrence,
        int $quantity,
        ?string $reason = null,
        bool $allowLate = false,
    ): RecurringServiceOccurrence {
        if ($quantity < 1) {
            throw new ContractRuleException('A confirmed quantity must be at least one meal.');
        }

        return DB::transaction(function () use ($actor, $occurrence, $quantity, $reason, $allowLate): RecurringServiceOccurrence {
            /** @var RecurringServiceOccurrence $locked */
            $locked = RecurringServiceOccurrence::query()->whereKey($occurrence->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('plan');

            if (in_array($locked->operational_status, [
                RecurringServiceOccurrence::OPERATIONAL_CANCELLED,
                RecurringServiceOccurrence::OPERATIONAL_MISSED,
            ], true)) {
                throw new ContractRuleException('A cancelled or missed occurrence cannot be confirmed.');
            }

            if ($locked->order_id !== null) {
                throw new ContractRuleException('An order has already been generated for this occurrence; its quantity is fixed.');
            }

            $min = $locked->plan?->min_quantity;
            $max = $locked->plan?->max_quantity;

            if ($min !== null && $quantity < (int) $min) {
                throw new ContractRuleException("The agreed minimum quantity for this plan is {$min}.");
            }

            if ($max !== null && $quantity > (int) $max) {
                throw new ContractRuleException("The agreed maximum quantity for this plan is {$max}.");
            }

            $late = $locked->confirmation_deadline !== null && now()->gt($locked->confirmation_deadline);

            if ($late && ! $allowLate) {
                throw new ContractRuleException('The confirmation cut-off has passed. A late change requires operations approval.');
            }

            $previous = $locked->confirmed_quantity;

            $locked->forceFill([
                'confirmed_quantity' => $quantity,
                'requested_quantity' => $quantity,
                'confirmation_status' => RecurringServiceOccurrence::CONFIRMATION_CONFIRMED,
                'confirmed_at' => now(),
                'confirmed_by_user_id' => $actor instanceof User ? $actor->id : null,
                'confirmed_by_customer_id' => $actor instanceof Customer ? $actor->id : null,
                'operational_status' => $locked->operational_status === RecurringServiceOccurrence::OPERATIONAL_SCHEDULED
                    ? RecurringServiceOccurrence::OPERATIONAL_CONFIRMED
                    : $locked->operational_status,
            ])->save();

            $locked->events()->create([
                'actor_type' => $actor instanceof User ? 'staff' : 'customer',
                'user_id' => $actor instanceof User ? $actor->id : null,
                'customer_id' => $actor instanceof Customer ? $actor->id : null,
                'action' => $previous === null ? 'quantity_confirmed' : 'quantity_changed',
                'from_status' => $previous === null ? null : (string) $previous,
                'to_status' => (string) $quantity,
                'metadata' => [
                    'previous_quantity' => $previous,
                    'confirmed_quantity' => $quantity,
                    'late' => $late,
                ],
                'reason' => $reason,
            ]);

            $this->audit->log(
                $actor instanceof User ? $actor : null,
                'recurring_occurrence.confirmed',
                "Occurrence {$locked->reference} confirmed at {$quantity}.",
                $locked,
                $previous !== null ? ['confirmed_quantity' => $previous] : null,
                ['confirmed_quantity' => $quantity, 'late' => $late],
            );

            return $locked->refresh();
        });
    }

    public function cancel(User $actor, RecurringServiceOccurrence $occurrence, string $reason): RecurringServiceOccurrence
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new ContractRuleException('A cancellation reason is required.');
        }

        return DB::transaction(function () use ($actor, $occurrence, $reason): RecurringServiceOccurrence {
            $locked = RecurringServiceOccurrence::query()->whereKey($occurrence->id)->lockForUpdate()->firstOrFail();

            if ($locked->order_id !== null) {
                throw new ContractRuleException('This occurrence already generated an order. Cancel the order through the existing order workflow.');
            }

            if ($locked->operational_status === RecurringServiceOccurrence::OPERATIONAL_CANCELLED) {
                return $locked;
            }

            $locked->forceFill([
                'operational_status' => RecurringServiceOccurrence::OPERATIONAL_CANCELLED,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ])->save();

            $locked->events()->create([
                'actor_type' => 'staff',
                'user_id' => $actor->id,
                'action' => 'cancelled',
                'from_status' => $locked->getOriginal('operational_status'),
                'to_status' => RecurringServiceOccurrence::OPERATIONAL_CANCELLED,
                'reason' => $reason,
            ]);

            $this->audit->log($actor, 'recurring_occurrence.cancelled', "Occurrence {$locked->reference} cancelled.", $locked, null, [
                'reason' => $reason,
            ]);

            return $locked->refresh();
        });
    }

    /** @return array<string, mixed> */
    public function present(RecurringServiceOccurrence $occurrence): array
    {
        return [
            'id' => $occurrence->id,
            'reference' => $occurrence->reference,
            'service_date' => $occurrence->service_date?->toDateString(),
            'meal_type' => $occurrence->meal_type,
            'menu_name' => $occurrence->menu_name,
            'menu_item_id' => $occurrence->menu_item_id,
            'location' => $occurrence->location?->label,
            'plan' => $occurrence->plan ? [
                'id' => $occurrence->plan->id,
                'reference' => $occurrence->plan->reference,
                'name' => $occurrence->plan->name,
                'min_quantity' => $occurrence->plan->min_quantity,
                'max_quantity' => $occurrence->plan->max_quantity,
            ] : null,
            'contract' => $occurrence->contract ? [
                'id' => $occurrence->contract->id,
                'reference' => $occurrence->contract->reference,
                'title' => $occurrence->contract->title,
                'status' => $occurrence->contract->status,
            ] : null,
            'organisation' => $occurrence->organisation ? [
                'id' => $occurrence->organisation->id,
                'name' => $occurrence->organisation->name,
            ] : null,
            'planned_quantity' => $occurrence->planned_quantity,
            'requested_quantity' => $occurrence->requested_quantity,
            'confirmed_quantity' => $occurrence->confirmed_quantity,
            'dietary_breakdown' => $occurrence->dietary_breakdown,
            'unit_price' => $occurrence->unit_price,
            'price_version' => $occurrence->price_version,
            'currency' => $occurrence->currency,
            'confirmation_status' => $occurrence->confirmation_status,
            'confirmation_deadline' => $occurrence->confirmation_deadline,
            'operational_status' => $occurrence->operational_status,
            'confirmed_at' => $occurrence->confirmed_at,
            'order' => $occurrence->order ? [
                'id' => $occurrence->order->id,
                'order_number' => $occurrence->order->order_number,
                'status' => $occurrence->order->status,
                'payment_status' => $occurrence->order->payment_status,
                'total' => $occurrence->order->total,
            ] : null,
            'cancellation_reason' => $occurrence->cancellation_reason,
            'exception_note' => $occurrence->exception_note,
        ];
    }

    public static function occurrenceKey(RecurringServicePlan $plan, Carbon $date): string
    {
        return sprintf(
            'P%d|%s|L%d|%s',
            $plan->id,
            $date->toDateString(),
            (int) ($plan->service_contract_location_id ?? 0),
            $plan->meal_type,
        );
    }

    private function dateMatches(RecurringServicePlan $plan, Carbon $date): bool
    {
        $iso = $date->toDateString();

        if (in_array($iso, $plan->excluded_dates ?? [], true)) {
            return false;
        }

        return match ($plan->frequency) {
            RecurringServicePlan::FREQ_DAILY => true,
            RecurringServicePlan::FREQ_WEEKDAYS => $date->isoWeekday() <= 5,
            RecurringServicePlan::FREQ_WEEKLY => in_array($date->isoWeekday(), array_map('intval', $plan->service_days ?? []), true),
            RecurringServicePlan::FREQ_MONTHLY => $this->matchesMonthlyAnchor($plan, $date),
            RecurringServicePlan::FREQ_EXPLICIT => in_array($iso, $plan->service_days ?? [], true),
            default => false,
        };
    }

    /**
     * Monthly recurrence keeps the plan's start day-of-month. When the month is
     * shorter the last day of that month is used (D26-05 month-end handling).
     */
    private function matchesMonthlyAnchor(RecurringServicePlan $plan, Carbon $date): bool
    {
        $anchor = (int) $plan->start_date->day;
        $lastDay = (int) $date->copy()->endOfMonth()->day;
        $target = min($anchor, $lastDay);

        return (int) $date->day === $target;
    }
}
