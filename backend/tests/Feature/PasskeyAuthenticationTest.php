<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithPasskeys;
use Tests\Support\SoftwareAuthenticator;
use Tests\TestCase;

class PasskeyAuthenticationTest extends TestCase
{
    use InteractsWithPasskeys;
    use RefreshDatabase;

    private const CUSTOMER_BASE = '/api/v1/customer/security/passkeys';

    private const STAFF_BASE = '/api/v1/auth/passkeys';

    private Customer $customer;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->configureWebAuthn();

        $this->customer = $this->makeCustomer('ama.passkey@example.test', '0244000222');
        $this->staff = $this->makeStaff('waiter.passkey@example.test', 'waiter-waitress');
        $this->enrollTwoFactor($this->staff);
    }

    public function test_a_customer_signs_in_with_a_passkey_and_receives_a_customer_session(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);

        $ceremony = $this->startAuthentication('customer');

        $response = $this->verifyAuthentication($authenticator, $ceremony)->assertOk();

        $this->assertNull($response->json('data.two_factor_required'));
        $this->assertSame('passkey', $response->json('data.authentication_method'));
        $this->assertSame($this->customer->email, $response->json('data.customer.email'));

        $token = $response->json('data.token');
        $this->assertIsString($token);

        $this->asToken($token)->getJson('/api/v1/customer/profile')
            ->assertOk()
            ->assertJsonPath('data.email', $this->customer->email);
    }

    public function test_a_staff_member_signs_in_with_a_passkey_and_then_completes_the_existing_second_factor(): void
    {
        $authenticator = $this->registerStaffPasskey($this->staff);

        $ceremony = $this->startAuthentication('staff');
        $response = $this->verifyAuthentication($authenticator, $ceremony)->assertOk();

        // The approved staff policy still requires the authenticator step.
        $response->assertJsonPath('data.two_factor_required', true)
            ->assertJsonPath('data.authentication_method', 'passkey');
        $this->assertNull($response->json('data.token'));

        $challenge = $response->json('data.challenge');
        $completed = $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => $this->totp($this->staff),
        ])->assertOk();

        $this->asToken($completed->json('data.token'))
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.email', $this->staff->email);
    }

    public function test_a_staff_passkey_satisfies_mfa_only_when_the_policy_is_enabled(): void
    {
        config(['webauthn.staff_passkey_satisfies_mfa' => true]);
        $authenticator = $this->registerStaffPasskey($this->staff);

        $ceremony = $this->startAuthentication('staff');
        $response = $this->verifyAuthentication($authenticator, $ceremony)->assertOk();

        $this->assertNull($response->json('data.two_factor_required'));
        $this->assertIsString($response->json('data.token'));
        $this->assertDatabaseHas('account_security_events', [
            'user_id' => $this->staff->id,
            'event' => 'webauthn_passkey_satisfied_mfa',
        ]);
    }

    public function test_a_staff_member_without_enrolled_two_factor_is_routed_to_mandatory_enrollment(): void
    {
        $unenrolled = $this->makeStaff('unenrolled.passkey@example.test', 'waiter-waitress');
        $this->unenrollTwoFactor($unenrolled);
        $authenticator = $this->registerStaffPasskey($unenrolled);

        $ceremony = $this->startAuthentication('staff');
        $this->verifyAuthentication($authenticator, $ceremony)
            ->assertOk()
            ->assertJsonPath('data.two_factor_enrollment_required', true)
            ->assertJsonMissingPath('data.token');
    }

    public function test_a_customer_with_two_factor_still_completes_the_authenticator_step(): void
    {
        $this->enrollTwoFactor($this->customer);
        $authenticator = $this->registerCustomerPasskey($this->customer);

        $ceremony = $this->startAuthentication('customer');
        $response = $this->verifyAuthentication($authenticator, $ceremony)->assertOk()
            ->assertJsonPath('data.two_factor_required', true);

        $challenge = $response->json('data.challenge');
        $completed = $this->postJson('/api/v1/customers/login/two-factor', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => $this->totp($this->customer),
        ])->assertOk();

        $this->assertIsString($completed->json('data.token'));
    }

    public function test_a_remembered_passkey_sign_in_uses_the_existing_remember_cookie(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);
        $ceremony = $this->startAuthentication('customer');

        $response = $this->verifyAuthentication($authenticator, $ceremony, ['remember' => true])->assertOk();

        // Remembered sign-ins keep the null-token contract: the session lives in
        // an HttpOnly cookie, never in local storage.
        $this->assertNull($response->json('data.token'));
        $this->assertNotNull($response->getCookie('sd_customer_remember', false));
    }

    public function test_no_session_exists_before_the_assertion_is_verified(): void
    {
        $this->registerCustomerPasskey($this->customer);

        $before = $this->customer->tokens()->count();

        $ceremony = $this->startAuthentication('customer');

        $this->assertArrayNotHasKey('token', $ceremony);
        $this->assertSame($before, $this->customer->tokens()->count());
    }

    public function test_an_unknown_credential_is_rejected(): void
    {
        $this->registerCustomerPasskey($this->customer);

        $ceremony = $this->startAuthentication('customer');
        $stranger = $this->authenticator();

        $this->verifyAuthentication($stranger, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_an_invalid_signature_is_rejected(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);
        $ceremony = $this->startAuthentication('customer');

        $this->verifyAuthentication($authenticator, $ceremony, [], 0, null, corruptSignature: true)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_an_expired_authentication_challenge_is_rejected(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);
        $ceremony = $this->startAuthentication('customer');

        $this->travel(6)->minutes();

        $this->verifyAuthentication($authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('challenge');
    }

    public function test_a_replayed_authentication_challenge_is_rejected(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);
        $ceremony = $this->startAuthentication('customer');

        $this->verifyAuthentication($authenticator, $ceremony)->assertOk();

        $this->verifyAuthentication($authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('challenge');
    }

    public function test_a_revoked_credential_cannot_authenticate(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);

        $this->asToken($this->customerToken($this->customer))
            ->deleteJson(self::CUSTOMER_BASE.'/'.$this->credentialId($this->customer), [
                'password' => self::PASSKEY_PASSWORD,
            ])->assertOk();

        $ceremony = $this->startAuthentication('customer');

        $this->verifyAuthentication($authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_a_deactivated_account_cannot_authenticate_with_a_passkey(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);
        $this->customer->forceFill(['is_active' => false])->save();

        $ceremony = $this->startAuthentication('customer');

        $this->verifyAuthentication($authenticator, $ceremony)
            ->assertForbidden()
            ->assertJsonPath('success', false);
    }

    public function test_a_wrong_user_handle_is_rejected(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);
        $authenticator->userHandleOverride = str_repeat('a', 64);

        $ceremony = $this->startAuthentication('customer');

        $this->verifyAuthentication($authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_authentication_from_a_different_origin_is_rejected(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);
        $authenticator->originOverride = 'https://evil.example';

        $ceremony = $this->startAuthentication('customer');

        $this->verifyAuthentication($authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_authentication_for_a_different_relying_party_is_rejected(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);
        $authenticator->rpIdOverride = 'evil.example';

        $ceremony = $this->startAuthentication('customer');

        $this->verifyAuthentication($authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_user_verification_is_required(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);
        $ceremony = $this->startAuthentication('customer');

        // User present only.
        $this->verifyAuthentication($authenticator, $ceremony, [], 0, 0x01)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_user_presence_is_required(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);
        $ceremony = $this->startAuthentication('customer');

        // User verified but not present.
        $this->verifyAuthentication($authenticator, $ceremony, [], 0, 0x04)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_a_customer_passkey_cannot_authenticate_a_staff_account(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);

        $ceremony = $this->startAuthentication('staff');

        $this->verifyAuthentication($authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_a_staff_passkey_cannot_authenticate_a_customer_account(): void
    {
        $authenticator = $this->registerStaffPasskey($this->staff);

        $ceremony = $this->startAuthentication('customer');

        $this->verifyAuthentication($authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential')
            ->assertJsonMissingPath('data.token');
    }

    public function test_an_invalid_second_factor_after_a_verified_passkey_issues_no_session(): void
    {
        $authenticator = $this->registerStaffPasskey($this->staff);

        $ceremony = $this->startAuthentication('staff');
        $challenge = $this->verifyAuthentication($authenticator, $ceremony)
            ->assertOk()
            ->assertJsonPath('data.two_factor_required', true)
            ->json('data.challenge');

        $tokensBefore = DB::table('personal_access_tokens')->count();

        $rejected = $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => '000000',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'two_factor_invalid_code');

        $rejected->assertJsonMissingPath('data.token');

        // A rejected second factor never mints a session token.
        $this->assertSame($tokensBefore, DB::table('personal_access_tokens')->count());
    }

    public function test_a_credential_from_another_account_is_rejected_when_an_identifier_is_given(): void
    {
        $authenticator = $this->registerCustomerPasskey($this->customer);

        $other = $this->makeCustomer('kofi.passkey@example.test', '0244000333');
        $this->registerCustomerPasskey($other);

        $ceremony = $this->startAuthentication('customer', $other->email);

        $this->verifyAuthentication($authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_a_super_administrator_passkey_login_is_not_weaker_than_the_staff_policy(): void
    {
        $admin = $this->makeStaff('superadmin.passkey@example.test', 'super-admin');
        $this->enrollTwoFactor($admin);
        $authenticator = $this->registerStaffPasskey($admin);

        $ceremony = $this->startAuthentication('staff');
        $this->verifyAuthentication($authenticator, $ceremony)
            ->assertOk()
            ->assertJsonPath('data.two_factor_required', true)
            ->assertJsonMissingPath('data.token');
    }

    public function test_a_synced_passkey_with_a_zero_signature_counter_is_accepted(): void
    {
        $authenticator = $this->authenticator();

        // UP | UV | AT | BE | BS — a backup-eligible, backed-up (synced) passkey.
        $ceremony = $this->startRegistration(
            $this->customerToken($this->customer),
            self::CUSTOMER_BASE,
            $this->customer,
        );
        $this->completeRegistration(
            $this->customerToken($this->customer),
            self::CUSTOMER_BASE,
            $authenticator,
            $ceremony,
            ['label' => 'Synced passkey'],
            flags: 0x45 | 0x08 | 0x10,
        )->assertCreated()->assertJsonPath('data.passkey.backup_eligible', true);

        // A synced passkey reports a zero counter on every ceremony; it must not
        // be treated as a cloned hardware key.
        $first = $this->verifyAuthentication($authenticator, $this->startAuthentication('customer'), [], 0, 0x05 | 0x08 | 0x10);
        $first->assertOk();

        $second = $this->verifyAuthentication($authenticator, $this->startAuthentication('customer'), [], 0, 0x05 | 0x08 | 0x10);
        $second->assertOk();
    }

    public function test_logout_invalidates_the_passkey_session(): void
    {
        $authenticator = $this->registerStaffPasskey($this->staff);

        $ceremony = $this->startAuthentication('staff');
        $challenge = $this->verifyAuthentication($authenticator, $ceremony)->json('data.challenge');

        $token = $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => $this->totp($this->staff),
        ])->assertOk()->json('data.token');

        $this->asToken($token)->postJson('/api/v1/auth/logout')->assertOk();

        $this->asToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    private function makeCustomer(string $email, string $phone): Customer
    {
        return Customer::create([
            'name' => 'Passkey Customer',
            'phone' => $phone,
            'email' => $email,
            'password' => bcrypt(self::PASSKEY_PASSWORD),
            'is_active' => true,
        ]);
    }

    private function makeStaff(string $email, string $role): User
    {
        $staff = User::factory()->create([
            'email' => $email,
            'password' => bcrypt(self::PASSKEY_PASSWORD),
            'is_active' => true,
        ]);
        $staff->roles()->attach(Role::where('slug', $role)->firstOrFail());

        return $staff;
    }

    private function registerCustomerPasskey(Customer $customer): SoftwareAuthenticator
    {
        $authenticator = $this->authenticator();

        $this->registerPasskey(
            $this->customerToken($customer),
            self::CUSTOMER_BASE,
            $customer,
            $authenticator,
        )->assertCreated();

        return $authenticator;
    }

    private function registerStaffPasskey(User $staff): SoftwareAuthenticator
    {
        $authenticator = $this->authenticator();

        $this->registerPasskey(
            $this->staffToken($staff),
            self::STAFF_BASE,
            $staff,
            $authenticator,
        )->assertCreated();

        return $authenticator;
    }

    private function credentialId(Customer|User $account): string
    {
        return (string) $account->activePasskeys()->firstOrFail()->public_id;
    }
}
