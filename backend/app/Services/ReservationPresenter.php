<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\ReservationStatusHistory;
use App\Models\ReservationTableAllocation;

/**
 * Stage 5.4 — the staff-facing shape of a reservation.
 *
 * Only the reservation's own customer, venue and tables are ever included.
 * Conflict responses never travel through this presenter, so no other guest's
 * reservation or dine-in order detail can leak through it.
 */
class ReservationPresenter
{
    /** Relations every response needs. */
    public const RELATIONS = [
        'customer:id,name,email,phone',
        'venue:id,name,code',
        'organisation:id,name',
        'creator:id,name',
        'allocations.table:id,table_number,capacity,venue_id',
        'statusHistories.actor:id,name',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function summary(Reservation $reservation): array
    {
        return [
            'id' => $reservation->id,
            'reference' => $reservation->reference,
            'status' => $reservation->status,
            'category' => $reservation->category,
            'customer' => self::customer($reservation),
            'venue' => self::venue($reservation),
            'reservation_date' => $reservation->reservation_date?->toDateString(),
            'start_time' => self::time($reservation->start_time),
            'end_time' => self::time($reservation->end_time),
            'guest_count' => (int) $reservation->guest_count,
            'requested_table_count' => (int) $reservation->requested_table_count,
            'tables' => self::activeTables($reservation),
            'created_at' => $reservation->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(Reservation $reservation): array
    {
        return self::summary($reservation) + [
            'organisation' => $reservation->organisation
                ? ['id' => $reservation->organisation->id, 'name' => $reservation->organisation->name]
                : null,
            'special_instructions' => $reservation->special_instructions,
            'internal_notes' => $reservation->internal_notes,
            'created_by' => $reservation->creator
                ? ['id' => $reservation->creator->id, 'name' => $reservation->creator->name]
                : null,
            'updated_at' => $reservation->updated_at?->toIso8601String(),
            'is_terminal' => $reservation->isTerminal(),
            'allowed_transitions' => $reservation->allowedTransitions(),
            'allocations' => self::allocations($reservation),
            'status_history' => self::statusHistory($reservation),
        ];
    }

    /**
     * @return array{id: int, name: string, email: string|null, phone: string|null}|null
     */
    private static function customer(Reservation $reservation): ?array
    {
        $customer = $reservation->customer;

        if (! $customer) {
            return null;
        }

        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'email' => $customer->email,
            'phone' => $customer->phone,
        ];
    }

    /**
     * @return array{id: int, name: string, code: string}|null
     */
    private static function venue(Reservation $reservation): ?array
    {
        $venue = $reservation->venue;

        if (! $venue) {
            return null;
        }

        return [
            'id' => $venue->id,
            'name' => $venue->name,
            'code' => $venue->code,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function activeTables(Reservation $reservation): array
    {
        return $reservation->allocations
            ->filter(fn (ReservationTableAllocation $allocation): bool => $allocation->released_at === null)
            ->sortBy('restaurant_table_id')
            ->map(fn (ReservationTableAllocation $allocation): array => [
                'allocation_id' => $allocation->id,
                'table_id' => $allocation->restaurant_table_id,
                'table_number' => $allocation->table?->table_number,
                'capacity' => $allocation->table?->capacity,
            ])
            ->values()
            ->all();
    }

    /**
     * Every allocation the reservation ever held, released ones included.
     *
     * @return list<array<string, mixed>>
     */
    private static function allocations(Reservation $reservation): array
    {
        return $reservation->allocations
            ->sortBy('id')
            ->map(fn (ReservationTableAllocation $allocation): array => [
                'id' => $allocation->id,
                'table_id' => $allocation->restaurant_table_id,
                'table_number' => $allocation->table?->table_number,
                'capacity' => $allocation->table?->capacity,
                'occupancy_start' => $allocation->occupancy_start?->toIso8601String(),
                'occupancy_end' => $allocation->occupancy_end?->toIso8601String(),
                'released_at' => $allocation->released_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function statusHistory(Reservation $reservation): array
    {
        return $reservation->statusHistories
            ->sortBy('id')
            ->map(fn (ReservationStatusHistory $history): array => [
                'id' => $history->id,
                'previous_status' => $history->previous_status,
                'new_status' => $history->new_status,
                'action' => $history->metadata['action'] ?? null,
                'reason' => $history->reason,
                'changed_by' => $history->actor
                    ? ['id' => $history->actor->id, 'name' => $history->actor->name]
                    : null,
                'created_at' => $history->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    private static function time(?string $time): ?string
    {
        return $time === null ? null : substr($time, 0, 5);
    }
}
