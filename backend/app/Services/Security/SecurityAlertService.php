<?php

namespace App\Services\Security;

use App\Models\AccountDevice;
use App\Models\AccountLoginEvent;
use App\Models\AccountSecurityAlert;
use Illuminate\Database\Eloquent\Model;

/**
 * Raise the account's own security alerts and the security team's queue entry.
 *
 * An alert is unique per login event and type, so a retried request or a queued
 * job can never create a duplicate row. An alert without a login event (a device
 * block, for example) is de-duplicated within the configured window.
 */
class SecurityAlertService
{
    public function __construct(private readonly SecurityBroadcaster $broadcaster) {}

    public function raise(
        Model $account,
        string $type,
        string $level,
        string $title,
        ?string $message = null,
        ?AccountLoginEvent $event = null,
        ?AccountDevice $device = null,
    ): AccountSecurityAlert {
        $attributes = [
            'authenticatable_type' => $account->getMorphClass(),
            'authenticatable_id' => $account->getKey(),
            'account_device_id' => $device?->getKey(),
            'risk_level' => $level,
            'title' => $title,
            'message' => $message,
            'status' => AccountSecurityAlert::STATUS_OPEN,
        ];

        if ($event !== null) {
            $alert = AccountSecurityAlert::firstOrCreate(
                ['account_login_event_id' => $event->getKey(), 'type' => $type],
                $attributes,
            );
        } else {
            $minutes = max(1, (int) config('login-security.notifications.dedupe_minutes', 60));

            $alert = AccountSecurityAlert::query()
                ->where('authenticatable_type', $account->getMorphClass())
                ->where('authenticatable_id', $account->getKey())
                ->where('type', $type)
                ->where('created_at', '>=', now()->subMinutes($minutes))
                ->first()
                ?? AccountSecurityAlert::create($attributes + ['type' => $type]);
        }

        $this->broadcaster->updated($account, SecurityBroadcaster::ALERTS, (int) $alert->getKey());

        return $alert;
    }

    /**
     * Send the alert's email once and record the outcome on the alert.
     *
     * @return array{sent:bool, error:?string}
     */
    public function notify(
        AccountSecurityAlert $alert,
        Model $account,
        string $mailEvent,
        array $context,
        SecurityNotificationService $notifications,
    ): array {
        if ($alert->notified_at !== null) {
            return ['sent' => true, 'error' => null];
        }

        $result = $notifications->send($mailEvent, $account, $context);

        $alert->forceFill([
            'notified_at' => $result['sent'] ? now() : null,
            'notification_error' => $result['error'],
        ])->save();

        return $result;
    }
}
