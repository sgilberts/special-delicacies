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
            ->with(['images', 'tables' => fn ($query) => $query->bookable()])
            ->orderBy('display_order')->orderBy('name')->get()
            ->map(fn (SeatingArea $area) => [
                'id' => $area->id,
                'name' => $area->name,
                'description' => $area->description,
                'capacity' => $area->capacity,
                'images' => $area->images->map(fn ($image) => [
                    'id' => $image->id,
                    'url' => $image->url,
                ])->values(),
                'primary_image_url' => $area->images->first()?->url,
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
            'venue' => [
                'name' => 'Whole venue',
                'description' => $this->settings->venueDescription(),
                'capacity' => $this->settings->venueCapacity(),
                'enabled' => $this->settings->venueEnabled(),
            ],
        ]]);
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

    public function venueCalendar(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
        ]);

        try {
            $calendar = $this->availability->venueCalendar($validated['from'], $validated['to']);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }

        return response()->json(['success' => true, 'data' => $calendar]);
    }

    public function venueDay(Request $request): JsonResponse
    {
        $validated = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);

        try {
            $day = $this->availability->venueDay($validated['date']);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }

        return response()->json(['success' => true, 'data' => $day]);
    }

    /**
     * Secure reference lookup: the reference alone is never enough, so a
     * matching phone number or email is required. Only non-sensitive booking
     * facts are returned; no contact details or financials.
     */
    public function lookup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reference' => ['required', 'string', 'max:40'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'contact_email' => ['nullable', 'email', 'max:255'],
        ]);

        $phone = $this->normalisePhone((string) ($validated['contact_phone'] ?? ''));
        $email = strtolower(trim((string) ($validated['contact_email'] ?? '')));
        if ($phone === '' && $email === '') {
            return response()->json([
                'success' => false,
                'message' => 'Enter the phone number or email used for the booking.',
            ], 422);
        }

        $reservation = Reservation::query()->where('reference', $validated['reference'])->first();
        $matches = $reservation !== null && (
            ($phone !== '' && $this->normalisePhone((string) $reservation->contact_phone) === $phone)
            || ($email !== '' && strtolower((string) $reservation->contact_email) === $email)
        );

        if (! $matches) {
            return response()->json([
                'success' => false,
                'message' => 'We could not find a booking with those details.',
            ], 404);
        }

        $presented = $this->presenter->present($reservation, 'public');

        return response()->json(['success' => true, 'data' => [
            'reference' => $presented['reference'],
            'resource_mode' => $presented['resource_mode'],
            'category' => $presented['category'],
            'party_size' => $presented['party_size'],
            'starts_at' => $presented['starts_at'],
            'ends_at' => $presented['ends_at'],
            'tables' => $presented['tables'],
            'seating_areas' => $presented['seating_areas'],
            'status' => $presented['status'],
            'status_label' => $presented['status_label'],
            'payment_status_label' => $presented['payment_status_label'],
            'next_step' => $presented['next_step'],
        ]]);
    }

    private function normalisePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return strlen($digits) > 9 ? substr($digits, -9) : $digits;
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
