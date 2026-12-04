<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Models\RestaurantTable;
use App\Models\SeatingArea;
use App\Services\ReservationAvailabilityService;
use App\Services\ReservationPaymentService;
use App\Services\ReservationPresenter;
use App\Services\ReservationService;
use App\Services\ReservationSettings;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * Phase 15 — public reservation booking, secure guest lookup, deposit payment
 * and cancellation. A guest booking returns a one-time access token; only its
 * SHA-256 hash is stored, following the existing public tracking convention.
 */
class ReservationController extends Controller
{
    public function __construct(
        private readonly ReservationService $reservations,
        private readonly ReservationAvailabilityService $availability,
        private readonly ReservationPaymentService $payments,
        private readonly ReservationPresenter $presenter,
        private readonly ReservationSettings $settings,
    ) {}

    public function config(): JsonResponse
    {
        $areas = SeatingArea::query()->bookable()
            ->with(['tables' => fn ($query) => $query->bookable()])
            ->orderBy('display_order')->orderBy('name')->get()
            ->map(fn (SeatingArea $area) => [
                'id' => $area->id,
                'name' => $area->name,
                'description' => $area->description,
                'image_url' => $area->imageUrl(),
                'capacity' => $area->capacity,
                'tables' => $area->tables->map(fn (RestaurantTable $table) => [
                    'id' => $table->id,
                    'table_number' => $table->table_number,
                    'display_name' => $table->display_name ?: 'Table '.$table->table_number,
                    'capacity' => $table->capacity,
                ])->values(),
            ]);

        $tables = RestaurantTable::query()->bookable()->with('seatingArea:id,name')
            ->orderBy('display_order')->orderBy('table_number')->get()
            ->map(fn (RestaurantTable $table) => [
                'id' => $table->id,
                'table_number' => $table->table_number,
                'display_name' => $table->display_name ?: 'Table '.$table->table_number,
                'description' => $table->description,
                'capacity' => $table->capacity,
                'seating_area_id' => $table->seating_area_id,
                'seating_area' => $table->seatingArea?->name,
            ]);

        return response()->json(['success' => true, 'data' => [
            'policy' => $this->settings->publicPolicy(),
            'currency' => 'GHS',
            'categories' => ReservationCategory::query()->active()->orderBy('display_order')->get()->map(fn (ReservationCategory $category) => [
                'code' => $category->code,
                'name' => $category->name,
                'description' => $category->description,
                'pricing_mode' => $category->pricing_mode,
                'price_per_guest' => $category->price_per_guest,
                'deposit_percentage' => (string) $category->deposit_percentage,
                'requires_approval' => (bool) $category->requires_approval,
            ])->values(),
            'areas' => $areas,
            'tables' => $tables,
            'venue' => $this->settings->venue(),
        ]]);
    }

    /** Whole-venue calendar: which dates already carry blocking bookings. */
    public function venueCalendar(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $timezone = $this->settings->timezone();
        $from = CarbonImmutable::parse($validator->validated()['from'] ?? now($timezone)->toDateString(), $timezone)->startOfDay();
        $to = CarbonImmutable::parse($validator->validated()['to'] ?? $from->addDays(59)->toDateString(), $timezone)->startOfDay();
        if ($to->lessThan($from)) {
            return response()->json(['success' => false, 'message' => 'The end date must be on or after the start date.'], 422);
        }
        if ($from->diffInDays($to) > 120) {
            return response()->json(['success' => false, 'message' => 'Choose a range of 120 days or fewer.'], 422);
        }

        return response()->json(['success' => true, 'data' => $this->availability->venueCalendar($from, $to)]);
    }

    /** Occupied and available periods for one whole-venue date. */
    public function venueDay(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['date' => ['required', 'date_format:Y-m-d']]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        return response()->json(['success' => true, 'data' => $this->availability->venueDay($validator->validated()['date'])]);
    }

    /**
     * Reference + contact lookup for guests who did not keep their access token.
     * The reference alone is never enough: the contact on the booking must match,
     * and the route is rate limited to prevent enumeration.
     */
    public function lookup(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reference' => ['required', 'string', 'max:32'],
            'contact' => ['required', 'string', 'max:255'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $reservation = Reservation::query()->where('reference', strtoupper(trim((string) $validator->validated()['reference'])))->first();
        $contact = mb_strtolower(trim((string) $validator->validated()['contact']));
        $digits = preg_replace('/\D+/', '', $contact) ?? '';
        $email = mb_strtolower((string) $reservation?->contact_email);
        $phone = preg_replace('/\D+/', '', (string) $reservation?->contact_phone) ?? '';

        // Telephone numbers are accepted in local or international form, so the
        // national significant number (last 9 digits) must match either way.
        $phoneMatches = strlen($phone) >= 9 && strlen($digits) >= 9
            && substr($phone, -9) === substr($digits, -9);

        $matches = $reservation !== null && (
            ($email !== '' && $email === $contact)
            || $phoneMatches
        );

        if (! $matches) {
            return response()->json(['success' => false, 'message' => 'No reservation matches that reference and contact detail.'], 404);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($reservation, 'public', false)]);
    }

    public function availability(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:1440'],
            'party_size' => ['required', 'integer', 'min:1', 'max:1000'],
            'seating_area_id' => ['nullable', 'integer'],
            'reservation_category' => ['nullable', 'string', 'in:table,seating_area,whole_venue'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $result = $this->availability->search($validator->validated());
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ReservationService::rules());
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $account = Auth::guard('sanctum')->user();
        $customer = $account instanceof Customer && $account->is_active ? $account : null;

        try {
            $result = $this->reservations->create($validator->validated(), $customer, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        $reservation = $result['reservation'];

        return response()->json(['success' => true, 'message' => $this->confirmationMessage($reservation), 'data' => [
            'reference' => $reservation->reference,
            'access_token' => $result['access_token'],
            'status' => $reservation->status,
            'payment_status' => $reservation->payment_status,
            'hold_expires_at' => $reservation->hold_expires_at?->toIso8601String(),
            'deposit_required' => (string) $reservation->deposit_required,
            'deposit_percentage' => (string) $reservation->deposit_percentage,
            'price_total' => (string) $reservation->price_total,
            'currency' => $reservation->currency,
            'signed_in' => $customer !== null,
            'replayed' => $result['replayed'],
            'reservation' => $this->presenter->present($reservation, 'public'),
        ]], $result['replayed'] ? 200 : 201);
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        $reservation = $this->reservations->findByReferenceAndToken($reference, $this->token($request));

        return response()->json(['success' => true, 'data' => $this->presenter->present($reservation, 'public')]);
    }

    public function cancel(Request $request, string $reference): JsonResponse
    {
        $reservation = $this->reservations->findByReferenceAndToken($reference, $this->token($request));
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        try {
            $cancelled = $this->reservations->cancel(
                $reservation,
                'customer',
                $reservation->customer_id,
                $request,
                $validated['reason'] ?? null,
                true,
            );
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Reservation cancelled.', 'data' => $this->presenter->present($cancelled, 'public')]);
    }

    public function deposit(Request $request, string $reference): JsonResponse
    {
        $reservation = $this->reservations->findByReferenceAndToken($reference, $this->token($request));

        try {
            $result = $this->payments->initialize($reservation, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        } catch (RuntimeException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function verifyPayment(Request $request, string $reference): JsonResponse
    {
        $reservation = $this->reservations->findByReferenceAndToken($reference, $this->token($request));

        try {
            $result = $this->payments->verify($reservation, $request->query('reference') ? (string) $request->query('reference') : null);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => [
            'provider_status' => $result['provider_status'],
            'reservation' => $this->presenter->present($result['reservation'], 'public'),
        ]]);
    }

    private function token(Request $request): string
    {
        $token = (string) ($request->query('token') ?? $request->input('access_token') ?? $request->header('X-Reservation-Token', ''));
        abort_if($token === '', 404, 'Reservation not found.');

        return $token;
    }

    private function confirmationMessage(Reservation $reservation): string
    {
        return match ($reservation->status) {
            Reservation::STATUS_CONFIRMED => 'Your reservation is confirmed.',
            Reservation::STATUS_AWAITING_PAYMENT => 'Your table is held. Pay the deposit to confirm the reservation.',
            default => 'Your reservation request has been received and is awaiting review.',
        };
    }
}
