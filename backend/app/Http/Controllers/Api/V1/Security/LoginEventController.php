<?php

namespace App\Http\Controllers\Api\V1\Security;

use App\Models\AccountLoginEvent;
use App\Models\AccountSecurityAlert;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in account's own login history, with server-side pagination and
 * filters. The frontend never receives an unbounded history.
 */
class LoginEventController extends SecurityAccountController
{
    public function index(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $presenter = $this->presenter();

        $query = AccountLoginEvent::query()
            ->with(['device', 'session'])
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey());

        $this->applyFilters($query, $request);

        $page = $query->orderByDesc('occurred_at')->paginate($this->perPage($request));

        return response()->json([
            'success' => true,
            'data' => [
                'events' => collect($page->items())->map(fn (AccountLoginEvent $event) => $presenter->event($event))->all(),
                'filters' => [
                    'result' => $request->query('result'),
                    'device_id' => $request->query('device_id'),
                    'country' => $request->query('country'),
                    'method' => $request->query('method'),
                    'suspicious' => $request->boolean('suspicious'),
                    'from' => $request->query('from'),
                    'to' => $request->query('to'),
                ],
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
        $account = $this->account($request);
        $model = $this->eventFor($account, $event);

        $alerts = AccountSecurityAlert::query()
            ->with(['device', 'event'])
            ->where('account_login_event_id', $model->getKey())
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'event' => $this->presenter()->event($model),
                'alerts' => $alerts->map(fn (AccountSecurityAlert $alert) => $this->presenter()->alert($alert))->all(),
            ],
        ]);
    }

    /** @param Builder<AccountLoginEvent> $query */
    private function applyFilters(Builder $query, Request $request): void
    {
        if (in_array($request->query('result'), ['success', 'failure'], true)) {
            $query->where('result', $request->query('result'));
        }

        if ($request->filled('device_id')) {
            $query->where('account_device_id', $request->integer('device_id'));
        }

        if ($request->filled('country')) {
            $query->where('geo_country_code', strtoupper(substr((string) $request->query('country'), 0, 2)));
        }

        if ($request->filled('method')) {
            $query->where('auth_method', (string) $request->query('method'));
        }

        if ($request->boolean('suspicious')) {
            $query->whereIn('risk_level', ['medium', 'high', 'critical']);
        }

        if ($request->filled('from')) {
            $query->where('occurred_at', '>=', $request->date('from'));
        }

        if ($request->filled('to')) {
            $query->where('occurred_at', '<=', $request->date('to')?->endOfDay());
        }
    }
}
