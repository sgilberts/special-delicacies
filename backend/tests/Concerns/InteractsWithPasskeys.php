<?php

namespace Tests\Concerns;

use App\Models\Customer;
use App\Models\TwoFactorSetting;
use App\Models\User;
use App\Services\ApiTokenSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\SoftwareAuthenticator;

trait InteractsWithPasskeys
{
    protected const PASSKEY_PASSWORD = 'correct-horse-2026';

    protected function configureWebAuthn(): void
    {
        config([
            'webauthn.rp_id' => 'special-delicacies.local',
            'webauthn.allowed_origins' => ['https://special-delicacies.local'],
            'webauthn.staff_passkey_satisfies_mfa' => false,
            'webauthn.customer_passkey_satisfies_mfa' => false,
        ]);
    }

    protected function authenticator(): SoftwareAuthenticator
    {
        return SoftwareAuthenticator::create(
            (string) config('webauthn.rp_id'),
            (string) config('webauthn.allowed_origins')[0],
        );
    }

    protected function staffToken(User $staff): string
    {
        return app(ApiTokenSession::class)->issue($staff, 'admin-token', false)['token'];
    }

    protected function customerToken(Customer $customer): string
    {
        return app(ApiTokenSession::class)->issue($customer, 'customer-session', false)['token'];
    }

    /** Send the next request as the bearer token, resolving the guard fresh. */
    protected function asToken(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    /**
     * Give the account a known authenticator secret so re-authentication can be
     * completed deterministically. Staff accounts are already enrolled by the
     * base test case with a random secret, so the row is updated in place.
     */
    protected function enrollTwoFactor(Model $account, string $secret = 'JBSWY3DPEHPK3PXP'): string
    {
        TwoFactorSetting::query()->updateOrCreate(
            [
                'authenticatable_type' => $account->getMorphClass(),
                'authenticatable_id' => $account->getKey(),
            ],
            ['secret' => $secret, 'confirmed_at' => now(), 'last_used_counter' => null],
        );

        return $secret;
    }

    /** Remove the confirmed authenticator, modelling a staff account without a factor. */
    protected function unenrollTwoFactor(Model $account): void
    {
        TwoFactorSetting::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->delete();
    }

    /** Current authenticator code, with the replay counter reset for repeat use. */
    protected function totp(Model $account): string
    {
        TwoFactorSetting::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->update(['last_used_counter' => null]);

        $secret = TwoFactorSetting::query()
            ->where('authenticatable_type', $account->getMorphClass())
            ->where('authenticatable_id', $account->getKey())
            ->firstOrFail()
            ->secret;

        return (new Google2FA)->getCurrentOtp($secret);
    }

    /** @return array<string, mixed> */
    protected function startRegistration(string $token, string $base, Model $account, array $payload = []): array
    {
        $response = $this->asToken($token)->postJson($base.'/options', array_merge([
            'password' => self::PASSKEY_PASSWORD,
            'code' => $account->hasEnabledTwoFactor() ? $this->totp($account) : null,
        ], $payload));

        $response->assertOk();

        return (array) $response->json('data');
    }

    /**
     * @param  array<string, mixed>  $ceremony
     */
    protected function completeRegistration(
        string $token,
        string $base,
        SoftwareAuthenticator $authenticator,
        array $ceremony,
        array $payload = [],
        ?int $flags = null,
    ): TestResponse {
        return $this->asToken($token)->postJson($base, array_merge([
            'challenge_id' => $ceremony['challenge']['challenge_id'],
            'token' => $ceremony['challenge']['token'],
            'label' => 'Test Device',
            'credential' => $authenticator->register($ceremony['options'], $flags),
        ], $payload));
    }

    protected function registerPasskey(
        string $token,
        string $base,
        Model $account,
        SoftwareAuthenticator $authenticator,
        string $label = 'Test Device',
    ): TestResponse {
        $ceremony = $this->startRegistration($token, $base, $account);

        return $this->completeRegistration($token, $base, $authenticator, $ceremony, ['label' => $label]);
    }

    /** @return array<string, mixed> */
    protected function startAuthentication(string $accountType, ?string $identifier = null): array
    {
        $response = $this->postJson('/api/v1/auth/passkeys/authentication/options', [
            'account_type' => $accountType,
            'identifier' => $identifier,
        ]);

        $response->assertOk();

        return (array) $response->json('data');
    }

    /**
     * @param  array<string, mixed>  $ceremony
     */
    protected function verifyAuthentication(
        SoftwareAuthenticator $authenticator,
        array $ceremony,
        array $payload = [],
        ?int $signCount = 0,
        ?int $flags = null,
        bool $corruptSignature = false,
    ): TestResponse {
        return $this->postJson('/api/v1/auth/passkeys/authentication/verify', array_merge([
            'account_type' => $ceremony['account_type'],
            'challenge_id' => $ceremony['challenge']['challenge_id'],
            'token' => $ceremony['challenge']['token'],
            'credential' => $authenticator->assert($ceremony['options'], $signCount, $flags, $corruptSignature),
        ], $payload));
    }
}
