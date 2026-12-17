<?php

namespace Tests\Concerns;

use App\Models\Customer;
use App\Models\TwoFactorSetting;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;

trait InteractsWithLoginSecurity
{
    protected const CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    protected const SAFARI_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.2 Mobile/15E148 Safari/604.1';

    protected const CHROME_ANDROID = 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';

    /**
     * A production request is resolved by a fresh application; a test reuses one.
     * Forget the memoised guard user before every request so a bearer token is
     * re-evaluated exactly as it would be in production (this is what makes a
     * revoked token observably rejected).
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app['auth']->forgetGuards();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function makeCustomer(array $attributes = []): Customer
    {
        $verifiedAt = array_key_exists('email_verified_at', $attributes)
            ? $attributes['email_verified_at']
            : now();

        unset($attributes['email_verified_at']);

        $customer = Customer::create(array_merge([
            'name' => 'Ama Mensah',
            'email' => 'customer-'.bin2hex(random_bytes(4)).'@example.test',
            'phone' => '+2332'.random_int(10000000, 99999999),
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ], $attributes));

        if ($verifiedAt !== null) {
            $customer->forceFill(['email_verified_at' => $verifiedAt])->save();
        }

        return $customer->fresh();
    }

    /** The device recognition cookie value set by a login response. */
    protected function deviceCookie(TestResponse $response): ?string
    {
        $name = (string) config('login-security.device_cookie', 'sd_device');

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name && $cookie->getValue() !== '') {
                return $cookie->getValue();
            }
        }

        return null;
    }

    /** The remember-me cookie value set by a login response. */
    protected function rememberCookie(TestResponse $response, string $name): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name && $cookie->getValue() !== '') {
                return $cookie->getValue();
            }
        }

        return null;
    }

    /**
     * Sign a customer in through the real endpoint.
     *
     * @param  array{remember?:bool, user_agent?:string, password?:string}  $options
     */
    protected function signInCustomer(Customer $customer, ?string $device = null, array $options = []): TestResponse
    {
        // JSON requests send the prepared cookies only when credentials are
        // enabled, exactly as a browser would with a first-party request. A
        // sign-in request never carries a previous session's bearer token.
        $this->withCredentials();
        $this->withHeader('Authorization', '');
        $this->withHeader('User-Agent', $options['user_agent'] ?? self::CHROME_WINDOWS);

        if ($device !== null) {
            // The API stack does not run the cookie encryption middleware, so the
            // recognition identifier travels exactly as the browser holds it.
            $this->withUnencryptedCookie((string) config('login-security.device_cookie', 'sd_device'), $device);
        }

        return $this->postJson('/api/v1/customers/login', array_filter([
            'email' => $customer->email,
            'password' => $options['password'] ?? 'correct-horse-2026',
            'remember' => $options['remember'] ?? null,
        ], fn ($value) => $value !== null));
    }

    /**
     * Sign a staff member in through the real two-step endpoint.
     *
     * @param  array{user_agent?:string, password?:string}  $options
     */
    protected function signInStaff(User $staff, array $options = []): TestResponse
    {
        $this->withCredentials();
        $this->withHeader('Authorization', '');
        $this->withHeader('User-Agent', $options['user_agent'] ?? self::CHROME_WINDOWS);

        $first = $this->postJson('/api/v1/auth/login', [
            'email' => $staff->email,
            'password' => $options['password'] ?? 'correct-horse-2026',
        ]);

        if ($first->json('data.two_factor_required') !== true) {
            return $first;
        }

        $setting = TwoFactorSetting::query()
            ->where('authenticatable_type', $staff->getMorphClass())
            ->where('authenticatable_id', $staff->getKey())
            ->sole();

        TwoFactorSetting::query()->whereKey($setting->id)->update(['last_used_counter' => null]);

        $challenge = $first->json('data.challenge');

        return $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => (new Google2FA)->getCurrentOtp($setting->secret),
        ]);
    }

    protected function token(TestResponse $response): string
    {
        return (string) $response->json('data.token');
    }
}
