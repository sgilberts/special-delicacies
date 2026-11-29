<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Services\ReservationDepositObligationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Stage 5.5 — read-only deposit position on a reservation.
 *
 * Gated on `reservations.view`: a deposit obligation is part of the reservation
 * record, so this exposes no ledger or payment detail. No write endpoint exists
 * in this stage — obligations are created by the service, and lifecycle wiring
 * waits for the owner's deposit decisions.
 */
class ReservationDepositController extends Controller
{
    public function __construct(
        protected ReservationDepositObligationService $obligations
    ) {}

    public function show(Request $request, int $id): JsonResponse
    {
        $reservation = Reservation::query()->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->obligations->position($reservation, $request->user()),
        ]);
    }
}
