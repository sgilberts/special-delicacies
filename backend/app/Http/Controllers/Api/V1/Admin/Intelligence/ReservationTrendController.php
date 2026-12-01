<?php

namespace App\Http\Controllers\Api\V1\Admin\Intelligence;

use App\Http\Controllers\Api\V1\Admin\Intelligence\Concerns\IntelligenceResponses;
use App\Http\Controllers\Controller;
use App\Services\Intelligence\ReservationEventTrendService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 27 — reservation and event demand trends. Reservation and event
 * permissions are separate, so each endpoint returns only its own section.
 */
class ReservationTrendController extends Controller
{
    use IntelligenceResponses;

    public function reservations(Request $request, ReservationEventTrendService $service): JsonResponse
    {
        $result = $service->build($this->periodInput($request));

        return $this->ok([
            'generated_at' => $result['generated_at'],
            'period' => $result['period'],
            'reservations' => $result['reservations'],
            'warnings' => $result['warnings'],
            'definitions' => $result['definitions'],
        ]);
    }

    public function events(Request $request, ReservationEventTrendService $service): JsonResponse
    {
        $result = $service->build($this->periodInput($request));

        return $this->ok([
            'generated_at' => $result['generated_at'],
            'period' => $result['period'],
            'events' => $result['events'],
            'upcoming' => $result['upcoming'],
            'forecast' => $result['forecast'],
            'warnings' => $result['warnings'],
            'definitions' => $result['definitions'],
        ]);
    }
}
