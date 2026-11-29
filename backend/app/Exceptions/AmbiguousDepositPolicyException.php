<?php

namespace App\Exceptions;

use App\Models\ReservationDepositPolicy;
use DomainException;

/**
 * Stage 5.5 / D-5L — more than one active deposit policy matches a reservation.
 *
 * The resolver never chooses between candidates: it raises this instead, so a
 * deposit amount can never depend on row order, on which policy is newest or
 * oldest, on which policy is worth more, or on any combination of them.
 *
 * The candidate list exists only so an authorised policy administrator can find
 * and fix the overlap. It carries identifying fields only — no amounts,
 * percentages or clamp values — because those figures are not needed to resolve
 * the conflict and D-5E is still undecided. Callers without the deposit policy
 * permissions receive the message alone.
 */
class AmbiguousDepositPolicyException extends DomainException
{
    public const CODE = 'deposit_policy_ambiguous';

    /** @var list<ReservationDepositPolicy> */
    private readonly array $candidates;

    /**
     * @param  iterable<int, ReservationDepositPolicy>  $candidates
     */
    public function __construct(iterable $candidates)
    {
        $this->candidates = is_array($candidates) ? array_values($candidates) : iterator_to_array($candidates, false);

        parent::__construct(
            'More than one active deposit policy matches this reservation, so no deposit amount can be determined. '
            .'Resolve the overlapping policies before a deposit is calculated.'
        );
    }

    /**
     * Identifying detail for an administrator, ordered by policy id so the
     * diagnostic itself is stable.
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(): array
    {
        $rows = array_map(static fn (ReservationDepositPolicy $policy): array => [
            'id' => $policy->id,
            'name' => $policy->name,
            'category' => $policy->category,
            'venue_id' => $policy->venue_id,
            'effective_from' => $policy->effective_from?->toDateString(),
            'effective_to' => $policy->effective_to?->toDateString(),
        ], $this->candidates);

        usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $rows;
    }
}
