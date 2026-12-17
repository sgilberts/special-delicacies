<?php

namespace Tests\Concerns;

use App\Models\Customer;
use App\Models\TwoFactorSetting;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;

trait InteractsWithTwoFactor
{
    protected function twoFactorSecret(Model $account): string
    {
        return TwoFactorSetting::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->firstOrFail()
            ->secret;
    }

    /** Current authenticator code, with the replay counter reset for repeat sign-ins. */
    protected function currentTotp(Model $account): string
    {
        TwoFactorSetting::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->update(['last_used_counter' => null]);

        return (new Google2FA)->getCurrentOtp($this->twoFactorSecret($account));
    }

    /** Complete the two-step staff sign-in and return the finished response. */
    protected function loginStaff(User $user, string $password, array $payload = []): TestResponse
    {
        $first = $this->postJson('/api/v1/auth/login', array_merge([
            'email' => $user->email,
            'password' => $password,
        ], $payload));

        if ($first->json('data.two_factor_required') !== true) {
            return $first;
        }

        $challenge = $first->json('data.challenge');

        return $this->postJson('/api/v1/auth/2fa/verify', array_merge([
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => $this->currentTotp($user),
        ], $payload));
    }

    /** Complete the two-step customer sign-in and return the finished response. */
    protected function loginCustomer(Customer $customer, array $credentials, array $payload = []): TestResponse
    {
        $first = $this->postJson('/api/v1/customers/login', array_merge($credentials, $payload));

        if ($first->json('data.two_factor_required') !== true) {
            return $first;
        }

        $challenge = $first->json('data.challenge');

        return $this->postJson('/api/v1/customers/login/two-factor', array_merge([
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => $this->currentTotp($customer),
        ], $payload));
    }
}
