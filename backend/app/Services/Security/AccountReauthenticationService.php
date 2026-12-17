<?php

namespace App\Services\Security;

use App\Services\CompatiblePasswordHasher;
use App\Services\TwoFactor\TwoFactorService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Re-authenticate the signed-in account before a security-sensitive change.
 *
 * Blocking a device, lifting a block and revoking every session all ask for the
 * account password and, when the account has a second factor, a current
 * authenticator or recovery code. The check runs on the backend: a request that
 * skips the form is refused with a validation error.
 */
class AccountReauthenticationService
{
    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function verify(Model $account, Request $request, bool $requireSecondFactor = true): void
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:32'],
        ]);

        $password = (string) ($validated['password'] ?? '');
        $hash = (string) $account->getAttribute('password');

        if ($hash === '' || ! app(CompatiblePasswordHasher::class)->check($password, $hash)) {
            throw ValidationException::withMessages([
                'password' => ['The password you entered is incorrect.'],
            ]);
        }

        if (! $requireSecondFactor || ! $this->twoFactor->isEnabled($account)) {
            return;
        }

        $code = trim((string) ($validated['code'] ?? ''));

        if ($code === '') {
            throw ValidationException::withMessages([
                'code' => ['Enter the current code from your authenticator app.'],
            ]);
        }

        $passed = str_contains($code, '-') || strlen($code) > 8
            ? $this->twoFactor->useRecoveryCode($account, $code, $request)
            : $this->twoFactor->verifyTotp($account, $code, $request);

        if (! $passed) {
            throw ValidationException::withMessages([
                'code' => ['That code is not valid. Check your authenticator app and try again.'],
            ]);
        }
    }

    public function secondFactorRequired(Model $account): bool
    {
        return $this->twoFactor->isEnabled($account);
    }
}
