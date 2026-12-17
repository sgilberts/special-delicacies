<?php

namespace App\Http\Controllers\Api\V1\TwoFactor;

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\TwoFactorChallenge;
use App\Models\User;
use App\Services\Security\AccountSessionService;
use App\Services\TwoFactor\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * The second step of sign-in. A pending challenge is an opaque, single-purpose
 * token that was created only after the password was verified; it can do
 * nothing except be redeemed here, and a full session is issued only after the
 * authenticator or recovery code has been validated by the backend.
 */
class TwoFactorLoginController extends Controller
{
    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function verifyStaff(Request $request): JsonResponse
    {
        return $this->verifyChallenge($request, User::class);
    }

    public function verifyCustomer(Request $request): JsonResponse
    {
        return $this->verifyChallenge($request, Customer::class);
    }

    /** Provision the authenticator secret for a mandatory staff enrollment. */
    public function provisionStaffEnrollment(Request $request): JsonResponse
    {
        [$challenge, $account] = $this->resolveEnrollmentChallenge($request);

        if ($this->twoFactor->isEnabled($account)) {
            throw ValidationException::withMessages(['challenge' => ['Two-factor authentication is already enabled. Sign in again.']]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Scan the QR code with your authenticator app, then enter the current code to finish setup.',
            'data' => $this->twoFactor->beginEnrollment($account, $request),
        ]);
    }

    /**
     * Confirm a mandatory staff enrollment and, in the same step, complete the
     * sign-in that was paused for enrollment.
     */
    public function confirmStaffEnrollment(Request $request): JsonResponse
    {
        [$challenge, $account] = $this->resolveEnrollmentChallenge($request);

        $validated = $request->validate(['code' => ['required', 'string', 'max:16']]);

        try {
            $codes = $this->twoFactor->confirmEnrollment($account, $validated['code'], $request);
        } catch (ValidationException $exception) {
            $this->twoFactor->failChallenge($challenge);
            throw $exception;
        }

        $this->twoFactor->consumeChallenge($challenge);

        $response = app(AuthController::class)->completeStaffLogin($account, $request, [
            'recovery_codes' => $codes,
            'authentication_method' => 'password_totp',
        ]);

        return $this->attachTrustedDevice($response, $request, $account);
    }

    private function verifyChallenge(Request $request, string $expected): JsonResponse
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'max:64'],
            'token' => ['required', 'string', 'max:128'],
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
            'remember' => ['sometimes', 'boolean'],
            'trust_device' => ['sometimes', 'boolean'],
        ]);

        if (empty($validated['code']) && empty($validated['recovery_code'])) {
            throw ValidationException::withMessages(['code' => ['Enter a current authenticator code or a recovery code.']]);
        }

        $challenge = $this->twoFactor->resolveChallenge(
            $validated['challenge_id'],
            $validated['token'],
            TwoFactorChallenge::PURPOSE_LOGIN,
        );
        $account = $this->twoFactor->challengeAccount($challenge);

        if (! $account instanceof $expected) {
            throw ValidationException::withMessages(['challenge' => ['The verification challenge is invalid or expired. Start again.']]);
        }

        if ($account instanceof User && $account->roles()->doesntExist()) {
            throw ValidationException::withMessages(['challenge' => ['Access denied. This account has no assigned staff role.']]);
        }

        $passed = ! empty($validated['recovery_code'])
            ? $this->twoFactor->useRecoveryCode($account, $validated['recovery_code'], $request)
            : $this->twoFactor->verifyTotp($account, $validated['code'], $request);

        if (! $passed) {
            $this->twoFactor->failChallenge($challenge);

            app(AccountSessionService::class)->recordFailure(
                $account,
                $request,
                'invalid_second_factor',
                (string) ($account->email ?? $account->phone ?? ''),
                $this->firstFactor($validated['challenge_id']),
            );

            return response()->json([
                'success' => false,
                'code' => 'two_factor_invalid_code',
                'message' => 'That code is not valid. Check your authenticator app and try again.',
            ], 422);
        }

        $this->twoFactor->consumeChallenge($challenge);

        // The first factor that started this challenge is recorded server-side,
        // so a passkey sign-in is never reported as a password sign-in.
        $firstFactor = $this->firstFactor($validated['challenge_id']);
        $extra = [
            'authentication_method' => $firstFactor === 'passkey'
                ? (! empty($validated['recovery_code']) ? 'password_recovery_code' : 'passkey_totp')
                : (! empty($validated['recovery_code']) ? 'password_recovery_code' : 'password_totp'),
            'recovery_codes_remaining' => $this->twoFactor->status($account)['recovery_codes_remaining'],
        ];

        $response = $account instanceof Customer
            ? app(CustomerController::class)->completeCustomerLogin($account, $request, $extra)
            : app(AuthController::class)->completeStaffLogin($account, $request, $extra);

        return $this->attachTrustedDevice($response, $request, $account);
    }

    /** @return array{0:TwoFactorChallenge, 1:User} */
    private function resolveEnrollmentChallenge(Request $request): array
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'max:64'],
            'token' => ['required', 'string', 'max:128'],
        ]);

        $challenge = $this->twoFactor->resolveChallenge(
            $validated['challenge_id'],
            $validated['token'],
            TwoFactorChallenge::PURPOSE_ENROLLMENT,
        );
        $account = $this->twoFactor->challengeAccount($challenge);

        if (! $account instanceof User) {
            throw ValidationException::withMessages(['challenge' => ['The verification challenge is invalid or expired. Start again.']]);
        }

        if ($account->roles()->doesntExist()) {
            throw ValidationException::withMessages(['challenge' => ['Access denied. This account has no assigned staff role.']]);
        }

        return [$challenge, $account];
    }

    /** Which first factor opened this challenge ('password' unless a passkey did). */
    private function firstFactor(string $challengeId): string
    {
        $value = Cache::pull('two-factor:first-factor:'.$challengeId);

        return $value === 'passkey' ? 'passkey' : 'password';
    }

    private function attachTrustedDevice(JsonResponse $response, Request $request, Customer|User $account): JsonResponse
    {
        if (! $request->boolean('trust_device')) {
            return $response;
        }

        $remembered = $this->twoFactor->rememberDevice($account, $request);

        return $response->withCookie($remembered['cookie']);
    }
}
