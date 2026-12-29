<?php

namespace App\Http\Controllers\Api\V1\Admin\Security;

use App\Models\AccountBlockedDevice;
use App\Models\AccountDevice;
use App\Models\AccountLoginSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Administrative view of recognised login devices.
 *
 * Device detail is account-scoped and read-only here: the account holder blocks
 * and unblocks their own devices, and an administrator can only do so through
 * the explicitly permissioned support endpoints.
 */
class DeviceController extends SecurityAdminController
{
    public function index(Request $request): JsonResponse
    {
        $sensitive = $this->canViewSensitive($request);
        $presenter = $this->presenter();

        $query = AccountDevice::query()
            ->with('account');

        $this->applySort($query, $request, [
            'last_seen_at' => 'last_seen_at',
            'first_seen_at' => 'first_seen_at',
            'os' => 'os_family',
        ], 'last_seen_at');

        $this->applyAudience($query, $request);

        if ($request->filled('q')) {
            $term = '%'.trim((string) $request->query('q')).'%';
            $query->where(function ($inner) use ($term): void {
                $inner->where('label', 'like', $term)
                    ->orWhere('browser_family', 'like', $term)
                    ->orWhere('os_family', 'like', $term);
            });
        }

        $page = $query->paginate($this->perPage($request));

        $ids = collect($page->items())->pluck('id')->all();

        $latest = $ids === [] ? collect() : AccountLoginSession::query()
            ->whereIn('account_device_id', $ids)
            ->orderByDesc('authenticated_at')
            ->get()
            ->unique('account_device_id')
            ->keyBy('account_device_id');

        $blocked = $ids === [] ? [] : AccountBlockedDevice::query()
            ->whereIn('account_device_id', $ids)
            ->whereNull('unblocked_at')
            ->pluck('account_device_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $devices = collect($page->items())
            ->map(fn (AccountDevice $device) => array_merge(
                $presenter->device(
                    $device,
                    $latest->get($device->getKey()),
                    false,
                    in_array((int) $device->getKey(), $blocked, true),
                    0,
                    $sensitive,
                ),
                ['account' => $this->accountPayload($device->account)],
            ))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => ['devices' => $devices, 'can_view_sensitive' => $sensitive],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(Request $request, int $device): JsonResponse
    {
        $sensitive = $this->canViewSensitive($request);
        $presenter = $this->presenter();

        $model = AccountDevice::query()->with('account')->findOrFail($device);

        $sessions = AccountLoginSession::query()
            ->with('device')
            ->where('account_device_id', $model->getKey())
            ->orderByDesc('authenticated_at')
            ->limit(25)
            ->get();

        $blocked = AccountBlockedDevice::query()
            ->where('account_device_id', $model->getKey())
            ->whereNull('unblocked_at')
            ->exists();

        return response()->json([
            'success' => true,
            'data' => [
                'device' => array_merge(
                    $presenter->device($model, $sessions->first(), false, $blocked, 0, $sensitive),
                    ['account' => $this->accountPayload($model->account)],
                ),
                'sessions' => $sessions->map(fn (AccountLoginSession $session) => $presenter->session($session, null, $sensitive))->all(),
                'can_view_sensitive' => $sensitive,
            ],
        ]);
    }
}
