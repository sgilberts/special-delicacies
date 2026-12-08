<?php

namespace App\Services;

use App\Events\CustomerAccountUpdated;
use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Single entry point for "this customer's account changed" real-time signals.
 *
 * Callers name the dataset that changed; the client refreshes just that dataset
 * from its authenticated API instead of re-reading the whole account. The
 * announcement is queued for after the surrounding transaction commits, and a
 * broadcast failure is reported rather than allowed to break the business
 * transaction it describes.
 */
class CustomerAccountBroadcaster
{
    public const PROFILE = 'profile';
    public const ADDRESSES = 'addresses';
    public const ORDERS = 'orders';
    public const RESERVATIONS = 'reservations';
    public const QUOTATIONS = 'quotations';
    public const INVOICES = 'invoices';
    public const PAYMENTS = 'payments';
    public const DEPOSITS = 'deposits';
    public const CREDIT = 'credit';
    public const CATERING = 'catering';
    public const LOYALTY = 'loyalty';
    public const NOTIFICATIONS = 'notifications';

    public function updated(Customer|int|null $customer, string $resource, ?int $recordId = null): void
    {
        $customerId = $customer instanceof Customer ? (int) $customer->getKey() : (int) ($customer ?? 0);
        if ($customerId <= 0) {
            return;
        }

        DB::afterCommit(function () use ($customerId, $resource, $recordId): void {
            try {
                event(new CustomerAccountUpdated($customerId, $resource, $recordId));
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
