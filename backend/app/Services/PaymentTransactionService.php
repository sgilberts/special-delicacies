<?php

namespace App\Services;

use App\Events\FinancialPaymentUpdated;
use App\Events\OrderPaymentStatusUpdated;
use App\Events\OrderTrackingUpdated;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PaymentTransactionService
{
    public function recordPending(Order $order): PaymentTransaction
    {
        $reference = $order->payment_reference ?: 'CASH-'.$order->order_number;
        return PaymentTransaction::firstOrCreate(
            ['transaction_reference' => $reference],
            [
                'order_id' => $order->id,
                'provider' => $order->paymentGateway?->provider,
                'payment_method' => $order->payment_method,
                'amount' => $order->total,
                'currency' => 'GHS',
                'status' => 'pending',
                'provider_reference' => $order->payment_reference,
                'reporting_date' => $order->created_at?->toDateString() ?? now()->toDateString(),
            ]
        );
    }

    public function recordGatewaySuccess(Order $order, ?string $providerReference = null): PaymentTransaction
    {
        [$transaction, $changed, $held] = DB::transaction(function () use ($order, $providerReference) {
            $order = Order::query()->with('paymentGateway')->lockForUpdate()->findOrFail($order->id);
            $reference = $order->payment_reference;
            $transaction = PaymentTransaction::query()->where('transaction_reference', $reference)->lockForUpdate()->first();
            if ($transaction && (int) $transaction->order_id !== (int) $order->id) {
                throw new \DomainException('The payment transaction is associated with a different order.');
            }
            if ($transaction && ($transaction->currency !== 'GHS' || (int) round((float) $transaction->amount * 100) !== (int) round((float) $order->total * 100))) {
                throw new \DomainException('The payment transaction amount or currency does not match the order.');
            }
            if (! $transaction) {
                $transaction = PaymentTransaction::create([
                    'order_id' => $order->id,
                    'transaction_reference' => $reference,
                    'provider' => $order->paymentGateway?->provider,
                    'payment_method' => 'gateway',
                    'amount' => $order->total,
                    'currency' => 'GHS',
                    'status' => 'pending',
                    'reporting_date' => $order->created_at?->toDateString() ?? now()->toDateString(),
                ]);
            }
            $changed = false;
            // A charge that lands after the order was cancelled is real money, so
            // it is recorded, but it is never applied: it stays on the receipt for
            // staff to refund or credit, and the order keeps its own payment state.
            $held = ! $order->acceptsPayment();
            // A replayed success must not undo a later refund.
            if (! in_array($transaction->status, ['succeeded', 'refunded'], true)) {
                $transaction->forceFill([
                    'status' => 'succeeded',
                    'provider_reference' => $providerReference ?: $reference,
                    'verified_at' => now(),
                    'received_at' => now(),
                    'reporting_date' => now()->toDateString(),
                ])->save();
                $changed = true;
            }
            // Repair legacy/inconsistent rows even when the transaction was already
            // successful. This is the source of the reported Pending-after-payment bug.
            if (! $held && $order->payment_status !== Order::PAYMENT_STATUS_PAID) {
                $order->forceFill(['payment_status' => Order::PAYMENT_STATUS_PAID])->save();
                $changed = true;
            }
            if (! $held
                && $order->order_type === Order::TYPE_DELIVERY
                && $order->delivery_fee_payment_method === 'online'
                && (int) round((float) $order->delivery_fee * 100) > 0
                && $order->delivery_fee_payment_status !== Order::DELIVERY_FEE_PAID) {
                $order->forceFill(['delivery_fee_payment_status' => Order::DELIVERY_FEE_PAID])->save();
                $changed = true;
            }
            return [$transaction->fresh(), $changed, $held];
        });

        if ($changed) {
            $freshOrder = $transaction->order()->firstOrFail();
            rescue(fn () => event(new FinancialPaymentUpdated($transaction)));
            event(new OrderTrackingUpdated($freshOrder));
            rescue(fn () => event(new OrderPaymentStatusUpdated($freshOrder)));

            // Phase 18: confirm the received payment to the customer. A delivery
            // problem never rolls back or blocks the recorded payment.
            app(LifecycleNotifier::class)->paymentReceived($transaction, $held);
            if ($held) {
                // The order was called off, so finance must return the money.
                rescue(fn () => app(LifecycleNotifier::class)->paymentHeldForRefund($transaction));
            }

            // Phase 20: award loyalty points for the verified receipt. Idempotent
            // per receipt and never allowed to affect the recorded payment.
            app(\App\Services\Loyalty\LoyaltyEarningService::class)->awardForReceiptSafely($transaction);
        }
        return $transaction;
    }

    public function recordGatewayStatus(Order $order, string $status, ?string $providerReference = null): ?PaymentTransaction
    {
        if (! in_array($status, ['failed', 'cancelled'], true)) return null;
        [$transaction, $changed] = DB::transaction(function () use ($order, $status, $providerReference) {
            $order = Order::query()->with('paymentGateway')->lockForUpdate()->findOrFail($order->id);
            $transaction = PaymentTransaction::query()->where('transaction_reference', $order->payment_reference)->lockForUpdate()->first();
            if ($transaction && (int) $transaction->order_id !== (int) $order->id) {
                throw new \DomainException('The payment transaction is associated with a different order.');
            }
            if ($transaction?->status === 'refunded') return [$transaction, false];
            if ($transaction?->status === 'succeeded') {
                $changed = false;
                if ($order->acceptsPayment() && $order->payment_status !== Order::PAYMENT_STATUS_PAID) {
                    $order->forceFill(['payment_status' => Order::PAYMENT_STATUS_PAID])->save();
                    $changed = true;
                }
                return [$transaction->fresh(), $changed];
            }
            if (! $transaction && $order->payment_status === Order::PAYMENT_STATUS_PAID) return [null, false];
            $changed = false;
            if (! $transaction) {
                $transaction = PaymentTransaction::create([
                    'order_id' => $order->id,
                    'transaction_reference' => $order->payment_reference,
                    'provider' => $order->paymentGateway?->provider,
                    'payment_method' => 'gateway',
                    'amount' => $order->total,
                    'currency' => 'GHS',
                    'status' => $status,
                    'provider_reference' => $providerReference,
                    'verified_at' => now(),
                    'reporting_date' => now()->toDateString(),
                ]);
                $changed = true;
            } elseif ($transaction->status !== $status) {
                $changed = true;
                $transaction->forceFill([
                    'status' => $status,
                    'provider_reference' => $providerReference ?: $transaction->provider_reference,
                    'verified_at' => now(),
                    'reporting_date' => now()->toDateString(),
                ])->save();
            }
            return [$transaction->fresh(), $changed];
        });
        if ($transaction && $changed) {
            $freshOrder = $transaction->order()->firstOrFail();
            rescue(fn () => event(new FinancialPaymentUpdated($transaction)));
            event(new OrderTrackingUpdated($freshOrder));
            rescue(fn () => event(new OrderPaymentStatusUpdated($freshOrder)));
        }
        return $transaction;
    }

    /**
     * Write the cash receipt for an order. The caller holds the order's row lock
     * and commits it together with the order's paid state.
     */
    public function writeCashReceipt(Order $lockedOrder, User $user): PaymentTransaction
    {
        $reference = 'CASH-'.$lockedOrder->order_number;
        $transaction = PaymentTransaction::query()->where('order_id', $lockedOrder->id)->lockForUpdate()->first();
        if ($transaction?->status === 'succeeded') return $transaction;

        $transaction ??= PaymentTransaction::firstOrCreate(
            ['transaction_reference' => $reference],
            [
                'order_id' => $lockedOrder->id,
                'payment_method' => 'cash',
                'amount' => $lockedOrder->total,
                'currency' => 'GHS',
                'status' => 'pending',
                'reporting_date' => $lockedOrder->created_at?->toDateString() ?? now()->toDateString(),
            ]
        );
        $transaction->forceFill([
            'status' => 'succeeded',
            'verified_at' => now(),
            'received_at' => now(),
            'reporting_date' => now()->toDateString(),
            'confirmed_by' => $user->id,
        ])->save();

        return $transaction->fresh();
    }

    /** Record and publish a cash receipt for an order in one step. */
    public function confirmCash(Order $order, User $user): PaymentTransaction
    {
        $transaction = DB::transaction(function () use ($order, $user): PaymentTransaction {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $transaction = $this->writeCashReceipt($lockedOrder, $user);
            $lockedOrder->forceFill(['payment_status' => Order::PAYMENT_STATUS_PAID])->save();

            return $transaction;
        });
        $this->announceCashReceipt($transaction);

        return $transaction;
    }

    /** Publish a committed cash receipt. */
    public function announceCashReceipt(PaymentTransaction $transaction): void
    {
        rescue(fn () => event(new FinancialPaymentUpdated($transaction)));
        event(new OrderTrackingUpdated($transaction->order()->firstOrFail()));

        // Phase 18: a cash confirmation is a received payment too.
        app(LifecycleNotifier::class)->paymentReceived($transaction);

        // Phase 20: a confirmed cash receipt earns points on the same terms as a
        // gateway receipt.
        app(\App\Services\Loyalty\LoyaltyEarningService::class)->awardForReceiptSafely($transaction);
    }

    public function confirmDeliveryFeeCash(Order $order, User $user): PaymentTransaction
    {
        $transaction = DB::transaction(function () use ($order, $user) {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($lockedOrder->order_type !== Order::TYPE_DELIVERY
                || $lockedOrder->delivery_fee_payment_method !== 'cash_on_delivery'
                || $lockedOrder->payment_status !== Order::PAYMENT_STATUS_PAID
                || $lockedOrder->status !== Order::STATUS_DELIVERED) {
                throw new \DomainException('The food must be paid online and the delivery must be marked delivered before confirming its cash delivery fee.');
            }

            $reference = 'DELIVERY-FEE-CASH-'.$lockedOrder->order_number;
            $transaction = PaymentTransaction::query()->where('transaction_reference', $reference)->lockForUpdate()->first();
            if ($transaction?->status === 'succeeded') return $transaction;

            $transaction ??= PaymentTransaction::create([
                'order_id' => $lockedOrder->id,
                'transaction_reference' => $reference,
                'payment_method' => 'cash',
                'amount' => $lockedOrder->delivery_fee,
                'currency' => 'GHS',
                'status' => 'pending',
                'reporting_date' => now()->toDateString(),
            ]);
            $transaction->forceFill([
                'status' => 'succeeded',
                'verified_at' => now(),
                'received_at' => now(),
                'reporting_date' => now()->toDateString(),
                'confirmed_by' => $user->id,
            ])->save();
            $lockedOrder->forceFill([
                'delivery_fee_payment_status' => Order::DELIVERY_FEE_PAID,
                'delivery_fee_confirmed_at' => now(),
                'delivery_fee_confirmed_by' => $user->id,
            ])->save();

            return $transaction->fresh();
        });

        rescue(fn () => event(new FinancialPaymentUpdated($transaction)));
        event(new OrderTrackingUpdated($transaction->order()->firstOrFail()));

        // Phase 18: a cash confirmation is a received payment too.
        app(LifecycleNotifier::class)->paymentReceived($transaction);

        // Phase 20: the delivery fee itself is not eligible spend, so this
        // receipt earns nothing (L1 default); the call is harmless and keeps the
        // earning rule in one place.
        app(\App\Services\Loyalty\LoyaltyEarningService::class)->awardForReceiptSafely($transaction);

        return $transaction;
    }

    public function cancelPending(Order $order): void
    {
        // Under the same locks as a provider callback, so a charge that has just
        // succeeded is never overwritten as cancelled.
        $transaction = DB::transaction(function () use ($order) {
            Order::query()->whereKey($order->id)->lockForUpdate()->value('id');
            $transaction = PaymentTransaction::query()->where('order_id', $order->id)->where('status', 'pending')->lockForUpdate()->first();
            $transaction?->forceFill(['status' => 'cancelled', 'verified_at' => now(), 'reporting_date' => now()->toDateString()])->save();

            return $transaction;
        }, 3);
        if (! $transaction) return;
        rescue(fn () => event(new FinancialPaymentUpdated($transaction->fresh())));
    }
}
