<?php

namespace App\Services\Loyalty;

use App\Models\LoyaltyLedgerEntry;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Services\PaymentAllocationService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Loyalty earning (decisions L1–L4).
 *
 * Awarding is driven by a verified receipt — the moment money actually arrived —
 * never by an order being placed, an invoice being issued or a total being
 * assumed. Every rule is resolved here rather than in the caller:
 *
 *  - only a `succeeded` receipt with a `verified_at` timestamp is eligible;
 *  - only a receipt attached to an order is in scope (L1 default: restaurant
 *    orders only), and only when the order is attributable to a signed-in
 *    customer (L11: no guest or phone-matched earning);
 *  - the eligible amount excludes the delivery fee (L1 default) and is computed
 *    in integer minor units — no floating-point arithmetic touches money;
 *  - the rate comes from the programme settings, never from the request;
 *  - `earn:payment_transaction:{id}` makes a replayed payment callback a no-op.
 *
 * A loyalty failure must never block or roll back a recorded payment, so callers
 * invoke this inside a try/catch and the failure is logged.
 */
class LoyaltyEarningService
{
    public function __construct(
        private readonly LoyaltySettingsService $settings,
        private readonly LoyaltyLedgerService $ledger,
    ) {}

    public function awardForReceipt(PaymentTransaction $transaction): ?LoyaltyLedgerEntry
    {
        if (! $this->settings->awardingEnabled()) {
            return null;
        }

        if ($transaction->status !== 'succeeded' || $transaction->verified_at === null) {
            return null;
        }

        if ($transaction->order_id === null) {
            // Catering, reservations, corporate and school receipts have no
            // approved qualifying record yet (L1 unresolved).
            return null;
        }

        $order = Order::query()->find($transaction->order_id);

        if (! $order) {
            return null;
        }

        if ($order->status === Order::STATUS_CANCELLED) {
            return null;
        }

        if (config('loyalty.earning.require_authenticated_customer', true) && $order->customer_id === null) {
            return null;
        }

        $settings = $this->settings->current();

        if ($order->customer_id === null) {
            return null;
        }

        $receiptMinor = $this->toMinorUnits((string) $transaction->amount);
        $deliveryMinor = (bool) $settings->include_delivery_fee ? 0 : $this->toMinorUnits((string) $order->delivery_fee);
        $eligibleMinor = $receiptMinor - $deliveryMinor;

        if ($eligibleMinor <= 0) {
            return null;
        }

        if ($settings->minimum_qualifying_amount !== null
            && $eligibleMinor < $this->toMinorUnits((string) $settings->minimum_qualifying_amount)) {
            return null;
        }

        $rateMicro = $this->rateToMicro((string) $settings->points_per_unit);
        $points = intdiv($eligibleMinor * $rateMicro, 1_000_000);

        if ($settings->maximum_points_per_source !== null) {
            $points = min($points, (int) $settings->maximum_points_per_source);
        }

        if ($points <= 0) {
            return null;
        }

        $key = $this->idempotencyKey($transaction);

        if ($this->ledger->entryFor($key) !== null) {
            return $this->ledger->entryFor($key);
        }

        try {
            return DB::transaction(function () use ($transaction, $order, $settings, $eligibleMinor, $points, $rateMicro, $key): ?LoyaltyLedgerEntry {
                $customer = $order->customer()->first();
                if (! $customer) {
                    return null;
                }

                $account = $this->ledger->accountFor($customer, lock: true);

                $existing = $this->ledger->entryFor($key);
                if ($existing !== null) {
                    return $existing;
                }

                return $this->ledger->append($account, LoyaltyLedgerEntry::TYPE_EARN, $points, [
                    'source_type' => LoyaltyLedgerEntry::SOURCE_PAYMENT_TRANSACTION,
                    'source_id' => $transaction->id,
                    'idempotency_key' => $key,
                    'eligible_amount' => number_format($eligibleMinor / 100, 2, '.', ''),
                    'currency' => $transaction->currency ?: $settings->currency,
                    'earning_rate' => (string) $settings->points_per_unit,
                    'calculation' => [
                        'basis' => $settings->earning_basis,
                        'receipt_reference' => $transaction->transaction_reference,
                        'order_number' => $order->order_number,
                        'receipt_minor' => $this->toMinorUnits((string) $transaction->amount),
                        'delivery_fee_minor' => (bool) $settings->include_delivery_fee ? 0 : $this->toMinorUnits((string) $order->delivery_fee),
                        'eligible_minor' => $eligibleMinor,
                        'rate_micro' => $rateMicro,
                        'rounding' => $settings->rounding_mode,
                    ],
                    'reason' => 'Points earned on verified receipt '.$transaction->transaction_reference.'.',
                ]);
            });
        } catch (QueryException $exception) {
            // A concurrent award for the same receipt lost the unique-key race;
            // the other request's entry is the authoritative one.
            Log::info('Loyalty award skipped because it already exists.', ['receipt' => $transaction->id]);

            return $this->ledger->entryFor($key);
        }
    }

    /**
     * Award for a receipt without ever failing the financial operation that
     * triggered it.
     */
    public function awardForReceiptSafely(PaymentTransaction $transaction): void
    {
        try {
            $this->awardForReceipt($transaction);
        } catch (\Throwable $exception) {
            Log::warning('Loyalty award failed; the payment record is unaffected.', [
                'receipt' => $transaction->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function idempotencyKey(PaymentTransaction $transaction): string
    {
        return 'earn:'.LoyaltyLedgerEntry::SOURCE_PAYMENT_TRANSACTION.':'.$transaction->id;
    }

    /**
     * Money is parsed from its decimal string into integer minor units, using
     * the application's existing convention — never floating-point arithmetic.
     */
    public function toMinorUnits(string $amount): int
    {
        return PaymentAllocationService::toMinorUnits($amount);
    }

    /** Points-per-unit as an integer in ten-thousandths (10.0000 → 100000). */
    private function rateToMicro(string $rate): int
    {
        if (! preg_match('/^(\d{1,9})(?:\.(\d{1,4}))?$/', trim($rate), $parts)) {
            throw new \DomainException('The loyalty earning rate is not a valid decimal value.');
        }

        return ((int) $parts[1] * 10000) + (int) str_pad($parts[2] ?? '', 4, '0');
    }
}
