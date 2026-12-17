<?php

namespace App\Http\Controllers\Api\V1\Security;

use App\Models\AccountBlockedDevice;
use App\Models\AccountDevice;
use App\Models\AccountLoginEvent;
use App\Models\AccountLoginSession;
use App\Models\AccountSecurityAlert;
use App\Services\Security\AccountReauthenticationService;
use App\Services\Security\DeviceBlockingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in account's own login devices.
 *
 * A device is only ever read, renamed, blocked or unblocked on the account that
 * owns it. Blocking and unblocking ask for the account password and, when the
 * account has one, a current second factor.
 */
class DeviceController extends SecurityAccountController
{
    public function index(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $presenter = $this->presenter();
        $sessions = $this->sessions();
        $active = $sessions->activeSessions($account);
        $current = $sessions->currentSession($account, $request);
        $blocked = $this->blockedDeviceIds($account);

        $devices = AccountDevice::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->orderByDesc('last_seen_at')
            ->get();

        $latest = AccountLoginSession::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->whereNotNull('account_device_id')
            ->orderByDesc('authenticated_at')
            ->get()
            ->unique('account_device_id')
            ->keyBy('account_device_id');

        $counts = $active->groupBy('account_device_id')->map->count();

        $items = $devices->map(fn (AccountDevice $device) => $presenter->device(
            $device,
            $latest->get($device->getKey()),
            $current?->account_device_id === $device->getKey(),
            in_array((int) $device->getKey(), $blocked, true),
            (int) ($counts[$device->getKey()] ?? 0),
        ))->values()->all();

        $lastLogin = AccountLoginEvent::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->where('result', AccountLoginEvent::RESULT_SUCCESS)
            ->orderByDesc('occurred_at')
            ->first();

        $openAlerts = AccountSecurityAlert::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->whereIn('status', [AccountSecurityAlert::STATUS_OPEN, AccountSecurityAlert::STATUS_ACKNOWLEDGED])
            ->count();

        $pendingConfirmations = AccountLoginEvent::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->where('confirmation_status', AccountLoginEvent::CONFIRMATION_PENDING)
            ->count();

        return response()->json([
            'success' => true,
            'data' => [
                'devices' => $items,
                'summary' => [
                    'total_devices' => count($items),
                    'recognized_devices' => $devices->filter->isRecognized()->count(),
                    'active_sessions' => $active->count(),
                    'blocked_devices' => count($blocked),
                    'open_alerts' => $openAlerts,
                    'pending_confirmations' => $pendingConfirmations,
                    'current_device_id' => $current?->account_device_id,
                    'last_login_at' => $lastLogin?->occurred_at?->toIso8601String(),
                ],
                'geolocation' => [
                    'configured' => config('login-security.geolocation.provider', 'none') !== 'none',
                    'notice' => 'Approximate location is derived from the network address and is never the device’s exact position.',
                ],
            ],
        ]);
    }

    public function show(Request $request, int $device): JsonResponse
    {
        $account = $this->account($request);
        $presenter = $this->presenter();
        $sessions = $this->sessions();
        $model = $this->deviceFor($account, $device);
        $current = $sessions->currentSession($account, $request);
        $blocked = $this->blockedDeviceIds($account);

        $deviceSessions = AccountLoginSession::query()
            ->with('device')
            ->where('account_device_id', $model->getKey())
            ->orderByDesc('authenticated_at')
            ->limit(25)
            ->get();

        $events = AccountLoginEvent::query()
            ->with(['device', 'session'])
            ->where('account_device_id', $model->getKey())
            ->orderByDesc('occurred_at')
            ->limit(25)
            ->get();

        $alerts = AccountSecurityAlert::query()
            ->with(['device', 'event'])
            ->where('account_device_id', $model->getKey())
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'device' => $presenter->device(
                    $model,
                    $deviceSessions->first(),
                    $current?->account_device_id === $model->getKey(),
                    in_array((int) $model->getKey(), $blocked, true),
                    $sessions->activeSessions($account)->where('account_device_id', $model->getKey())->count(),
                ),
                'sessions' => $deviceSessions->map(fn (AccountLoginSession $session) => $presenter->session($session, $current?->getKey()))->all(),
                'events' => $events->map(fn (AccountLoginEvent $event) => $presenter->event($event))->all(),
                'alerts' => $alerts->map(fn (AccountSecurityAlert $alert) => $presenter->alert($alert))->all(),
            ],
        ]);
    }

    public function update(Request $request, int $device): JsonResponse
    {
        $account = $this->account($request);
        $model = $this->deviceFor($account, $device);

        $validated = $request->validate([
            'label' => ['nullable', 'string', 'max:'.(int) config('login-security.device_label_max', 60)],
        ]);

        $label = trim((string) ($validated['label'] ?? ''));

        $model->forceFill(['label' => $label === '' ? null : $label])->save();

        app(\App\Services\Security\SecurityAuditService::class)->record(
            $account,
            'login_device_renamed',
            $request,
            null,
            null,
            ['device_id' => $model->getKey()],
        );

        return response()->json([
            'success' => true,
            'message' => 'Device name saved.',
            'data' => ['label' => $this->presenter()->deviceSummary($model)['label']],
        ]);
    }

    public function block(Request $request, int $device): JsonResponse
    {
        $account = $this->account($request);
        $model = $this->deviceFor($account, $device);

        app(AccountReauthenticationService::class)->verify($account, $request);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $result = app(DeviceBlockingService::class)->block(
            $account,
            $model,
            null,
            trim((string) ($validated['reason'] ?? '')) ?: 'Reported by the account holder as an unauthorised device',
            $request,
        );

        return response()->json([
            'success' => true,
            'message' => 'Device blocked. Its active sessions were ended.',
            'data' => [
                'blocked' => true,
                'revoked_sessions' => $result['revoked_sessions'],
            ],
        ]);
    }

    public function unblock(Request $request, int $device): JsonResponse
    {
        $account = $this->account($request);
        $model = $this->deviceFor($account, $device);

        app(AccountReauthenticationService::class)->verify($account, $request);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $lifted = app(DeviceBlockingService::class)->unblock(
            $account,
            $model,
            null,
            trim((string) ($validated['reason'] ?? '')) ?: 'Block lifted by the account holder',
            $request,
        );

        if (! $lifted) {
            return response()->json([
                'success' => false,
                'message' => 'That device is not currently blocked.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Device unblocked. It will be asked for your full sign-in details again.',
            'data' => ['blocked' => false],
        ]);
    }
}
