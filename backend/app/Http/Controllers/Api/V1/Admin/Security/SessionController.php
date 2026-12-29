<?php

namespace App\Http\Controllers\Api\V1\Admin\Security;

use App\Models\AccountLoginSession;
use App\Models\Customer;
use App\Models\User;
use App\Services\Security\AccountSessionService;
use App\Services\Security\SecurityAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Administrative view of active sessions, and permission-controlled revocation.
 *
 * Revoking a session here deletes the same Sanctum token the account's own
 * dashboard would delete, so the backend rejects the revoked session on its next
 * request. Every administrative revocation is written to the account security
 * event stream with the acting administrator.
 */
class SessionController extends SecurityAdminController
{
    public function index(Request $request): JsonResponse
    {
        $sensitive = $this->canViewSensitive($request);
        $presenter = $this->presenter();

        $query = AccountLoginSession::query()
            ->with(['account', 'device'])
            ->whereNull('revoked_at')
            // A session whose token has gone, or that has expired, is not active
            // whatever the row says. Filtering here keeps the totals accurate.
            ->whereExists(fn ($token) => $token->selectRaw('1')
                ->from('personal_access_tokens')
                ->whereColumn('personal_access_tokens.id', 'account_login_sessions.personal_access_token_id'))
            ->where(fn ($expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '>', now()));

        $this->selectRiskRank($query);
        $this->applySort($query, $request, [
            'authenticated_at' => 'authenticated_at',
            'last_activity_at' => 'last_activity_at',
            'risk_level' => 'risk_rank',
        ], 'authenticated_at');

        $this->applyAudience($query, $request);

        if ($request->filled('q')) {
            $term = '%'.trim((string) $request->query('q')).'%';
            $query->whereHasMorph('account', [Customer::class, User::class], function ($account) use ($term): void {
                $account->where('name', 'like', $term)->orWhere('email', 'like', $term);
            });
        }

        $page = $query->paginate($this->perPage($request));

        $sessions = collect($page->items())
            ->map(fn (AccountLoginSession $session) => array_merge(
                $presenter->session($session, null, $sensitive),
                ['account' => $this->accountPayload($session->account)],
            ))->values()->all();

        return response()->json([
            'success' => true,
            'data' => ['sessions' => $sessions, 'can_view_sensitive' => $sensitive],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function destroy(Request $request, int $session): JsonResponse
    {
        $model = AccountLoginSession::query()->with(['account', 'device'])->findOrFail($session);

        if ($model->account === null) {
            return response()->json(['success' => false, 'message' => 'That session has no account.'], 422);
        }

        if ($model->isRevoked()) {
            return response()->json(['success' => false, 'message' => 'That session has already ended.'], 422);
        }

        $actor = $request->user();

        app(AccountSessionService::class)->revoke($model, $model->account, $actor, 'administrative_review', $request, true);

        app(SecurityAuditService::class)->record(
            $model->account,
            'login_session_revoked_by_staff',
            $request,
            $actor,
            'administrative_review',
            ['session_id' => $model->getKey(), 'device_id' => $model->account_device_id],
        );

        return response()->json([
            'success' => true,
            'message' => 'The session was revoked.',
            'data' => ['revoked' => true],
        ]);
    }
}
