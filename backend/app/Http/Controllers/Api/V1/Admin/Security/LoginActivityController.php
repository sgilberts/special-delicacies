<?php

namespace App\Http\Controllers\Api\V1\Admin\Security;

use App\Models\AccountLoginEvent;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Administrative login activity.
 *
 * Guarded by `security.login_activity.view`. Raw IP addresses and full device
 * detail require `security.login_activity.view_sensitive`; every other viewer
 * sees a masked address.
 */
class LoginActivityController extends SecurityAdminController
{
    public function index(Request $request): JsonResponse
    {
        $sensitive = $this->canViewSensitive($request);
        $presenter = $this->presenter();

        $query = AccountLoginEvent::query()
            ->with(['account', 'device', 'session']);

        $this->selectRiskRank($query);
        $this->applySort($query, $request, [
            'occurred_at' => 'occurred_at',
            'result' => 'result',
            'risk_level' => 'risk_rank',
        ], 'occurred_at');

        $this->applyAudience($query, $request);
        $this->applyFilters($query, $request);

        $page = $query->paginate($this->perPage($request));

        return response()->json([
            'success' => true,
            'data' => [
                'events' => collect($page->items())->map(fn (AccountLoginEvent $event) => array_merge(
                    $presenter->event($event, $sensitive),
                    ['account' => $this->accountPayload($event->account)],
                ))->all(),
                'can_view_sensitive' => $sensitive,
            ],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(Request $request, int $event): JsonResponse
    {
        $sensitive = $this->canViewSensitive($request);

        $model = AccountLoginEvent::query()
            ->with(['account', 'device', 'session', 'alerts.device'])
            ->findOrFail($event);

        return response()->json([
            'success' => true,
            'data' => [
                'event' => array_merge(
                    $this->presenter()->event($model, $sensitive),
                    ['account' => $this->accountPayload($model->account)],
                ),
                'alerts' => $model->alerts->map(fn ($alert) => $this->presenter()->alert($alert))->all(),
                'can_view_sensitive' => $sensitive,
            ],
        ]);
    }

    /** @param Builder<AccountLoginEvent> $query */
    private function applyFilters(Builder $query, Request $request): void
    {
        if (in_array($request->query('result'), ['success', 'failure'], true)) {
            $query->where('result', $request->query('result'));
        }

        if (in_array($request->query('risk_level'), ['low', 'medium', 'high', 'critical'], true)) {
            $query->where('risk_level', $request->query('risk_level'));
        }

        if ($request->boolean('suspicious')) {
            $query->whereIn('risk_level', ['medium', 'high', 'critical']);
        }

        if ($request->filled('country')) {
            $query->where('geo_country_code', strtoupper(substr((string) $request->query('country'), 0, 2)));
        }

        if ($request->filled('from')) {
            $query->where('occurred_at', '>=', $request->date('from'));
        }

        if ($request->filled('to')) {
            $query->where('occurred_at', '<=', $request->date('to')?->endOfDay());
        }

        if ($request->filled('q')) {
            $term = '%'.trim((string) $request->query('q')).'%';
            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('attempted_identifier', 'like', $term)
                    ->orWhereHasMorph('account', [Customer::class, User::class], function (Builder $account) use ($term): void {
                        $account->where('name', 'like', $term)->orWhere('email', 'like', $term);
                    });
            });
        }
    }
}
