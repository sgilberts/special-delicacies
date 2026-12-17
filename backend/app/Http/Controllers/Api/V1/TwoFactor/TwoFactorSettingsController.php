<?php

namespace App\Http\Controllers\Api\V1\TwoFactor;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use App\Services\CompatiblePasswordHasher;
use App\Services\TwoFactor\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Self-service two-factor management for the signed-in customer or staff
 * account. Every mutating action requires the account password again so a
 * stolen active session cannot change account protection on its own.
 */
class TwoFactorSettingsController extends Controller
{
    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function status(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->twoFactor->status($this->account($request)),
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $validated = $request->validate(['password' => ['required', 'string']]);
        $account = $this->account($request);
        $this->confirmPassword($account, $validated['password']);

        return response()->json([
            'success' => true,
            'message' => 'Scan the QR code with your authenticator app, then enter the current code to finish setup.',
            'data' => $this->twoFactor->beginEnrollment($account, $request),
        ]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:16']]);

        $codes = $this->twoFactor->confirmEnrollment($this->account($request), $validated['code'], $request);

        return response()->json([
            'success' => true,
            'message' => 'Two-factor authentication is enabled. Store these recovery codes securely — they are shown only once.',
            'data' => [
                'recovery_codes' => $codes,
                'status' => $this->twoFactor->status($this->account($request)),
            ],
        ]);
    }

    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $validated = $request->validate(['password' => ['required', 'string']]);
        $account = $this->account($request);
        $this->confirmPassword($account, $validated['password']);

        return response()->json([
            'success' => true,
            'message' => 'New recovery codes were issued. All earlier codes no longer work.',
            'data' => ['recovery_codes' => $this->twoFactor->regenerateRecoveryCodes($account, $request)],
        ]);
    }

    public function disable(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ]);

        if (empty($validated['code']) && empty($validated['recovery_code'])) {
            throw ValidationException::withMessages(['code' => ['Enter a current authenticator code or a recovery code.']]);
        }

        $account = $this->account($request);
        $this->confirmPassword($account, $validated['password']);

        $passed = ! empty($validated['recovery_code'])
            ? $this->twoFactor->useRecoveryCode($account, $validated['recovery_code'], $request)
            : $this->twoFactor->verifyTotp($account, $validated['code'], $request);

        if (! $passed) {
            throw ValidationException::withMessages(['code' => ['That authenticator or recovery code is not valid.']]);
        }

        $this->twoFactor->disable($account, $request);

        $response = response()->json([
            'success' => true,
            'message' => 'Two-factor authentication is disabled for this account.',
            'data' => ['status' => $this->twoFactor->status($account)],
        ]);

        return $this->twoFactor->clearDeviceCookie($response, $account, $request);
    }

    public function devices(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => ['devices' => $this->twoFactor->listDevices($this->account($request))],
        ]);
    }

    public function revokeDevice(Request $request, int $device): JsonResponse
    {
        $account = $this->account($request);
        $this->twoFactor->revokeDevice($account, $device, $request);

        return response()->json([
            'success' => true,
            'message' => 'That trusted device was removed.',
            'data' => ['devices' => $this->twoFactor->listDevices($account)],
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => ['events' => $this->twoFactor->recentEvents($this->account($request))],
        ]);
    }

    /** @return Customer|User */
    private function account(Request $request): Customer|User
    {
        /** @var Customer|User $account */
        $account = $request->user();

        return $account;
    }

    private function confirmPassword(Customer|User $account, string $password): void
    {
        if (! app(CompatiblePasswordHasher::class)->check($password, (string) $account->getAttribute('password'))) {
            throw ValidationException::withMessages(['password' => ['The password you entered is incorrect.']]);
        }
    }
}
