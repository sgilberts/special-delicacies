<?php

namespace App\Services\Reporting;

use Illuminate\Support\Facades\DB;

/**
 * Phase 19 — REPORT B (corporate) and REPORT C (school) meal programmes.
 *
 * A programme is one order for a week of service days; a scheduled delivery is
 * one production job for one service day. They are counted separately so one
 * recurring programme is never reported as one completed delivery.
 *
 * School reporting never selects a student record, a student label or a
 * dietary instruction: only aggregated meal quantities leave this service.
 */
class ProgrammeReportService extends BaseReportService
{
    /** On-screen sort key => column or select alias. */
    public const SORTS = [
        'reference' => 'o.reference',
        'status' => 'o.status',
        'days_in_period' => 'days_in_period',
        'meal_quantity' => 'meal_quantity',
        'deliveries' => 'deliveries_completed',
        'total' => 'o.total',
    ];

    /**
     * @var array<string, array{orders: string, days: string, items: string, day_fk: string, order_fk: string, source: string, label: string}>
     */
    private const PROGRAMMES = [
        'corporate' => [
            'orders' => 'corporate_meal_orders',
            'days' => 'corporate_meal_order_days',
            'items' => 'corporate_meal_order_items',
            'day_fk' => 'corporate_meal_order_day_id',
            'order_fk' => 'corporate_meal_order_id',
            'source' => 'corporate',
            'label' => 'Corporate meal programme',
        ],
        'school' => [
            'orders' => 'school_meal_orders',
            'days' => 'school_meal_order_days',
            'items' => 'school_meal_order_items',
            'day_fk' => 'school_meal_order_day_id',
            'order_fk' => 'school_meal_order_id',
            'source' => 'school',
            'label' => 'School meal programme',
        ],
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function build(string $kind, ReportPeriod $period, array $filters, int $page, int $perPage): array
    {
        $config = self::PROGRAMMES[$kind];
        $paginated = $this->paginated($this->sorted($this->query($kind, $period, $filters), $filters, self::SORTS, 'o.id'), $page, $perPage);

        return [
            'period' => $period->meta(),
            'programme' => $config['label'],
            'summary' => $this->summary($kind, $period),
            'rows' => array_map(fn (array $row): array => $this->presentRow($kind, $row), $paginated['rows']),
            'pagination' => $paginated['pagination'],
            'definitions' => [
                'programmes' => 'Meal programme orders created in the period or with a service day inside it.',
                'service_days' => 'Individual scheduled service days in the period.',
                'meal_quantity' => 'Total meals ordered across those service days.',
                'deliveries' => 'Production jobs generated for one service day of a programme. Not the programme itself.',
                'special_quantity' => 'School meals ordered outside the standard dietary profile, aggregated only.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function stream(string $kind, ReportPeriod $period, array $filters): \Generator
    {
        foreach ($this->query($kind, $period, $filters)->orderBy('o.created_at')->cursor() as $row) {
            $row = $this->presentRow($kind, (array) $row);

            yield [
                (string) $row['reference'],
                (string) $row['status'],
                (string) $row['days_in_period'],
                (string) $row['meal_quantity'],
                (string) $row['deliveries_scheduled'],
                (string) $row['deliveries_completed'],
                (string) $row['deliveries_failed'],
                (string) $row['total'],
                (string) $row['currency'],
                (string) $row['created_at'],
            ];
        }
    }

    /** @return list<string> */
    public function headings(): array
    {
        return ['Reference', 'Status', 'Service days in period', 'Meal quantity', 'Deliveries scheduled', 'Deliveries completed', 'Deliveries failed', 'Order value', 'Currency', 'Created at'];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function query(string $kind, ReportPeriod $period, array $filters): mixed
    {
        $config = self::PROGRAMMES[$kind];
        [$start, $end] = [$period->startDateTime(), $period->endDateTime()];
        [$fromDate, $toDate] = [$period->startDate(), $period->endDate()];

        $query = DB::table($config['orders'].' as o')
            ->where(function ($inner) use ($config, $start, $end, $fromDate, $toDate): void {
                $inner->whereBetween('o.created_at', [$start, $end])
                    ->orWhereExists(function ($days) use ($config, $fromDate, $toDate): void {
                        $days->select(DB::raw(1))
                            ->from($config['days'].' as d')
                            ->whereColumn('d.'.$config['order_fk'], 'o.id')
                            ->whereBetween('d.service_date', [$fromDate, $toDate]);
                    });
            })
            ->select([
                'o.id', 'o.reference', 'o.status', 'o.currency', 'o.total', 'o.created_at', 'o.invoice_id',
            ])
            ->selectSub(fn ($sub) => $sub->from($config['days'].' as d')
                ->whereColumn('d.'.$config['order_fk'], 'o.id')
                ->whereBetween('d.service_date', [$fromDate, $toDate])
                ->selectRaw('COUNT(*)'), 'days_in_period')
            ->selectSub(fn ($sub) => $sub->from($config['items'].' as i')
                ->join($config['days'].' as d', 'd.id', '=', 'i.'.$config['day_fk'])
                ->whereColumn('d.'.$config['order_fk'], 'o.id')
                ->whereBetween('d.service_date', [$fromDate, $toDate])
                ->selectRaw('COALESCE(SUM(i.quantity), 0)'), 'meal_quantity')
            ->selectSub($this->deliveryCountSub($config['source'], $fromDate, $toDate), 'deliveries_scheduled')
            ->selectSub($this->deliveryCountSub($config['source'], $fromDate, $toDate, 'delivered'), 'deliveries_completed')
            ->selectSub($this->deliveryCountSub($config['source'], $fromDate, $toDate, 'failed'), 'deliveries_failed');

        if (filled($filters['status'] ?? null)) {
            $query->where('o.status', $filters['status']);
        }

        if ($search = $this->likeSearch($filters['search'] ?? null)) {
            $query->where(function ($inner) use ($search): void {
                $inner->where('o.reference', 'like', $search)
                    ->orWhere('o.contact_name', 'like', $search);
            });
        }

        return $query->orderByDesc('o.created_at')->orderByDesc('o.id');
    }

    private function deliveryCountSub(string $source, string $fromDate, string $toDate, ?string $dispatchStatus = null): \Closure
    {
        return function ($sub) use ($source, $fromDate, $toDate, $dispatchStatus): void {
            $sub->from('production_jobs as pj')
                ->whereColumn('pj.source_id', 'o.id')
                ->where('pj.source_type', $source)
                ->whereBetween('pj.fulfilment_date', [$fromDate, $toDate])
                ->selectRaw('COUNT(*)');

            if ($dispatchStatus !== null) {
                $sub->where('pj.dispatch_status', $dispatchStatus);
            }
        };
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentRow(string $kind, array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'reference' => $row['reference'],
            'status' => $row['status'],
            'days_in_period' => (int) $row['days_in_period'],
            'meal_quantity' => (int) $row['meal_quantity'],
            'deliveries_scheduled' => (int) $row['deliveries_scheduled'],
            'deliveries_completed' => (int) $row['deliveries_completed'],
            'deliveries_failed' => (int) $row['deliveries_failed'],
            'total' => $this->money($row['total']),
            'currency' => $row['currency'],
            'created_at' => $row['created_at'],
            'link' => $kind === 'corporate' ? '/admin/corporate-orders' : '/admin/school-orders',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(string $kind, ReportPeriod $period): array
    {
        $config = self::PROGRAMMES[$kind];
        [$start, $end] = [$period->startDateTime(), $period->endDateTime()];
        [$fromDate, $toDate] = [$period->startDate(), $period->endDate()];

        $byStatus = DB::table($config['orders'])
            ->select('status')
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count): int => (int) $count)
            ->all();

        $serviceDays = DB::table($config['days'].' as d')
            ->join($config['orders'].' as o', 'o.id', '=', 'd.'.$config['order_fk'])
            ->where('o.status', 'approved')
            ->whereBetween('d.service_date', [$fromDate, $toDate])
            ->count();

        $mealQuantity = (int) DB::table($config['items'].' as i')
            ->join($config['days'].' as d', 'd.id', '=', 'i.'.$config['day_fk'])
            ->join($config['orders'].' as o', 'o.id', '=', 'd.'.$config['order_fk'])
            ->where('o.status', 'approved')
            ->whereBetween('d.service_date', [$fromDate, $toDate])
            ->sum('i.quantity');

        $summary = [
            'programmes' => (int) DB::table($config['orders'])
                ->whereBetween('created_at', [$start, $end])->count(),
            'by_status' => $byStatus,
            'active' => (int) ($byStatus['approved'] ?? 0),
            'awaiting_approval' => (int) ($byStatus['pending_approval'] ?? 0),
            'service_days' => $serviceDays,
            'meal_quantity' => $mealQuantity,
            'deliveries_scheduled' => $this->deliveryJobs($config['source'], $fromDate, $toDate),
            'deliveries_completed' => $this->deliveryJobs($config['source'], $fromDate, $toDate, 'delivered'),
            'deliveries_failed' => $this->deliveryJobs($config['source'], $fromDate, $toDate, 'failed'),
            'deliveries_pending' => $this->deliveryJobs($config['source'], $fromDate, $toDate, 'pending'),
        ];

        if ($kind === 'school') {
            $summary['standard_quantity'] = $this->schoolQuantity($fromDate, $toDate, true);
            $summary['special_quantity'] = $this->schoolQuantity($fromDate, $toDate, false);
            $summary['privacy'] = 'Individual student identities and dietary instructions are never included in management reporting.';
        }

        return $summary;
    }

    private function deliveryJobs(string $source, string $fromDate, string $toDate, ?string $state = null): int
    {
        $query = DB::table('production_jobs')
            ->where('source_type', $source)
            ->whereBetween('fulfilment_date', [$fromDate, $toDate]);

        match ($state) {
            'delivered' => $query->where('dispatch_status', 'delivered'),
            'failed' => $query->where('dispatch_status', 'failed'),
            'pending' => $query->whereNotIn('dispatch_status', ['delivered', 'failed']),
            default => null,
        };

        return $query->count();
    }

    private function schoolQuantity(string $fromDate, string $toDate, bool $standard): int
    {
        $query = DB::table('school_meal_order_items as i')
            ->join('school_meal_order_days as d', 'd.id', '=', 'i.school_meal_order_day_id')
            ->join('school_meal_orders as o', 'o.id', '=', 'd.school_meal_order_id')
            ->where('o.status', 'approved')
            ->whereBetween('d.service_date', [$fromDate, $toDate]);

        $standard ? $query->where('i.dietary_profile', 'standard') : $query->where('i.dietary_profile', '!=', 'standard');

        return (int) $query->sum('i.quantity');
    }
}
