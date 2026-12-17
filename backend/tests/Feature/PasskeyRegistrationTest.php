<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Models\WebAuthnCredential;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPasskeys;
use Tests\TestCase;

class PasskeyRegistrationTest extends TestCase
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

        $this->customer = Customer::create([
            'name' => 'Ama Mensah',
            'phone' => '0244000222',
            'email' => 'ama.passkey@example.test',
            'password' => bcrypt(self::PASSKEY_PASSWORD),
            'is_active' => true,
        ]);

        $this->staff = User::factory()->create([
            'email' => 'waiter.passkey@example.test',
            'password' => bcrypt(self::PASSKEY_PASSWORD),
            'is_active' => true,
        ]);
        $this->staff->roles()->attach(Role::where('slug', 'waiter-waitress')->firstOrFail());
        $this->enrollTwoFactor($this->staff);
    }

    public function test_an_authenticated_customer_registers_a_passkey_for_their_own_account(): void
    {
        $authenticator = $this->authenticator();

        $response = $this->registerPasskey(
            $this->customerToken($this->customer),
            self::CUSTOMER_BASE,
            $this->customer,
            $authenticator,
            'My Android Phone',
        );

        $response->assertCreated()
            ->assertJsonPath('data.passkey.label', 'My Android Phone')
            ->assertJsonPath('data.passkey.status', 'active')
            ->assertJsonPath('data.passkey.type', 'passkey');

        $credential = WebAuthnCredential::query()->firstOrFail();
        $this->assertSame('customer', $credential->guard);
        $this->assertSame($this->customer->id, (int) $credential->authenticatable_id);
        $this->assertSame($authenticator->credentialIdBase64(), $credential->credential_id);
        // Only the public credential record is stored.
        $this->assertStringNotContainsString('private', strtolower($credential->credential_record));
        $this->assertSame(1, $this->customer->activePasskeys()->count());
    }

    public function test_an_authenticated_staff_member_registers_a_passkey_for_their_own_account(): void
    {
        $response = $this->registerPasskey(
            $this->staffToken($this->staff),
            self::STAFF_BASE,
            $this->staff,
            $this->authenticator(),
            'Office Laptop',
        );

        $response->assertCreated()->assertJsonPath('data.passkey.label', 'Office Laptop');

        $credential = WebAuthnCredential::query()->firstOrFail();
        $this->assertSame('staff', $credential->guard);
        $this->assertSame($this->staff->id, (int) $credential->authenticatable_id);
    }

    public function test_unauthenticated_registration_is_rejected(): void
    {
        $this->postJson(self::CUSTOMER_BASE.'/options', ['password' => self::PASSKEY_PASSWORD])
            ->assertUnauthorized();

        $this->postJson(self::STAFF_BASE.'/options', ['password' => self::PASSKEY_PASSWORD])
            ->assertUnauthorized();
    }

    public function test_registration_requires_the_account_password(): void
    {
        $this->asToken($this->customerToken($this->customer))
            ->postJson(self::CUSTOMER_BASE.'/options', ['password' => 'not-the-password'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertSame(0, WebAuthnCredential::query()->count());
    }

    public function test_staff_registration_requires_the_existing_second_factor(): void
    {
        $this->asToken($this->staffToken($this->staff))
            ->postJson(self::STAFF_BASE.'/options', ['password' => self::PASSKEY_PASSWORD])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    public function test_registration_challenge_expires(): void
    {
        $token = $this->customerToken($this->customer);
        $authenticator = $this->authenticator();
        $ceremony = $this->startRegistration($token, self::CUSTOMER_BASE, $this->customer);

        $this->travel(6)->minutes();

        $this->completeRegistration($token, self::CUSTOMER_BASE, $authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('challenge');
    }

    public function test_registration_challenge_cannot_be_reused(): void
    {
        $token = $this->customerToken($this->customer);
        $authenticator = $this->authenticator();
        $ceremony = $this->startRegistration($token, self::CUSTOMER_BASE, $this->customer);

        $this->completeRegistration($token, self::CUSTOMER_BASE, $authenticator, $ceremony)->assertCreated();

        $this->completeRegistration($token, self::CUSTOMER_BASE, $authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('challenge');
    }

    public function test_registration_from_a_different_origin_is_rejected(): void
    {
        $authenticator = $this->authenticator();
        $authenticator->originOverride = 'https://evil.example';

        $token = $this->customerToken($this->customer);
        $ceremony = $this->startRegistration($token, self::CUSTOMER_BASE, $this->customer);

        $this->completeRegistration($token, self::CUSTOMER_BASE, $authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');

        $this->assertSame(0, WebAuthnCredential::query()->count());
    }

    public function test_registration_for_a_different_relying_party_is_rejected(): void
    {
        $authenticator = $this->authenticator();
        $authenticator->rpIdOverride = 'evil.example';

        $token = $this->customerToken($this->customer);
        $ceremony = $this->startRegistration($token, self::CUSTOMER_BASE, $this->customer);

        $this->completeRegistration($token, self::CUSTOMER_BASE, $authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_registration_without_user_verification_is_rejected(): void
    {
        $token = $this->customerToken($this->customer);
        $ceremony = $this->startRegistration($token, self::CUSTOMER_BASE, $this->customer);

        // UP + AT only: the authenticator did not verify the user.
        $this->completeRegistration($token, self::CUSTOMER_BASE, $this->authenticator(), $ceremony, [], 0x41)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_duplicate_credential_registration_is_rejected(): void
    {
        $token = $this->customerToken($this->customer);
        $authenticator = $this->authenticator();

        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $authenticator)->assertCreated();

        $ceremony = $this->startRegistration($token, self::CUSTOMER_BASE, $this->customer);
        $this->completeRegistration($token, self::CUSTOMER_BASE, $authenticator, $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');

        $this->assertSame(1, WebAuthnCredential::query()->count());
    }

    public function test_a_customer_cannot_register_a_credential_for_another_customer(): void
    {
        $other = Customer::create([
            'name' => 'Kofi Boateng',
            'phone' => '0244000333',
            'email' => 'kofi.passkey@example.test',
            'password' => bcrypt(self::PASSKEY_PASSWORD),
            'is_active' => true,
        ]);

        // The challenge was issued to the first customer; the second customer's
        // session tries to redeem it.
        $ceremony = $this->startRegistration($this->customerToken($this->customer), self::CUSTOMER_BASE, $this->customer);

        $this->completeRegistration($this->customerToken($other), self::CUSTOMER_BASE, $this->authenticator(), $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('challenge');

        $this->assertSame(0, WebAuthnCredential::query()->count());
    }

    public function test_a_staff_member_cannot_register_a_credential_for_another_staff_account(): void
    {
        $other = User::factory()->create([
            'email' => 'other.staff@example.test',
            'password' => bcrypt(self::PASSKEY_PASSWORD),
            'is_active' => true,
        ]);
        $other->roles()->attach(Role::where('slug', 'waiter-waitress')->firstOrFail());
        $this->enrollTwoFactor($other);

        $ceremony = $this->startRegistration($this->staffToken($this->staff), self::STAFF_BASE, $this->staff);

        $this->completeRegistration($this->staffToken($other), self::STAFF_BASE, $this->authenticator(), $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('challenge');

        $this->assertSame(0, WebAuthnCredential::query()->count());
    }

    public function test_cross_guard_credential_registration_is_rejected(): void
    {
        $ceremony = $this->startRegistration($this->customerToken($this->customer), self::CUSTOMER_BASE, $this->customer);

        $this->completeRegistration($this->staffToken($this->staff), self::STAFF_BASE, $this->authenticator(), $ceremony)
            ->assertStatus(422)
            ->assertJsonValidationErrors('challenge');
    }

    public function test_an_account_id_in_the_body_never_decides_credential_ownership(): void
    {
        $other = Customer::create([
            'name' => 'Esi Owusu',
            'phone' => '0244000444',
            'email' => 'esi.passkey@example.test',
            'password' => bcrypt(self::PASSKEY_PASSWORD),
            'is_active' => true,
        ]);

        $token = $this->customerToken($this->customer);
        $ceremony = $this->startRegistration($token, self::CUSTOMER_BASE, $this->customer);

        $this->completeRegistration($token, self::CUSTOMER_BASE, $this->authenticator(), $ceremony, [
            'authenticatable_id' => $other->id,
            'account_id' => $other->id,
            'customer_id' => $other->id,
        ])->assertCreated();

        $credential = WebAuthnCredential::query()->firstOrFail();
        $this->assertSame($this->customer->id, (int) $credential->authenticatable_id);
        $this->assertSame(0, $other->activePasskeys()->count());
    }
}
