<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Concerns\SortsListings;
use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Models\ReservationAllocation;
use App\Models\RestaurantSetting;
use App\Services\ReservationAvailabilityService;
use App\Services\ReservationPresenter;
use App\Services\ReservationService;
use App\Services\ReservationSettings;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 15 (P15.8) — staff reservation workspace: list, calendar, detail,
 * approval, modification, deposit override and price estimate.
 */
class ReservationController extends Controller
{
    use SortsListings;

    public function __construct(
        private readonly ReservationService $reservations,
        private readonly ReservationAvailabilityService $availability,
        private readonly ReservationPresenter $presenter,
        private readonly ReservationSettings $settings,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Reservation::query()->with(['category', 'allocations.table', 'allocations.seatingArea', 'quotation', 'customer:id,name,phone,email']);

        if ($request->filled('date')) {
            $query->whereDate('starts_at', $request->query('date'));
        }
        if ($request->filled('from')) {
            $query->where('ends_at', '>=', $request->query('from'));
        }
        if ($request->filled('to')) {
            $query->where('starts_at', '<=', $request->query('to'));
        }
        if ($request->filled('status')) {
            $statuses = is_array($request->query('status')) ? $request->query('status') : explode(',', (string) $request->query('status'));
            $query->whereIn('status', array_filter($statuses));
        }
        if ($request->filled('mode')) {
            $query->where('resource_mode', $request->query('mode'));
        }
        if ($request->filled('category')) {
            $query->whereHas('category', fn ($category) => $category->where('code', $request->query('category')));
        }
        if ($request->filled('seating_area_id')) {
            $query->whereHas('allocations', fn ($allocation) => $allocation->where('seating_area_id', (int) $request->query('seating_area_id')));
        }
        if ($request->filled('table_id')) {
            $query->whereHas('allocations', fn ($allocation) => $allocation->where('restaurant_table_id', (int) $request->query('table_id')));
        }
        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->query('payment_status'));
        }
        if ($request->boolean('upcoming')) {
            $query->where('ends_at', '>=', now());
        }
        if ($request->filled('search')) {
            $search = '%'.$request->query('search').'%';
            $query->where(function ($inner) use ($search): void {
                $inner->where('reference', 'like', $search)
                    ->orWhere('contact_name', 'like', $search)
                    ->orWhere('contact_phone', 'like', $search)
                    ->orWhere('contact_email', 'like', $search);
            });
        }

        $this->applySort($query, $request, [
            'reference' => 'reference',
            'guest' => 'contact_name',
            'time' => 'starts_at',
            'status' => 'status',
        ], 'starts_at', 'asc');

        $rows = $query->paginate(max(1, min((int) $request->query('per_page', 20), 100)));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (Reservation $reservation) => $this->presenter->present($reservation, 'staff', $this->canSeeFinancials($request))),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
            ],
            'stats' => $this->stats(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $reservation = Reservation::query()->with([
            'category', 'allocations.table', 'allocations.seatingArea', 'quotation',
            'customer:id,name,phone,email', 'events', 'depositChanges', 'payments',
        ])->find($id);

        if (! $reservation) {
            return response()->json(['success' => false, 'message' => 'Reservation not found.'], 404);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($reservation, 'staff', $this->canSeeFinancials($request))]);
    }

    public function calendar(Request $request): JsonResponse
    {
        $from = $request->query('from') ?: now()->toDateString();
        $to = $request->query('to') ?: now()->addDays(7)->toDateString();

        $reservations = Reservation::query()
            ->with(['category:id,code,name', 'allocations.table:id,table_number,display_name', 'allocations.seatingArea:id,name'])
            ->where('starts_at', '<=', $to.' 23:59:59')
            ->where('ends_at', '>=', $from.' 00:00:00')
            ->whereNotIn('status', [Reservation::STATUS_DECLINED, Reservation::STATUS_CANCELLED])
            ->orderBy('starts_at')
            ->get();

        return response()->json(['success' => true, 'data' => [
            'from' => $from,
            'to' => $to,
            'reservations' => $reservations->map(fn (Reservation $reservation) => [
                'id' => $reservation->id,
                'reference' => $reservation->reference,
                'status' => $reservation->status,
                'resource_mode' => $reservation->resource_mode,
                'party_size' => $reservation->party_size,
                'starts_at' => $reservation->starts_at?->toIso8601String(),
                'ends_at' => $reservation->ends_at?->toIso8601String(),
                'hold_expires_at' => $reservation->hold_expires_at?->toIso8601String(),
                'contact_name' => $reservation->contact_name,
                'is_multi_day' => $reservation->isMultiDay(),
                'tables' => $reservation->allocations->where('resource_type', ReservationAllocation::TYPE_TABLE)
                    ->map(fn (ReservationAllocation $allocation) => $allocation->table?->display_name ?: ('Table '.$allocation->table?->table_number))->values(),
                'seating_area' => $reservation->allocations->firstWhere('resource_type', ReservationAllocation::TYPE_AREA)?->seatingArea?->name,
                'blocks_venue' => $reservation->resource_mode === Reservation::MODE_VENUE,
            ])->values(),
        ]]);
    }

    public function availability(Request $request): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $this->availability->search($request->all())]);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        return $this->act($request, $id, fn (Reservation $reservation, Request $request) => $this->reservations->approve(
            $request->user(), $reservation, $request, $request->input('note'),
        ));
    }

    public function decline(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        return $this->act($request, $id, fn (Reservation $reservation, Request $request) => $this->reservations->decline(
            $request->user(), $reservation, $request, $validated['reason'] ?? null,
        ));
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        return $this->act($request, $id, fn (Reservation $reservation, Request $request) => $this->reservations->confirm(
            $request->user(), $reservation, $request, $request->input('note'),
        ));
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        return $this->act($request, $id, fn (Reservation $reservation, Request $request) => $this->reservations->cancel(
            $reservation, 'staff', $request->user()->id, $request, $validated['reason'] ?? null,
        ));
    }

    public function complete(Request $request, int $id): JsonResponse
    {
        return $this->act($request, $id, fn (Reservation $reservation, Request $request) => $this->reservations->complete(
            $request->user(), $reservation, $request,
        ));
    }

    public function updateDeposit(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'deposit_percentage' => ['required', 'numeric', 'min:0', 'max:100'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->act($request, $id, fn (Reservation $reservation, Request $request) => $this->reservations->updateDepositPercentage(
            $request->user(), $reservation, (string) $validated['deposit_percentage'], $validated['reason'] ?? null, $request,
        ));
    }

    public function updatePrice(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'price_total' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->act($request, $id, fn (Reservation $reservation, Request $request) => $this->reservations->updatePrice(
            $request->user(), $reservation, (string) $validated['price_total'], $validated['reason'] ?? null, $request,
        ));
    }

    public function updateTables(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'table_ids' => ['required', 'array', 'min:1', 'max:20'],
            'table_ids.*' => ['integer', 'distinct'],
        ]);

        return $this->act($request, $id, fn (Reservation $reservation, Request $request) => $this->reservations->reallocateTables(
            $request->user(), $reservation, $validated['table_ids'], $request,
        ));
    }

    public function updateNotes(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['internal_notes' => ['nullable', 'string', 'max:4000']]);
        $reservation = Reservation::findOrFail($id);

        return $this->act($request, $id, fn (Reservation $reservation, Request $request) => $this->reservations->updateInternalNotes(
            $request->user(), $reservation, $validated['internal_notes'] ?? null, $request,
        ));
    }

    public function settings(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'policy' => $this->settings->publicPolicy(),
            'editable' => [
                ReservationSettings::KEY_HOLD_MINUTES,
                ReservationSettings::KEY_BUFFER_MINUTES,
                ReservationSettings::KEY_MIN_ADVANCE_MINUTES,
                ReservationSettings::KEY_MAX_DAYS_AHEAD,
                ReservationSettings::KEY_MIN_DURATION_MINUTES,
                ReservationSettings::KEY_MAX_DURATION_MINUTES,
                ReservationSettings::KEY_MAX_VENUE_DAYS,
                ReservationSettings::KEY_CANCELLATION_DEADLINE_HOURS,
                ReservationSettings::KEY_VENUE_CAPACITY,
                ReservationSettings::KEY_VENUE_DESCRIPTION,
                ReservationSettings::KEY_VENUE_ENABLED,
            ],
            'values' => collect([
                ReservationSettings::KEY_HOLD_MINUTES => $this->settings->holdMinutes(),
                ReservationSettings::KEY_BUFFER_MINUTES => $this->settings->bufferMinutes(),
                ReservationSettings::KEY_MIN_ADVANCE_MINUTES => $this->settings->minAdvanceMinutes(),
                ReservationSettings::KEY_MAX_DAYS_AHEAD => $this->settings->maxDaysAhead(),
                ReservationSettings::KEY_MIN_DURATION_MINUTES => $this->settings->minDurationMinutes(),
                ReservationSettings::KEY_MAX_DURATION_MINUTES => $this->settings->maxDurationMinutes(),
                ReservationSettings::KEY_MAX_VENUE_DAYS => $this->settings->maxVenueDays(),
                ReservationSettings::KEY_CANCELLATION_DEADLINE_HOURS => $this->settings->cancellationDeadlineHours(),
                ReservationSettings::KEY_VENUE_CAPACITY => $this->settings->venueCapacity(),
                ReservationSettings::KEY_VENUE_DESCRIPTION => $this->settings->venueDescription(),
                ReservationSettings::KEY_VENUE_ENABLED => $this->settings->venueEnabled() ? 1 : 0,
            ]),
        ]]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            ReservationSettings::KEY_HOLD_MINUTES => ['sometimes', 'integer', 'min:1', 'max:1440'],
            ReservationSettings::KEY_BUFFER_MINUTES => ['sometimes', 'integer', 'min:0', 'max:240'],
            ReservationSettings::KEY_MIN_ADVANCE_MINUTES => ['sometimes', 'integer', 'min:0', 'max:43200'],
            ReservationSettings::KEY_MAX_DAYS_AHEAD => ['sometimes', 'integer', 'min:1', 'max:730'],
            ReservationSettings::KEY_MIN_DURATION_MINUTES => ['sometimes', 'integer', 'min:15', 'max:1440'],
            ReservationSettings::KEY_MAX_DURATION_MINUTES => ['sometimes', 'integer', 'min:15', 'max:1440'],
            ReservationSettings::KEY_MAX_VENUE_DAYS => ['sometimes', 'integer', 'min:1', 'max:90'],
            ReservationSettings::KEY_CANCELLATION_DEADLINE_HOURS => ['sometimes', 'integer', 'min:0', 'max:720'],
            ReservationSettings::KEY_VENUE_CAPACITY => ['sometimes', 'integer', 'min:0', 'max:100000'],
            ReservationSettings::KEY_VENUE_DESCRIPTION => ['sometimes', 'nullable', 'string', 'max:2000'],
            ReservationSettings::KEY_VENUE_ENABLED => ['sometimes', 'boolean'],
        ]);

        $old = [];
        $new = [];
        foreach ($validated as $key => $value) {
            $old[$key] = RestaurantSetting::getValue($key);
            RestaurantSetting::setValue($key, (string) $value, ReservationSettings::GROUP);
            $new[$key] = (string) $value;
        }

        app(\App\Services\AuditService::class)->log(
            $request->user(), 'reservation.settings.updated', 'Reservation policy updated',
            null, $old, $new, $request,
        );

        return response()->json(['success' => true, 'message' => 'Reservation settings updated.', 'data' => $this->settings->publicPolicy()]);
    }

    private function act(Request $request, int $id, callable $action): JsonResponse
    {
        $reservation = Reservation::find($id);
        if (! $reservation) {
            return response()->json(['success' => false, 'message' => 'Reservation not found.'], 404);
        }

        try {
            $updated = $action($reservation, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($updated->fresh([
            'category', 'allocations.table', 'allocations.seatingArea', 'quotation', 'events', 'depositChanges', 'payments',
        ]), 'staff', $this->canSeeFinancials($request))]);
    }

    private function canSeeFinancials(Request $request): bool
    {
        return (bool) $request->user()?->hasPermission('reservations.financials.view');
    }

    private function stats(): array
    {
        $today = now()->toDateString();
        $counts = Reservation::query()
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        return [
            'today' => Reservation::query()->whereDate('starts_at', $today)->count(),
            'total' => array_sum(array_map('intval', $counts)),
            'pending' => (int) ($counts[Reservation::STATUS_PENDING] ?? 0),
            'awaiting_payment' => (int) ($counts[Reservation::STATUS_AWAITING_PAYMENT] ?? 0),
            'confirmed' => (int) ($counts[Reservation::STATUS_CONFIRMED] ?? 0),
            'cancelled' => (int) ($counts[Reservation::STATUS_CANCELLED] ?? 0),
            'venue_bookings' => Reservation::query()->venue()->whereIn('status', [
                Reservation::STATUS_PENDING, Reservation::STATUS_AWAITING_PAYMENT, Reservation::STATUS_CONFIRMED,
            ])->count(),
            'holds_expiring' => Reservation::query()
                ->where('status', Reservation::STATUS_AWAITING_PAYMENT)
                ->whereNotNull('hold_expires_at')
                ->where('hold_expires_at', '<=', now()->addHour())
                ->count(),
        ];
    }
}
