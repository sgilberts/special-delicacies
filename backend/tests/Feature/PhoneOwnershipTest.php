<?php

namespace Tests\Feature;

use App\Contracts\SmsOtpDelivery;
use App\Models\AdminAuditLog;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\PhoneOwnership;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PhoneOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public static function formats(): array
    {
        return [
            'as stored' => ['0241234567'],
            'international' => ['+233241234567'],
            'spaced' => ['024 123 4567'],
            'dialled international prefix' => ['00233241234567'],
        ];
    }

    public function test_a_new_number_registers_and_starts_unverified(): void
    {
        $this->owner(verified: true);

        $this->register('0247654321')->assertCreated();
        $this->assertNull(Customer::where('phone', '0247654321')->firstOrFail()->phone_verified_at);
    }

    #[DataProvider('formats')]
    public function test_a_number_verified_elsewhere_is_refused_without_naming_the_owner(string $typed): void
    {
        $owner = $this->owner(verified: true);

        $response = $this->register($typed)->assertUnprocessable()->assertJsonPath('code', 'phone_already_verified');

        foreach ([$owner->name, $owner->email, 'CUS-'] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
        $this->assertSame(['success', 'code', 'message', 'errors'], array_keys($response->json()));
        $this->assertSame(1, Customer::count());
    }

    #[DataProvider('formats')]
    public function test_an_unverified_duplicate_keeps_the_ordinary_duplicate_error(string $typed): void
    {
        $this->owner(verified: false);

        $this->register($typed)->assertUnprocessable()->assertJsonValidationErrors('phone')->assertJsonMissingPath('code');
        $this->assertSame(1, Customer::count());
    }

    public function test_an_incomplete_registration_does_not_reveal_that_a_number_is_verified(): void
    {
        $this->owner(verified: true);

        $this->register('0241234567', ['password_confirmation' => 'different-password'])
            ->assertUnprocessable()->assertJsonValidationErrors('phone')->assertJsonMissingPath('code');
    }

    public function test_changing_to_a_number_verified_elsewhere_is_refused_and_changes_nothing(): void
    {
        $this->owner(verified: true);
        $customer = $this->customer('0207654321', true);
        Sanctum::actingAs($customer);

        $this->patchJson('/api/v1/customer/profile', ['name' => 'New Name', 'phone' => '+233 24 123 4567'])
            ->assertUnprocessable()->assertJsonPath('code', 'phone_already_verified');

        $fresh = $customer->fresh();
        $this->assertSame(['0207654321', 'Second Customer'], [$fresh->phone, $fresh->name]);
        $this->assertNotNull($fresh->phone_verified_at);
    }

    public function test_a_changed_number_needs_verification_but_a_reformatted_one_does_not(): void
    {
        $customer = $this->customer('0207654321', true);
        Sanctum::actingAs($customer);

        $this->patchJson('/api/v1/customer/profile', ['phone' => '+233207654321'])->assertOk();
        $this->assertNotNull($customer->fresh()->phone_verified_at);

        $this->patchJson('/api/v1/customer/profile', ['phone' => '0209999999'])
            ->assertOk()->assertJsonPath('data.phone_verified_at', null);
        $this->assertNull($customer->fresh()->phone_verified_at);
    }

    public function test_the_second_account_cannot_verify_a_number_another_account_verified_first(): void
    {
        // Two historical accounts can share a number in different formats.
        $sms = new class implements SmsOtpDelivery {
            public string $message = '';

            public function send(string $phone, string $message): void
            {
                $this->message = $message;
            }
        };
        $this->app->instance(SmsOtpDelivery::class, $sms);
        $owner = $this->owner(verified: false);
        $second = $this->customer('+233241234567', false);
        Sanctum::actingAs($second);
        $challenge = $this->postJson('/api/v1/customer/verification/phone/request')->assertAccepted()->json('data.challenge_id');
        preg_match('/code is (\d{6})/', $sms->message, $match);

        $owner->forceFill(['phone_verified_at' => now()])->save();

        $this->postJson('/api/v1/customer/verification/phone/verify', ['challenge_id' => $challenge, 'code' => $match[1]])
            ->assertUnprocessable()->assertJsonPath('code', 'phone_already_verified');
        $this->assertNull($second->fresh()->phone_verified_at);
        $this->postJson('/api/v1/customer/verification/phone/request')->assertJsonPath('code', 'phone_already_verified');
    }

    public function test_claims_on_one_number_are_serialised_across_formats(): void
    {
        $ownership = app(PhoneOwnership::class);
        $blocked = null;

        $ownership->claim(Customer::class, '0241234567', null, function () use ($ownership, &$blocked): void {
            // A simultaneous claim in another format waits for this one; here
            // the first never finishes, so the second gives up without running.
            try {
                $ownership->claim(Customer::class, '+233 24 123 4567', null, function () use (&$blocked): void {
                    $blocked = false;
                });
            } catch (LockTimeoutException) {
                $blocked = true;
            }
        });

        $this->assertTrue($blocked);
    }

    public function test_staff_cannot_take_a_number_verified_by_another_staff_member(): void
    {
        User::factory()->create(['phone' => '0241234567', 'phone_verified_at' => now()]);
        $staff = User::factory()->create(['phone' => '0207654321', 'phone_verified_at' => now()]);
        Sanctum::actingAs($staff);

        $this->postJson('/api/v1/auth/profile', ['phone' => '+233241234567'])
            ->assertUnprocessable()->assertJsonPath('code', 'phone_already_verified');
        $this->assertSame('0207654321', $staff->fresh()->phone);
    }

    // ---- Staff editing someone else's number ------------------------------------

    /** @return array<string, array{0: list<string>|null}> null is a Super Admin */
    public static function editors(): array
    {
        return ['ordinary staff' => [[]], 'staff who may override' => [['security.phone_override']], 'super administrator' => [null]];
    }

    #[DataProvider('editors')]
    public function test_nobody_can_give_an_account_a_number_another_account_holds(?array $extra): void
    {
        $owner = $this->owner(verified: true);
        $target = $this->customer('0207654321', false);
        $colleague = User::factory()->create(['name' => 'Private Colleague', 'phone' => '0241234567', 'phone_verified_at' => now()]);
        $member = User::factory()->create(['phone' => '0207654321']);
        Sanctum::actingAs($this->editor($extra));

        foreach (['0241234567', '+233 24 123 4567', '00233241234567'] as $typed) {
            $response = $this->putJson('/api/v1/admin/customers/'.$target->id, ['phone' => $typed, 'phone_change_reason' => 'Asked at the desk'])
                ->assertUnprocessable()->assertJsonPath('code', 'phone_already_verified');
            $this->assertStringNotContainsString($owner->name, $response->getContent());
            $this->assertStringNotContainsString($owner->email, $response->getContent());
            $this->postJson('/api/v1/admin/customers', ['name' => 'Copy', 'phone' => $typed])->assertUnprocessable();
            $staff = $this->putJson('/api/v1/admin/staff/'.$member->id, $this->staffForm($member, $typed))->assertUnprocessable();
            $this->assertStringNotContainsString($colleague->name, $staff->getContent());
        }
        $this->assertSame(['0207654321', '0241234567'], [$target->fresh()->phone, $owner->fresh()->phone]);
        $this->assertNotNull($owner->fresh()->phone_verified_at);
        $this->assertSame('0207654321', $member->fresh()->phone);
    }

    public function test_ordinary_staff_cannot_replace_a_verified_number(): void
    {
        $owner = $this->owner(verified: true);
        $member = User::factory()->create(['phone' => '0207654321', 'phone_verified_at' => now()]);
        Sanctum::actingAs($this->editor([]));

        $this->putJson('/api/v1/admin/customers/'.$owner->id, ['phone' => '0209999999', 'phone_change_reason' => 'Asked at the desk'])
            ->assertForbidden()->assertJsonPath('code', 'phone_override_forbidden');
        foreach (['0209999999', null] as $phone) {
            $this->putJson('/api/v1/admin/staff/'.$member->id, $this->staffForm($member, $phone))->assertForbidden();
        }
        $this->assertSame(['0241234567', '0207654321'], [$owner->fresh()->phone, $member->fresh()->phone]);
        $this->assertNotNull($owner->fresh()->phone_verified_at);

        // Everything else about the account, and the same number retyped, is still editable.
        $this->putJson('/api/v1/admin/customers/'.$owner->id, ['name' => 'Corrected Name', 'phone' => '+233241234567'])->assertOk();
        $this->assertNotNull($owner->fresh()->phone_verified_at);
    }

    #[DataProvider('overriders')]
    public function test_an_authorised_override_needs_a_reason_is_audited_and_starts_unverified(?array $extra): void
    {
        $owner = $this->owner(verified: true);
        $member = User::factory()->create(['phone' => '0207654321', 'phone_verified_at' => now()]);
        Sanctum::actingAs($actor = $this->editor($extra));

        $this->putJson('/api/v1/admin/customers/'.$owner->id, ['phone' => '0209999999'])
            ->assertUnprocessable()->assertJsonPath('code', 'phone_override_reason_required')->assertJsonValidationErrors('phone_change_reason');
        $this->assertSame('0241234567', $owner->fresh()->phone);

        $this->putJson('/api/v1/admin/customers/'.$owner->id, ['phone' => '0209999999', 'phone_change_reason' => 'Lost SIM, identity checked'])->assertOk();
        $this->putJson('/api/v1/admin/staff/'.$member->id, $this->staffForm($member, '0208888888') + ['phone_change_reason' => 'Lost SIM, identity checked'])->assertOk();

        $this->assertSame(['+233209999999', null], [$owner->fresh()->phone, $owner->fresh()->phone_verified_at]);
        $this->assertSame(['0208888888', null], [$member->fresh()->phone, $member->fresh()->phone_verified_at]);
        foreach (['customer.phone_override' => $owner->id, 'staff.phone_override' => $member->id] as $action => $id) {
            $entry = AdminAuditLog::where('action', $action)->sole();
            $this->assertSame([$actor->id, (string) $id, 'Lost SIM, identity checked'], [$entry->user_id, $entry->entity_id, $entry->new_values['reason']]);
        }
    }

    public static function overriders(): array
    {
        return array_slice(self::editors(), 1);
    }

    public function test_an_unverified_number_can_be_corrected_without_an_override(): void
    {
        $customer = $this->customer('0207654321', false);
        Sanctum::actingAs($this->editor([]));

        $this->putJson('/api/v1/admin/customers/'.$customer->id, ['phone' => '0209999999'])->assertOk();
        $this->assertSame(['+233209999999', null], [$customer->fresh()->phone, $customer->fresh()->phone_verified_at]);
        $this->assertSame(0, AdminAuditLog::where('action', 'customer.phone_override')->count());
    }

    public function test_a_code_sent_to_the_old_number_cannot_verify_the_new_one(): void
    {
        $sms = new class implements SmsOtpDelivery {
            public string $message = '';

            public function send(string $phone, string $message): void
            {
                $this->message = $message;
            }
        };
        $this->app->instance(SmsOtpDelivery::class, $sms);
        $customer = $this->customer('0207654321', false);
        Sanctum::actingAs($customer);
        $challenge = $this->postJson('/api/v1/customer/verification/phone/request')->assertAccepted()->json('data.challenge_id');
        preg_match('/code is (\d{6})/', $sms->message, $match);

        // Staff change the number while the customer's request still holds the old one.
        Customer::query()->whereKey($customer->id)->update(['phone' => '+233209999999']);
        $this->postJson('/api/v1/customer/verification/phone/verify', ['challenge_id' => $challenge, 'code' => $match[1]])->assertUnprocessable();
        $this->assertNull($customer->fresh()->phone_verified_at);
    }

    private function editor(?array $extra): User
    {
        $role = Role::firstOrCreate(['slug' => $extra === null ? 'super-admin' : 'editor-'.count($extra)], ['name' => $extra === null ? 'Super Admin' : 'Editor '.count($extra)]);
        $slugs = ['customers.create', 'customers.update', 'staff.manage', ...($extra ?? [])];
        $role->permissions()->sync(array_map(fn (string $slug) => Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'description' => $slug])->id, $slugs));
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function staffForm(User $member, ?string $phone): array
    {
        return ['name' => $member->name, 'email' => $member->email, 'phone' => $phone];
    }

    private function owner(bool $verified): Customer
    {
        return $this->customer('0241234567', $verified, ['name' => 'Private Owner', 'email' => 'private-owner@example.test']);
    }

    private function customer(string $phone, bool $verified, array $overrides = []): Customer
    {
        $customer = Customer::create($overrides + [
            'name' => 'Second Customer', 'email' => sha1($phone).'@example.test', 'phone' => $phone,
            'password' => 'correct-horse-2026', 'is_active' => true,
        ]);
        $customer->forceFill(['phone_verified_at' => $verified ? now() : null])->save();

        return $customer;
    }

    private function register(string $phone, array $overrides = [])
    {
        return $this->postJson('/api/v1/customers/register', $overrides + [
            'name' => 'New Customer', 'email' => 'new-customer@example.test', 'phone' => $phone,
            'password' => 'correct-horse-2026', 'password_confirmation' => 'correct-horse-2026',
        ]);
    }
}
