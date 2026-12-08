<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Reservation;
use App\Services\CustomerAccountBroadcaster;
use App\Services\ReservationPaymentService;
use App\Services\ReservationPresenter;
use App\Services\ReservationService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Phase 15 — authenticated customer reservation management. Every query is
 * scoped to the signed-in customer, so a guessed reference cannot expose or
 * modify another customer's booking.
 */
class CustomerReservationController extends Controller
{
    public function __construct(
        private readonly ReservationService $reservations,
        private readonly ReservationPaymentService $payments,
        private readonly ReservationPresenter $presenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        // Link pre-account guest bookings once the customer can prove the
        // verified email/phone used on the booking.
        $this->reservations->claimGuestReservationsFor($customer);

        $query = Reservation::query()->where('customer_id', $customer->id)
            ->with(['category', 'allocations.table', 'allocations.seatingArea', 'quotation', 'invoices.activeAllocations']);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('upcoming')) {
            $query->where('ends_at', '>=', now());
        }

        $rows = $query->orderByDesc('starts_at')->paginate(max(1, min((int) $request->query('per_page', 20), 50)));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (Reservation $reservation) => $this->presenter->present($reservation, 'customer')),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
            ],
        ]);
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        $reservation = $this->reservations->findVisibleToCustomer($request->user(), $reference);

        return response()->json(['success' => true, 'data' => $this->presenter->present($reservation, 'customer')]);
    }

    public function cancel(Request $request, string $reference): JsonResponse
    {
        $reservation = $this->reservations->findVisibleToCustomer($request->user(), $reference);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        try {
            $cancelled = $this->reservations->cancel(
                $reservation,
                'customer',
                $request->user()->id,
                $request,
                $validated['reason'] ?? null,
                true,
            );
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        app(CustomerAccountBroadcaster::class)->updated($request->user(), CustomerAccountBroadcaster::RESERVATIONS, $cancelled->id);

        return response()->json(['success' => true, 'message' => 'Reservation cancelled.', 'data' => $this->presenter->present($cancelled, 'customer')]);
    }

    public function requestModification(Request $request, string $reference): JsonResponse
    {
        $reservation = $this->reservations->findVisibleToCustomer($request->user(), $reference);
        $validated = $request->validate(['message' => ['required', 'string', 'max:1000']]);

        try {
            $updated = $this->reservations->requestModification($request->user(), $reservation, $validated['message'], $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        app(CustomerAccountBroadcaster::class)->updated($request->user(), CustomerAccountBroadcaster::RESERVATIONS, $updated->id);

        return response()->json(['success' => true, 'message' => 'Your modification request has been sent to the restaurant.', 'data' => $this->presenter->present($updated, 'customer')]);
    }

    public function deposit(Request $request, string $reference): JsonResponse
    {
        $reservation = $this->reservations->findVisibleToCustomer($request->user(), $reference);

        try {
            $result = $this->payments->initialize($reservation, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        } catch (RuntimeException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }

        app(CustomerAccountBroadcaster::class)->updated($request->user(), CustomerAccountBroadcaster::RESERVATIONS, $reservation->id);

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function verifyPayment(Request $request, string $reference): JsonResponse
    {
        $reservation = $this->reservations->findVisibleToCustomer($request->user(), $reference);

        try {
            $result = $this->payments->verify($reservation, $request->query('reference') ? (string) $request->query('reference') : null);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => [
            'provider_status' => $result['provider_status'],
            'reservation' => $this->presenter->present($result['reservation'], 'customer'),
        ]]);
    }
}
