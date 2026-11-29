<?php

namespace App\Services;

use App\Exceptions\AmbiguousDepositPolicyException;
use App\Models\Reservation;
use App\Models\ReservationDepositObligation;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stage 5.5 — deposit obligations.
 *
 * This service records what a reservation owes under the applicable policy. It
 * is deliberately NOT called from the Stage 5.4 lifecycle yet: which transitions
 * create or recalculate an obligation depends on D-5G/D-5H, so reservation
 * behaviour stays exactly as accepted in Stage 5.4.
 *
 * Creating the same obligation twice for one reservation, policy and policy
 * event returns the existing open row instead of writing a duplicate.
 */
class ReservationDepositObligationService
{
    public function __construct(
        private readonly ReservationDepositPolicyResolver $resolver,
        private readonly ReservationDepositCalculator $calculator,
        private readonly AuditService $audit,
    ) {}

    public function create(
        User $actor,
        Reservation $reservation,
        string $trigger = ReservationDepositObligation::TRIGGER_MANUAL
    ): ReservationDepositObligation {
        if (! in_array($trigger, ReservationDepositObligation::TRIGGERS, true)) {
            throw new DomainException("Unsupported deposit obligation trigger [{$trigger}].");
        }

        return DB::transaction(function () use ($actor, $reservation, $trigger): ReservationDepositObligation {
            $locked = Reservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isTerminal()) {
                throw ValidationException::withMessages([
                    'reservation' => 'A closed reservation cannot acquire a deposit obligation.',
                ]);
            }

            $existing = ReservationDepositObligation::query()
                ->where('reservation_id', $locked->id)
                ->where('trigger', $trigger)
                ->open()
                ->first();

            if ($existing) {
                return $existing;
            }

            $policy = $this->resolver->resolve($locked);

            if ($policy === null) {
                throw ValidationException::withMessages([
                    'policy' => 'No active deposit policy applies to this reservation.',
                ]);
            }

            $calculation = $this->calculator->calculate(
                $policy,
                $locked->booking_value,
                (int) $locked->guest_count
            );

            $obligation = ReservationDepositObligation::create([
                'reservation_id' => $locked->id,
                'policy_id' => $policy->id,
                'trigger' => $trigger,
                'status' => ReservationDepositObligation::STATUS_OPEN,
                'basis' => $calculation['basis'],
                'percentage_basis_points' => $calculation['percentage_basis_points'],
                'fixed_amount_minor' => $calculation['fixed_amount_minor'],
                'minimum_amount_minor' => $calculation['minimum_amount_minor'],
                'maximum_amount_minor' => $calculation['maximum_amount_minor'],
                'booking_value_minor' => $calculation['booking_value_minor'],
                'guest_count' => $calculation['guest_count'],
                'required_amount_minor' => $calculation['required_amount_minor'],
                'currency' => $calculation['currency'],
                'policy_snapshot' => [
                    'policy' => ReservationDepositPresenter::policy($policy),
                    'calculation' => $calculation,
                    'captured_at' => now()->toIso8601String(),
                ],
                'created_by' => $actor->id,
            ]);

            $this->audit->log(
                $actor,
                'reservation.deposit.obligation_created',
                "Recorded a deposit obligation of {$obligation->currency} "
                    .PaymentAllocationService::formatMinorUnits($obligation->required_amount_minor)
                    ." on reservation {$locked->reference}.",
                $obligation,
                null,
                ReservationDepositPresenter::obligation($obligation)
            );

            return $obligation;
        });
    }

    /**
     * Read-only deposit position for the staff reservation detail.
     *
     * An ambiguous policy set is reported as a conflict, never as an amount:
     * `policy_applies` stays false and no obligation is invented. The candidate
     * policies are attached only for a viewer who may administer deposit
     * policies (D-5L); everyone else gets the message alone.
     *
     * @return array<string, mixed>
     */
    public function position(Reservation $reservation, ?User $viewer = null): array
    {
        $policy = null;
        $policyError = null;
        $policyConflict = null;

        try {
            $policy = $this->resolver->resolve($reservation);
        } catch (AmbiguousDepositPolicyException $exception) {
            $policyError = $exception->getMessage();
            $policyConflict = [
                'code' => AmbiguousDepositPolicyException::CODE,
                'message' => $exception->getMessage(),
                'candidates' => $this->maySeePolicyDiagnostics($viewer) ? $exception->candidates() : [],
            ];
        } catch (DomainException $exception) {
            $policyError = $exception->getMessage();
        }

        $obligation = ReservationDepositObligation::query()
            ->where('reservation_id', $reservation->id)
            ->orderByDesc('id')
            ->first();

        return [
            'policy_applies' => $policy !== null,
            'required' => $obligation !== null && $obligation->isOpen(),
            'policy' => ReservationDepositPresenter::policy($policy),
            'policy_error' => $policyError,
            'policy_conflict' => $policyConflict,
            'obligation' => ReservationDepositPresenter::obligation($obligation),
        ];
    }

    /**
     * D-5L: policy-conflict diagnostics are administration detail. They are
     * shown only to a viewer who holds a deposit policy permission; a super
     * administrator's implicit access covers both slugs.
     */
    private function maySeePolicyDiagnostics(?User $viewer): bool
    {
        return $viewer !== null && $viewer->hasAnyPermission([
            'reservations.deposits.policy.view',
            'reservations.deposits.policy.manage',
        ]);
    }
}
