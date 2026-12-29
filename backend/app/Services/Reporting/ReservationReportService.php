<?php

namespace App\Services\Reporting;

use Illuminate\Support\Facades\DB;

/**
 * Phase 19 — REPORT E: reservations and venue utilisation.
 *
 * Reservation counts come from the Phase 15 records. Venue utilisation is only
 * reported when a reliable denominator exists: the application stores table
 * capacity, but not bookable operating periods, so a utilisation percentage is
 * not calculated and the reason is returned with the report.
 */
class ReservationReportService extends BaseReportService
{
    /** On-screen sort key => column or select alias. */
    public const SORTS = [
        'reference' => 'r.reference',
        'status' => 'r.status',
        'resource_mode' => 'r.resource_mode',
        'party_size' => 'r.party_size',
        'starts_at' => 'r.starts_at',
        'payment_status' => 'r.payment_status',
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function build(ReportPeriod $period, array $filters, int $page, int $perPage, bool $includeFinancial): array
    {
        // Ordering by price would reveal it, so it needs the same access as the figure.
        $sorts = $includeFinancial ? self::SORTS + ['price_total' => 'r.price_total'] : self::SORTS;
        $paginated = $this->paginated($this->sorted($this->query($period, $filters), $filters, $sorts, 'r.id'), $page, $perPage);

        return [
            'period' => $period->meta(),
            'financial_visible' => $includeFinancial,
            'summary' => $this->summary($period, $includeFinancial),
            'rows' => array_map(fn (array $row): array => $this->presentRow($row, $includeFinancial), $paginated['rows']),
            'pagination' => $paginated['pagination'],
            'definitions' => [
                'bookings' => 'Reservations whose booking period starts inside the selected dates.',
                'guests' => 'Total party size across reservations that are not cancelled, declined or expired.',
                'multi_day' => 'Reservations whose start and end fall on different calendar days.',
                'utilisation' => 'Not calculated: no configured bookable capacity or operating period exists to divide by.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function stream(ReportPeriod $period, array $filters, bool $includeFinancial): \Generator
    {
        foreach ($this->query($period, $filters)->orderBy('r.starts_at')->cursor() as $row) {
            $row = $this->presentRow((array) $row, $includeFinancial);

            yield [
                (string) $row['reference'],
                (string) $row['status'],
                (string) $row['resource_mode'],
                (string) $row['party_size'],
                (string) ($row['starts_at'] ?? ''),
                (string) ($row['ends_at'] ?? ''),
                (string) $row['payment_status'],
                $includeFinancial ? (string) $row['price_total'] : '',
                $includeFinancial ? (string) $row['currency'] : '',
            ];
        }
    }

    /** @return list<string> */
    public function headings(bool $includeFinancial): array
    {
        $headings = ['Reference', 'Status', 'Booking type', 'Guests', 'Starts at', 'Ends at', 'Payment status'];

        return $includeFinancial ? [...$headings, 'Price total', 'Currency'] : $headings;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function query(ReportPeriod $period, array $filters): mixed
    {
        $query = DB::table('reservations as r')
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('organisations as org', 'org.id', '=', 'r.organisation_id')
            ->whereBetween('r.starts_at', [$period->startDateTime(), $period->endDateTime()])
            ->select([
                'r.id', 'r.reference', 'r.status', 'r.resource_mode', 'r.payment_status', 'r.party_size',
                'r.starts_at', 'r.ends_at', 'r.contact_name', 'r.price_total', 'r.deposit_required',
                'r.amount_paid', 'r.currency', 'r.confirmed_at', 'r.completed_at', 'r.cancelled_at',
                'c.name as customer_name', 'org.name as organisation_name',
            ]);

        if (filled($filters['status'] ?? null)) {
            $query->where('r.status', $filters['status']);
        }
        if (filled($filters['resource_mode'] ?? null)) {
            $query->where('r.resource_mode', $filters['resource_mode']);
        }
        if ($search = $this->likeSearch($filters['search'] ?? null)) {
            $query->where(function ($inner) use ($search): void {
                $inner->where('r.reference', 'like', $search)->orWhere('r.contact_name', 'like', $search);
            });
        }

        return $query->orderByDesc('r.starts_at')->orderByDesc('r.id');
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentRow(array $row, bool $includeFinancial): array
    {
        $presented = [
            'id' => (int) $row['id'],
            'reference' => $row['reference'],
            'status' => $row['status'],
            'resource_mode' => $row['resource_mode'],
            'payment_status' => $row['payment_status'],
            'party_size' => (int) $row['party_size'],
            'starts_at' => $row['starts_at'],
            'ends_at' => $row['ends_at'],
            'contact_name' => $row['contact_name'],
            'customer_name' => $row['customer_name'],
            'organisation_name' => $row['organisation_name'],
            'link' => '/admin/reservations',
        ];

        if ($includeFinancial) {
            $presented['price_total'] = $this->money($row['price_total']);
            $presented['deposit_required'] = $this->money($row['deposit_required']);
            $presented['amount_paid'] = $this->money($row['amount_paid']);
            $presented['currency'] = $row['currency'];
        }

        return $presented;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(ReportPeriod $period, bool $includeFinancial): array
    {
        [$start, $end] = [$period->startDateTime(), $period->endDateTime()];

        $base = fn () => DB::table('reservations')->whereBetween('starts_at', [$start, $end]);

        $byStatus = $base()->select('status')->selectRaw('COUNT(*) as aggregate')->groupBy('status')
            ->pluck('aggregate', 'status')->map(fn ($count): int => (int) $count)->all();

        $byMode = $base()->select('resource_mode')->selectRaw('COUNT(*) as aggregate')->groupBy('resource_mode')
            ->pluck('aggregate', 'resource_mode')->map(fn ($count): int => (int) $count)->all();

        $summary = [
            'bookings' => array_sum($byStatus),
            'by_status' => $byStatus,
            'by_mode' => $byMode,
            'guests' => (int) $base()->whereNotIn('status', ['cancelled', 'declined', 'expired'])->sum('party_size'),
            'multi_day' => (int) $base()->whereRaw('date(starts_at) <> date(ends_at)')->count(),
            'confirmed' => (int) ($byStatus['confirmed'] ?? 0),
            'pending' => (int) ($byStatus['pending'] ?? 0) + (int) ($byStatus['awaiting_payment'] ?? 0),
            'completed' => (int) ($byStatus['completed'] ?? 0),
            'cancelled_or_declined' => (int) ($byStatus['cancelled'] ?? 0) + (int) ($byStatus['declined'] ?? 0) + (int) ($byStatus['expired'] ?? 0),
            'allocated_tables' => (int) DB::table('reservation_allocations as ra')
                ->join('reservations as r', 'r.id', '=', 'ra.reservation_id')
                ->whereBetween('r.starts_at', [$start, $end])
                ->where('ra.resource_type', 'table')->count(),
            'allocated_venues' => (int) DB::table('reservation_allocations as ra')
                ->join('reservations as r', 'r.id', '=', 'ra.reservation_id')
                ->whereBetween('r.starts_at', [$start, $end])
                ->where('ra.resource_type', 'venue')->count(),
            'utilisation' => [
                'available' => false,
                'reason' => 'Venue utilisation needs configured bookable capacity and operating periods. The application stores table capacity but no bookable operating period, so a utilisation percentage would be an assumption.',
            ],
        ];

        if ($includeFinancial) {
            $summary['deposits_required'] = CurrencyTotals::fromRows($base()
                ->select('currency')->selectRaw('SUM(deposit_required) as amount')->groupBy('currency')->get())->rows();
            $summary['amount_paid'] = CurrencyTotals::fromRows($base()
                ->whereNotIn('status', ['cancelled', 'declined', 'expired'])
                ->select('currency')->selectRaw('SUM(amount_paid) as amount')->groupBy('currency')->get())->rows();
        }

        return $summary;
    }
}
