<?php

namespace App\Http\Controllers\Api\V1\Security;

use App\Models\AccountSecurityAlert;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in account's own security alerts.
 */
class AlertController extends SecurityAccountController
{
    public function index(Request $request): JsonResponse
    {
        $account = $this->account($request);

        $query = AccountSecurityAlert::query()
            ->with(['device', 'event'])
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey());

        $this->applyFilters($query, $request);

        $page = $query->orderByDesc('created_at')->paginate($this->perPage($request, 15));

        return response()->json([
            'success' => true,
            'data' => [
                'alerts' => collect($page->items())->map(fn (AccountSecurityAlert $alert) => $this->presenter()->alert($alert))->all(),
            ],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function acknowledge(Request $request, int $alert): JsonResponse
    {
        $account = $this->account($request);
        $model = $this->alertFor($account, $alert);

        if ($model->status === AccountSecurityAlert::STATUS_OPEN) {
            $model->forceFill(['status' => AccountSecurityAlert::STATUS_ACKNOWLEDGED])->save();

            app(\App\Services\Security\SecurityAuditService::class)->record(
                $account,
                'security_alert_acknowledged',
                $request,
                null,
                null,
                ['alert_id' => $model->getKey()],
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Alert marked as seen.',
            'data' => ['alert' => $this->presenter()->alert($model->fresh(['device', 'event']))],
        ]);
    }

    /** @param Builder<AccountSecurityAlert> $query */
    private function applyFilters(Builder $query, Request $request): void
    {
        if (in_array($request->query('status'), ['open', 'acknowledged', 'reviewed'], true)) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('type')) {
            $query->where('type', (string) $request->query('type'));
        }

        if (in_array($request->query('risk_level'), ['low', 'medium', 'high', 'critical'], true)) {
            $query->where('risk_level', $request->query('risk_level'));
        }
    }
}
