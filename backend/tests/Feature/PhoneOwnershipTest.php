<?php

namespace Tests\Feature;

use App\Contracts\SmsOtpDelivery;
use App\Models\Customer;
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
