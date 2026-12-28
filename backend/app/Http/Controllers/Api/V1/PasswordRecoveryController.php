<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AccountSecurityService;
use App\Services\Communication\CommunicationSettings;
use App\Services\PasswordRecoveryLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PasswordRecoveryController extends Controller
{
    public function __construct(
        private readonly AccountSecurityService $security,
        private readonly PasswordRecoveryLimiter $limiter,
        private readonly CommunicationSettings $communication,
    ) {}

    public function requestCustomerEmail(Request $request): JsonResponse
    {
        $values = $request->validate(['email' => ['required', 'email', 'max:255']]);

        return $this->issue('customer', 'email', $values['email'], $request);
    }

    public function requestStaffEmail(Request $request): JsonResponse
    {
        $values = $request->validate(['email' => ['required', 'email', 'max:255']]);

        return $this->issue('staff', 'email', $values['email'], $request);
    }

    public function requestCustomerPhone(Request $request): JsonResponse
    {
        $values = $request->validate(['phone' => ['required', 'string', 'max:30']]);

        return $this->issue('customer', 'phone', $values['phone'], $request);
    }

    public function requestStaffPhone(Request $request): JsonResponse
    {
        $values = $request->validate(['phone' => ['required', 'string', 'max:30']]);

        return $this->issue('staff', 'phone', $values['phone'], $request);
    }

    public function resetCustomerEmail(Request $request): JsonResponse
    {
        $values = $this->validateEmailReset($request);
        $this->security->resetWithEmailToken('customer', $values['challenge_id'], $values['token'], $values['password'], $request);
        return response()->json(['success' => true, 'message' => 'Password reset successfully. Please sign in again.']);
    }

    public function resetStaffEmail(Request $request): JsonResponse
    {
        $values = $this->validateEmailReset($request);
        $this->security->resetWithEmailToken('staff', $values['challenge_id'], $values['token'], $values['password'], $request);
        return response()->json(['success' => true, 'message' => 'Password reset successfully. Please sign in again.']);
    }

    /** Reset with the emailed link token, or with the six-digit code. */
    public function resetCustomerEmailCode(Request $request): JsonResponse
    {
        $values = $this->validateEmailCode($request);
        $this->security->resetWithEmailCode('customer', $values['challenge_id'], $values['code'], $values['password'], $request);
        return response()->json(['success' => true, 'message' => 'Password reset successfully. Please sign in again.']);
    }

    public function resetStaffEmailCode(Request $request): JsonResponse
    {
        $values = $this->validateEmailCode($request);
        $this->security->resetWithEmailCode('staff', $values['challenge_id'], $values['code'], $values['password'], $request);
        return response()->json(['success' => true, 'message' => 'Password reset successfully. Please sign in again.']);
    }

    private function validateEmailReset(Request $request): array
    {
        return $request->validate([
            'challenge_id' => ['required', 'string', 'size:48'], 'token' => ['required', 'string', 'size:64'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);
    }

    private function validateEmailCode(Request $request): array
    {
        return $request->validate([
            'challenge_id' => ['required', 'string', 'size:48'], 'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);
    }

    public function resetCustomerPhone(Request $request): JsonResponse
    {
        $values = $request->validate([
            'challenge_id' => ['required', 'string', 'size:48'], 'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);
        $this->security->resetCustomerWithPhoneOtp($values['challenge_id'], $values['code'], $values['password'], $request);
        return response()->json(['success' => true, 'message' => 'Password reset successfully. Please sign in again.']);
    }

    public function resetStaffPhone(Request $request): JsonResponse
    {
        $values = $request->validate([
            'challenge_id' => ['required', 'string', 'size:48'], 'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);
        $this->security->resetStaffWithPhoneOtp($values['challenge_id'], $values['code'], $values['password'], $request);
        return response()->json(['success' => true, 'message' => 'Password reset successfully. Please sign in again.']);
    }

    public function verifyCustomerPin(Request $request): JsonResponse
    {
        return $this->verifyPin('customer', $request);
    }

    public function verifyStaffPin(Request $request): JsonResponse
    {
        return $this->verifyPin('staff', $request);
    }

    /** Trade a correct PIN for the short-lived token that authorises the reset. */
    private function verifyPin(string $accountType, Request $request): JsonResponse
    {
        $values = $request->validate([
            'email' => ['required_without:phone', 'prohibits:phone', 'email', 'max:255'],
            'phone' => ['required_without:email', 'string', 'max:30'],
            'code' => ['required', 'digits:6'],
        ]);
        $channel = isset($values['email']) ? 'email' : 'phone';

        return response()->json([
            'success' => true,
            'message' => 'PIN verified. Choose a new password.',
            'data' => $this->security->verifyRecoveryPin($accountType, $channel, $values[$channel], $values['code'], $request),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Accept a recovery request and answer identically for every address.
     *
     * Account lookup and delivery run after the response is sent, so neither
     * the body nor the response time says whether the account exists. Expiry
     * and cooldown are durations rather than timestamps: the browser counts
     * down from the moment it received them, whatever its clock says.
     */
    private function issue(string $accountType, string $channel, string $identifier, Request $request): JsonResponse
    {
        if ($channel === 'email' && ! $this->security->emailRecoveryAvailable()) {
            return response()->json([
                'success' => false,
                'code' => 'recovery_unavailable',
                'message' => 'Password recovery messages cannot be sent right now. Please contact the restaurant.',
            ], 503);
        }

        $retryAfter = $this->limiter->reserve($accountType, $channel, $identifier);
        if ($retryAfter > 0) {
            return response()->json([
                'success' => false,
                'code' => 'recovery_cooldown',
                'message' => 'A new PIN was not sent. Please wait before requesting another one.',
                'data' => ['resend_in' => $retryAfter],
            ], 429)->header('Retry-After', (string) $retryAfter);
        }

        $expiresIn = $this->communication->otpExpiryMinutes() * 60;
        defer(function () use ($accountType, $channel, $identifier, $request): void {
            $channel === 'email'
                ? $this->security->requestEmailPasswordReset($accountType, $identifier, $request)
                : $this->security->requestPhonePasswordReset($accountType, $identifier, $request);
        });

        return response()->json([
            'success' => true,
            'message' => 'If the account can use this recovery method, a six-digit PIN will be sent.',
            'data' => [
                'code_length' => 6,
                'expires_in' => $expiresIn,
                'resend_in' => PasswordRecoveryLimiter::COOLDOWN_SECONDS,
            ],
        ], 202);
    }
}
