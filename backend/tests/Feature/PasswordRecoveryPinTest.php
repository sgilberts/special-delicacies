<?php

namespace Tests\Feature;

use App\Contracts\SmsOtpDelivery;
use App\Mail\PasswordRecoveryMail;
use App\Models\AccountSecurityChallenge;
use App\Models\Customer;
use App\Models\RestaurantSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\PasswordRecoveryLimiter;
use App\Services\TwoFactor\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The email → six-digit PIN → new password journey for both account types. */
class PasswordRecoveryPinTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'a-brand-new-password';

    protected function setUp(): void
    {
        parent::setUp();
        // Cooldowns are whole seconds. A real clock ticking over between two
        // requests reports 59 instead of 60, so time only moves when a test says.
        $this->freezeSecond();
        Mail::fake();
        // The per-minute route limit is exercised separately from PIN policy.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    public static function accountTypes(): array
    {
        return [
            'customer' => ['customer', '/api/v1/customers/password'],
            'staff' => ['staff', '/api/v1/auth/password'],
        ];
    }

    #[DataProvider('accountTypes')]
    public function test_a_correct_pin_authorises_exactly_one_reset(string $type, string $base): void
    {
        $account = $this->account($type);
        $account->createToken('open-session');
        $pin = $this->requestPin($base, $account->email);

        $transaction = $this->verify($base, $account->email, $pin)
            ->assertOk()
            ->assertJsonPath('data.expires_in', 600)
            ->json('data');
        $payload = $this->resetPayload($transaction);

        $this->postJson("$base/reset", $payload)->assertOk()->assertJsonMissingPath('data.token');
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $account->fresh()->password));
        $this->assertSame(0, $account->tokens()->count(), 'Existing sessions end after a reset.');

        // Neither the transaction nor the PIN can be used a second time.
        $this->postJson("$base/reset", $payload)->assertUnprocessable();
        $this->verify($base, $account->email, $pin)->assertUnprocessable();
        $this->postJson($type === 'staff' ? '/api/v1/auth/login' : '/api/v1/customers/login', ['email' => $account->email, 'password' => self::NEW_PASSWORD])->assertOk();
    }

    #[DataProvider('accountTypes')]
    public function test_a_spent_pin_is_refused_before_the_password_is_changed(string $type, string $base): void
    {
        $account = $this->account($type);
        $pin = $this->requestPin($base, $account->email);

        $this->verify($base, $account->email, $pin)->assertOk();
        $this->verify($base, $account->email, $pin)->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    #[DataProvider('accountTypes')]
    public function test_wrong_pins_are_refused_and_exhaust_the_challenge(string $type, string $base): void
    {
        $account = $this->account($type);
        $pin = $this->requestPin($base, $account->email);
        $wrong = $pin === '111111' ? '222222' : '111111';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->verify($base, $account->email, $wrong)->assertUnprocessable();
        }

        $this->verify($base, $account->email, $pin)->assertUnprocessable();
        $this->assertTrue(Hash::check('original-password', $account->fresh()->password));
    }

    #[DataProvider('accountTypes')]
    public function test_the_issued_expiry_is_the_enforced_expiry(string $type, string $base): void
    {
        RestaurantSetting::setValue('recovery_otp_expiry_minutes', '3', 'communication');
        RestaurantSetting::setValue('recovery_mode', 'email', 'communication');
        RestaurantSetting::setValue('email_enabled', '1', 'communication');
        $account = $this->account($type);

        $response = $this->postJson("$base/forgot", ['email' => $account->email])->assertAccepted();
        $expiresIn = $response->json('data.expires_in');
        $this->assertSame(180, $expiresIn);
        $pin = $this->latestPin();

        $this->travel($expiresIn + 1)->seconds();
        $this->verify($base, $account->email, $pin)->assertUnprocessable();
    }

    #[DataProvider('accountTypes')]
    public function test_the_reset_transaction_expires(string $type, string $base): void
    {
        $account = $this->account($type);
        $transaction = $this->verify($base, $account->email, $this->requestPin($base, $account->email))->json('data');

        $this->travel($transaction['expires_in'] + 1)->seconds();
        $this->postJson("$base/reset", $this->resetPayload($transaction))->assertUnprocessable();
        $this->assertTrue(Hash::check('original-password', $account->fresh()->password));
    }

    #[DataProvider('accountTypes')]
    public function test_resend_waits_for_the_cooldown_and_replaces_the_old_pin(string $type, string $base): void
    {
        $account = $this->account($type);
        $first = $this->requestPin($base, $account->email);

        $this->postJson("$base/forgot", ['email' => $account->email])
            ->assertStatus(429)
            ->assertJsonPath('code', 'recovery_cooldown')
            ->assertJsonPath('data.resend_in', PasswordRecoveryLimiter::COOLDOWN_SECONDS);
        Mail::assertSentCount(1);

        $this->travel(PasswordRecoveryLimiter::COOLDOWN_SECONDS)->seconds();
        $second = $this->requestPin($base, $account->email);
        Mail::assertSentCount(2);

        if ($first !== $second) {
            $this->verify($base, $account->email, $first)->assertUnprocessable();
        }
        $this->verify($base, $account->email, $second)->assertOk();
    }

    #[DataProvider('accountTypes')]
    public function test_unknown_accounts_get_the_same_answers(string $type, string $base): void
    {
        $account = $this->account($type);
        $unknown = 'nobody@example.test';

        foreach (['assertAccepted', 'assertTooManyRequests'] as $expected) {
            $known = $this->postJson("$base/forgot", ['email' => $account->email])->{$expected}();
            $missing = $this->postJson("$base/forgot", ['email' => $unknown])->{$expected}();
            $this->assertSame($known->json(), $missing->json());
        }

        $wrong = $this->latestPin() === '111111' ? '222222' : '111111';
        $this->assertSame(
            $this->verify($base, $account->email, $wrong)->assertUnprocessable()->json(),
            $this->verify($base, $unknown, $wrong)->assertUnprocessable()->json(),
        );
    }

    #[DataProvider('accountTypes')]
    public function test_requests_are_capped_per_address(string $type, string $base): void
    {
        for ($request = 0; $request < 5; $request++) {
            $this->postJson("$base/forgot", ['email' => 'someone@example.test'])->assertAccepted();
            $this->travel(61)->seconds();
        }

        $this->postJson("$base/forgot", ['email' => 'someone@example.test'])->assertTooManyRequests();
    }

    #[DataProvider('accountTypes')]
    public function test_input_and_password_policy_are_enforced(string $type, string $base): void
    {
        $account = $this->account($type);
        $this->postJson("$base/forgot", ['email' => 'not-an-email'])->assertJsonValidationErrors('email');
        $transaction = $this->verify($base, $account->email, $this->requestPin($base, $account->email))->json('data');

        $this->postJson("$base/reset", ['password' => 'short', 'password_confirmation' => 'short'] + $this->resetPayload($transaction))
            ->assertJsonValidationErrors('password');
        $this->postJson("$base/reset", ['password_confirmation' => 'something-else'] + $this->resetPayload($transaction))
            ->assertJsonValidationErrors('password');
        // A rejected password does not spend the transaction.
        $this->postJson("$base/reset", $this->resetPayload($transaction))->assertOk();
    }

    public function test_a_pin_and_transaction_never_cross_between_customer_and_staff(): void
    {
        $customer = $this->account('customer');
        User::factory()->create(['email' => $customer->email, 'password' => 'original-password', 'is_active' => true]);
        $pin = $this->requestPin('/api/v1/customers/password', $customer->email);

        $this->verify('/api/v1/auth/password', $customer->email, $pin)->assertUnprocessable();
        $transaction = $this->verify('/api/v1/customers/password', $customer->email, $pin)->assertOk()->json('data');
        $this->postJson('/api/v1/auth/password/reset', $this->resetPayload($transaction))->assertUnprocessable();
    }

    public function test_a_reset_does_not_bypass_staff_two_factor(): void
    {
        $staff = $this->account('staff');
        $this->assertTrue(app(TwoFactorService::class)->isEnabled($staff));
        $base = '/api/v1/auth/password';
        $transaction = $this->verify($base, $staff->email, $this->requestPin($base, $staff->email))->json('data');
        $this->postJson("$base/reset", $this->resetPayload($transaction))->assertOk();

        $this->postJson('/api/v1/auth/login', ['email' => $staff->email, 'password' => self::NEW_PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.two_factor_required', true)
            ->assertJsonMissingPath('data.token');
    }

    public function test_the_phone_pin_opens_the_same_reset_transaction(): void
    {
        $sms = new class implements SmsOtpDelivery {
            public string $message = '';

            public function send(string $phone, string $message): void
            {
                $this->message = $message;
            }
        };
        $this->app->instance(SmsOtpDelivery::class, $sms);
        $customer = $this->account('customer');
        $base = '/api/v1/customers/password';

        $this->postJson("$base/phone/forgot", ['phone' => $customer->phone])->assertAccepted();
        preg_match('/code is (\d{6})/', $sms->message, $match);

        $transaction = $this->postJson("$base/pin/verify", ['phone' => '+233 20 555 0101', 'code' => $match[1]])->assertOk()->json('data');
        $this->postJson("$base/reset", $this->resetPayload($transaction))->assertOk();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $customer->fresh()->password));
    }

    public function test_an_unconfigured_mailer_is_reported_instead_of_a_false_success(): void
    {
        config(['mail.default' => 'log']);
        $this->account('customer');

        $this->postJson('/api/v1/customers/password/forgot', ['email' => 'nobody@example.test'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'recovery_unavailable');
        $this->assertSame(0, AccountSecurityChallenge::count());
    }

    private function account(string $type): Customer|User
    {
        if ($type === 'staff') {
            $staff = User::factory()->create(['email' => 'pin-staff@example.test', 'password' => 'original-password', 'is_active' => true]);
            $staff->roles()->attach(Role::firstOrCreate(['slug' => 'waiter-waitress'], ['name' => 'Waiter']));

            return $staff;
        }

        return Customer::create([
            'name' => 'Pin Customer', 'email' => 'pin-customer@example.test', 'phone' => '0205550101',
            'password' => 'original-password', 'is_active' => true,
        ]);
    }

    private function requestPin(string $base, string $email): string
    {
        $this->postJson("$base/forgot", ['email' => $email])->assertAccepted();

        return $this->latestPin();
    }

    private function latestPin(): string
    {
        return Mail::sent(PasswordRecoveryMail::class)->last()->code;
    }

    private function verify(string $base, string $email, string $pin): TestResponse
    {
        return $this->postJson("$base/pin/verify", ['email' => $email, 'code' => $pin]);
    }

    private function resetPayload(array $transaction): array
    {
        return [
            'challenge_id' => $transaction['challenge_id'],
            'token' => $transaction['token'],
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ];
    }
}
