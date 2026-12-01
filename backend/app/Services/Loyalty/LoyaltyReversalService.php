<?php

namespace App\Services\Loyalty;

use App\Models\LoyaltyLedgerEntry;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Loyalty reversal (decision L5 — unresolved; the restrictive default is applied).
 *
 * A confirmed refund reverses the points that receipt earned, proportionally for
 * a partial refund and floored to whole points, as a *new* `reverse` entry. The
 * original award is never edited or deleted, and a balance never goes below zero:
 * any shortfall is recorded on the entry rather than creating a negative balance.
 *
 * The operation is idempotent per refund request and recomputes the target from
 * the cumulative confirmed refunds on the receipt, so a second confirmation or a
 * retried callback cannot double-reverse.
 */
class LoyaltyReversalService
{
    public function __construct(
        private readonly LoyaltySettingsService $settings,
        private readonly LoyaltyLedgerService $ledger,
        private readonly LoyaltyEarningService $earning,
    ) {}

    public function reverseForRefund(RefundRequest $refund): ?LoyaltyLedgerEntry
    {
        if (! config('loyalty.reversal.enabled', true)) {
            return null;
        }

        if ($refund->status !== RefundRequest::STATUS_CONFIRMED || $refund->payment_transaction_id === null) {
            return null;
        }

        if (! $this->settings->awardingEnabled()) {
            return null;
        }

        $key = 'reverse:refund_request:'.$refund->id;

        if ($this->ledger->entryFor($key) !== null) {
            return $this->ledger->entryFor($key);
        }

        $award = LoyaltyLedgerEntry::query()
            ->where('source_type', LoyaltyLedgerEntry::SOURCE_PAYMENT_TRANSACTION)
            ->where('source_id', $refund->payment_transaction_id)
            ->where('entry_type', LoyaltyLedgerEntry::TYPE_EARN)
            ->first();

        if (! $award) {
            // Nothing was awarded for this receipt, so there is nothing to reverse.
            return null;
        }

        $payment = PaymentTransaction::query()->find($refund->payment_transaction_id);
        if (! $payment) {
            return null;
        }

        $receiptMinor = $this->earning->toMinorUnits((string) $payment->amount);
        if ($receiptMinor <= 0) {
            return null;
        }

        $refundedMinor = (int) RefundRequest::query()
            ->where('payment_transaction_id', $refund->payment_transaction_id)
            ->where('status', RefundRequest::STATUS_CONFIRMED)
            ->get()
            ->sum(fn (RefundRequest $confirmed) => $this->earning->toMinorUnits((string) $confirmed->amount));

        $targetReversed = (int) min(
            (int) $award->points,
            intdiv((int) $award->points * $refundedMinor, $receiptMinor),
        );

        $alreadyReversed = (int) LoyaltyLedgerEntry::query()
            ->where('source_type', LoyaltyLedgerEntry::SOURCE_PAYMENT_TRANSACTION)
            ->where('source_id', $refund->payment_transaction_id)
            ->where('entry_type', LoyaltyLedgerEntry::TYPE_REVERSE)
            ->get()
            ->sum(fn (LoyaltyLedgerEntry $entry) => abs((int) $entry->points));

        $delta = $targetReversed - $alreadyReversed;

        if ($delta <= 0) {
            return null;
        }

        return DB::transaction(function () use ($refund, $award, $delta, $key, $receiptMinor, $refundedMinor, $alreadyReversed): ?LoyaltyLedgerEntry {
            $account = $this->ledger->accountFor($award->account->customer, lock: true);

            $existing = $this->ledger->entryFor($key);
            if ($existing !== null) {
                return $existing;
            }

            $available = (int) $account->points_balance;
            $reversed = min($delta, $available);
            $shortfall = $delta - $reversed;

            if ($reversed <= 0) {
                Log::info('Loyalty reversal deferred because the balance is empty.', ['refund' => $refund->id]);

                return null;
            }

            return $this->ledger->append($account, LoyaltyLedgerEntry::TYPE_REVERSE, -$reversed, [
                'source_type' => LoyaltyLedgerEntry::SOURCE_PAYMENT_TRANSACTION,
                'source_id' => $refund->payment_transaction_id,
                'idempotency_key' => $key,
                'currency' => $award->currency,
                'earning_rate' => $award->earning_rate,
                'calculation' => [
                    'basis' => 'confirmed_refund',
                    'refund_request_id' => $refund->id,
                    'refund_reference' => $refund->refund_reference,
                    'award_entry_id' => $award->id,
                    'award_points' => (int) $award->points,
                    'receipt_minor' => $receiptMinor,
                    'cumulative_refunded_minor' => $refundedMinor,
                    'target_reversed_points' => $delta + $alreadyReversed,
                    'shortfall_points' => $shortfall,
                ],
                'reason' => 'Points reversed for confirmed refund '.$refund->refund_reference.'.',
            ]);
        });
    }

    /** Never let a reversal failure affect the confirmed refund. */
    public function reverseForRefundSafely(RefundRequest $refund): void
    {
        try {
            $this->reverseForRefund($refund);
        } catch (\Throwable $exception) {
            Log::warning('Loyalty reversal failed; the confirmed refund is unaffected.', [
                'refund' => $refund->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
