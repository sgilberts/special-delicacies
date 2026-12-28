<?php

namespace App\Services;

use App\Models\CateringRequest;
use App\Models\CommercialDocument;
use App\Models\CorporateMealOrder;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\Reservation;
use App\Models\SchoolMealOrder;
use Closure;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one order in which money rows are locked.
 *
 *   service record → its orders → payer → invoice → payment → refund request
 *
 * within a table, lowest id first. Cancelling a service locks the service
 * record first, so a payment and a cancellation always queue on that row and
 * whichever commits first decides the outcome.
 *
 * Every row is locked by primary key before the work reads anything. On MySQL
 * the first ordinary read fixes what the transaction can see, so balances read
 * inside the work are current, not a snapshot from before the locks.
 */
class FinancialLocks
{
    /** Deadlock retries. The work must have no outside effects until it commits. */
    private const ATTEMPTS = 3;

    /** Table => rows, in locking order. */
    private const ORDER = [
        'reservations', 'catering_requests', 'corporate_meal_orders', 'school_meal_orders', 'orders',
        'customers', 'organisations', 'commercial_documents', 'payment_transactions',
    ];

    /**
     * Run $work in a transaction holding everything the named records touch.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  array<int, int|null>  $invoices
     * @param  array<int, int|null>  $payments
     * @param  int|null  $reservation  also locks this reservation's invoices and deposits
     * @return T
     */
    public function run(Closure $work, array $invoices = [], array $payments = [], ?int $reservation = null): mixed
    {
        $rows = fn (): array => $this->rows($invoices, $payments, $reservation);

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $planned = $rows();
            $stale = false;
            $result = DB::transaction(function () use ($work, $rows, $planned, &$stale): mixed {
                $this->acquire($planned);
                // A linked record can appear between planning and locking.
                $stale = $rows() !== $planned;

                return $stale ? null : $work();
            }, self::ATTEMPTS);
            if (! $stale) {
                return $result;
            }
        }

        throw new DomainException('This record is being changed by someone else. Please try again.');
    }

    /** @param  array<string, array<int, int>>  $rows */
    private function acquire(array $rows): void
    {
        foreach (self::ORDER as $table) {
            foreach ($rows[$table] as $id) {
                // One primary-key lookup per row locks that row and nothing around it.
                DB::table($table)->where('id', $id)->lockForUpdate()->value('id');
            }
        }
    }

    /** @return array<string, array<int, int>> */
    private function rows(array $invoiceIds, array $paymentIds, ?int $reservationId): array
    {
        $payments = PaymentTransaction::query()->whereIn('id', array_filter($paymentIds))
            ->when($reservationId, fn ($query) => $query->orWhere(fn ($deposits) => $deposits
                ->where('reservation_id', $reservationId)->where('payment_purpose', ReservationPaymentService::PURPOSE)))
            ->get(['id', 'reservation_id', 'commercial_document_id', 'customer_id', 'organisation_id']);
        $invoices = CommercialDocument::query()->whereIn('id', [...array_filter($invoiceIds), ...$payments->pluck('commercial_document_id')->filter()])
            ->when($reservationId, fn ($query) => $query->orWhere('reservation_id', $reservationId))
            ->get(['id', 'reservation_id', 'catering_request_id', 'corporate_meal_order_id', 'school_meal_order_id', 'customer_id', 'organisation_id']);
        $reservations = Reservation::query()
            ->whereIn('id', [$reservationId, ...$payments->pluck('reservation_id'), ...$invoices->pluck('reservation_id')])
            ->get(['id', 'customer_id', 'organisation_id']);

        $documents = $invoices->pluck('id')->all();
        $services = [];
        foreach (self::bulkOrders() as $table => [$model, $column]) {
            $services[$table] = $documents === [] ? collect() : $model::query()
                ->whereIn('invoice_id', $documents)->orWhereIn('id', $invoices->pluck($column)->filter())
                ->get(['id', 'order_id']);
        }
        $orders = $documents === [] ? collect() : Order::query()->whereIn('commercial_document_id', $documents)
            ->orWhereIn('id', collect($services)->flatMap(fn (Collection $records) => $records->pluck('order_id'))->filter())
            ->pluck('id');

        // The payer is the organisation when there is one, otherwise the customer.
        $payers = $payments->concat($invoices)->concat($reservations);

        return array_map(fn (Collection $ids): array => $ids->filter()->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all(), [
            'reservations' => $reservations->pluck('id'),
            ...array_map(fn (Collection $records) => $records->pluck('id'), $services),
            'orders' => $orders,
            'customers' => $payers->whereNull('organisation_id')->pluck('customer_id'),
            'organisations' => $payers->pluck('organisation_id'),
            'commercial_documents' => $invoices->pluck('id'),
            'payment_transactions' => $payments->pluck('id'),
        ]);
    }

    /**
     * Kitchen bulk orders, and the invoice column that points back at each.
     *
     * @return array<string, array{0: class-string<CateringRequest|CorporateMealOrder|SchoolMealOrder>, 1: string}>
     */
    public static function bulkOrders(): array
    {
        return [
            'catering_requests' => [CateringRequest::class, 'catering_request_id'],
            'corporate_meal_orders' => [CorporateMealOrder::class, 'corporate_meal_order_id'],
            'school_meal_orders' => [SchoolMealOrder::class, 'school_meal_order_id'],
        ];
    }
}
