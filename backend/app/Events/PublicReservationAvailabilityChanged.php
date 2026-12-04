<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Public availability signal for the reservation page. The payload is the
 * affected service date only — never customer data — and listeners re-read
 * authoritative availability from the API.
 */
class PublicReservationAvailabilityChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const CHANNEL = 'reservations.availability';

    public function __construct(public string $date) {}

    public function broadcastOn(): Channel
    {
        return new Channel(self::CHANNEL);
    }

    public function broadcastAs(): string
    {
        return 'availability.changed';
    }

    /** @return array{date: string} */
    public function broadcastWith(): array
    {
        return ['date' => $this->date];
    }
}
