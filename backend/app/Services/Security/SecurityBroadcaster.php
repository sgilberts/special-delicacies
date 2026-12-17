<?php

namespace App\Services\Security;

use App\Events\AccountSecurityUpdated;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Single entry point for "this account's login security changed" signals.
 *
 * The announcement is queued for after the surrounding transaction commits, and
 * a broadcast failure is reported rather than allowed to break the security
 * action it describes. Customers and staff are told on separate private
 * channels so a customer record is never announced on a staff channel.
 */
class SecurityBroadcaster
{
    public const DEVICES = 'devices';

    public const SESSIONS = 'sessions';

    public const LOGIN_EVENTS = 'login_events';

    public const ALERTS = 'alerts';

    public function updated(Model $account, string $resource, ?int $recordId = null): void
    {
        $accountId = (int) $account->getKey();
        if ($accountId <= 0) {
            return;
        }

        $audience = $account instanceof Customer ? 'customer' : 'staff';

        DB::afterCommit(function () use ($audience, $accountId, $resource, $recordId): void {
            try {
                event(new AccountSecurityUpdated($audience, $accountId, $resource, $recordId));
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
