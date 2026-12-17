<?php

namespace App\Http\Controllers\Api\V1\Passkey;

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\TwoFactorChallenge;
use App\Models\User;
use App\Services\TwoFactor\TwoFactorService;
use App\Services\WebAuthn\PasskeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passwordless sign-in with a registered passkey.
 *
 * The browser never proves anything by itself: it returns a signed assertion and
 * the backend verifies the challenge, origin, relying-party ID, signature,
 * user-presence and user-verification flags against the stored public key. Only
 * then is a session issued, through the existing session services and with the
 * existing customer/staff separation, account-status and two-factor policy.
 */
class PasskeyLoginController extends Controller
{
    public function __construct(
        private readonly PasskeyService $passkeys,
        private readonly TwoFactorService $twoFactor,
    ) {}

    /** Issue a single-use authentication challenge and its options. */
    public function options(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'account_type' => ['required', 'string', 'in:staff,customer'],
            'identifier' => ['nullable', 'string', 'max:255'],
        ]);

        $ceremony = $this->passkeys->beginAuthentication(
            $validated['account_type'],
            $validated['identifier'] ?? null,
            $request,
        );

        return response()->json([
            'success' => true,
            'message' => 'Confirm with your fingerprint, face or device screen lock.',
            'data' => [
                'account_type' => $validated['account_type'],
                'challenge' => $ceremony['challenge'],
                'options' => $ceremony['options'],
            ],
        ]);
    }

    /** Verify the assertion and issue the appropriate session. */
    public function verify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'account_type' => ['required', 'string', 'in:staff,customer'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $result = $this->passkeys->completeAuthentication($validated['account_type'], $request);
        $account = $result['account'];

        if ($account instanceof Customer) {
            return $this->completeCustomerSignIn($account, $request);
        }

        if ($account instanceof User) {
            return $this->completeStaffSignIn($account, $request);
        }

        throw ValidationException::withMessages([
            'credential' => ['That passkey could not be used to sign in.'],
        ]);
    }

    private function completeCustomerSignIn(Customer $customer, Request $request): JsonResponse
    {
        if (! $customer->is_active || $customer->isArchived()) {
            return response()->json([
                'success' => false,
                'message' => 'This customer account is deactivated.',
            ], Response::HTTP_FORBIDDEN);
        }

        if ($this->passkeys->customerSecondFactorStillRequired($customer)) {
            $challenge = $this->twoFactor->createChallenge($customer, TwoFactorChallenge::PURPOSE_LOGIN, $request);
            $this->rememberPasskeyAsFirstFactor($challenge);

            return response()->json([
                'success' => true,
                'message' => 'Passkey verified. Enter the current code from your authenticator app to finish signing in.',
                'data' => [
                    'two_factor_required' => true,
                    'methods' => ['authenticator', 'recovery_code'],
                    'challenge' => $challenge,
                    'authentication_method' => 'passkey',
                ],
            ]);
        }

        return app(CustomerController::class)->completeCustomerLogin($customer, $request, [
            'authentication_method' => 'passkey',
        ]);
    }

    private function completeStaffSignIn(User $staff, Request $request): JsonResponse
    {
        $staff->loadMissing(['roles.permissions']);

        if (! $staff->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Your account is deactivated. Contact the Super Admin.',
            ], Response::HTTP_FORBIDDEN);
        }

        if ($staff->roles()->doesntExist()) {
            return response()->json([
                'success' => false,
                'message' => 'Access denied. This account has no assigned staff role.',
            ], Response::HTTP_FORBIDDEN);
        }

        // Mandatory staff enrollment is never bypassed by a passkey: an account
        // without a confirmed authenticator is routed to enrollment first.
        if (! $staff->hasEnabledTwoFactor()) {
            $challenge = $this->twoFactor->createChallenge($staff, TwoFactorChallenge::PURPOSE_ENROLLMENT, $request);

            return response()->json([
                'success' => true,
                'message' => 'Two-factor authentication is required for staff accounts. Set up your authenticator app to continue.',
                'data' => [
                    'two_factor_enrollment_required' => true,
                    'challenge' => $challenge,
                    'authentication_method' => 'passkey',
                ],
            ]);
        }

        if ($this->passkeys->staffSecondFactorStillRequired($staff)) {
            $challenge = $this->twoFactor->createChallenge($staff, TwoFactorChallenge::PURPOSE_LOGIN, $request);
            $this->rememberPasskeyAsFirstFactor($challenge);

            return response()->json([
                'success' => true,
                'message' => 'Passkey verified. Enter the current code from your authenticator app to finish signing in.',
                'data' => [
                    'two_factor_required' => true,
                    'methods' => ['authenticator', 'recovery_code'],
                    'challenge' => $challenge,
                    'authentication_method' => 'passkey',
                ],
            ]);
        }

        $this->passkeys->record($staff, 'webauthn_passkey_satisfied_mfa', $request);

        return app(AuthController::class)->completeStaffLogin($staff, $request, [
            'authentication_method' => 'passkey',
        ]);
    }

    /**
     * Record, server-side, that a passkey started the pending second-factor
     * challenge, so the completed sign-in is reported as a passkey sign-in.
     *
     * @param  array{challenge_id?:string}  $challenge
     */
    private function rememberPasskeyAsFirstFactor(array $challenge): void
    {
        $id = (string) ($challenge['challenge_id'] ?? '');
        if ($id === '') {
            return;
        }

        \Illuminate\Support\Facades\Cache::put(
            'two-factor:first-factor:'.$id,
            'passkey',
            now()->addMinutes(15),
        );
    }
}
