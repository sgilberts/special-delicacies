<?php

namespace App\Console\Commands;

use App\Services\ReservationService;
use Illuminate\Console\Command;

class ExpireReservationHolds extends Command
{
    protected $signature = 'reservations:expire-holds';

    protected $description = 'Release reservation holds whose deposit window has expired';

    public function handle(ReservationService $reservations): int
    {
        $expired = $reservations->expireHolds();
        $this->info("Expired {$expired} reservation hold(s).");

        return self::SUCCESS;
    }
}
