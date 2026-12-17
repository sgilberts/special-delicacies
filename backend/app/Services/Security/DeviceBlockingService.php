<?php

namespace App\Services\Security;

use App\Mail\AccountSecurityMail;
use App\Models\AccountBlockedDevice;
use App\Models\AccountDevice;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Account-scoped device blocking.
 *
 * A block affects one account and one device record. It is never a global
 * hardware blacklist, it never erases the device's history, and it is not proof
 * that the physical device is the only one that could present the identifier:
 * clearing browser data creates a new, unrecognised device that must still pass
 * the full authentication and risk policy.
 */
class DeviceBlockingService
{
    public function __construct(
        private readonly AccountSessionService $sessions,
        private readonly SecurityAlertService $alerts,
        private readonly SecurityBroadcaster $broadcaster,
        private readonly SecurityNotificationService $notifications,
        private readonly DeviceRecognitionService $devices,
        private readonly SecurityAuditService $audit,
    ) {}

    /**
     * @return array{block:AccountBlockedDevice, revoked_sessions:int}
     */
    public function block(
        Model $account,
        AccountDevice $device,
        ?User $actor,
        string $reason,
        Request $request,
        string $blockedByType = AccountBlockedDevice::BLOCKED_BY_ACCOUNT,
    ): array {
        $block = DB::transaction(function () use ($account, $device, $actor, $reason, $blockedByType): AccountBlockedDevice {
            $existing = AccountBlockedDevice::query()
                ->where('account_device_id', $device->getKey())
                ->whereNull('unblocked_at')
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            return AccountBlockedDevice::create([
                'authenticatable_type' => $account->getMorphClass(),
                'authenticatable_id' => $account->getKey(),
                'account_device_id' => $device->getKey(),
                'reason' => mb_substr($reason, 0, 255),
                'blocked_by_type' => $blockedByType,
                'blocked_by_user_id' => $actor?->getKey(),
                'blocked_at' => now(),
            ]);
        });

        $revoked = $this->sessions->revokeDeviceSessions($device, $account, $actor, 'device_blocked', $request);

        $this->audit->record($account, 'device_blocked', $request, $actor, $reason, [
            'device_id' => $device->getKey(),
            'device' => $this->devices->displayName($device),
            'revoked_sessions' => $revoked,
        ]);

        $alert = $this->alerts->raise(
            $account,
            \App\Models\AccountSecurityAlert::TYPE_DEVICE_BLOCKED,
            'medium',
            'Device blocked',
            $this->devices->displayName($device).' was blocked from this account.',
            null,
            $device,
        );

        $this->alerts->notify($alert, $account, AccountSecurityMail::DEVICE_BLOCKED, [
            'account_name' => (string) $account->getAttribute('name'),
            'details' => [
                ['Device', $this->devices->displayName($device)],
                ['Reason', $reason !== '' ? $reason : 'Reported as an unauthorised device'],
                ['Sessions ended', (string) $revoked],
                ['When', now()->timezone(config('app.timezone'))->format('j F Y, g:i A T')],
            ],
            'actions' => [
                ['label' => 'Review blocked devices', 'url' => $this->notifications->securityUrl($account)],
            ],
        ], $this->notifications);

        $this->broadcaster->updated($account, SecurityBroadcaster::DEVICES, (int) $device->getKey());

        return ['block' => $block, 'revoked_sessions' => $revoked];
    }

    public function unblock(Model $account, AccountDevice $device, ?User $actor, string $reason, Request $request): bool
    {
        $block = AccountBlockedDevice::query()
            ->where('account_device_id', $device->getKey())
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->whereNull('unblocked_at')
            ->first();

        if ($block === null) {
            return false;
        }

        $block->forceFill([
            'unblocked_at' => now(),
            'unblocked_by_user_id' => $actor?->getKey(),
            'unblock_reason' => mb_substr($reason, 0, 255),
        ])->save();

        $this->audit->record($account, 'device_unblocked', $request, $actor, $reason, [
            'device_id' => $device->getKey(),
            'device' => $this->devices->displayName($device),
        ]);

        $alert = $this->alerts->raise(
            $account,
            'device_unblocked',
            'low',
            'Device block lifted',
            $this->devices->displayName($device).' is no longer blocked.',
            null,
            $device,
        );

        $this->alerts->notify($alert, $account, AccountSecurityMail::DEVICE_UNBLOCKED, [
            'account_name' => (string) $account->getAttribute('name'),
            'details' => [
                ['Device', $this->devices->displayName($device)],
                ['When', now()->timezone(config('app.timezone'))->format('j F Y, g:i A T')],
            ],
            'actions' => [
                ['label' => 'Review my login devices', 'url' => $this->notifications->securityUrl($account)],
            ],
        ], $this->notifications);

        $this->broadcaster->updated($account, SecurityBroadcaster::DEVICES, (int) $device->getKey());

        return true;
    }

    public function activeBlock(AccountDevice $device): ?AccountBlockedDevice
    {
        return AccountBlockedDevice::query()
            ->where('account_device_id', $device->getKey())
            ->whereNull('unblocked_at')
            ->first();
    }

}
