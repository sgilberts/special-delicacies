<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CancelReservationRequest;
use App\Http\Requests\Admin\RescheduleReservationRequest;
use App\Http\Requests\Admin\StoreReservationRequest;
use App\Http\Requests\Admin\UpdateReservationRequest;
use App\Models\Customer;
use App\Models\Reservation;
use App\Models\Venue;
use App\Services\ReservationLifecycleService;
use App\Services\ReservationPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stage 5.4 — staff-facing reservation lifecycle API.
 *
 * This controller only validates and delegates: every write goes through
 * ReservationLifecycleService, so no route can bypass the transition table or
 * the Stage 5.3 allocation guard. Permission enforcement is the route
 * middleware; a hidden button is never the authorisation.
 */
class ReservationController extends Controller
{
    public function __construct(
        protected ReservationLifecycleService $lifecycle
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(Reservation::STATUSES)],
            'venue_id' => ['nullable', 'integer', 'exists:venues,id'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Reservation::query()->with(ReservationPresenter::RELATIONS);

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['venue_id'])) {
            $query->where('venue_id', (int) $validated['venue_id']);
        }

        if (! empty($validated['date_from'])) {
            $query->whereDate('reservation_date', '>=', $validated['date_from']);
        }

        if (! empty($validated['date_to'])) {
            $query->whereDate('reservation_date', '<=', $validated['date_to']);
        }

        if (! empty($validated['search'])) {
            $search = (string) $validated['search'];

            $query->where(function ($inner) use ($search): void {
                $inner->where('reference', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($customer) => $customer
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%"));
            });
        }

        $page = $query
            ->orderByDesc('reservation_date')
            ->orderByDesc('start_time')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 20));

        return response()->json([
            'success' => true,
            'data' => array_map([ReservationPresenter::class, 'summary'], $page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return $this->respond($this->find($id));
    }

    /**
     * Customer lookup for the booking form.
     *
     * Booking on behalf of a customer requires identifying them, so this
     * endpoint is gated on the reservation write permissions rather than on
     * customer administration. It returns only what the booking form needs and
     * never exposes financial or account detail.
     */
    public function customers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $search = (string) ($validated['search'] ?? '');

        $query = Customer::query()
            ->whereNull('archived_at')
            ->where('is_active', true);

        if ($search !== '') {
            $query->where(function ($inner) use ($search): void {
                $inner->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query
                ->orderBy('name')
                ->limit(10)
                ->get(['id', 'name', 'phone', 'email'])
                ->map(fn (Customer $customer): array => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'phone' => $customer->phone,
                    'email' => $customer->email,
                ])
                ->all(),
        ]);
    }

    /**
     * Venue options for the booking form.
     *
     * Booking needs the venues that accept reservations; that is narrower than
     * venue configuration, so it is gated on the reservation write permissions.
     */
    public function venues(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => Venue::query()
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'operational_status', 'reservation_enabled'])
                ->map(fn (Venue $venue): array => [
                    'id' => $venue->id,
                    'name' => $venue->name,
                    'code' => $venue->code,
                    'operational_status' => $venue->operational_status,
                    'reservation_enabled' => (bool) $venue->reservation_enabled,
                ])
                ->all(),
        ]);
    }

    public function store(StoreReservationRequest $request): JsonResponse
    {
        $reservation = $this->lifecycle->create($request->user(), $request->validated());

        return $this->respond($reservation, 'Reservation created.', Response::HTTP_CREATED);
    }

    public function update(UpdateReservationRequest $request, int $id): JsonResponse
    {
        $reservation = $this->lifecycle->update($request->user(), $this->find($id), $request->validated());

        return $this->respond($reservation, 'Reservation updated.');
    }

    public function review(Request $request, int $id): JsonResponse
    {
        $reservation = $this->lifecycle->review($request->user(), $this->find($id), $this->reason($request));

        return $this->respond($reservation, 'Reservation moved into review.');
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $reservation = $this->lifecycle->confirm($request->user(), $this->find($id), $this->reason($request));

        return $this->respond($reservation, 'Reservation confirmed.');
    }

    public function reschedule(RescheduleReservationRequest $request, int $id): JsonResponse
    {
        $reservation = $this->lifecycle->reschedule($request->user(), $this->find($id), $request->validated());

        return $this->respond($reservation, 'Reservation rescheduled.');
    }

    public function cancel(CancelReservationRequest $request, int $id): JsonResponse
    {
        $reservation = $this->lifecycle->cancel($request->user(), $this->find($id), $request->validated()['reason'] ?? null);

        return $this->respond($reservation, 'Reservation cancelled.');
    }

    public function complete(Request $request, int $id): JsonResponse
    {
        $reservation = $this->lifecycle->complete($request->user(), $this->find($id), $this->reason($request));

        return $this->respond($reservation, 'Reservation completed.');
    }

    public function noShow(Request $request, int $id): JsonResponse
    {
        $reservation = $this->lifecycle->markNoShow($request->user(), $this->find($id), $this->reason($request));

        return $this->respond($reservation, 'Reservation marked as a no-show.');
    }

    private function reason(Request $request): ?string
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        return $validated['reason'] ?? null;
    }

    private function find(int $id): Reservation
    {
        $reservation = Reservation::query()->find($id);

        if (! $reservation) {
            abort(response()->json([
                'success' => false,
                'message' => 'Reservation not found.',
            ], Response::HTTP_NOT_FOUND));
        }

        return $reservation;
    }

    private function respond(
        Reservation $reservation,
        ?string $message = null,
        int $status = Response::HTTP_OK
    ): JsonResponse {
        $reservation->load(ReservationPresenter::RELATIONS);

        $payload = [
            'success' => true,
            'data' => ReservationPresenter::detail($reservation),
        ];

        if ($message !== null) {
            $payload['message'] = $message;
        }

        return response()->json($payload, $status);
    }
}
