<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Venue;
use App\Services\ReservationAvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stage 5.3 — reservation availability evaluation for staff.
 *
 * Read-only: it reports which tables could serve the requested period and why
 * the others cannot. No reservation is created, confirmed or held here, and no
 * customer or order detail is exposed in the response.
 */
class ReservationAvailabilityController extends Controller
{
    public function __construct(
        protected ReservationAvailabilityService $availability
    ) {}

    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'venue_id' => ['required', 'integer', 'exists:venues,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'party_size' => ['required', 'integer', 'min:1', 'max:65535'],
            // Stage 5.4: a reschedule evaluates the period it is moving to, so
            // the reservation's own allocation must not report a conflict with
            // itself. Still advisory — the allocation guard decides under lock.
            'reservation_id' => ['nullable', 'integer', 'exists:reservations,id'],
        ]);

        if ($validated['end_time'] <= $validated['start_time']) {
            throw ValidationException::withMessages([
                'end_time' => 'The end time must be after the start time.',
            ]);
        }

        $venue = Venue::find($validated['venue_id']);

        if (! $venue) {
            return response()->json([
                'success' => false,
                'message' => 'Venue not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($venue->operational_status !== Venue::STATUS_ACTIVE || ! $venue->reservation_enabled) {
            return response()->json([
                'success' => false,
                'code' => 'venue_not_eligible',
                'message' => 'This venue is not accepting reservations.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $timezone = (string) config('app.timezone', 'Africa/Accra');
        $startsAt = CarbonImmutable::createFromFormat(
            'Y-m-d H:i',
            $validated['date'].' '.$validated['start_time'],
            $timezone
        );
        $endsAt = CarbonImmutable::createFromFormat(
            'Y-m-d H:i',
            $validated['date'].' '.$validated['end_time'],
            $timezone
        );

        return response()->json([
            'success' => true,
            'data' => $this->availability->check(
                $venue,
                $startsAt,
                $endsAt,
                (int) $validated['party_size'],
                isset($validated['reservation_id']) ? (int) $validated['reservation_id'] : null
            ),
        ]);
    }
}
