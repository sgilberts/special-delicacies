<?php

namespace App\Services\Reporting;

use Illuminate\Support\Facades\DB;

/**
 * Phase 19 — REPORT A: event catering.
 *
 * Counts come from catering requests; quoted and accepted values come from the
 * linked commercial documents. A quotation is never treated as an invoice and a
 * quotation value is never treated as money received.
 */
class CateringReportService extends BaseReportService
{
    /** On-screen sort key => column or select alias. */
    public const SORTS = [
        'reference' => 'cr.reference',
        'event_name' => 'cr.event_name',
        'status' => 'cr.status',
        'event_date' => 'cr.event_date',
        'guest_count' => 'cr.guest_count',
        'quotation' => 'q.document_number',
        'created_at' => 'cr.created_at',
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function build(ReportPeriod $period, array $filters, int $page, int $perPage): array
    {
        $paginated = $this->paginated($this->sorted($this->query($period, $filters), $filters, self::SORTS, 'cr.id'), $page, $perPage);

        return [
            'period' => $period->meta(),
            'summary' => $this->summary($period, $filters),
            'rows' => array_map(fn (array $row): array => $this->presentRow($row), $paginated['rows']),
            'pagination' => $paginated['pagination'],
            'definitions' => [
                'quoted_value' => 'Total of quotations linked to catering requests created in the period.',
                'accepted_value' => 'Total of linked quotations the customer accepted.',
                'invoice_value' => 'Total of invoices linked to catering requests created in the period. Not proof of payment.',
                'awaiting_restaurant_action' => 'Requests still received, under review, awaiting clarification or in quotation preparation.',
                'awaiting_customer_response' => 'Requests whose quotation has been issued.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function stream(ReportPeriod $period, array $filters): \Generator
    {
        foreach ($this->query($period, $filters)->orderBy('cr.created_at')->cursor() as $row) {
            $row = $this->presentRow((array) $row);

            yield [
                (string) $row['reference'],
                (string) $row['event_name'],
                (string) $row['status'],
                (string) ($row['event_date'] ?? ''),
                (string) ($row['guest_count'] ?? ''),
                (string) $row['quotation_number'],
                (string) $row['quotation_status'],
                (string) $row['quotation_total'],
                (string) $row['quotation_currency'],
                (string) $row['invoice_number'],
                (string) $row['invoice_total'],
                (string) $row['created_at'],
            ];
        }
    }

    /** @return list<string> */
    public function headings(): array
    {
        return ['Reference', 'Event', 'Status', 'Event date', 'Guests', 'Quotation', 'Quotation status', 'Quoted value', 'Currency', 'Invoice', 'Invoice value', 'Requested at'];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function query(ReportPeriod $period, array $filters): mixed
    {
        $query = DB::table('catering_requests as cr')
            ->leftJoin('commercial_documents as q', 'q.id', '=', 'cr.quotation_id')
            ->leftJoin('commercial_documents as inv', 'inv.id', '=', 'cr.invoice_id')
            ->whereBetween('cr.created_at', [$period->startDateTime(), $period->endDateTime()])
            ->select([
                'cr.id', 'cr.reference', 'cr.status', 'cr.request_type', 'cr.event_name', 'cr.event_date',
                'cr.guest_count', 'cr.contact_name', 'cr.created_at',
                'q.document_number as quotation_number', 'q.status as quotation_status',
                'q.total as quotation_total', 'q.currency as quotation_currency',
                'inv.document_number as invoice_number', 'inv.status as invoice_status',
                'inv.total as invoice_total', 'inv.currency as invoice_currency',
            ]);

        if (filled($filters['status'] ?? null)) {
            $query->where('cr.status', $filters['status']);
        }

        if ($search = $this->likeSearch($filters['search'] ?? null)) {
            $query->where(function ($inner) use ($search): void {
                $inner->where('cr.reference', 'like', $search)
                    ->orWhere('cr.event_name', 'like', $search)
                    ->orWhere('cr.contact_name', 'like', $search);
            });
        }

        return $query->orderByDesc('cr.created_at')->orderByDesc('cr.id');
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'reference' => $row['reference'],
            'status' => $row['status'],
            'request_type' => $row['request_type'],
            'event_name' => $row['event_name'],
            'event_date' => $row['event_date'],
            'guest_count' => $row['guest_count'] === null ? null : (int) $row['guest_count'],
            'contact_name' => $row['contact_name'],
            'created_at' => $row['created_at'],
            'quotation_number' => $row['quotation_number'],
            'quotation_status' => $row['quotation_status'],
            'quotation_total' => $row['quotation_total'] === null ? null : $this->money($row['quotation_total']),
            'quotation_currency' => $row['quotation_currency'],
            'invoice_number' => $row['invoice_number'],
            'invoice_status' => $row['invoice_status'],
            'invoice_total' => $row['invoice_total'] === null ? null : $this->money($row['invoice_total']),
            'invoice_currency' => $row['invoice_currency'],
            'link' => '/admin/catering',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function summary(ReportPeriod $period, array $filters): array
    {
        [$start, $end] = [$period->startDateTime(), $period->endDateTime()];

        $byStatus = DB::table('catering_requests')
            ->whereBetween('created_at', [$start, $end])
            ->select('status')
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count): int => (int) $count)
            ->all();

        $quotations = DB::table('catering_requests as cr')
            ->join('commercial_documents as q', 'q.id', '=', 'cr.quotation_id')
            ->whereBetween('cr.created_at', [$start, $end])
            ->selectRaw('COUNT(*) as prepared')
            ->selectRaw("SUM(CASE WHEN q.status IN ('issued','accepted','declined','expired') THEN 1 ELSE 0 END) as issued")
            ->selectRaw("SUM(CASE WHEN q.status = 'accepted' THEN 1 ELSE 0 END) as accepted")
            ->selectRaw("SUM(CASE WHEN q.status = 'declined' THEN 1 ELSE 0 END) as declined")
            ->first();

        return [
            'requests' => array_sum($byStatus),
            'by_status' => $byStatus,
            'quotations_prepared' => (int) ($quotations->prepared ?? 0),
            'quotations_issued' => (int) ($quotations->issued ?? 0),
            'quotations_accepted' => (int) ($quotations->accepted ?? 0),
            'quotations_declined' => (int) ($quotations->declined ?? 0),
            'awaiting_restaurant_action' => (int) collect(['received', 'under_review', 'awaiting_clarification', 'quotation_preparation'])
                ->sum(fn (string $status): int => $byStatus[$status] ?? 0),
            'awaiting_customer_response' => (int) ($byStatus['quotation_issued'] ?? 0),
            'quoted_value' => $this->linkedDocumentValue($start, $end, 'q'),
            'accepted_value' => $this->linkedDocumentValue($start, $end, 'q', "q.status = 'accepted'"),
            'invoice_value' => $this->linkedDocumentValue($start, $end, 'inv'),
            'invoices' => (int) DB::table('catering_requests as cr')
                ->join('commercial_documents as inv', 'inv.id', '=', 'cr.invoice_id')
                ->whereBetween('cr.created_at', [$start, $end])
                ->count(),
        ];
    }

    /** @return list<array{currency: string, amount: string}> */
    private function linkedDocumentValue(string $start, string $end, string $alias, ?string $extra = null): array
    {
        $query = DB::table('catering_requests as cr')
            ->join('commercial_documents as '.$alias, $alias.'.id', '=', 'cr.'.($alias === 'q' ? 'quotation_id' : 'invoice_id'))
            ->whereBetween('cr.created_at', [$start, $end])
            ->select($alias.'.currency')
            ->selectRaw('SUM('.$alias.'.total) as amount')
            ->groupBy($alias.'.currency');

        if ($extra !== null) {
            $query->whereRaw($extra);
        }

        return CurrencyTotals::fromRows($query->get())->rows();
    }
}
