<?php

namespace App\Http\Controllers\Api\V1\Security;

use App\Http\Controllers\Controller;
use App\Models\AccountBlockedDevice;
use App\Models\AccountDevice;
use App\Models\AccountLoginEvent;
use App\Models\AccountLoginSession;
use App\Models\AccountSecurityAlert;
use App\Models\Customer;
use App\Models\User;
use App\Services\Security\AccountSessionService;
use App\Services\Security\SecurityPresenter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Shared scoping for the signed-in account's own login-security endpoints.
 *
 * Every lookup is constrained to the authenticated account, so a record id
 * belonging to another account resolves to 404 rather than leaking its detail.
 */
abstract class SecurityAccountController extends Controller
{
    protected function account(Request $request): Customer|User
    {
        $account = $request->user();

        abort_unless($account instanceof Customer || $account instanceof User, 401, 'Authentication required.');

        return $account;
    }

    protected function presenter(): SecurityPresenter
    {
        return app(SecurityPresenter::class);
    }

    protected function sessions(): AccountSessionService
    {
        return app(AccountSessionService::class);
    }

    protected function deviceFor(Model $account, int $id): AccountDevice
    {
        return AccountDevice::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->findOrFail($id);
    }

    protected function sessionFor(Model $account, int $id): AccountLoginSession
    {
        return AccountLoginSession::query()
            ->with('device')
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->findOrFail($id);
    }

    protected function eventFor(Model $account, int $id): AccountLoginEvent
    {
        return AccountLoginEvent::query()
            ->with(['device', 'session'])
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->findOrFail($id);
    }

    protected function alertFor(Model $account, int $id): AccountSecurityAlert
    {
        return AccountSecurityAlert::query()
            ->with(['device', 'event'])
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->findOrFail($id);
    }

    /** @return list<int> */
    protected function blockedDeviceIds(Model $account): array
    {
        return AccountBlockedDevice::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->whereNull('unblocked_at')
            ->pluck('account_device_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Raw IP and full device detail are for authorised security staff only. */
    protected function canViewSensitive(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User
            && $user->hasPermission((string) config('login-security.sensitive_ip_permission', 'security.login_activity.view_sensitive'));
    }

    protected function perPage(Request $request, int $default = 20, int $max = 50): int
    {
        return min(max($request->integer('per_page', $default), 1), $max);
    }
}
