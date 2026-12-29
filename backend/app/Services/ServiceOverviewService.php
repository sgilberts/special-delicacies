<?php

namespace App\Services;

use App\Models\CateringRequest;
use App\Models\CommercialDocument;
use App\Models\CustomerCreditLedgerEntry;
use App\Models\RefundRequest;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Reservations, venue bookings and kitchen bulk orders with what each one owes.
 *
 * One read-only query puts every record in the same shape: operational state,
 * amount billed and amount paid, both taken from the invoice ledger exactly as
 * PaymentAllocationService::balance() reports them. Counts, totals, filters and
 * pages all run on that query in the database, limited to what the staff
 * member's permissions already let them open.
 */
class ServiceOverviewService
{
    public const STATES = ['pending', 'confirmed', 'completed', 'closed'];

    private const PATHS = [
        'reservation' => '/admin/reservations?reservation=',
        'catering' => '/admin/catering?request=',
        'corporate' => '/admin/corporate-orders?order=',
        'school' => '/admin/school-orders?order=',
    ];

    /** @return array<string, array<string, mixed>|null> one block per section, null where not permitted */
    public function summary(User $user): array
    {
        $sections = [];
        foreach (ServiceAccess::KINDS as $kind) {
            $sources = $this->visible($user, $kind);
            if ($sources === []) {
                $sections[$kind] = null;
                continue;
            }

            $counts = $this->rows($kind, $sources)
                ->selectRaw('COUNT(*) as total')
                ->selectRaw("SUM(CASE WHEN state = 'pending' THEN 1 ELSE 0 END) as pending")
                ->selectRaw("SUM(CASE WHEN state = 'confirmed' THEN 1 ELSE 0 END) as confirmed")
                ->selectRaw("SUM(CASE WHEN state = 'completed' THEN 1 ELSE 0 END) as completed")
                ->selectRaw("SUM(CASE WHEN state = 'closed' THEN 1 ELSE 0 END) as closed")
                ->selectRaw("SUM(CASE WHEN state IN ('pending', 'confirmed') AND scheduled_on >= ? THEN 1 ELSE 0 END) as upcoming", [today()->toDateString()])
                ->first();

            $sections[$kind] = [
                ...array_map('intval', (array) $counts),
                'money' => $this->money($kind, array_values(array_filter($sources, fn (string $source) => ServiceAccess::canViewMoney($user, $source)))),
            ];
        }

        return $sections;
    }

    /** @param  array{state?: ?string, financial_status?: ?string, outstanding?: ?bool, search?: ?string, sort?: ?string, direction?: ?string, per_page?: ?int}  $filters */
    public function listing(User $user, string $kind, array $filters): LengthAwarePaginator
    {
        $sources = $this->visible($user, $kind);
        abort_if($sources === [], 403, 'You do not have permission to view these records.');
        $financial = $filters['financial_status'] ?? null;
        $owing = (bool) ($filters['outstanding'] ?? false);
        if ($financial || $owing) {
            // Filtering by payment would reveal it, so it needs the same access.
            $sources = array_values(array_filter($sources, fn (string $source) => ServiceAccess::canViewMoney($user, $source)));
            abort_if($sources === [], 403, 'You do not have permission to filter by payment.');
        }

        $query = $this->rows($kind, $sources);
        if ($filters['state'] ?? null) {
            $query->where('state', $filters['state']);
        }
        if ($financial) {
            $query->whereRaw(self::FINANCIAL_CONDITIONS[$financial]);
        }
        if ($owing) {
            $query->whereRaw(self::OWING);
        }
        if (filled($filters['search'] ?? null)) {
            $term = '%'.strtr(trim((string) $filters['search']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $match) => $match->whereRaw("reference LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("customer LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("contact_phone LIKE ? ESCAPE '!'", [$term])
                // An invoice number is financial detail, so it is only searchable
                // where the viewer could also see it.
                ->orWhere(fn (Builder $invoice) => $invoice
                    ->whereIn('source', array_filter($sources, fn (string $source) => ServiceAccess::canViewMoney($user, $source)))
                    ->whereRaw("invoice_number LIKE ? ESCAPE '!'", [$term])));
        }

        if (! $this->applyRequestedSort($query, $user, $sources, $filters)) {
            // Upcoming first, soonest at the top; then past records, newest first.
            $today = today()->toDateString();
            $query->orderByRaw('CASE WHEN scheduled_on >= ? THEN 0 ELSE 1 END', [$today])
                ->orderByRaw('CASE WHEN scheduled_on >= ? THEN scheduled_on END', [$today])
                ->orderByDesc('scheduled_on')
                ->orderByDesc('record_id');
        }

        return $query
            ->paginate(max(1, min((int) ($filters['per_page'] ?? 10), 100)))
            ->through(fn (object $row) => $this->present($row, $user));
    }

    /**
     * Order by a whitelisted key; false keeps the default order. Ordering by an
     * amount would reveal it, so a money key needs access to every listed amount.
     *
     * @param  array<int, string>  $sources
     * @param  array{sort?: ?string, direction?: ?string}  $filters
     */
    private function applyRequestedSort(Builder $query, User $user, array $sources, array $filters): bool
    {
        $key = $filters['sort'] ?? '';
        $direction = strtolower((string) ($filters['direction'] ?? '')) === 'desc' ? 'desc' : 'asc';

        if (isset(self::SORTS[$key])) {
            foreach (self::SORTS[$key] as $column) {
                $query->orderBy($column, $direction);
            }
        } elseif (isset(self::MONEY_SORTS[$key]) && array_filter($sources, fn (string $source) => ! ServiceAccess::canViewMoney($user, $source)) === []) {
            $query->orderByRaw(self::MONEY_SORTS[$key].' '.$direction);
        } else {
            return false;
        }

        // Record ids repeat across sources, so the source completes the tiebreak.
        $query->orderBy('record_id', $direction)->orderBy('source', $direction);

        return true;
    }

    /** Verified and attempted payments for one record. */
    public function payments(User $user, string $source, int $recordId): array
    {
        abort_unless(ServiceAccess::canViewMoney($user, $source), 403, 'You do not have permission to view payments.');
        $kind = $source === 'reservation' ? null : ServiceAccess::BULK;
        $row = $this->rows($kind, [$source])->where('record_id', $recordId)->first();
        abort_if($row === null, 404);

        $payments = DB::table('payment_transactions as pt')
            ->where(function (Builder $match) use ($row, $source, $recordId): void {
                $match->where('pt.commercial_document_id', $row->invoice_id ?? 0)
                    ->orWhereIn('pt.id', DB::table('payment_allocations as pa')
                        ->join('payment_allocation_operations as po', 'po.id', '=', 'pa.payment_allocation_operation_id')
                        ->where('pa.commercial_document_id', $row->invoice_id ?? 0)
                        ->select('po.payment_transaction_id'));
                if ($source === 'reservation') {
                    $match->orWhere('pt.reservation_id', $recordId);
                }
            })
            ->orderByDesc('pt.id')
            ->get(['pt.id', 'pt.transaction_reference', 'pt.payment_purpose', 'pt.payment_method', 'pt.provider', 'pt.amount', 'pt.currency', 'pt.status', 'pt.received_at', 'pt.created_at']);

        return [
            'record' => $this->present($row, $user),
            'payments' => $payments->map(fn (object $payment) => [
                'reference' => $payment->transaction_reference,
                'purpose' => $payment->payment_purpose === ReservationPaymentService::PURPOSE ? 'Deposit' : 'Invoice payment',
                'method' => $payment->payment_method === 'gateway' ? ucfirst((string) $payment->provider) : ucfirst((string) $payment->payment_method),
                'amount' => PaymentAllocationService::formatMinorUnits((int) round((float) $payment->amount * 100)),
                'applied' => PaymentAllocationService::formatMinorUnits(app(PaymentAllocationService::class)->paymentAllocatedMinorForPayment((int) $payment->id)),
                'currency' => $payment->currency,
                'status' => $payment->status,
                'at' => $payment->received_at ?? $payment->created_at,
            ])->all(),
        ];
    }

    /** Amounts are compared in whole pesewas so no rounding decides a status. */
    private const TOTAL = 'ROUND(total * 100)';
    private const PAID = 'ROUND(paid * 100)';
    /** Declined and cancelled work is not collectable, so it is never "owed". */
    private const OWING = "state <> 'closed' AND billed = 1 AND ".self::TOTAL.' > '.self::PAID;
    private const FINANCIAL_CONDITIONS = [
        ServiceFinancials::NOT_BILLED => self::TOTAL.' <= 0 AND '.self::PAID.' <= 0 AND refunded <= 0',
        ServiceFinancials::UNPAID => self::TOTAL.' > 0 AND '.self::PAID.' <= 0 AND refunded <= 0',
        ServiceFinancials::REFUNDED => self::PAID.' <= 0 AND refunded > 0',
        ServiceFinancials::FULLY_PAID => self::TOTAL.' > 0 AND '.self::PAID.' >= '.self::TOTAL,
        ServiceFinancials::DEPOSIT_PAID => self::PAID.' > 0 AND '.self::PAID.' < '.self::TOTAL.' AND '.self::PAID." = ROUND(deposit * 100) AND state <> 'completed'",
        ServiceFinancials::PARTIALLY_PAID => self::PAID.' > 0 AND '.self::PAID.' < '.self::TOTAL.' AND ('.self::PAID." <> ROUND(deposit * 100) OR state = 'completed')",
    ];

    /** List sort key => columns of the shared record shape. */
    private const SORTS = [
        'reference' => ['reference'],
        'customer' => ['customer'],
        'scheduled_on' => ['scheduled_on', 'scheduled_time'],
        'status' => ['status'],
    ];

    /** Sort keys that need access to a record's money; the values match what `present()` shows. */
    private const MONEY_SORTS = [
        'paid' => self::PAID,
        'outstanding' => "CASE WHEN state <> 'closed' AND ".self::TOTAL.' > '.self::PAID.' THEN '.self::TOTAL.' - '.self::PAID.' ELSE 0 END',
        'financial_status' => 'CASE WHEN '.self::FINANCIAL_CONDITIONS[ServiceFinancials::REFUNDED]." THEN 'Refunded'"
            .' WHEN '.self::FINANCIAL_CONDITIONS[ServiceFinancials::NOT_BILLED]." THEN 'Not billed yet'"
            .' WHEN '.self::FINANCIAL_CONDITIONS[ServiceFinancials::UNPAID]." THEN 'Unpaid'"
            .' WHEN '.self::FINANCIAL_CONDITIONS[ServiceFinancials::FULLY_PAID]." THEN 'Fully paid'"
            .' WHEN '.self::FINANCIAL_CONDITIONS[ServiceFinancials::DEPOSIT_PAID]." THEN 'Deposit paid'"
            ." ELSE 'Partially paid' END",
    ];

    private function money(string $kind, array $sources): ?array
    {
        if ($sources === []) {
            return null;
        }

        $row = $this->rows($kind, $sources)
            ->selectRaw('SUM(CASE WHEN invoice_id IS NOT NULL THEN 1 ELSE 0 END) as invoices')
            ->selectRaw('COALESCE(SUM(CASE WHEN invoice_id IS NOT NULL THEN '.self::TOTAL.' ELSE 0 END), 0) as invoiced')
            ->selectRaw('COALESCE(SUM('.self::PAID.'), 0) as paid')
            ->selectRaw('COALESCE(SUM(CASE WHEN '.self::OWING.' THEN '.self::TOTAL.' - '.self::PAID.' ELSE 0 END), 0) as outstanding')
            ->selectRaw('SUM(CASE WHEN '.self::OWING.' THEN 1 ELSE 0 END) as owing')
            ->selectRaw("SUM(CASE WHEN state = 'completed' AND ".self::OWING.' THEN 1 ELSE 0 END) as completed_owing')
            ->selectRaw('SUM(CASE WHEN ('.self::FINANCIAL_CONDITIONS[ServiceFinancials::PARTIALLY_PAID].') OR ('.self::FINANCIAL_CONDITIONS[ServiceFinancials::DEPOSIT_PAID].') THEN 1 ELSE 0 END) as partially_paid')
            ->selectRaw('SUM(CASE WHEN '.self::FINANCIAL_CONDITIONS[ServiceFinancials::FULLY_PAID].' THEN 1 ELSE 0 END) as fully_paid')
            ->first();
        $format = fn ($minor): string => PaymentAllocationService::formatMinorUnits((int) round((float) $minor));

        return [
            'currency' => 'GHS',
            'invoices' => (int) $row->invoices,
            'invoiced' => $format($row->invoiced),
            'paid' => $format($row->paid),
            'outstanding' => $format($row->outstanding),
            'owing' => (int) $row->owing,
            'completed_owing' => (int) $row->completed_owing,
            'partially_paid' => (int) $row->partially_paid,
            'fully_paid' => (int) $row->fully_paid,
        ];
    }

    /** @return array<int, string> */
    private function visible(User $user, string $kind): array
    {
        return array_values(array_filter(ServiceAccess::sources($kind), fn (string $source) => ServiceAccess::canView($user, $source)));
    }

    private function present(object $row, User $user): array
    {
        $minor = fn ($amount): int => (int) round((float) $amount * 100);
        $money = ServiceAccess::canViewMoney($user, $row->source);

        return [
            'id' => (int) $row->record_id,
            'source' => $row->source,
            'reference' => $row->reference,
            'customer' => $row->customer,
            'contact_phone' => $row->contact_phone,
            'detail' => $row->detail,
            'party_size' => $row->party_size === null ? null : (int) $row->party_size,
            'fulfilment' => $row->fulfilment,
            'scheduled_on' => $row->scheduled_on ? substr((string) $row->scheduled_on, 0, 10) : null,
            'scheduled_time' => $row->scheduled_time ? substr((string) $row->scheduled_time, 0, 5) : null,
            'status' => $row->status,
            'state' => $row->state,
            'path' => self::PATHS[$row->source].$row->record_id,
            'invoice' => $money && $row->invoice_id ? ['id' => (int) $row->invoice_id, 'number' => $row->invoice_number] : null,
            'financials' => $money
                ? ServiceFinancials::block('GHS', $minor($row->total), $minor($row->paid), $minor($row->deposit), $row->state === 'completed', $minor($row->refunded))
                : null,
        ];
    }

    /** @param  array<int, string>  $sources */
    private function rows(?string $kind, array $sources): Builder
    {
        $union = null;
        foreach ($sources as $source) {
            $part = match ($source) {
                'reservation' => $this->reservations($kind),
                'catering' => $this->catering(),
                'corporate' => $this->mealOrders('corporate', 'corporate_meal_orders', 'corporate_meal_order_days', 'corporate_meal_order_id'),
                'school' => $this->mealOrders('school', 'school_meal_orders', 'school_meal_order_days', 'school_meal_order_id'),
            };
            $union = $union ? $union->unionAll($part) : $part;
        }

        return DB::query()->fromSub($union, 'services');
    }

    private function reservations(?string $kind): Builder
    {
        $latest = DB::table('commercial_documents as cd')
            ->selectRaw('MAX(cd.id)')
            ->whereColumn('cd.reservation_id', 'r.id')
            ->where('cd.document_type', CommercialDocument::TYPE_INVOICE)
            ->where('cd.status', CommercialDocument::STATUS_ISSUED)
            ->whereNull('cd.voided_at');
        // An estimate on an unreviewed request is not money owed yet.
        $agreed = "('".implode("', '", [Reservation::STATUS_AWAITING_PAYMENT, Reservation::STATUS_CONFIRMED, Reservation::STATUS_COMPLETED])."')";

        return DB::table('reservations as r')
            ->leftJoin('commercial_documents as inv', 'inv.id', '=', DB::raw('('.$latest->toRawSql().')'))
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('organisations as o', 'o.id', '=', 'r.organisation_id')
            ->leftJoin('reservation_categories as rc', 'rc.id', '=', 'r.reservation_category_id')
            ->when($kind === ServiceAccess::BOOKINGS, fn (Builder $query) => $query->where('r.resource_mode', Reservation::MODE_VENUE))
            ->when($kind === ServiceAccess::RESERVATIONS, fn (Builder $query) => $query->where('r.resource_mode', '<>', Reservation::MODE_VENUE))
            ->selectRaw("'reservation' as source, r.id as record_id, r.reference as reference")
            ->selectRaw('COALESCE(o.name, c.name, r.contact_name) as customer, r.contact_phone as contact_phone')
            ->selectRaw('rc.name as detail, r.party_size as party_size, NULL as fulfilment')
            ->selectRaw('DATE(r.starts_at) as scheduled_on, SUBSTR(r.starts_at, 12, 5) as scheduled_time')
            ->selectRaw("r.status as status, CASE WHEN r.status = 'completed' THEN 'completed' WHEN r.status = 'confirmed' THEN 'confirmed' WHEN r.status IN ('declined', 'cancelled', 'expired') THEN 'closed' ELSE 'pending' END as state")
            ->selectRaw('inv.id as invoice_id, inv.document_number as invoice_number')
            ->selectRaw("CASE WHEN inv.id IS NOT NULL OR r.status IN $agreed THEN 1 ELSE 0 END as billed")
            ->selectRaw('COALESCE(inv.total, r.price_total, 0) as total')
            ->selectRaw('CASE WHEN inv.id IS NOT NULL THEN '.$this->settled('inv.id').' ELSE COALESCE(r.amount_paid, 0) END as paid')
            ->selectRaw('COALESCE(CASE WHEN inv.id IS NOT NULL THEN inv.minimum_payment_amount ELSE r.deposit_required END, 0) as deposit')
            ->selectRaw($this->refunded('pt.reservation_id = r.id').' as refunded');
    }

    private function catering(): Builder
    {
        return DB::table('catering_requests as r')
            ->leftJoin('commercial_documents as inv', fn ($join) => $join->on('inv.id', '=', 'r.invoice_id')
                ->where('inv.status', CommercialDocument::STATUS_ISSUED)->whereNull('inv.voided_at'))
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('organisations as o', 'o.id', '=', 'r.organisation_id')
            ->selectRaw("'catering' as source, r.id as record_id, r.reference as reference")
            ->selectRaw('COALESCE(o.name, c.name, r.contact_name) as customer, r.contact_phone as contact_phone')
            ->selectRaw("COALESCE(r.event_name, CASE WHEN r.request_type = '".CateringRequest::TYPE_BULK."' THEN 'Bulk order' ELSE 'Event catering' END) as detail, r.guest_count as party_size, r.fulfilment_method as fulfilment")
            ->selectRaw('DATE(r.event_date) as scheduled_on, r.service_time as scheduled_time')
            ->selectRaw("r.status as status, CASE WHEN r.status = 'completed' THEN 'completed' WHEN r.status IN ('confirmed', 'in_progress') THEN 'confirmed' WHEN r.status IN ('declined', 'cancelled') THEN 'closed' ELSE 'pending' END as state")
            ->selectRaw($this->invoiceColumns("COALESCE((SELECT ps.amount FROM commercial_document_payment_schedules ps WHERE ps.commercial_document_id = inv.id AND ps.kind = 'deposit' ORDER BY ps.position, ps.id LIMIT 1), inv.minimum_payment_amount, 0)"));
    }

    private function mealOrders(string $source, string $table, string $days, string $foreignKey): Builder
    {
        // A school order is fulfilled day by day; any meal order is finished
        // once its production order is.
        $finished = "ord.status = 'completed'";
        if ($source === 'school') {
            $finished .= " OR (EXISTS (SELECT 1 FROM $days d WHERE d.$foreignKey = r.id) AND NOT EXISTS (SELECT 1 FROM $days d WHERE d.$foreignKey = r.id AND d.status <> 'completed'))";
        }

        return DB::table("$table as r")
            ->leftJoin('commercial_documents as inv', fn ($join) => $join->on('inv.id', '=', 'r.invoice_id')
                ->where('inv.status', CommercialDocument::STATUS_ISSUED)->whereNull('inv.voided_at'))
            ->leftJoin('organisations as o', 'o.id', '=', 'r.organisation_id')
            ->leftJoin('orders as ord', 'ord.id', '=', 'r.order_id')
            ->selectRaw("'$source' as source, r.id as record_id, r.reference as reference")
            ->selectRaw('COALESCE(o.name, r.contact_name) as customer, r.contact_phone as contact_phone')
            ->selectRaw("'".ucfirst($source)." meals' as detail, NULL as party_size, (SELECT MIN(d.fulfilment_method) FROM $days d WHERE d.$foreignKey = r.id) as fulfilment")
            ->selectRaw("(SELECT DATE(MIN(d.service_date)) FROM $days d WHERE d.$foreignKey = r.id) as scheduled_on, NULL as scheduled_time")
            ->selectRaw("r.status as status, CASE WHEN r.status IN ('rejected', 'cancelled') OR ord.status = 'cancelled' THEN 'closed' WHEN r.status = 'pending_approval' THEN 'pending' WHEN $finished THEN 'completed' ELSE 'confirmed' END as state")
            ->selectRaw($this->invoiceColumns('COALESCE(inv.minimum_payment_amount, 0)'));
    }

    private function invoiceColumns(string $deposit): string
    {
        return 'inv.id as invoice_id, inv.document_number as invoice_number, CASE WHEN inv.id IS NOT NULL THEN 1 ELSE 0 END as billed, '
            .'COALESCE(inv.total, 0) as total, '.$this->settled('inv.id')." as paid, $deposit as deposit, "
            .$this->refunded('pt.commercial_document_id = inv.id').' as refunded';
    }

    /** Active allocations plus applied credit: the ledger's settled amount. */
    private function settled(string $invoice): string
    {
        return "(COALESCE((SELECT SUM(pa.amount) FROM payment_allocations pa LEFT JOIN payment_allocation_reversals pr ON pr.payment_allocation_id = pa.id WHERE pa.commercial_document_id = $invoice AND pr.id IS NULL), 0)"
            ." + COALESCE((SELECT SUM(ce.amount) FROM customer_credit_ledger_entries ce WHERE ce.commercial_document_id = $invoice AND ce.entry_type = '".CustomerCreditLedgerEntry::TYPE_APPLICATION."'), 0))";
    }

    private function refunded(string $payment): string
    {
        return "COALESCE((SELECT SUM(rf.amount) FROM refund_requests rf JOIN payment_transactions pt ON pt.id = rf.payment_transaction_id WHERE $payment AND rf.status = '".RefundRequest::STATUS_CONFIRMED."'), 0)";
    }
}
