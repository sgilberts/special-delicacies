<?php

namespace App\Services\Intelligence;

use App\Models\CateringRequest;
use App\Models\Reservation;
use App\Services\Intelligence\Forecast\TimeSeriesForecaster;
use App\Services\Intelligence\Support\IntelligenceSupport;
use App\Services\Reporting\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Phase 27 — reservation and event demand trends.
 *
 * Enquiry, request, quotation, approved event, confirmed reservation, completed
 * event and cancelled event are kept distinct. An enquiry or quotation is never
 * counted as guaranteed revenue or production demand. Reservation confirmation,
 * deposit and cancellation rules are untouched.
 */
class ReservationEventTrendService
{
    private const RESERVATION_STATUSES = [
        Reservation::STATUS_PENDING,
        Reservation::STATUS_AWAITING_PAYMENT,
        Reservation::STATUS_CONFIRMED,
        Reservation::STATUS_DECLINED,
        Reservation::STATUS_CANCELLED,
        Reservation::STATUS_EXPIRED,
        Reservation::STATUS_COMPLETED,
    ];

    private const CATERING_STATUSES = [
        CateringRequest::STATUS_RECEIVED,
        CateringRequest::STATUS_UNDER_REVIEW,
        CateringRequest::STATUS_AWAITING_CLARIFICATION,
        CateringRequest::STATUS_QUOTATION_PREPARATION,
        CateringRequest::STATUS_QUOTATION_ISSUED,
        CateringRequest::STATUS_AWAITING_PAYMENT,
        CateringRequest::STATUS_CONFIRMED,
        CateringRequest::STATUS_IN_PROGRESS,
        CateringRequest::STATUS_COMPLETED,
        CateringRequest::STATUS_DECLINED,
        CateringRequest::STATUS_CANCELLED,
    ];

    private const CONFIRMED_CATERING = [
        CateringRequest::STATUS_CONFIRMED,
        CateringRequest::STATUS_IN_PROGRESS,
        CateringRequest::STATUS_COMPLETED,
    ];

    public function __construct(private readonly TimeSeriesForecaster $forecaster) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function build(array $input): array
    {
        $period = ReportPeriod::fromRequest($input);
        $timezone = (string) config('app.timezone', 'Africa/Accra');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $horizon = max(1, min(
            (int) config('intelligence.forecast.max_horizon_days', 56),
            (int) ($input['horizon_days'] ?? config('intelligence.forecast.default_horizon_days', 14)),
        ));

        $reservationCounts = Reservation::query()
            ->whereBetween('created_at', [$period->startDateTime(), $period->endDateTime()])
            ->select('status', DB::raw('COUNT(*) as total'), DB::raw('SUM(party_size) as guests'))
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $reservations = [];
        foreach (self::RESERVATION_STATUSES as $status) {
            $row = $reservationCounts->get($status);
            $reservations[] = [
                'status' => $status,
                'requests' => $row ? (int) $row->total : 0,
                'guests' => $row ? (int) $row->guests : 0,
            ];
        }

        $reservationTotal = array_sum(array_column($reservations, 'requests'));
        $confirmedReservations = (int) ($reservationCounts->get(Reservation::STATUS_CONFIRMED)?->total ?? 0)
            + (int) ($reservationCounts->get(Reservation::STATUS_COMPLETED)?->total ?? 0);
        $cancelledReservations = (int) ($reservationCounts->get(Reservation::STATUS_CANCELLED)?->total ?? 0);

        $cateringCounts = CateringRequest::query()
            ->whereBetween('created_at', [$period->startDateTime(), $period->endDateTime()])
            ->select('status', DB::raw('COUNT(*) as total'), DB::raw('SUM(guest_count) as guests'))
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $catering = [];
        foreach (self::CATERING_STATUSES as $status) {
            $row = $cateringCounts->get($status);
            $catering[] = [
                'status' => $status,
                'requests' => $row ? (int) $row->total : 0,
                'guests' => $row ? (int) $row->guests : 0,
            ];
        }

        $eventCommitments = CateringRequest::query()
            ->whereIn('status', self::CONFIRMED_CATERING)
            ->whereBetween('event_date', [$period->startDateTime(), $period->endDateTime()])
            ->selectRaw('COUNT(*) as events, SUM(guest_count) as guests')
            ->first();

        $quoted = CateringRequest::query()
            ->whereNotNull('quotation_id')
            ->whereBetween('created_at', [$period->startDateTime(), $period->endDateTime()])
            ->count();

        $acceptedQuotations = CateringRequest::query()
            ->whereNotNull('quotation_id')
            ->whereIn('status', self::CONFIRMED_CATERING)
            ->whereBetween('created_at', [$period->startDateTime(), $period->endDateTime()])
            ->count();

        $upcomingFrom = $today;
        $upcomingTo = $today->addDays($horizon - 1);
        $upcoming = CateringRequest::query()
            ->whereIn('status', self::CONFIRMED_CATERING)
            ->whereBetween('event_date', [$upcomingFrom->startOfDay()->toDateTimeString(), $upcomingTo->endOfDay()->toDateTimeString()])
            ->selectRaw('COUNT(*) as events, SUM(guest_count) as guests')
            ->first();

        $historyFrom = $today->subDays((int) config('intelligence.forecast.history_days', 90));
        $historyTo = $today->subDay();

        $guestHistory = CateringRequest::query()
            ->whereIn('status', self::CONFIRMED_CATERING)
            ->whereBetween('event_date', [$historyFrom->startOfDay()->toDateTimeString(), $historyTo->endOfDay()->toDateTimeString()])
            ->selectRaw('event_date as date, SUM(guest_count) as value')
            ->groupBy('event_date')
            ->orderBy('event_date')
            ->get();

        $series = $this->forecaster->buildDailySeries($historyFrom, $historyTo, $guestHistory);
        $forecast = $this->forecaster->forecast($series, $today, $horizon);

        $warnings = ['unconfirmed_events_excluded'];
        if ($forecast['status'] !== 'ok') {
            $warnings[] = 'insufficient_historical_data';
        }

        return [
            'generated_at' => CarbonImmutable::now($timezone)->toDateTimeString(),
            'period' => $period->meta(),
            'reservations' => [
                'by_status' => $reservations,
                'requests' => $reservationTotal,
                'confirmed' => $confirmedReservations,
                'cancelled' => $cancelledReservations,
                'conversion_percentage' => $reservationTotal > 0
                    ? number_format(($confirmedReservations / $reservationTotal) * 100, 2, '.', '')
                    : null,
                'note' => 'Requests, confirmations, cancellations and completions are counted separately.',
            ],
            'events' => [
                'by_status' => $catering,
                'confirmed_events_in_period' => (int) ($eventCommitments->events ?? 0),
                'confirmed_guests_in_period' => (int) ($eventCommitments->guests ?? 0),
                'quotations_issued' => $quoted,
                'quotations_accepted' => $acceptedQuotations,
                'quotation_acceptance_percentage' => $quoted > 0
                    ? number_format(($acceptedQuotations / $quoted) * 100, 2, '.', '')
                    : null,
                'note' => 'Only confirmed, in-progress and completed events count as committed guest demand.',
            ],
            'upcoming' => [
                'from' => $upcomingFrom->toDateString(),
                'to' => $upcomingTo->toDateString(),
                'confirmed_events' => (int) ($upcoming->events ?? 0),
                'confirmed_guests' => (int) ($upcoming->guests ?? 0),
            ],
            'forecast' => [
                'status' => $forecast['status'],
                'method' => $forecast['method'],
                'method_label' => $forecast['method_label'],
                'total' => $forecast['total'],
                'daily_average' => $forecast['daily_average'],
                'points' => $forecast['points'],
                'history' => $forecast['history'],
                'backtest' => $forecast['backtest'],
                'reliability' => $forecast['reliability'],
            ],
            'warnings' => IntelligenceSupport::warnings($warnings),
            'definitions' => [
                ['key' => 'enquiry', 'definition' => 'A catering request that has not reached a quotation. Never counted as demand.'],
                ['key' => 'request', 'definition' => 'A submitted catering or reservation request awaiting a decision.'],
                ['key' => 'quotation', 'definition' => 'A priced proposal. Not revenue and not production demand.'],
                ['key' => 'approved_event', 'definition' => 'A catering request confirmed for delivery or service.'],
                ['key' => 'confirmed_reservation', 'definition' => 'A reservation in confirmed or completed status.'],
                ['key' => 'cancelled', 'definition' => 'Declined, cancelled or expired records. Excluded from committed demand.'],
            ],
        ];
    }
}
