<?php

namespace Tests\Feature\Security;

use App\Models\AccountLoginEvent;
use App\Models\AccountLoginSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithLoginSecurity;
use Tests\TestCase;

class LoginHistoryTest extends TestCase
{
    use InteractsWithLoginSecurity;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_a_wrong_password_is_recorded_as_a_failed_login_event(): void
    {
        $customer = $this->makeCustomer();

        $this->signInCustomer($customer, null, ['password' => 'not-the-password'])->assertStatus(422);

        $event = AccountLoginEvent::query()->sole();
        $this->assertSame(AccountLoginEvent::RESULT_FAILURE, $event->result);
        $this->assertSame('invalid_password', $event->failure_reason);
        $this->assertSame($customer->id, $event->authenticatable_id);
        $this->assertSame(0, AccountLoginSession::query()->count());
    }

    public function test_an_attempt_for_an_unknown_account_is_recorded_without_an_account_reference(): void
    {
        $this->withHeader('User-Agent', self::CHROME_WINDOWS)
            ->postJson('/api/v1/customers/login', [
                'email' => 'nobody@example.test',
                'password' => 'whatever-2026',
            ])->assertStatus(422);

        $event = AccountLoginEvent::query()->sole();
        $this->assertNull($event->authenticatable_id);
        $this->assertSame('unknown_account', $event->failure_reason);
        $this->assertSame('nobody@example.test', $event->attempted_identifier);
    }

    public function test_a_remember_me_session_is_flagged_on_the_session_record(): void
    {
        $customer = $this->makeCustomer();

        $response = $this->signInCustomer($customer, null, ['remember' => true])->assertOk();

        $this->assertNull($response->json('data.token'));
        $this->assertNotNull($this->rememberCookie($response, 'sd_customer_remember'));

        $session = AccountLoginSession::query()->sole();
        $this->assertTrue($session->remember_me);
        $this->assertNotNull($session->expires_at);
    }

    public function test_login_history_is_scoped_to_the_signed_in_account(): void
    {
        $first = $this->makeCustomer();
        $second = $this->makeCustomer();

        $this->signInCustomer($first)->assertOk();
        $secondLogin = $this->signInCustomer($second)->assertOk();

        $this->withToken($this->token($secondLogin))
            ->getJson('/api/v1/customer/security/login-events')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.events.0.device.category', 'Desktop or laptop');
    }

    public function test_login_history_is_paginated_and_filterable(): void
    {
        $customer = $this->makeCustomer();

        $first = $this->signInCustomer($customer)->assertOk();
        $cookie = $this->deviceCookie($first);
        $second = $this->signInCustomer($customer, $cookie)->assertOk();
        $this->signInCustomer($customer, $cookie, ['password' => 'wrong-password-2026'])->assertStatus(422);

        $token = $this->token($second);

        $this->withToken($token)
            ->getJson('/api/v1/customer/security/login-events?per_page=2')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonCount(2, 'data.events');

        $this->withToken($token)
            ->getJson('/api/v1/customer/security/login-events?result=failure')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.events.0.result', 'failure');
    }

    public function test_a_login_after_a_second_factor_is_recorded_with_its_method(): void
    {
        $customer = $this->makeCustomer();

        // A confirmed authenticator enrollment, created directly: the point of
        // this test is the completed two-step sign-in, not the enrollment flow.
        $setting = \App\Models\TwoFactorSetting::query()->create([
            'authenticatable_type' => $customer->getMorphClass(),
            'authenticatable_id' => $customer->id,
            'secret' => (new \PragmaRX\Google2FA\Google2FA)->generateSecretKey(32),
            'confirmed_at' => now(),
            'last_used_counter' => null,
        ]);

        $pending = $this->withHeader('User-Agent', self::CHROME_WINDOWS)
            ->postJson('/api/v1/customers/login', [
                'email' => $customer->email,
                'password' => 'correct-horse-2026',
            ])
            ->assertOk()
            ->assertJsonPath('data.two_factor_required', true);

        $this->assertNull($pending->json('data.token'), 'Password verification alone must not issue a session.');
        $this->assertSame(0, AccountLoginSession::query()->count());

        $challenge = $pending->json('data.challenge');

        $this->postJson('/api/v1/customers/login/two-factor', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => (new \PragmaRX\Google2FA\Google2FA)->getCurrentOtp($setting->secret),
        ])->assertOk()->assertJsonPath('data.authentication_method', 'password_totp');

        $event = AccountLoginEvent::query()->where('result', 'success')->sole();
        $this->assertSame('password_totp', $event->auth_method);
        $this->assertTrue(AccountLoginSession::query()->sole()->mfa_satisfied);
    }
}
