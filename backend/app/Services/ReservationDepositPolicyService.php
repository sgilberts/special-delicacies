<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\ReservationDepositPolicy;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stage 5.5 — deposit policy administration.
 *
 * Every write is audited through the existing AuditService. A policy is
 * created as a draft, may be edited only while a draft, and is frozen once
 * activated, so an approved financial policy can never be silently changed
 * under an existing obligation.
 *
 * Activating a policy that overlaps another active policy's scope and period is
 * refused: two matching policies would make the applicable amount ambiguous.
 */
class ReservationDepositPolicyService
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): ReservationDepositPolicy
    {
        $configuration = $this->normalise($data);

        return DB::transaction(function () use ($actor, $configuration): ReservationDepositPolicy {
            $policy = ReservationDepositPolicy::create($configuration + [
                'status' => ReservationDepositPolicy::STATUS_DRAFT,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->audit->log(
                $actor,
                'reservation.deposit.policy_created',
                "Created reservation deposit policy {$policy->name} as a draft.",
                $policy,
                null,
                $this->snapshot($policy)
            );

            return $policy;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, ReservationDepositPolicy $policy, array $data): ReservationDepositPolicy
    {
        return DB::transaction(function () use ($actor, $policy, $data): ReservationDepositPolicy {
            $locked = ReservationDepositPolicy::query()->whereKey($policy->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isDraft()) {
                throw ValidationException::withMessages([
                    'status' => 'Only a draft deposit policy can be edited. Deactivate it and create a new policy instead.',
                ]);
            }

            $configuration = $this->normalise($data, $locked);
            $before = $this->snapshot($locked);

            $locked->update($configuration + ['updated_by' => $actor->id]);

            $this->audit->log(
                $actor,
                'reservation.deposit.policy_updated',
                "Updated reservation deposit policy {$locked->name}.",
                $locked,
                $before,
                $this->snapshot($locked)
            );

            return $locked->refresh();
        });
    }

    public function activate(User $actor, ReservationDepositPolicy $policy): ReservationDepositPolicy
    {
        return DB::transaction(function () use ($actor, $policy): ReservationDepositPolicy {
            $locked = ReservationDepositPolicy::query()->whereKey($policy->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isDraft()) {
                throw ValidationException::withMessages([
                    'status' => 'Only a draft deposit policy can be activated.',
                ]);
            }

            $this->assertNoOverlappingActive($locked);

            $before = $this->snapshot($locked);

            $locked->update([
                'status' => ReservationDepositPolicy::STATUS_ACTIVE,
                'activated_at' => now(),
                'deactivated_at' => null,
                'updated_by' => $actor->id,
            ]);

            $this->audit->log(
                $actor,
                'reservation.deposit.policy_activated',
                "Activated reservation deposit policy {$locked->name}.",
                $locked,
                $before,
                $this->snapshot($locked)
            );

            return $locked->refresh();
        });
    }

    public function deactivate(User $actor, ReservationDepositPolicy $policy, ?string $reason = null): ReservationDepositPolicy
    {
        return DB::transaction(function () use ($actor, $policy, $reason): ReservationDepositPolicy {
            $locked = ReservationDepositPolicy::query()->whereKey($policy->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isActive()) {
                throw ValidationException::withMessages([
                    'status' => 'Only an active deposit policy can be deactivated.',
                ]);
            }

            $before = $this->snapshot($locked);

            $locked->update([
                'status' => ReservationDepositPolicy::STATUS_INACTIVE,
                'deactivated_at' => now(),
                'updated_by' => $actor->id,
            ]);

            $this->audit->log(
                $actor,
                'reservation.deposit.policy_deactivated',
                "Deactivated reservation deposit policy {$locked->name}.",
                $locked,
                $before,
                $this->snapshot($locked) + ['reason' => $reason]
            );

            return $locked->refresh();
        });
    }

    /**
     * Validate and normalise a policy configuration.
     *
     * Nothing is defaulted to a business value: a percentage basis requires the
     * owner's percentage, a fixed basis requires the owner's amount, and the
     * two are mutually exclusive.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalise(array $data, ?ReservationDepositPolicy $existing = null): array
    {
        $value = fn (string $key, mixed $default = null) => array_key_exists($key, $data)
            ? $data[$key]
            : ($existing?->{$key} ?? $default);

        $basis = (string) $value('basis', '');
        $percentage = $this->integerOrNull($value('percentage_basis_points'));
        $fixed = $this->integerOrNull($value('fixed_amount_minor'));
        $minimum = $this->integerOrNull($value('minimum_amount_minor'));
        $maximum = $this->integerOrNull($value('maximum_amount_minor'));

        $errors = [];

        $name = trim((string) $value('name', ''));

        if ($name === '' || mb_strlen($name) > 120) {
            $errors['name'] = 'Give the policy a name of 1 to 120 characters.';
        }

        if (! in_array($basis, ReservationDepositPolicy::BASES, true)) {
            $errors['basis'] = 'Choose a supported deposit basis.';
        }

        if ($basis === ReservationDepositPolicy::BASIS_PERCENTAGE) {
            if (! is_int($percentage)) {
                $errors['percentage_basis_points'] = 'A percentage policy needs a percentage in basis points.';
            } elseif ($percentage < 1 || $percentage > 10000) {
                $errors['percentage_basis_points'] = 'The percentage must be greater than 0 and at most 100.';
            }

            if ($fixed !== null) {
                $errors['fixed_amount_minor'] = 'A percentage policy cannot also set a fixed amount.';
            }

            if ($minimum !== null && (! is_int($minimum) || $minimum < 0)) {
                $errors['minimum_amount_minor'] = 'The minimum amount must be a whole number of pesewas.';
            }

            if ($maximum !== null && (! is_int($maximum) || $maximum < 1)) {
                $errors['maximum_amount_minor'] = 'The maximum amount must be a whole number of pesewas.';
            }

            if (is_int($minimum) && is_int($maximum) && $minimum > $maximum) {
                $errors['maximum_amount_minor'] = 'The maximum amount cannot be below the minimum amount.';
            }
        } elseif ($basis === ReservationDepositPolicy::BASIS_FIXED_AMOUNT) {
            if (! is_int($fixed) || $fixed < 1) {
                $errors['fixed_amount_minor'] = 'A fixed policy needs an amount greater than zero in pesewas.';
            }

            if ($percentage !== null) {
                $errors['percentage_basis_points'] = 'A fixed policy cannot also set a percentage.';
            }

            if ($minimum !== null || $maximum !== null) {
                $errors['minimum_amount_minor'] = 'Minimum and maximum amounts only apply to a percentage policy.';
            }
        }

        $category = $value('category');

        if ($category !== null && ! in_array($category, Reservation::CATEGORIES, true)) {
            $errors['category'] = 'Choose a supported reservation category.';
        }

        $venueId = $value('venue_id');

        if ($venueId !== null) {
            $venueId = (int) $venueId;

            if (! Venue::query()->whereKey($venueId)->exists()) {
                $errors['venue_id'] = 'Choose an existing venue.';
            }
        }

        $from = $value('effective_from');
        $to = $value('effective_to');

        if ($from !== null && $to !== null && strtotime((string) $from) !== false
            && strtotime((string) $to) !== false && strtotime((string) $from) > strtotime((string) $to)) {
            $errors['effective_to'] = 'The end date cannot be before the start date.';
        }

        $currency = strtoupper((string) $value('currency', ReservationDepositPolicy::CURRENCY_GHS));

        if ($currency !== ReservationDepositPolicy::CURRENCY_GHS) {
            $errors['currency'] = 'Only GHS deposit policies are supported.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'name' => $name,
            'description' => $value('description'),
            'basis' => $basis,
            'percentage_basis_points' => $basis === ReservationDepositPolicy::BASIS_PERCENTAGE ? (int) $percentage : null,
            'fixed_amount_minor' => $basis === ReservationDepositPolicy::BASIS_FIXED_AMOUNT ? (int) $fixed : null,
            'minimum_amount_minor' => $basis === ReservationDepositPolicy::BASIS_PERCENTAGE ? $minimum : null,
            'maximum_amount_minor' => $basis === ReservationDepositPolicy::BASIS_PERCENTAGE ? $maximum : null,
            'currency' => $currency,
            'category' => $category,
            'venue_id' => $venueId,
            'effective_from' => $from,
            'effective_to' => $to,
        ];
    }

    /**
     * Two active policies must never both apply to the same reservation.
     */
    private function assertNoOverlappingActive(ReservationDepositPolicy $policy): void
    {
        $others = ReservationDepositPolicy::query()
            ->active()
            ->whereKeyNot($policy->getKey())
            ->get();

        foreach ($others as $other) {
            if ($this->scopesOverlap($policy, $other)) {
                throw ValidationException::withMessages([
                    'status' => 'Another active deposit policy already covers this category, venue and period. Deactivate it first.',
                ]);
            }
        }
    }

    private function scopesOverlap(ReservationDepositPolicy $a, ReservationDepositPolicy $b): bool
    {
        $categoryOverlap = $a->category === null || $b->category === null || $a->category === $b->category;
        $venueOverlap = $a->venue_id === null || $b->venue_id === null || (int) $a->venue_id === (int) $b->venue_id;

        $fromA = $a->effective_from;
        $toA = $a->effective_to;
        $fromB = $b->effective_from;
        $toB = $b->effective_to;

        $periodOverlap = ($fromA === null || $toB === null || $fromA->lessThanOrEqualTo($toB))
            && ($fromB === null || $toA === null || $fromB->lessThanOrEqualTo($toA));

        return $categoryOverlap && $venueOverlap && $periodOverlap;
    }

    /**
     * Accept an int, a digit-only string, or null; anything else stays as-is so
     * the caller's validation rejects it.
     */
    private function integerOrNull(mixed $value): mixed
    {
        if ($value === null || is_int($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit(trim($value))) {
            return (int) trim($value);
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(ReservationDepositPolicy $policy): array
    {
        $snapshot = [];

        foreach (ReservationDepositPolicy::CONFIGURATION_FIELDS as $field) {
            $snapshot[$field] = $policy->{$field};
        }

        $snapshot['status'] = $policy->status;

        return $snapshot;
    }
}
