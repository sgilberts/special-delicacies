<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\TwoFactorRecoveryCode;
use App\Models\TwoFactorSetting;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\InteractsWithTwoFactor;
use Tests\TestCase;

class TwoFactorCustomerTest extends TestCase
{
    use InteractsWithTwoFactor;
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);

        $this->customer = Customer::create([
            'name' => 'Ama Mensah',
            'phone' => '0244000111',
            'email' => 'ama.twofactor@example.test',
            'password' => bcrypt('correct-horse-2026'),
            'is_active' => true,
        ]);
    }

    public function test_customer_without_two_factor_logs_in_normally(): void
    {
        $this->postJson('/api/v1/customers/login', [
            'email' => $this->customer->email,
            'password' => 'correct-horse-2026',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['token', 'customer' => ['id', 'email']]]);
    }

    public function test_enrollment_requires_the_account_password(): void
    {
        $token = $this->customerToken();

        $this->authAs($token)->postJson('/api/v1/customer/security/two-factor/start', [
            'password' => 'not-the-password',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->assertNull($this->setting());
    }

    public function test_pending_enrollment_does_not_activate_two_factor(): void
    {
        $token = $this->customerToken();
        $this->authAs($token)->postJson('/api/v1/customer/security/two-factor/start', [
            'password' => 'correct-horse-2026',
        ])->assertOk()->assertJsonPath('data.secret', fn ($secret) => is_string($secret) && strlen($secret) >= 16);

        $this->authAs($token)->getJson('/api/v1/customer/security/two-factor')
            ->assertOk()->assertJsonPath('data.enabled', false);

        // The password step still completes because 2FA was never confirmed.
        $this->postJson('/api/v1/customers/login', [
            'email' => $this->customer->email,
            'password' => 'correct-horse-2026',
        ])->assertOk()->assertJsonStructure(['data' => ['token']]);
    }

    public function test_wrong_confirmation_code_does_not_activate_two_factor(): void
    {
        $token = $this->customerToken();
        $this->authAs($token)->postJson('/api/v1/customer/security/two-factor/start', ['password' => 'correct-horse-2026']);

        $this->authAs($token)->postJson('/api/v1/customer/security/two-factor/confirm', ['code' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertFalse($this->setting()->isConfirmed());
    }

    public function test_correct_code_activates_two_factor_and_returns_recovery_codes_once(): void
    {
        [$secret, $codes, $token] = $this->enrollViaApi();

        $this->assertCount(10, $codes);
        $this->assertTrue($this->setting()->fresh()->isConfirmed());

        $status = $this->authAs($token)->getJson('/api/v1/customer/security/two-factor')->assertOk();
        $status->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.recovery_codes_remaining', 10)
            ->assertJsonMissingPath('data.secret');

        // The plaintext codes exist only in the generation response.
        $this->getJson('/api/v1/customer/profile')->assertOk()->assertJsonMissingPath('data.secret');
        $this->getJson('/api/v1/customer/security/events')->assertOk()->assertJsonPath('data.events.0.event', 'two_factor_enrollment_completed');
    }

    public function test_authenticator_secret_is_encrypted_at_rest(): void
    {
        [$secret] = $this->enrollViaApi();

        $raw = DB::table('two_factor_settings')->value('secret');
        $this->assertNotSame($secret, $raw);
        $this->assertStringNotContainsString($secret, (string) $raw);
        $this->assertSame($secret, $this->setting()->fresh()->secret);
    }

    public function test_enrolled_customer_must_pass_the_second_factor(): void
    {
        [$secret] = $this->enrollViaApi();

        $login = $this->postJson('/api/v1/customers/login', [
            'email' => $this->customer->email,
            'password' => 'correct-horse-2026',
        ])->assertOk()
            ->assertJsonPath('data.two_factor_required', true)
            ->assertJsonStructure(['data' => ['challenge' => ['challenge_id', 'token', 'expires_at']]]);

        // Password alone issues no session and reveals no account data.
        $this->assertNull($login->json('data.token'));
        $this->assertNull($login->json('data.customer'));

        $challenge = $login->json('data.challenge');

        $this->postJson('/api/v1/customers/login/two-factor', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => $this->currentTotp($this->customer),
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['token', 'customer' => ['email']]]);
    }

    public function test_wrong_authenticator_code_is_rejected_and_counts_an_attempt(): void
    {
        $this->enrollViaApi();
        $challenge = $this->startCustomerChallenge();

        $this->postJson('/api/v1/customers/login/two-factor', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => '123456',
        ])->assertStatus(422)->assertJsonPath('code', 'two_factor_invalid_code');

        $this->assertSame(1, (int) DB::table('two_factor_challenges')->where('public_id', $challenge['challenge_id'])->value('failed_attempts'));
    }

    public function test_invalid_code_format_is_rejected(): void
    {
        $this->enrollViaApi();
        $challenge = $this->startCustomerChallenge();

        $this->postJson('/api/v1/customers/login/two-factor', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => 'abcdef',
        ])->assertStatus(422);
    }

    public function test_expired_challenge_is_rejected(): void
    {
        $this->enrollViaApi();
        $challenge = $this->startCustomerChallenge();

        $this->travel(6)->minutes();

        $this->postJson('/api/v1/customers/login/two-factor', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => $this->currentTotp($this->customer),
        ])->assertStatus(422)->assertJsonValidationErrors('challenge');
    }

    public function test_pending_challenge_token_cannot_access_protected_endpoints(): void
    {
        $this->enrollViaApi();
        $challenge = $this->startCustomerChallenge();

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$challenge['token'])
            ->getJson('/api/v1/customer/profile')
            ->assertUnauthorized();
    }

    public function test_recovery_code_completes_login_and_cannot_be_reused(): void
    {
        [, $codes] = $this->enrollViaApi();

        $challenge = $this->startCustomerChallenge();
        $this->postJson('/api/v1/customers/login/two-factor', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'recovery_code' => $codes[0],
        ])->assertOk()->assertJsonPath('data.recovery_codes_remaining', 9);

        $challenge = $this->startCustomerChallenge();
        $this->postJson('/api/v1/customers/login/two-factor', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'recovery_code' => $codes[0],
        ])->assertStatus(422)->assertJsonPath('code', 'two_factor_invalid_code');
    }

    public function test_recovery_codes_are_stored_as_hashes(): void
    {
        [, $codes] = $this->enrollViaApi();

        $stored = TwoFactorRecoveryCode::query()->pluck('code_hash')->all();
        $this->assertCount(10, $stored);

        foreach ($stored as $hash) {
            $this->assertSame(64, strlen($hash));
            $this->assertNotContains($hash, $codes);
        }
    }

    public function test_regenerating_recovery_codes_invalidates_the_previous_set(): void
    {
        [, $codes, $token] = $this->enrollViaApi();

        $regenerated = $this->authAs($token)->postJson('/api/v1/customer/security/two-factor/recovery-codes', [
            'password' => 'correct-horse-2026',
        ])->assertOk()->json('data.recovery_codes');

        $this->assertNotEquals($codes[0], $regenerated[0]);

        $challenge = $this->startCustomerChallenge();
        $this->postJson('/api/v1/customers/login/two-factor', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'recovery_code' => $codes[0],
        ])->assertStatus(422);

        $challenge = $this->startCustomerChallenge();
        $this->postJson('/api/v1/customers/login/two-factor', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'recovery_code' => $regenerated[0],
        ])->assertOk();
    }

    public function test_disabling_requires_the_password_and_a_current_code(): void
    {
        [, , $token] = $this->enrollViaApi();

        $this->authAs($token)->postJson('/api/v1/customer/security/two-factor/disable', [
            'password' => 'wrong-password',
            'code' => $this->currentTotp($this->customer),
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->authAs($token)->postJson('/api/v1/customer/security/two-factor/disable', [
            'password' => 'correct-horse-2026',
            'code' => '000000',
        ])->assertStatus(422);

        $this->assertTrue($this->setting()->fresh()->isConfirmed());

        $this->authAs($token)->postJson('/api/v1/customer/security/two-factor/disable', [
            'password' => 'correct-horse-2026',
            'code' => $this->currentTotp($this->customer),
        ])->assertOk()->assertJsonPath('data.status.enabled', false);

        $this->assertNull($this->setting());
    }

    public function test_customer_security_settings_are_scoped_to_the_signed_in_account(): void
    {
        $this->enrollViaApi();

        $other = Customer::create([
            'name' => 'Other Customer',
            'phone' => '0244000222',
            'email' => 'other.twofactor@example.test',
            'password' => bcrypt('correct-horse-2026'),
            'is_active' => true,
        ]);

        $otherToken = $this->postJson('/api/v1/customers/login', [
            'email' => $other->email,
            'password' => 'correct-horse-2026',
        ])->json('data.token');

        $this->authAs($otherToken)->getJson('/api/v1/customer/security/two-factor')
            ->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_customer_and_staff_credentials_cannot_be_interchanged(): void
    {
        $customerToken = $this->customerToken();

        $this->authAs($customerToken)->getJson('/api/v1/auth/me')->assertForbidden();
    }

    /** @return array{0:string, 1:list<string>, 2:string} */
    private function enrollViaApi(): array
    {
        $token = $this->customerToken();

        $secret = $this->authAs($token)->postJson('/api/v1/customer/security/two-factor/start', [
            'password' => 'correct-horse-2026',
        ])->assertOk()->json('data.secret');

        $codes = $this->authAs($token)->postJson('/api/v1/customer/security/two-factor/confirm', [
            'code' => (new Google2FA)->getCurrentOtp($secret),
        ])->assertOk()->json('data.recovery_codes');

        return [$secret, $codes, $token];
    }

    private function customerToken(): string
    {
        return $this->postJson('/api/v1/customers/login', [
            'email' => $this->customer->email,
            'password' => 'correct-horse-2026',
        ])->assertOk()->json('data.token');
    }

    /** @return array{challenge_id:string, token:string} */
    private function startCustomerChallenge(): array
    {
        return $this->postJson('/api/v1/customers/login', [
            'email' => $this->customer->email,
            'password' => 'correct-horse-2026',
        ])->assertOk()->assertJsonPath('data.two_factor_required', true)->json('data.challenge');
    }

    private function authAs(string $token): static
    {
        // A fresh request in production re-resolves the guard; the test client
        // keeps the same application instance, so forget the cached guard.
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function setting(): ?TwoFactorSetting
    {
        return TwoFactorSetting::query()
            ->where('authenticatable_type', $this->customer->getMorphClass())
            ->where('authenticatable_id', $this->customer->id)
            ->first();
    }
}
