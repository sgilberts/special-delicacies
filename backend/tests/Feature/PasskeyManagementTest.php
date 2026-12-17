<?php

namespace Tests\Feature;

use App\Mail\PasskeySecurityAlertMail;
use App\Models\AccountSecurityEvent;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Models\WebAuthnCredential;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithPasskeys;
use Tests\Support\SoftwareAuthenticator;
use Tests\TestCase;

class PasskeyManagementTest extends TestCase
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

    public function test_an_account_can_register_several_independent_passkeys(): void
    {
        $token = $this->customerToken($this->customer);

        $phone = $this->authenticator();
        $laptop = $this->authenticator();

        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $phone, 'My Android Phone')->assertCreated();
        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $laptop, 'Office Laptop')->assertCreated();

        $list = $this->asToken($token)->getJson(self::CUSTOMER_BASE)->assertOk();

        $labels = array_column($list->json('data.passkeys'), 'label');
        $this->assertContains('My Android Phone', $labels);
        $this->assertContains('Office Laptop', $labels);
        $this->assertCount(2, $list->json('data.passkeys'));
    }

    public function test_a_passkey_can_be_renamed_after_re_authentication(): void
    {
        $token = $this->customerToken($this->customer);
        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $this->authenticator(), 'Old Name')->assertCreated();

        $passkey = $this->customer->activePasskeys()->firstOrFail();

        $this->asToken($token)->patchJson(self::CUSTOMER_BASE.'/'.$passkey->public_id, [
            'label' => 'MacBook Touch ID',
            'password' => self::PASSKEY_PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('data.passkey.label', 'MacBook Touch ID');

        $this->assertSame('MacBook Touch ID', $passkey->fresh()->label);
    }

    public function test_a_single_passkey_can_be_revoked_and_no_longer_authenticates(): void
    {
        $token = $this->customerToken($this->customer);
        $authenticator = $this->authenticator();
        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $authenticator)->assertCreated();

        $passkey = $this->customer->activePasskeys()->firstOrFail();

        $this->asToken($token)->deleteJson(self::CUSTOMER_BASE.'/'.$passkey->public_id, [
            'password' => self::PASSKEY_PASSWORD,
        ])->assertOk();

        $this->assertNotNull($passkey->fresh()->revoked_at);

        $this->verifyAuthentication($authenticator, $this->startAuthentication('customer'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('credential');
    }

    public function test_every_passkey_can_be_revoked_at_once(): void
    {
        $token = $this->customerToken($this->customer);
        $first = $this->authenticator();
        $second = $this->authenticator();
        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $first)->assertCreated();
        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $second)->assertCreated();

        $this->asToken($token)->deleteJson(self::CUSTOMER_BASE, [
            'password' => self::PASSKEY_PASSWORD,
        ])->assertOk();

        $this->assertSame(0, $this->customer->activePasskeys()->count());

        $this->verifyAuthentication($first, $this->startAuthentication('customer'))->assertStatus(422);
        $this->verifyAuthentication($second, $this->startAuthentication('customer'))->assertStatus(422);
    }

    public function test_revocation_requires_re_authentication(): void
    {
        $token = $this->customerToken($this->customer);
        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $this->authenticator())->assertCreated();
        $passkey = $this->customer->activePasskeys()->firstOrFail();

        $this->asToken($token)->deleteJson(self::CUSTOMER_BASE.'/'.$passkey->public_id, [
            'password' => 'not-the-password',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->assertNull($passkey->fresh()->revoked_at);
        $this->assertSame(1, $this->customer->activePasskeys()->count());
    }

    public function test_staff_revocation_requires_the_existing_second_factor(): void
    {
        $token = $this->staffToken($this->staff);
        $this->registerPasskey($token, self::STAFF_BASE, $this->staff, $this->authenticator())->assertCreated();
        $passkey = $this->staff->activePasskeys()->firstOrFail();

        $this->asToken($token)->deleteJson(self::STAFF_BASE.'/'.$passkey->public_id, [
            'password' => self::PASSKEY_PASSWORD,
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertNull($passkey->fresh()->revoked_at);
    }

    public function test_another_account_cannot_see_or_revoke_the_credential(): void
    {
        $this->registerPasskey(
            $this->customerToken($this->customer),
            self::CUSTOMER_BASE,
            $this->customer,
            $this->authenticator(),
        )->assertCreated();

        $passkey = $this->customer->activePasskeys()->firstOrFail();

        $other = Customer::create([
            'name' => 'Kofi Boateng',
            'phone' => '0244000333',
            'email' => 'kofi.passkey@example.test',
            'password' => bcrypt(self::PASSKEY_PASSWORD),
            'is_active' => true,
        ]);
        $otherToken = $this->customerToken($other);

        $this->assertSame([], $this->asToken($otherToken)->getJson(self::CUSTOMER_BASE)->assertOk()->json('data.passkeys'));

        $this->asToken($otherToken)->deleteJson(self::CUSTOMER_BASE.'/'.$passkey->public_id, [
            'password' => self::PASSKEY_PASSWORD,
        ])->assertNotFound();

        $this->assertNull($passkey->fresh()->revoked_at);

        // Renaming is scoped to the owner too: another account cannot retitle
        // the credential, let alone take it over — even after proving its own
        // identity.
        $this->asToken($otherToken)->patchJson(self::CUSTOMER_BASE.'/'.$passkey->public_id, [
            'label' => 'Taken over',
            'password' => self::PASSKEY_PASSWORD,
        ])->assertNotFound();

        $this->assertNotSame('Taken over', $passkey->fresh()->label);
    }

    public function test_a_customer_cannot_reach_the_staff_passkey_endpoints(): void
    {
        $this->asToken($this->customerToken($this->customer))
            ->getJson(self::STAFF_BASE)
            ->assertForbidden();
    }

    public function test_passkey_activity_is_written_to_the_existing_security_stream(): void
    {
        $token = $this->customerToken($this->customer);
        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $this->authenticator())->assertCreated();

        $passkey = $this->customer->activePasskeys()->firstOrFail();
        $this->asToken($token)->deleteJson(self::CUSTOMER_BASE.'/'.$passkey->public_id, [
            'password' => self::PASSKEY_PASSWORD,
        ])->assertOk();

        $events = $this->asToken($token)->getJson('/api/v1/customer/security/events')->assertOk()->json('data.events');
        $names = array_column($events, 'event');

        $this->assertContains('webauthn_registration_challenge_started', $names);
        $this->assertContains('webauthn_credential_registered', $names);
        $this->assertContains('webauthn_credential_revoked', $names);

        // Audit rows never carry credential material or secrets.
        $payload = json_encode($events);
        $this->assertStringNotContainsString('credential_record', (string) $payload);
        $this->assertStringNotContainsString('publicKey', (string) $payload);
    }

    public function test_the_account_owner_is_notified_when_a_passkey_is_added_or_removed(): void
    {
        Mail::fake();

        $token = $this->customerToken($this->customer);
        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $this->authenticator(), 'My iPhone')->assertCreated();

        Mail::assertSent(PasskeySecurityAlertMail::class, fn (PasskeySecurityAlertMail $mail): bool => $mail->event === 'passkey_registered'
            && $mail->hasTo($this->customer->email));

        $passkey = $this->customer->activePasskeys()->firstOrFail();
        $this->asToken($token)->deleteJson(self::CUSTOMER_BASE.'/'.$passkey->public_id, [
            'password' => self::PASSKEY_PASSWORD,
        ])->assertOk();

        Mail::assertSent(PasskeySecurityAlertMail::class, fn (PasskeySecurityAlertMail $mail): bool => $mail->event === 'passkey_revoked');
    }

    public function test_registering_a_passkey_never_disables_the_existing_two_factor_setting(): void
    {
        $this->enrollTwoFactor($this->customer);
        $this->assertTrue($this->customer->hasEnabledTwoFactor());

        $this->registerPasskey(
            $this->customerToken($this->customer),
            self::CUSTOMER_BASE,
            $this->customer,
            $this->authenticator(),
        )->assertCreated();

        $this->assertTrue($this->customer->fresh()->hasEnabledTwoFactor());
        $this->assertSame(1, AccountSecurityEvent::query()
            ->where('customer_id', $this->customer->id)
            ->where('event', 'webauthn_credential_registered')
            ->count());
        $this->assertSame(1, WebAuthnCredential::query()->whereNotNull('credential_record')->count());
    }

    // ---------------------------------------------------------------------
    // Rename re-authentication
    // ---------------------------------------------------------------------

    public function test_renaming_without_re_authentication_is_rejected(): void
    {
        $token = $this->customerToken($this->customer);
        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $this->authenticator(), 'Old Name')->assertCreated();
        $passkey = $this->customer->activePasskeys()->firstOrFail();

        $this->asToken($token)->patchJson(self::CUSTOMER_BASE.'/'.$passkey->public_id, ['label' => 'Taken over'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertSame('Old Name', $passkey->fresh()->label);
        $this->assertSame(0, AccountSecurityEvent::query()
            ->where('customer_id', $this->customer->id)
            ->where('event', 'webauthn_credential_renamed')
            ->count());
    }

    public function test_renaming_with_an_incorrect_password_is_rejected(): void
    {
        $token = $this->customerToken($this->customer);
        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $this->authenticator(), 'Old Name')->assertCreated();
        $passkey = $this->customer->activePasskeys()->firstOrFail();

        $this->asToken($token)->patchJson(self::CUSTOMER_BASE.'/'.$passkey->public_id, [
            'label' => 'Taken over',
            'password' => 'not-the-password',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->assertSame('Old Name', $passkey->fresh()->label);
        $this->assertSame(0, AccountSecurityEvent::query()
            ->where('customer_id', $this->customer->id)
            ->where('event', 'webauthn_credential_renamed')
            ->count());
    }

    public function test_staff_renaming_requires_the_existing_second_factor(): void
    {
        $token = $this->staffToken($this->staff);
        $this->registerPasskey($token, self::STAFF_BASE, $this->staff, $this->authenticator(), 'Old Name')->assertCreated();
        $passkey = $this->staff->activePasskeys()->firstOrFail();

        // The password alone is not enough for an enrolled staff account.
        $this->asToken($token)->patchJson(self::STAFF_BASE.'/'.$passkey->public_id, [
            'label' => 'Kitchen Tablet',
            'password' => self::PASSKEY_PASSWORD,
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertSame('Old Name', $passkey->fresh()->label);

        // An invalid authenticator code is rejected too.
        $this->asToken($token)->patchJson(self::STAFF_BASE.'/'.$passkey->public_id, [
            'label' => 'Kitchen Tablet',
            'password' => self::PASSKEY_PASSWORD,
            'code' => $this->wrongTotp($this->staff),
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertSame('Old Name', $passkey->fresh()->label);
    }

    public function test_staff_renaming_with_password_and_code_succeeds(): void
    {
        $token = $this->staffToken($this->staff);
        $this->registerPasskey($token, self::STAFF_BASE, $this->staff, $this->authenticator(), 'Old Name')->assertCreated();
        $passkey = $this->staff->activePasskeys()->firstOrFail();

        $this->asToken($token)->patchJson(self::STAFF_BASE.'/'.$passkey->public_id, [
            'label' => 'Kitchen Tablet',
            'password' => self::PASSKEY_PASSWORD,
            'code' => $this->totp($this->staff),
        ])->assertOk()->assertJsonPath('data.passkey.label', 'Kitchen Tablet');

        $this->assertSame('Kitchen Tablet', $passkey->fresh()->label);
    }

    public function test_a_super_administrator_rename_still_requires_the_second_factor(): void
    {
        $admin = $this->makeStaff('superadmin.rename@example.test', 'super-admin');
        $this->enrollTwoFactor($admin);
        $token = $this->staffToken($admin);
        $this->registerPasskey($token, self::STAFF_BASE, $admin, $this->authenticator(), 'Old Name')->assertCreated();
        $passkey = $admin->activePasskeys()->firstOrFail();

        $this->asToken($token)->patchJson(self::STAFF_BASE.'/'.$passkey->public_id, [
            'label' => 'Executive Laptop',
            'password' => self::PASSKEY_PASSWORD,
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertSame('Old Name', $passkey->fresh()->label);

        $this->asToken($token)->patchJson(self::STAFF_BASE.'/'.$passkey->public_id, [
            'label' => 'Executive Laptop',
            'password' => self::PASSKEY_PASSWORD,
            'code' => $this->totp($admin),
        ])->assertOk()->assertJsonPath('data.passkey.label', 'Executive Laptop');
    }

    public function test_re_authentication_is_bound_to_the_request_and_is_not_carried_over(): void
    {
        $token = $this->staffToken($this->staff);
        $first = $this->authenticator();
        $second = $this->authenticator();
        $this->registerPasskey($token, self::STAFF_BASE, $this->staff, $first, 'First')->assertCreated();
        $this->registerPasskey($token, self::STAFF_BASE, $this->staff, $second, 'Second')->assertCreated();

        $credentials = $this->staff->activePasskeys()->orderBy('id')->get();

        // One request proves identity and renames the first credential.
        $this->asToken($token)->patchJson(self::STAFF_BASE.'/'.$credentials[0]->public_id, [
            'label' => 'Kitchen Tablet',
            'password' => self::PASSKEY_PASSWORD,
            'code' => $this->totp($this->staff),
        ])->assertOk();

        // Re-authentication is verified inline for the request that performs the
        // change: it opens no session-wide window that a later request inherits.
        $this->asToken($token)->patchJson(self::STAFF_BASE.'/'.$credentials[1]->public_id, [
            'label' => 'Store Tablet',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->asToken($token)->patchJson(self::STAFF_BASE.'/'.$credentials[1]->public_id, [
            'label' => 'Store Tablet',
            'password' => self::PASSKEY_PASSWORD,
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertSame('Second', $credentials[1]->fresh()->label);
    }

    public function test_a_staff_member_cannot_rename_another_staff_members_credential(): void
    {
        $owner = $this->makeStaff('chef.rename@example.test', 'waiter-waitress');
        $this->enrollTwoFactor($owner);
        $this->registerPasskey($this->staffToken($owner), self::STAFF_BASE, $owner, $this->authenticator(), 'Owner Tablet')->assertCreated();
        $passkey = $owner->activePasskeys()->firstOrFail();

        $this->asToken($this->staffToken($this->staff))->patchJson(self::STAFF_BASE.'/'.$passkey->public_id, [
            'label' => 'Taken over',
            'password' => self::PASSKEY_PASSWORD,
            'code' => $this->totp($this->staff),
        ])->assertNotFound();

        $this->assertSame('Owner Tablet', $passkey->fresh()->label);
    }

    public function test_staff_credentials_cannot_be_renamed_through_the_customer_endpoints(): void
    {
        $this->registerPasskey($this->staffToken($this->staff), self::STAFF_BASE, $this->staff, $this->authenticator(), 'Staff Tablet')->assertCreated();
        $passkey = $this->staff->activePasskeys()->firstOrFail();

        $this->asToken($this->customerToken($this->customer))
            ->patchJson(self::CUSTOMER_BASE.'/'.$passkey->public_id, [
                'label' => 'Taken over',
                'password' => self::PASSKEY_PASSWORD,
            ])->assertNotFound();

        $this->assertSame('Staff Tablet', $passkey->fresh()->label);
    }

    public function test_customer_credentials_cannot_be_renamed_through_the_staff_endpoints(): void
    {
        $this->registerPasskey($this->customerToken($this->customer), self::CUSTOMER_BASE, $this->customer, $this->authenticator(), 'Customer Phone')->assertCreated();
        $passkey = $this->customer->activePasskeys()->firstOrFail();

        // A customer session cannot reach the staff endpoints at all.
        $this->asToken($this->customerToken($this->customer))
            ->patchJson(self::STAFF_BASE.'/'.$passkey->public_id, [
                'label' => 'Taken over',
                'password' => self::PASSKEY_PASSWORD,
            ])->assertForbidden();

        // A staff session that resolves the id still cannot touch it.
        $this->asToken($this->staffToken($this->staff))
            ->patchJson(self::STAFF_BASE.'/'.$passkey->public_id, [
                'label' => 'Taken over',
                'password' => self::PASSKEY_PASSWORD,
                'code' => $this->totp($this->staff),
            ])->assertNotFound();

        $this->assertSame('Customer Phone', $passkey->fresh()->label);
    }

    public function test_a_renamed_passkey_keeps_its_identity_and_still_authenticates(): void
    {
        $token = $this->customerToken($this->customer);
        $authenticator = $this->authenticator();
        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $authenticator, 'Old Name')->assertCreated();

        $passkey = $this->customer->activePasskeys()->firstOrFail();
        $recordBefore = $passkey->credential_record;

        $this->asToken($token)->patchJson(self::CUSTOMER_BASE.'/'.$passkey->public_id, [
            'label' => 'Renamed Phone',
            'password' => self::PASSKEY_PASSWORD,
        ])->assertOk();

        $renamed = $passkey->fresh();
        $this->assertSame('Renamed Phone', $renamed->label);
        $this->assertSame($recordBefore, $renamed->credential_record);
        $this->assertSame($this->customer->id, $renamed->authenticatable_id);
        $this->assertNull($renamed->revoked_at);

        $this->verifyAuthentication($authenticator, $this->startAuthentication('customer'))->assertOk();
    }

    public function test_renaming_is_written_to_the_existing_security_stream(): void
    {
        $token = $this->customerToken($this->customer);
        $this->registerPasskey($token, self::CUSTOMER_BASE, $this->customer, $this->authenticator(), 'Old Name')->assertCreated();
        $passkey = $this->customer->activePasskeys()->firstOrFail();

        $this->asToken($token)->patchJson(self::CUSTOMER_BASE.'/'.$passkey->public_id, [
            'label' => 'Renamed Phone',
            'password' => self::PASSKEY_PASSWORD,
        ])->assertOk();

        $events = $this->asToken($token)->getJson('/api/v1/customer/security/events')->assertOk()->json('data.events');
        $names = array_column($events, 'event');

        $this->assertContains('webauthn_reauthentication_succeeded', $names);
        $this->assertContains('webauthn_credential_renamed', $names);

        $renamed = collect($events)->firstWhere('event', 'webauthn_credential_renamed');
        $this->assertSame($passkey->public_id, $renamed['metadata']['credential']);
        $this->assertSame('Renamed Phone', $renamed['metadata']['label']);
    }

    public function test_a_repeated_identical_rename_is_idempotent_and_writes_one_event(): void
    {
        $token = $this->staffToken($this->staff);
        $this->registerPasskey($token, self::STAFF_BASE, $this->staff, $this->authenticator(), 'Old Name')->assertCreated();
        $passkey = $this->staff->activePasskeys()->firstOrFail();

        foreach ([1, 2] as $attempt) {
            $this->asToken($token)->patchJson(self::STAFF_BASE.'/'.$passkey->public_id, [
                'label' => 'Kitchen Tablet',
                'password' => self::PASSKEY_PASSWORD,
                'code' => $this->totp($this->staff),
            ])->assertOk();
        }

        $this->assertSame(1, $this->staff->activePasskeys()->count());
        $this->assertSame('Kitchen Tablet', $passkey->fresh()->label);
        $this->assertSame(1, AccountSecurityEvent::query()
            ->where('user_id', $this->staff->id)
            ->where('event', 'webauthn_credential_renamed')
            ->count());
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

    /** A six-digit code that is not valid for the account right now. */
    private function wrongTotp(User $staff): string
    {
        $valid = $this->totp($staff);
        $last = ((int) $valid[5] + 1) % 10;

        return substr($valid, 0, 5).$last;
    }
}
