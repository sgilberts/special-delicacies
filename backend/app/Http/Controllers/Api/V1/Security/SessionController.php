<?php

namespace App\Http\Controllers\Api\V1\Security;

use App\Models\AccountLoginSession;
use App\Services\ApiTokenSession;
use App\Services\Security\AccountSessionService;
use App\Services\Security\SecurityAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in account's own active sessions.
 *
 * Signing a device out deletes the Sanctum token behind that session, so the
 * revoked session is rejected by the backend on its next request. Signing every
 * device out also ends the current session and clears the remembered cookie.
 */
class SessionController extends SecurityAccountController
{
    public function index(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $sessions = $this->sessions();
        $current = $sessions->currentSession($account, $request);
        $presenter = $this->presenter();

        $items = $sessions->activeSessions($account)
            ->map(fn (AccountLoginSession $session) => $presenter->session($session, $current?->getKey()))
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'sessions' => $items,
                'current_session_id' => $current?->getKey(),
            ],
        ]);
    }

    public function destroy(Request $request, int $session): JsonResponse
    {
        $account = $this->account($request);
        $model = $this->sessionFor($account, $session);
        $current = $this->sessions()->currentSession($account, $request);

        if ($model->isRevoked()) {
            return response()->json([
                'success' => false,
                'message' => 'That session has already ended.',
            ], 422);
        }

        $this->sessions()->revoke($model, $account, null, 'signed_out_by_account', $request, true);

        app(SecurityAuditService::class)->record($account, 'login_session_revoked', $request, null, 'signed_out_by_account', [
            'session_id' => $model->getKey(),
            'device_id' => $model->account_device_id,
        ]);

        $response = response()->json([
            'success' => true,
            'message' => 'That device has been signed out.',
            'data' => ['signed_out_current' => $current?->getKey() === $model->getKey()],
        ]);

        return $current?->getKey() === $model->getKey()
            ? $this->clearRememberCookie($response, $request)
            : $response;
    }

    public function revokeOthers(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $current = $this->sessions()->currentSession($account, $request);

        // Keep the exact token that made this request, even for a legacy session
        // that predates session tracking.
        $currentTokenId = $this->sessions()->currentTokenId($request);
        $count = $this->sessions()->revokeOthers($account, $currentTokenId, null, $request);

        app(SecurityAuditService::class)->record($account, 'login_sessions_revoked_others', $request, null, null, [
            'revoked' => $count,
        ]);

        return response()->json([
            'success' => true,
            'message' => $count > 0
                ? $count.' other session(s) signed out. This device stayed signed in.'
                : 'No other active sessions were found.',
            'data' => ['revoked' => $count],
        ]);
    }

    public function revokeAll(Request $request): JsonResponse
    {
        $account = $this->account($request);

        $count = $this->sessions()->revokeOthers($account, null, null, $request);

        app(SecurityAuditService::class)->record($account, 'login_sessions_revoked_all', $request, null, null, [
            'revoked' => $count,
        ]);

        $response = response()->json([
            'success' => true,
            'message' => 'Every device has been signed out. Sign in again to continue.',
            'data' => ['revoked' => $count, 'signed_out_current' => true],
        ]);

        return $this->clearRememberCookie($response, $request);
    }

    private function clearRememberCookie(JsonResponse $response, Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $cookie = $request->user() instanceof \App\Models\Customer
            ? ApiTokenSession::CUSTOMER_COOKIE
            : ApiTokenSession::STAFF_COOKIE;

        return app(ApiTokenSession::class)->clearRememberCookie($response, $cookie, $request);
    }
}
