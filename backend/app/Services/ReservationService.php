<?php

namespace App\Services;

use App\Events\PublicReservationAvailabilityChanged;
use App\Models\Customer;
use App\Models\Reservation;
use App\Models\ReservationAllocation;
use App\Models\ReservationCategory;
use App\Models\ReservationDepositChange;
use App\Models\ReservationLock;
use App\Models\ReservationStatusEvent;
use App\Models\RestaurantTable;
use App\Models\SeatingArea;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 15 (P15.4-P15.8) — the reservation lifecycle.
 *
 * Every availability-affecting write runs inside a transaction that first locks
 * the single reservation lock row, then re-checks conflicts before inserting.
 * Two simultaneous requests therefore cannot allocate the same table, area or
 * the whole venue for overlapping periods.
 */
class ReservationService
{
    public function __construct(
        private readonly ReservationSettings $settings,
        private readonly ReservationAvailabilityService $availability,
        private readonly ReservationPricingService $pricing,
        private readonly ReservationNotifier $notifier,
        private readonly AuditService $audit,
    ) {}

    public static function rules(): array
    {
        return [
            'reservation_category' => ['nullable', 'string', 'in:table,seating_area,whole_venue'],
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:1440'],
            'party_size' => ['required', 'integer', 'min:1', 'max:1000'],
            'table_ids' => ['nullable', 'array', 'max:20'],
            'table_ids.*' => ['integer', 'distinct'],
            'seating_area_id' => ['nullable', 'integer'],
            'seating_area_ids' => ['nullable', 'array', 'max:10'],
            'seating_area_ids.*' => ['integer', 'distinct'],
            'organisation_id' => ['nullable', 'integer'],
            'contact_name' => ['required', 'string', 'max:120'],
            'contact_phone' => ['required', 'string', 'max:30'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'special_requests' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array{reservation: Reservation, access_token: ?string, replayed: bool}
     */
    public function create(array $input, ?Customer $customer, Request $request, ?User $staff = null): array
    {
        $code = (string) ($input['reservation_category'] ?? ReservationCategory::CODE_TABLE);
        $category = ReservationCategory::query()->active()->where('code', $code)->first();
        if (! $category) {
            throw new DomainException('That reservation type is not currently available.');
        }

        $isVenue = $code === ReservationCategory::CODE_WHOLE_VENUE;
        $window = $this->availability->buildWindow($input, $isVenue);
        $partySize = (int) $input['party_size'];

        // Whole-venue capacity is authoritative configuration, never a value
        // supplied by the browser. A venue with no configured capacity is
        // reported as an unresolved business rule instead of being guessed.
        if ($isVenue) {
            if (! $this->settings->venueEnabled()) {
                throw new DomainException('Whole-venue bookings are not currently open.');
            }
            $venueCapacity = $this->settings->venueCapacity();
            if ($venueCapacity > 0 && $partySize > $venueCapacity) {
                throw new DomainException('The whole venue seats up to '.$venueCapacity.' guests.');
            }
        }

        return DB::transaction(function () use ($input, $customer, $request, $staff, $category, $isVenue, $window, $partySize, $code) {
            $this->lockWrites();

            if (! empty($input['idempotency_key'])) {
                $existing = Reservation::query()->where('idempotency_key', $input['idempotency_key'])->first();
                if ($existing) {
                    return ['reservation' => $existing->fresh(), 'access_token' => null, 'replayed' => true];
                }
            }

            $tables = collect();
            $areas = collect();
            $mode = Reservation::MODE_TABLE;

            if ($isVenue) {
                $mode = Reservation::MODE_VENUE;
            } elseif ($code === ReservationCategory::CODE_SEATING_AREA) {
                $mode = Reservation::MODE_SEATING_AREA;
                $requestedAreaIds = $input['seating_area_ids'] ?? [];
                if ($requestedAreaIds === [] && ! empty($input['seating_area_id'])) {
                    $requestedAreaIds = [(int) $input['seating_area_id']];
                }
                $areas = $this->resolveAreas($requestedAreaIds, $partySize);
            } else {
                $tables = $this->resolveTables($input['table_ids'] ?? [], $partySize, $input['seating_area_id'] ?? null);
            }

            $buffer = $category->buffer_minutes ?? $this->settings->bufferMinutes();
            $quote = $this->pricing->quote($category, $partySize);
            $requiresApproval = (bool) $category->requires_approval;

            // A request that still needs staff review does not occupy anything;
            // the conflict check runs again when staff approve it. Everything
            // that is confirmed or held immediately is checked now.
            if (! $requiresApproval) {
                $checkStart = $window['starts_at']->subMinutes($buffer);
                $checkEnd = $window['ends_at']->addMinutes($buffer);
                $this->assertAvailable($checkStart, $checkEnd, $tables, $areas, $isVenue);
            }
            $status = $requiresApproval
                ? Reservation::STATUS_PENDING
                : ($quote['deposit_minor'] > 0 ? Reservation::STATUS_AWAITING_PAYMENT : Reservation::STATUS_CONFIRMED);

            $token = Str::random(48);
            $reservation = Reservation::create([
                'reference' => $this->newReference(),
                'access_token_hash' => hash('sha256', $token),
                'reservation_category_id' => $category->id,
                'customer_id' => $customer?->id,
                'organisation_id' => $this->validatedOrganisationId($input['organisation_id'] ?? null, $customer),
                'created_by_user_id' => $staff?->id,
                'resource_mode' => $mode,
                'status' => $status,
                'payment_status' => $quote['deposit_minor'] > 0 ? Reservation::PAYMENT_PENDING : Reservation::PAYMENT_NOT_REQUIRED,
                'party_size' => $partySize,
                'starts_at' => $window['starts_at']->setTimezone((string) config('app.timezone')),
                'ends_at' => $window['ends_at']->setTimezone((string) config('app.timezone')),
                'contact_name' => $input['contact_name'],
                'contact_phone' => $input['contact_phone'],
                'contact_email' => $input['contact_email'] ?? $customer?->email,
                'special_requests' => $input['special_requests'] ?? null,
                'price_total' => $quote['total'],
                'price_breakdown' => $quote['breakdown'],
                'currency' => 'GHS',
                'deposit_percentage' => $quote['deposit_percentage'],
                'deposit_required' => $quote['deposit_required'],
                'amount_paid' => '0.00',
                'hold_expires_at' => $status === Reservation::STATUS_AWAITING_PAYMENT
                    ? now()->addMinutes($this->holdMinutesFor($category))
                    : null,
                'idempotency_key' => $input['idempotency_key'] ?? null,
                'submitted_at' => now(),
                'confirmed_at' => $status === Reservation::STATUS_CONFIRMED ? now() : null,
            ]);

            $this->writeAllocations($reservation, $window, $tables, $areas, $isVenue, $buffer);
            $this->recordEvent($reservation, 'submitted', null, $status, $staff ? 'staff' : 'customer', $staff?->id ?? $customer?->id, null, [
                'resource_mode' => $mode,
                'party_size' => $partySize,
            ]);

            $this->audit->log($staff, 'reservation.created', 'Reservation '.$reservation->reference.' created', $reservation, null, [
                'status' => $status,
                'resource_mode' => $mode,
                'starts_at' => (string) $reservation->starts_at,
                'ends_at' => (string) $reservation->ends_at,
                'price_total' => $reservation->price_total,
                'deposit_percentage' => $reservation->deposit_percentage,
                'deposit_required' => $reservation->deposit_required,
            ], $request);

            if ($status === Reservation::STATUS_AWAITING_PAYMENT) {
                $this->notifier->customer($reservation, 'awaiting_payment', 'Please pay the reservation deposit to secure this booking.', true);
            } elseif ($status === Reservation::STATUS_CONFIRMED) {
                $this->notifier->customer($reservation, 'confirmed', null, true);
            } else {
                $this->notifier->customer($reservation, 'submitted', null, true);
                $this->notifier->staff($reservation, 'submitted', 'A new reservation request is awaiting review.');
            }

            return ['reservation' => $reservation->fresh(), 'access_token' => $token, 'replayed' => false];
        });
    }

    public function approve(User $actor, Reservation $reservation, Request $request, ?string $note = null): Reservation
    {
        return DB::transaction(function () use ($actor, $reservation, $request, $note) {
            $this->lockWrites();
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if ($locked->status !== Reservation::STATUS_PENDING) {
                throw new DomainException('Only a request awaiting review can be approved.');
            }
            if (! $this->availability->stillAvailable($locked)) {
                throw new DomainException('The requested period is no longer available. Decline or propose another time.');
            }

            $from = $locked->status;
            $depositMinor = PaymentAllocationService::toMinorUnits((string) $locked->deposit_required);
            $status = $depositMinor > 0 ? Reservation::STATUS_AWAITING_PAYMENT : Reservation::STATUS_CONFIRMED;
            $locked->forceFill([
                'status' => $status,
                'reviewed_at' => now(),
                'confirmed_at' => $status === Reservation::STATUS_CONFIRMED ? now() : null,
                'hold_expires_at' => $status === Reservation::STATUS_AWAITING_PAYMENT
                    ? now()->addMinutes($this->holdMinutesFor($locked->category))
                    : null,
                'payment_status' => $depositMinor > 0 ? Reservation::PAYMENT_PENDING : Reservation::PAYMENT_NOT_REQUIRED,
                'decision_reason' => $note ?? $locked->decision_reason,
            ])->save();

            $this->recordEvent($locked, 'approved', $from, $status, 'staff', $actor->id, $note);
            $this->audit->log($actor, 'reservation.approved', 'Reservation '.$locked->reference.' approved', $locked, ['status' => $from], ['status' => $status], $request);
            $this->notifier->customer($locked, $status === Reservation::STATUS_CONFIRMED ? 'confirmed' : 'approved', $note);

            return $locked->fresh();
        });
    }

    public function decline(User $actor, Reservation $reservation, Request $request, ?string $reason = null): Reservation
    {
        return DB::transaction(function () use ($actor, $reservation, $request, $reason) {
            $this->lockWrites();
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if (! in_array($locked->status, [Reservation::STATUS_PENDING, Reservation::STATUS_AWAITING_PAYMENT], true)) {
                throw new DomainException('This reservation can no longer be declined.');
            }
            $from = $locked->status;
            $locked->forceFill([
                'status' => Reservation::STATUS_DECLINED,
                'decision_reason' => $reason,
                'hold_expires_at' => null,
                'reviewed_at' => now(),
            ])->save();

            $this->recordEvent($locked, 'declined', $from, $locked->status, 'staff', $actor->id, $reason);
            $this->audit->log($actor, 'reservation.declined', 'Reservation '.$locked->reference.' declined', $locked, ['status' => $from], ['status' => $locked->status, 'reason' => $reason], $request);
            $this->notifier->customer($locked, 'declined', $reason);

            return $locked->fresh();
        });
    }

    public function confirm(User $actor, Reservation $reservation, Request $request, ?string $note = null): Reservation
    {
        return DB::transaction(function () use ($actor, $reservation, $request, $note) {
            $this->lockWrites();
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if (! in_array($locked->status, [Reservation::STATUS_PENDING, Reservation::STATUS_AWAITING_PAYMENT], true)) {
                throw new DomainException('This reservation cannot be confirmed from its current state.');
            }
            $paidMinor = PaymentAllocationService::toMinorUnits((string) $locked->amount_paid);
            $depositMinor = PaymentAllocationService::toMinorUnits((string) $locked->deposit_required);
            if ($paidMinor < $depositMinor) {
                throw new DomainException('The required deposit has not been verified yet.');
            }
            if (! $this->availability->stillAvailable($locked)) {
                throw new DomainException('The requested period is no longer available.');
            }

            $from = $locked->status;
            $locked->forceFill([
                'status' => Reservation::STATUS_CONFIRMED,
                'confirmed_at' => now(),
                'hold_expires_at' => null,
                'reviewed_at' => $locked->reviewed_at ?? now(),
                'decision_reason' => $note ?? $locked->decision_reason,
            ])->save();

            $this->recordEvent($locked, 'confirmed', $from, $locked->status, 'staff', $actor->id, $note);
            $this->audit->log($actor, 'reservation.confirmed', 'Reservation '.$locked->reference.' confirmed', $locked, ['status' => $from], ['status' => $locked->status], $request);
            $this->notifier->customer($locked, 'confirmed', $note);

            return $locked->fresh();
        });
    }

    public function cancel(
        Reservation $reservation,
        string $actorType,
        ?int $actorId,
        Request $request,
        ?string $reason = null,
        bool $enforceCustomerDeadline = false,
    ): Reservation {
        return DB::transaction(function () use ($reservation, $actorType, $actorId, $request, $reason, $enforceCustomerDeadline) {
            $this->lockWrites();
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if (! in_array($locked->status, [Reservation::STATUS_PENDING, Reservation::STATUS_AWAITING_PAYMENT, Reservation::STATUS_CONFIRMED], true)) {
                throw new DomainException('This reservation cannot be cancelled.');
            }
            if ($enforceCustomerDeadline && $locked->status === Reservation::STATUS_CONFIRMED) {
                $deadline = CarbonImmutable::instance($locked->starts_at)
                    ->subHours($this->settings->cancellationDeadlineHours());
                if (CarbonImmutable::now()->greaterThan($deadline)) {
                    throw new DomainException('The online cancellation window has closed. Please contact the restaurant.');
                }
            }

            $from = $locked->status;
            $locked->forceFill([
                'status' => Reservation::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
                'hold_expires_at' => null,
            ])->save();

            $this->recordEvent($locked, 'cancelled', $from, $locked->status, $actorType, $actorId, $reason);
            $this->audit->log($actorType === 'staff' ? $actorId : null, 'reservation.cancelled', 'Reservation '.$locked->reference.' cancelled', $locked, ['status' => $from], [
                'status' => $locked->status,
                'reason' => $reason,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
            ], $request);
            $this->notifier->customer($locked, 'cancelled', $reason);

            return $locked->fresh();
        });
    }

    public function complete(User $actor, Reservation $reservation, Request $request): Reservation
    {
        return DB::transaction(function () use ($actor, $reservation, $request) {
            $this->lockWrites();
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if ($locked->status !== Reservation::STATUS_CONFIRMED) {
                throw new DomainException('Only a confirmed reservation can be completed.');
            }
            $locked->forceFill(['status' => Reservation::STATUS_COMPLETED, 'completed_at' => now()])->save();
            $this->recordEvent($locked, 'completed', Reservation::STATUS_CONFIRMED, $locked->status, 'staff', $actor->id);
            $this->audit->log($actor, 'reservation.completed', 'Reservation '.$locked->reference.' completed', $locked, null, ['status' => $locked->status], $request);
            $this->notifier->customer($locked, 'completed');

            return $locked->fresh();
        });
    }

    /** Release expired payment holds. Safe to run repeatedly. */
    public function expireHolds(): int
    {
        $expired = 0;
        Reservation::query()
            ->where('status', Reservation::STATUS_AWAITING_PAYMENT)
            ->whereNotNull('hold_expires_at')
            ->where('hold_expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function ($reservations) use (&$expired): void {
                foreach ($reservations as $reservation) {
                    $didExpire = DB::transaction(function () use ($reservation): bool {
                        $locked = Reservation::query()->lockForUpdate()->find($reservation->id);
                        if (! $locked || $locked->status !== Reservation::STATUS_AWAITING_PAYMENT
                            || ! $locked->hold_expires_at || $locked->hold_expires_at->isFuture()) {
                            return false;
                        }
                        $locked->forceFill([
                            'status' => Reservation::STATUS_EXPIRED,
                            'expired_at' => now(),
                        ])->save();
                        $this->recordEvent($locked, 'hold_expired', Reservation::STATUS_AWAITING_PAYMENT, $locked->status, 'system', null);
                        $this->notifier->customer($locked, 'hold_expired', 'The deposit was not received in time, so the held table has been released.');
                        return true;
                    });
                    if ($didExpire) {
                        $expired++;
                    }
                }
            });

        return $expired;
    }

    public function updateDepositPercentage(
        User $actor,
        Reservation $reservation,
        string $percentage,
        ?string $reason,
        Request $request,
    ): Reservation {
        return DB::transaction(function () use ($actor, $reservation, $percentage, $reason, $request) {
            $this->lockWrites();
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if (in_array($locked->status, [Reservation::STATUS_CANCELLED, Reservation::STATUS_DECLINED, Reservation::STATUS_EXPIRED], true)) {
                throw new DomainException('The deposit cannot be changed on a closed reservation.');
            }

            $newPercentage = $this->pricing->normalisePercentage($percentage);
            $totalMinor = PaymentAllocationService::toMinorUnits((string) $locked->price_total);
            $newDepositMinor = $this->pricing->depositFor($totalMinor, $newPercentage);
            $paidMinor = PaymentAllocationService::toMinorUnits((string) $locked->amount_paid);
            if ($newDepositMinor < $paidMinor) {
                throw new DomainException('The new deposit is less than the amount already paid; refund it through the existing refund workflow first.');
            }

            $oldPercentage = (string) $locked->deposit_percentage;
            $oldDeposit = (string) $locked->deposit_required;
            $locked->forceFill([
                'deposit_percentage' => $newPercentage,
                'deposit_required' => PaymentAllocationService::formatMinorUnits($newDepositMinor),
                'payment_status' => $this->paymentStatusFor($newDepositMinor, $paidMinor, $totalMinor),
            ])->save();

            $this->recordDepositChange($locked, $oldPercentage, $newPercentage, (string) $locked->price_total, (string) $locked->price_total, $oldDeposit, (string) $locked->deposit_required, $actor->id, $reason);
            $this->recordEvent($locked, 'deposit_changed', $locked->status, $locked->status, 'staff', $actor->id, $reason, [
                'old_percentage' => $oldPercentage,
                'new_percentage' => $newPercentage,
                'deposit_required' => (string) $locked->deposit_required,
            ]);
            $this->audit->log($actor, 'reservation.deposit.updated', 'Reservation deposit percentage changed', $locked, [
                'deposit_percentage' => $oldPercentage,
                'deposit_required' => $oldDeposit,
            ], [
                'deposit_percentage' => $newPercentage,
                'deposit_required' => (string) $locked->deposit_required,
                'reason' => $reason,
            ], $request);

            if ($locked->status === Reservation::STATUS_AWAITING_PAYMENT && $newDepositMinor <= $paidMinor) {
                $locked->forceFill([
                    'status' => Reservation::STATUS_CONFIRMED,
                    'confirmed_at' => now(),
                    'hold_expires_at' => null,
                ])->save();
                $this->recordEvent($locked, 'confirmed', Reservation::STATUS_AWAITING_PAYMENT, $locked->status, 'staff', $actor->id, 'No deposit outstanding after adjustment.');
                $this->notifier->customer($locked, 'confirmed');
            }

            return $locked->fresh();
        });
    }

    public function updatePrice(User $actor, Reservation $reservation, string $total, ?string $reason, Request $request): Reservation
    {
        return DB::transaction(function () use ($actor, $reservation, $total, $reason, $request) {
            $this->lockWrites();
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if (in_array($locked->status, [Reservation::STATUS_CANCELLED, Reservation::STATUS_DECLINED, Reservation::STATUS_EXPIRED], true)) {
                throw new DomainException('The price cannot be changed on a closed reservation.');
            }

            $newTotal = $this->pricing->normaliseAmount($total);
            $totalMinor = PaymentAllocationService::toMinorUnits($newTotal);
            $paidMinor = PaymentAllocationService::toMinorUnits((string) $locked->amount_paid);
            if ($paidMinor > $totalMinor) {
                throw new DomainException('The new price is below the amount already paid; use the refund workflow instead.');
            }

            $newDepositMinor = $this->pricing->depositFor($totalMinor, (string) $locked->deposit_percentage);
            $oldPrice = (string) $locked->price_total;
            $oldDeposit = (string) $locked->deposit_required;
            $locked->forceFill([
                'price_total' => $newTotal,
                'deposit_required' => PaymentAllocationService::formatMinorUnits($newDepositMinor),
                'payment_status' => $this->paymentStatusFor($newDepositMinor, $paidMinor, $totalMinor),
            ])->save();

            $this->recordDepositChange($locked, (string) $locked->deposit_percentage, (string) $locked->deposit_percentage, $oldPrice, $newTotal, $oldDeposit, (string) $locked->deposit_required, $actor->id, $reason);
            $this->recordEvent($locked, 'price_updated', $locked->status, $locked->status, 'staff', $actor->id, $reason, [
                'old_total' => $oldPrice,
                'new_total' => $newTotal,
                'deposit_required' => (string) $locked->deposit_required,
            ]);
            $this->audit->log($actor, 'reservation.price.updated', 'Reservation price updated', $locked, [
                'price_total' => $oldPrice,
                'deposit_required' => $oldDeposit,
            ], [
                'price_total' => $newTotal,
                'deposit_required' => (string) $locked->deposit_required,
                'reason' => $reason,
            ], $request);

            return $locked->fresh();
        });
    }

    public function reallocateTables(User $actor, Reservation $reservation, array $tableIds, Request $request): Reservation
    {
        return DB::transaction(function () use ($actor, $reservation, $tableIds, $request) {
            $this->lockWrites();
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if ($locked->resource_mode !== Reservation::MODE_TABLE) {
                throw new DomainException('Only table reservations can be reallocated.');
            }
            if (in_array($locked->status, [Reservation::STATUS_CANCELLED, Reservation::STATUS_DECLINED, Reservation::STATUS_EXPIRED, Reservation::STATUS_COMPLETED], true)) {
                throw new DomainException('A closed reservation cannot be reallocated.');
            }

            $tables = $this->resolveTables($tableIds, (int) $locked->party_size, null);
            $buffer = $this->settings->bufferMinutes();
            $start = CarbonImmutable::instance($locked->starts_at)->subMinutes($buffer);
            $end = CarbonImmutable::instance($locked->ends_at)->addMinutes($buffer);
            $this->assertAvailable($start, $end, $tables, null, false, $locked->id);

            $old = $locked->allocations()->get()->map(fn (ReservationAllocation $allocation) => $allocation->restaurant_table_id)->filter()->values()->all();
            $locked->allocations()->delete();
            $this->writeAllocations($locked, [
                'starts_at' => CarbonImmutable::instance($locked->starts_at),
                'ends_at' => CarbonImmutable::instance($locked->ends_at),
            ], $tables, null, false, $buffer);

            $new = $tables->pluck('id')->all();
            $this->recordEvent($locked, 'resources_reallocated', $locked->status, $locked->status, 'staff', $actor->id, null, ['from' => $old, 'to' => $new]);
            $this->audit->log($actor, 'reservation.resources.reallocated', 'Reservation tables reallocated', $locked, ['table_ids' => $old], ['table_ids' => $new], $request);
            $this->notifier->customer($locked, 'modified', 'Your allocated table has been updated.');

            return $locked->fresh();
        });
    }

    public function updateInternalNotes(User $actor, Reservation $reservation, ?string $notes, Request $request): Reservation
    {
        $old = $reservation->internal_notes;
        $reservation->forceFill(['internal_notes' => $notes])->save();
        $this->recordEvent($reservation, 'internal_note', $reservation->status, $reservation->status, 'staff', $actor->id);
        $this->audit->log($actor, 'reservation.notes.updated', 'Reservation internal notes updated', $reservation, ['internal_notes' => $old], ['internal_notes' => $notes], $request);

        return $reservation->fresh();
    }

    public function requestModification(Customer $customer, Reservation $reservation, string $message, Request $request): Reservation
    {
        return DB::transaction(function () use ($customer, $reservation, $message, $request) {
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if (in_array($locked->status, [Reservation::STATUS_CANCELLED, Reservation::STATUS_DECLINED, Reservation::STATUS_EXPIRED, Reservation::STATUS_COMPLETED], true)) {
                throw new DomainException('A closed reservation cannot be modified.');
            }
            $this->recordEvent($locked, 'modification_requested', $locked->status, $locked->status, 'customer', $customer->id, $message);
            $this->audit->log(null, 'reservation.modification.requested', 'Customer requested a reservation modification', $locked, null, [
                'customer_id' => $customer->id,
                'message' => $message,
            ], $request);
            $this->notifier->staff($locked, 'modified', 'Customer modification request: '.$message);

            return $locked->fresh();
        });
    }

    /**
     * Link guest bookings that were made before the customer had an account (or
     * while their token was not attached) to the account that can prove the
     * contact detail. Only a verified email address or telephone number is
     * accepted as proof; an unverified value never grants access to a booking.
     *
     * The update is scoped to `customer_id = null`, so an existing owner is
     * never replaced.
     */
    public function claimGuestReservationsFor(Customer $customer): int
    {
        if (! $customer->is_active) {
            return 0;
        }

        $email = mb_strtolower(trim((string) $customer->email));
        $digits = preg_replace('/\D+/', '', (string) $customer->phone) ?? '';
        $lastNine = strlen($digits) >= 9 ? substr($digits, -9) : '';

        $emailVerified = $customer->email_verified_at !== null && $email !== '';
        $phoneVerified = $customer->phone_verified_at !== null && strlen($lastNine) === 9;
        if (! $emailVerified && ! $phoneVerified) {
            return 0;
        }

        return Reservation::query()
            ->whereNull('customer_id')
            ->where(function ($query) use ($email, $emailVerified, $lastNine, $phoneVerified): void {
                if ($emailVerified) {
                    $query->whereRaw('LOWER(contact_email) = ?', [$email]);
                }
                if ($phoneVerified) {
                    $emailVerified
                        ? $query->orWhere('contact_phone', 'like', '%'.$lastNine.'%')
                        : $query->where('contact_phone', 'like', '%'.$lastNine.'%');
                }
            })
            ->update(['customer_id' => $customer->id]);
    }

    public function findVisibleToCustomer(Customer $customer, string $reference): Reservation
    {
        $reservation = Reservation::query()
            ->where('reference', $reference)
            ->where('customer_id', $customer->id)
            ->first();

        // A booking created before the account linkage existed is claimed only
        // when the customer can prove the verified contact detail.
        if (! $reservation) {
            $this->claimGuestReservationsFor($customer);
            $reservation = Reservation::query()
                ->where('reference', $reference)
                ->where('customer_id', $customer->id)
                ->first();
        }

        abort_if(! $reservation, 404, 'Reservation not found.');

        return $reservation;
    }

    public function findByReferenceAndToken(string $reference, string $token): Reservation
    {
        $reservation = Reservation::query()->where('reference', $reference)->first();
        // The booking's own one-time token and the key-derived token embedded in
        // reservation e-mails are both accepted; neither is stored in plain text.
        abort_if(! $reservation || ! app(ReservationAccess::class)->matches($reservation, $token), 404, 'Reservation not found.');

        return $reservation;
    }

    private function holdMinutesFor(?ReservationCategory $category): int
    {
        return $category?->hold_minutes ?: $this->settings->holdMinutes();
    }

    private function paymentStatusFor(int $depositMinor, int $paidMinor, int $totalMinor): string
    {
        if ($totalMinor > 0 && $paidMinor >= $totalMinor) {
            return Reservation::PAYMENT_PAID;
        }
        if ($depositMinor > 0 && $paidMinor >= $depositMinor) {
            return Reservation::PAYMENT_DEPOSIT_PAID;
        }

        return $depositMinor > 0 ? Reservation::PAYMENT_PENDING : Reservation::PAYMENT_NOT_REQUIRED;
    }

    private function lockWrites(): void
    {
        ReservationLock::query()->where('name', 'reservations')->lockForUpdate()->first();
    }

    private function newReference(): string
    {
        do {
            $reference = 'RSV-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (Reservation::query()->where('reference', $reference)->exists());

        return $reference;
    }

    private function validatedOrganisationId(mixed $organisationId, ?Customer $customer): ?int
    {
        if ($organisationId === null || $organisationId === '' || $customer === null) {
            return null;
        }
        $member = $customer->organisationMemberships()
            ->where('organisation_id', (int) $organisationId)
            ->where('status', 'active')
            ->exists();
        if (! $member) {
            throw new DomainException('You are not an active member of that organisation.');
        }

        return (int) $organisationId;
    }

    /** @return \Illuminate\Support\Collection<int, RestaurantTable> */
    private function resolveTables(array $tableIds, int $partySize, mixed $areaId): \Illuminate\Support\Collection
    {
        $tableIds = array_values(array_unique(array_map('intval', $tableIds)));
        if ($tableIds === []) {
            throw new DomainException('Select at least one table for this reservation.');
        }

        $tables = RestaurantTable::query()->with('seatingArea')->whereIn('id', $tableIds)->get();
        if ($tables->count() !== count($tableIds)) {
            throw new DomainException('One or more selected tables no longer exist.');
        }
        foreach ($tables as $table) {
            if (! $table->is_active || ! $table->booking_eligible) {
                throw new DomainException('Table '.$table->table_number.' is not available for reservations.');
            }
            if ($table->seatingArea && (! $table->seatingArea->is_active || ! $table->seatingArea->is_bookable)) {
                throw new DomainException('The seating area for table '.$table->table_number.' is not bookable.');
            }
            if ($areaId !== null && $areaId !== '' && (int) $table->seating_area_id !== (int) $areaId) {
                throw new DomainException('Every selected table must belong to the chosen seating area.');
            }
        }
        if ($tables->sum('capacity') < $partySize) {
            throw new DomainException('The selected tables seat '.$tables->sum('capacity').' guests, fewer than the party size of '.$partySize.'.');
        }

        return $tables;
    }

    /**
     * Resolve every selected seating area against authoritative records.
     * Duplicate, inactive, unbookable or unknown ids are rejected; the
     * combined capacity is the sum of the stored capacities.
     *
     * @param  array<int, mixed>  $areaIds
     * @return \Illuminate\Support\Collection<int, SeatingArea>
     */
    private function resolveAreas(array $areaIds, int $partySize): \Illuminate\Support\Collection
    {
        $ids = array_values(array_unique(array_map('intval', $areaIds)));
        $ids = array_values(array_filter($ids, fn (int $id) => $id > 0));
        if ($ids === []) {
            throw new DomainException('Choose at least one seating area.');
        }

        $areas = SeatingArea::query()->whereIn('id', $ids)->get();
        if ($areas->count() !== count($ids)) {
            throw new DomainException('One or more selected seating areas are not available.');
        }
        foreach ($areas as $area) {
            if (! $area->is_active || ! $area->is_bookable) {
                throw new DomainException('One or more selected seating areas are not available.');
            }
        }

        $combinedCapacity = (int) $areas->sum(fn (SeatingArea $area) => max(0, (int) $area->capacity));
        if ($combinedCapacity > 0 && $combinedCapacity < $partySize) {
            throw new DomainException('The selected seating areas seat up to '.$combinedCapacity.' guests, fewer than the party size.');
        }

        return $areas->values();
    }

    /**
     * Re-check every resource in the requested window. Must be called inside
     * the locked transaction.
     */
    private function assertAvailable(
        CarbonImmutable $start,
        CarbonImmutable $end,
        \Illuminate\Support\Collection $tables,
        SeatingArea|\Illuminate\Support\Collection|null $area,
        bool $venue,
        ?int $excludeReservationId = null,
    ): void {
        $areaList = $area instanceof SeatingArea
            ? collect([$area])
            : ($area instanceof \Illuminate\Support\Collection ? $area : collect());
        $blocked = $this->availability->blockedResources($start, $end, $excludeReservationId);

        if ($venue) {
            if ($blocked['venue'] || $blocked['tables'] !== [] || $blocked['areas'] !== []) {
                throw new DomainException('The whole venue is already booked or held for part of that period.');
            }
            return;
        }

        if ($blocked['venue']) {
            throw new DomainException('The whole venue is exclusively booked for part of that period.');
        }

        if ($areaList->isNotEmpty()) {
            foreach ($areaList as $one) {
                $areaTableIds = RestaurantTable::query()->where('seating_area_id', $one->id)->pluck('id')->all();
                if ($this->availability->areaIsBlocked($one->id, $blocked, $areaTableIds)) {
                    throw new DomainException('Seating area '.$one->name.' is already reserved for part of that period.');
                }
            }
            return;
        }

        foreach ($tables as $table) {
            if ($this->availability->tableIsBlocked($table, $blocked)) {
                throw new DomainException('Table '.$table->table_number.' is already reserved for part of that period.');
            }
        }
    }

    private function writeAllocations(
        Reservation $reservation,
        array $window,
        \Illuminate\Support\Collection $tables,
        SeatingArea|\Illuminate\Support\Collection|null $area,
        bool $venue,
        int $buffer,
    ): void {
        $areaList = $area instanceof SeatingArea
            ? collect([$area])
            : ($area instanceof \Illuminate\Support\Collection ? $area : collect());
        $start = CarbonImmutable::instance($window['starts_at'])->subMinutes($buffer);
        $end = CarbonImmutable::instance($window['ends_at'])->addMinutes($buffer);

        if ($venue) {
            ReservationAllocation::create([
                'reservation_id' => $reservation->id,
                'resource_type' => ReservationAllocation::TYPE_VENUE,
                'starts_at' => $start->setTimezone((string) config('app.timezone')),
                'ends_at' => $end->setTimezone((string) config('app.timezone')),
                'buffer_before_minutes' => $buffer,
                'buffer_after_minutes' => $buffer,
            ]);
            return;
        }

        if ($areaList->isNotEmpty()) {
            foreach ($areaList as $one) {
                ReservationAllocation::create([
                    'reservation_id' => $reservation->id,
                    'resource_type' => ReservationAllocation::TYPE_AREA,
                    'seating_area_id' => $one->id,
                    'starts_at' => $start->setTimezone((string) config('app.timezone')),
                    'ends_at' => $end->setTimezone((string) config('app.timezone')),
                    'buffer_before_minutes' => $buffer,
                    'buffer_after_minutes' => $buffer,
                ]);
            }
            return;
        }

        foreach ($tables as $table) {
            ReservationAllocation::create([
                'reservation_id' => $reservation->id,
                'resource_type' => ReservationAllocation::TYPE_TABLE,
                'restaurant_table_id' => $table->id,
                'seating_area_id' => $table->seating_area_id,
                'starts_at' => $start->setTimezone((string) config('app.timezone')),
                'ends_at' => $end->setTimezone((string) config('app.timezone')),
                'buffer_before_minutes' => $buffer,
                'buffer_after_minutes' => $buffer,
            ]);
        }
    }

    private function recordEvent(
        Reservation $reservation,
        string $type,
        ?string $from,
        ?string $to,
        string $actorType,
        ?int $actorId,
        ?string $notes = null,
        array $metadata = [],
    ): void {
        ReservationStatusEvent::create([
            'reservation_id' => $reservation->id,
            'event_type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'notes' => $notes,
            'metadata' => $metadata ?: null,
        ]);

        // Every status transition can free or consume capacity on that service
        // date, so public reservation pages re-read availability. The payload is
        // the date only; the API remains the authoritative source.
        PublicReservationAvailabilityChanged::dispatch($reservation->starts_at->toDateString());
    }

    private function recordDepositChange(
        Reservation $reservation,
        string $oldPercentage,
        string $newPercentage,
        string $oldPrice,
        string $newPrice,
        string $oldDeposit,
        string $newDeposit,
        int $actorId,
        ?string $reason,
    ): void {
        ReservationDepositChange::create([
            'reservation_id' => $reservation->id,
            'old_percentage' => $oldPercentage,
            'new_percentage' => $newPercentage,
            'old_price_total' => $oldPrice,
            'new_price_total' => $newPrice,
            'old_deposit_required' => $oldDeposit,
            'new_deposit_required' => $newDeposit,
            'actor_user_id' => $actorId,
            'reason' => $reason,
        ]);
    }
}
