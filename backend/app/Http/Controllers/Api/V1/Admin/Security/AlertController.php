<?php

namespace App\Http\Controllers\Api\V1\Admin\Security;

use App\Models\AccountSecurityAlert;
use App\Models\Customer;
use App\Models\User;
use App\Services\Security\SecurityAuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The security team's alert queue: suspicious sign-ins, impossible travel,
 * blocked-device attempts and sign-ins reported as not recognised.
 *
 * Viewing requires `security.alerts.view`; reviewing and recording an
 * investigation note requires `security.alerts.manage`.
 */
class AlertController extends SecurityAdminController
{
    public function index(Request $request): JsonResponse
    {
        $presenter = $this->presenter();

        $query = AccountSecurityAlert::query()
            ->with(['account', 'device', 'event']);

        $this->selectRiskRank($query);
        $this->applySort($query, $request, [
            'created_at' => 'created_at',
            'title' => 'title',
            'status' => 'status',
            'risk_level' => 'risk_rank',
        ], 'created_at');

        $this->applyAudience($query, $request);
        $this->applyFilters($query, $request);

        $page = $query->paginate($this->perPage($request));

        return response()->json([
            'success' => true,
            'data' => [
                'alerts' => collect($page->items())->map(fn (AccountSecurityAlert $alert) => array_merge(
                    $presenter->alert($alert),
                    [
                        'account' => $this->accountPayload($alert->account),
                        'event_occurred_at' => $alert->event?->occurred_at?->toIso8601String(),
                        'risk_reasons' => collect($alert->event?->risk_signals ?? [])
                            ->pluck('label')
                            ->filter()
                            ->values()
                            ->all(),
                    ],
                ))->all(),
                'summary' => [
                    'open' => AccountSecurityAlert::query()->where('status', AccountSecurityAlert::STATUS_OPEN)->count(),
                    'reviewed' => AccountSecurityAlert::query()->where('status', AccountSecurityAlert::STATUS_REVIEWED)->count(),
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

    public function review(Request $request, int $alert): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:acknowledged,reviewed'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $model = AccountSecurityAlert::query()->with(['account', 'device', 'event'])->findOrFail($alert);
        $actor = $request->user();

        $model->forceFill([
            'status' => $validated['status'],
            'reviewed_at' => now(),
            'reviewed_by_user_id' => $actor?->getKey(),
            'review_notes' => $validated['notes'] ?? $model->review_notes,
        ])->save();

        if ($model->account !== null) {
            app(SecurityAuditService::class)->record(
                $model->account,
                'security_alert_reviewed',
                $request,
                $actor,
                null,
                ['alert_id' => $model->getKey(), 'status' => $validated['status']],
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Alert updated.',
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

        if ($request->filled('q')) {
            $term = '%'.trim((string) $request->query('q')).'%';
            $query->whereHasMorph('account', [Customer::class, User::class], function ($account) use ($term): void {
                $account->where('name', 'like', $term)->orWhere('email', 'like', $term);
            });
        }
    }
}
