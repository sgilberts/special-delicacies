<?php

namespace App\Http\Controllers\Api\V1\Passkey;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Services\WebAuthn\PasskeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Self-service passkey management for the signed-in customer or staff account.
 *
 * Every credential is scoped to the session's account: a passkey registered to
 * one account is never visible, renameable or revocable from another. The
 * account is never read from the request body.
 */
class PasskeySettingsController extends Controller
{
    public function __construct(private readonly PasskeyService $passkeys) {}

    public function index(Request $request): JsonResponse
    {
        $account = $this->account($request);

        return response()->json([
            'success' => true,
            'data' => [
                'passkeys' => $this->passkeys->listPasskeys($account),
                'events' => $this->passkeys->recentEvents($account),
                // The form asks for an authenticator code only when the account
                // actually has a second factor to confirm.
                'second_factor_required' => $account->hasEnabledTwoFactor(),
            ],
        ]);
    }

    /** Start a registration ceremony after re-authentication. */
    public function options(Request $request): JsonResponse
    {
        $ceremony = $this->passkeys->beginRegistration($this->account($request), $request);

        return response()->json([
            'success' => true,
            'message' => 'Confirm with your fingerprint, face or device screen lock.',
            'data' => [
                'challenge' => $ceremony['challenge'],
                'options' => $ceremony['options'],
            ],
        ]);
    }

    /** Verify the attestation and store the credential on the signed-in account. */
    public function store(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $credential = $this->passkeys->completeRegistration($account, $request);

        return response()->json([
            'success' => true,
            'message' => 'Passkey registered. This device can now sign in without a password.',
            'data' => [
                'passkey' => $credential->devicePayload(),
                'passkeys' => $this->passkeys->listPasskeys($account),
            ],
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, WebAuthnCredential $passkey): JsonResponse
    {
        $validated = $request->validate(['label' => ['nullable', 'string', 'max:60']]);
        $account = $this->account($request);

        $credential = $this->passkeys->rename($account, $passkey->public_id, $validated['label'] ?? null, $request);

        return response()->json([
            'success' => true,
            'message' => 'Passkey renamed.',
            'data' => [
                'passkey' => $credential->devicePayload(),
                'passkeys' => $this->passkeys->listPasskeys($account),
            ],
        ]);
    }

    public function destroy(Request $request, WebAuthnCredential $passkey): JsonResponse
    {
        $account = $this->account($request);
        $this->passkeys->revoke($account, $passkey->public_id, $request);

        return response()->json([
            'success' => true,
            'message' => 'That passkey can no longer sign in to this account.',
            'data' => ['passkeys' => $this->passkeys->listPasskeys($account)],
        ]);
    }

    public function destroyAll(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $revoked = $this->passkeys->revokeAll($account, $request);

        return response()->json([
            'success' => true,
            'message' => $revoked > 0
                ? 'Every passkey was removed from this account.'
                : 'This account has no active passkeys.',
            'data' => ['passkeys' => $this->passkeys->listPasskeys($account)],
        ]);
    }

    private function account(Request $request): Customer|User
    {
        $account = $request->user();

        if (! $account instanceof Customer && ! $account instanceof User) {
            abort(Response::HTTP_FORBIDDEN, 'Account required.');
        }

        return $account;
    }
}
