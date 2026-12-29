<?php

namespace App\Services\Reporting;

use Illuminate\Support\Facades\DB;

/**
 * Phase 19 — REPORT K: customer activity.
 *
 * Counts come from the records the customer is actually attached to. Guest
 * orders carry only a name and phone number on the order, so they are counted
 * as orders placed but are never attributed to a customer record.
 *
 * This is operational activity only: no segmentation, loyalty, campaign or
 * lifetime-value modelling is performed here.
 */
class CustomerActivityReportService extends BaseReportService
{
    /** On-screen sort key => column or select alias. */
    public const SORTS = [
        'name' => 'c.name',
        'email' => 'c.email',
        'phone' => 'c.phone',
        'catering_requests' => 'catering_requests',
        'reservations' => 'reservations',
        'documents' => 'documents',
        'created_at' => 'c.created_at',
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function build(ReportPeriod $period, array $filters, int $page, int $perPage, bool $includeFinancial): array
    {
        $paginated = $this->paginated($this->sorted($this->query($period, $filters), $filters, self::SORTS, 'c.id'), $page, $perPage);

        return [
            'period' => $period->meta(),
            'financial_visible' => $includeFinancial,
            'summary' => $this->summary($period),
            'rows' => array_map(fn (array $row): array => $this->presentRow($row, $includeFinancial), $paginated['rows']),
            'pagination' => $paginated['pagination'],
            'definitions' => [
                'new_customers' => 'Customer accounts created in the period.',
                'active_customers' => 'Customers with at least one catering request, reservation or commercial document in the period.',
                'orders_placed' => 'Restaurant orders created in the period. Guest orders are counted but cannot be attributed to a customer record.',
                'payments' => 'Successful payment transactions reported in the period.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function stream(ReportPeriod $period, array $filters, bool $includeFinancial): \Generator
    {
        foreach ($this->query($period, $filters)->orderBy('c.created_at')->cursor() as $row) {
            $row = $this->presentRow((array) $row, $includeFinancial);

            yield [
                (string) $row['name'],
                (string) ($row['email'] ?? ''),
                (string) ($row['phone'] ?? ''),
                (string) $row['catering_requests'],
                (string) $row['reservations'],
                (string) $row['documents'],
                $includeFinancial ? (string) $row['payments'] : '',
                (string) $row['created_at'],
            ];
        }
    }

    /** @return list<string> */
    public function headings(bool $includeFinancial): array
    {
        $headings = ['Customer', 'Email', 'Phone', 'Catering requests', 'Reservations', 'Commercial documents'];

        return $includeFinancial ? [...$headings, 'Payments', 'Created at'] : [...$headings, 'Created at'];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function query(ReportPeriod $period, array $filters): mixed
    {
        [$start, $end] = [$period->startDateTime(), $period->endDateTime()];

        $query = DB::table('customers as c')
            ->where(function ($inner) use ($start, $end): void {
                $inner->whereBetween('c.created_at', [$start, $end])
                    ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))->from('catering_requests as cr')
                        ->whereColumn('cr.customer_id', 'c.id')->whereBetween('cr.created_at', [$start, $end]))
                    ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))->from('reservations as r')
                        ->whereColumn('r.customer_id', 'c.id')->whereBetween('r.created_at', [$start, $end]))
                    ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))->from('commercial_documents as cd')
                        ->whereColumn('cd.customer_id', 'c.id')->whereBetween('cd.created_at', [$start, $end]));
            })
            ->select(['c.id', 'c.name', 'c.email', 'c.phone', 'c.is_active', 'c.created_at'])
            ->selectSub(fn ($sub) => $sub->from('catering_requests as cr')
                ->whereColumn('cr.customer_id', 'c.id')
                ->whereBetween('cr.created_at', [$start, $end])
                ->selectRaw('COUNT(*)'), 'catering_requests')
            ->selectSub(fn ($sub) => $sub->from('reservations as r')
                ->whereColumn('r.customer_id', 'c.id')
                ->whereBetween('r.created_at', [$start, $end])
                ->selectRaw('COUNT(*)'), 'reservations')
            ->selectSub(fn ($sub) => $sub->from('commercial_documents as cd')
                ->whereColumn('cd.customer_id', 'c.id')
                ->whereBetween('cd.created_at', [$start, $end])
                ->selectRaw('COUNT(*)'), 'documents')
            ->selectSub(fn ($sub) => $sub->from('payment_transactions as pt')
                ->whereColumn('pt.customer_id', 'c.id')
                ->where('pt.status', 'succeeded')
                ->whereBetween('pt.reporting_date', [substr($start, 0, 10), substr($end, 0, 10)])
                ->selectRaw('COUNT(*)'), 'payments');

        if (($filters['new_only'] ?? 'false') === 'true') {
            $query->whereBetween('c.created_at', [$start, $end]);
        }
        if ($search = $this->likeSearch($filters['search'] ?? null)) {
            $query->where(function ($inner) use ($search): void {
                $inner->where('c.name', 'like', $search)->orWhere('c.email', 'like', $search)->orWhere('c.phone', 'like', $search);
            });
        }

        return $query->orderByDesc('c.created_at')->orderByDesc('c.id');
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentRow(array $row, bool $includeFinancial): array
    {
        $presented = [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'email' => $row['email'],
            'phone' => $row['phone'],
            'is_active' => (bool) $row['is_active'],
            'catering_requests' => (int) $row['catering_requests'],
            'reservations' => (int) $row['reservations'],
            'documents' => (int) $row['documents'],
            'created_at' => $row['created_at'],
            'link' => '/admin/customers',
        ];

        if ($includeFinancial) {
            $presented['payments'] = (int) $row['payments'];
        }

        return $presented;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(ReportPeriod $period): array
    {
        [$start, $end] = [$period->startDateTime(), $period->endDateTime()];

        return [
            'new_customers' => DB::table('customers')->whereBetween('created_at', [$start, $end])->count(),
            'active_customers' => DB::table('customers as c')
                ->where(function ($inner) use ($start, $end): void {
                    $inner->whereExists(fn ($sub) => $sub->select(DB::raw(1))->from('catering_requests as cr')
                        ->whereColumn('cr.customer_id', 'c.id')->whereBetween('cr.created_at', [$start, $end]))
                        ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))->from('reservations as r')
                            ->whereColumn('r.customer_id', 'c.id')->whereBetween('r.created_at', [$start, $end]))
                        ->orWhereExists(fn ($sub) => $sub->select(DB::raw(1))->from('commercial_documents as cd')
                            ->whereColumn('cd.customer_id', 'c.id')->whereBetween('cd.created_at', [$start, $end]));
                })
                ->count(),
            'orders_placed' => DB::table('orders')->whereBetween('created_at', [$start, $end])->count(),
            'catering_requests' => DB::table('catering_requests')->whereBetween('created_at', [$start, $end])->count(),
            'reservations' => DB::table('reservations')->whereBetween('created_at', [$start, $end])->count(),
            'documents_issued' => DB::table('commercial_documents')
                ->whereIn('document_type', ['quotation', 'invoice'])
                ->whereBetween('issued_at', [$start, $end])->count(),
            'payments_received' => DB::table('payment_transactions')
                ->where('status', 'succeeded')
                ->whereBetween('reporting_date', [$period->startDate(), $period->endDate()])->count(),
        ];
    }
}
