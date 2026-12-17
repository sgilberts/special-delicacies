<?php

namespace App\Console\Commands;

use App\Models\AccountLoginEvent;
use App\Models\AccountLoginSession;
use App\Models\AccountSecurityConfirmation;
use Illuminate\Console\Command;

/**
 * Apply the documented login-security retention policy.
 *
 * - Detailed login events older than the retention period are deleted, except
 *   those still referenced by an open or acknowledged security alert, which are
 *   kept as incident evidence.
 * - Raw IP addresses older than the shorter raw-IP period are cleared from both
 *   login events and sessions. The country, region and city needed for the
 *   account's own history stay.
 * - Used or expired confirmation tokens are deleted after their own window.
 *
 * The policy and its defaults are documented in
 * docs/LOGIN-DEVICES-AND-SESSION-MANAGEMENT-DESIGN.md.
 */
class PruneLoginSecurityData extends Command
{
    protected $signature = 'security:prune-login-data';

    protected $description = 'Apply the login-security data retention policy (login events, raw IP addresses, confirmation tokens).';

    public function handle(): int
    {
        $eventDays = max(1, (int) config('login-security.retention.login_event_days', 365));
        $ipDays = max(1, (int) config('login-security.retention.raw_ip_days', 90));
        $confirmationDays = max(1, (int) config('login-security.retention.confirmation_days', 30));

        $eventCutoff = now()->subDays($eventDays);
        $ipCutoff = now()->subDays($ipDays);
        $confirmationCutoff = now()->subDays($confirmationDays);

        $deletedEvents = AccountLoginEvent::query()
            ->where('occurred_at', '<', $eventCutoff)
            ->whereDoesntHave('alerts', function ($query): void {
                $query->whereIn('status', ['open', 'acknowledged']);
            })
            ->delete();

        $maskedEvents = AccountLoginEvent::query()
            ->whereNotNull('ip_address')
            ->where('occurred_at', '<', $ipCutoff)
            ->update(['ip_address' => null]);

        $maskedSessions = AccountLoginSession::query()
            ->whereNotNull('ip_address')
            ->where('authenticated_at', '<', $ipCutoff)
            ->update(['ip_address' => null]);

        $deletedConfirmations = AccountSecurityConfirmation::query()
            ->where('expires_at', '<', $confirmationCutoff)
            ->delete();

        $this->info(sprintf(
            'Login-security retention applied: %d login event(s) deleted, %d event IP(s) cleared, %d session IP(s) cleared, %d confirmation token(s) deleted.',
            $deletedEvents,
            $maskedEvents,
            $maskedSessions,
            $deletedConfirmations,
        ));

        return self::SUCCESS;
    }
}
