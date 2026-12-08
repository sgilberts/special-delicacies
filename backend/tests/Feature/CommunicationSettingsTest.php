<?php

namespace Tests\Feature;

use App\Contracts\SmsOtpDelivery;
use App\Mail\PasswordRecoveryMail;
use App\Models\CommunicationDelivery;
use App\Models\Customer;
use App\Models\RestaurantSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\Communication\CommunicationSettings;
use App\Services\Sms\HubtelSmsOtpDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/**
 * Administrator-controlled password-recovery delivery: email/SMS settings,
 * channel modes, credential masking and the Hubtel adapter.
 */
class CommunicationSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private const ARKESEL_OK = ['status' => 'success', 'data' => [['id' => 'ark-1']]];

    private const HUBTEL_OK = ['status' => 0, 'messageId' => 'hub-1', 'statusDescription' => 'request submitted successfully'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RoleAndPermissionSeeder']);
        $this->admin = User::create([
            'name' => 'Comm Admin', 'email' => 'comm@test.local',
            'password' => bcrypt('secret1234'), 'is_active' => true,
        ]);
        $this->admin->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());
        Mail::fake();
    }

    private function configure(array $overrides = []): void
    {
        $this->actingAs($this->admin, 'sanctum')->putJson('/api/v1/admin/communication-settings', array_merge([
            'recovery_mode' => 'email',
            'sms_provider' => 'arkesel',
            'recovery_otp_expiry_minutes' => 15,
            'email_enabled' => true,
            'smtp_host' => 'smtp.example.test',
            'smtp_port' => 587,
            'smtp_encryption' => 'tls',
            'smtp_username' => 'mailer@example.test',
            'smtp_password' => 'smtp-secret',
            'mail_from_address' => 'hello@example.test',
            'mail_from_name' => 'Special Delicacies',
            'arkesel_enabled' => false,
            'arkesel_api_key' => null,
            'arkesel_sender_id' => 'SpecialDel',
            'hubtel_enabled' => false,
            'hubtel_client_id' => null,
            'hubtel_client_secret' => null,
            'hubtel_sender_id' => 'SpecialDel',
        ], $overrides))->assertOk();
    }

    private function customer(array $attributes = []): Customer
    {
        // Verification timestamps are not mass assignable, so they are set
        // explicitly after the account is created.
        $emailVerified = array_key_exists('email_verified_at', $attributes) ? $attributes['email_verified_at'] : now();
        $phoneVerified = array_key_exists('phone_verified_at', $attributes) ? $attributes['phone_verified_at'] : now();
        unset($attributes['email_verified_at'], $attributes['phone_verified_at']);

        $customer = Customer::create(array_merge([
            'name' => 'Recovery Customer',
            'email' => 'recovery@example.test',
            'phone' => '0200000701',
            'password' => 'original-password',
            'is_active' => true,
        ], $attributes));
        $customer->forceFill(['email_verified_at' => $emailVerified, 'phone_verified_at' => $phoneVerified])->save();

        return $customer;
    }

    public function test_settings_load_and_never_expose_secrets(): void
    {
        $this->configure(['arkesel_enabled' => true, 'arkesel_api_key' => 'ark-live-key']);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/communication-settings')->assertOk();

        $response->assertJsonPath('data.settings.arkesel_api_key_configured', true)
            ->assertJsonPath('data.settings.smtp_password_configured', true)
            ->assertJsonMissingPath('data.settings.arkesel_api_key')
            ->assertJsonMissingPath('data.settings.smtp_password')
            ->assertJsonMissingPath('data.settings.hubtel_client_secret');

        $raw = RestaurantSetting::query()->where('key', 'arkesel_api_key')->value('value');
        $this->assertNotSame('ark-live-key', $raw);
        $this->assertSame('ark-live-key', Crypt::decryptString($raw));
    }

    public function test_blank_secret_on_update_keeps_the_stored_value(): void
    {
        $this->configure(['arkesel_enabled' => true, 'arkesel_api_key' => 'ark-first-key']);

        $this->actingAs($this->admin, 'sanctum')->putJson('/api/v1/admin/communication-settings', [
            'recovery_mode' => 'email', 'sms_provider' => 'arkesel', 'recovery_otp_expiry_minutes' => 10,
            'email_enabled' => true, 'smtp_host' => 'smtp.example.test', 'smtp_port' => 587,
            'smtp_encryption' => 'tls', 'arkesel_enabled' => true, 'arkesel_api_key' => '',
            'arkesel_sender_id' => 'SpecialDel',
        ])->assertOk()->assertJsonPath('data.settings.arkesel_api_key_configured', true);

        $this->assertSame('ark-first-key', RestaurantSetting::getValue('arkesel_api_key'));
    }

    public function test_settings_are_restricted_to_authorised_administrators(): void
    {
        $ordinary = User::create([
            'name' => 'Ordinary Staff', 'email' => 'ordinary@test.local',
            'password' => bcrypt('secret1234'), 'is_active' => true,
        ]);

        $this->actingAs($ordinary, 'sanctum')->getJson('/api/v1/admin/communication-settings')->assertForbidden();
        $this->actingAs($ordinary, 'sanctum')->putJson('/api/v1/admin/communication-settings', [])->assertForbidden();
        $this->actingAs($ordinary, 'sanctum')->postJson('/api/v1/admin/communication-settings/test-sms', [])->assertForbidden();
    }

    public function test_test_email_reports_success_and_unconfigured_delivery(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/communication-settings/test-email', ['email' => 'admin@example.test'])
            ->assertStatus(422)->assertJsonPath('success', false);

        $this->configure();
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/communication-settings/test-email', ['email' => 'admin@example.test'])
            ->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('communication_deliveries', ['channel' => 'email', 'purpose' => 'test', 'status' => 'accepted']);
    }

    public function test_hubtel_adapter_uses_documented_request_and_reports_rejection(): void
    {
        Http::fake(['sms.hubtel.com/*' => Http::response(self::HUBTEL_OK, 200)]);

        $adapter = new HubtelSmsOtpDelivery('client-id', 'client-secret', 'SpecialDel', 'https://sms.hubtel.com/v1/messages/send');
        $adapter->send('+233244000001', 'Your code is 123456.');

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://sms.hubtel.com/v1/messages/send'
                && $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('client-id:client-secret'))
                && $request['From'] === 'SpecialDel'
                && $request['To'] === '233244000001'
                && $request['Content'] === 'Your code is 123456.';
        });
        $this->assertSame('hub-1', $adapter->providerReference());
    }

    public function test_hubtel_provider_rejection_raises_delivery_unavailable(): void
    {
        Http::fake(['sms.hubtel.com/*' => Http::response(['status' => 1, 'statusDescription' => 'Invalid sender'], 200)]);

        $this->expectException(\App\Exceptions\OtpDeliveryUnavailable::class);
        (new HubtelSmsOtpDelivery('client-id', 'client-secret', 'SpecialDel', 'https://sms.hubtel.com/v1/messages/send'))
            ->send('+233244000001', 'Code 999999');
    }

    public function test_hubtel_timeout_raises_delivery_unavailable(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->expectException(\App\Exceptions\OtpDeliveryUnavailable::class);
        (new HubtelSmsOtpDelivery('client-id', 'client-secret', 'SpecialDel', 'https://sms.hubtel.com/v1/messages/send'))
            ->send('+233244000001', 'Code 123123');
    }

    public function test_email_only_mode_sends_email_and_never_sms(): void
    {
        $this->configure(['recovery_mode' => 'email']);
        $this->customer();

        $this->postJson('/api/v1/customers/password/forgot', ['email' => 'recovery@example.test'])
            ->assertAccepted()->assertJsonMissingPath('data.code')->assertJsonMissingPath('data.challenge_id');

        Mail::assertSent(PasswordRecoveryMail::class);
        $this->assertDatabaseCount('communication_deliveries', 1);
        $this->assertDatabaseHas('communication_deliveries', ['channel' => 'email', 'status' => 'accepted']);
    }

    public function test_sms_only_mode_sends_sms_and_never_email(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(self::ARKESEL_OK, 200)]);
        $this->configure([
            'recovery_mode' => 'sms',
            'email_enabled' => false,
            'arkesel_enabled' => true,
            'arkesel_api_key' => 'ark-key',
        ]);
        $this->customer();

        $this->postJson('/api/v1/customers/password/forgot', ['email' => 'recovery@example.test'])->assertAccepted();

        Mail::assertNothingSent();
        $this->assertDatabaseHas('communication_deliveries', ['channel' => 'sms', 'provider' => 'arkesel', 'status' => 'accepted']);
    }

    public function test_both_mode_delivers_one_code_to_both_channels(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(self::ARKESEL_OK, 200)]);
        $this->configure([
            'recovery_mode' => 'both',
            'arkesel_enabled' => true,
            'arkesel_api_key' => 'ark-key',
        ]);
        $this->customer();

        $this->postJson('/api/v1/customers/password/forgot', ['email' => 'recovery@example.test'])->assertAccepted();

        $mailCode = null;
        Mail::assertSent(PasswordRecoveryMail::class, function (PasswordRecoveryMail $mail) use (&$mailCode): bool {
            $mailCode = $mail->code;
            return true;
        });
        $smsCode = null;
        Http::assertSent(function (Request $request) use (&$smsCode): bool {
            preg_match('/code is (\d{6})/', (string) $request['message'], $matches);
            $smsCode = $matches[1] ?? null;
            return true;
        });

        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $mailCode);
        $this->assertSame($mailCode, $smsCode);
        $this->assertSame(2, CommunicationDelivery::query()->count());
        $this->assertDatabaseHas('communication_deliveries', ['channel' => 'email', 'status' => 'accepted']);
        $this->assertDatabaseHas('communication_deliveries', ['channel' => 'sms', 'status' => 'accepted']);
    }

    public function test_partial_failure_records_each_outcome_separately(): void
    {
        Http::fake(['sms.hubtel.com/*' => Http::response(['status' => 1, 'statusDescription' => 'rejected'], 200)]);
        $this->configure([
            'recovery_mode' => 'both',
            'sms_provider' => 'hubtel',
            'hubtel_enabled' => true,
            'hubtel_client_id' => 'hub-id',
            'hubtel_client_secret' => 'hub-secret',
        ]);
        $this->customer();

        $this->postJson('/api/v1/customers/password/forgot', ['email' => 'recovery@example.test'])->assertAccepted();

        Mail::assertSent(PasswordRecoveryMail::class);
        $this->assertDatabaseHas('communication_deliveries', ['channel' => 'email', 'status' => 'accepted']);
        $this->assertDatabaseHas('communication_deliveries', ['channel' => 'sms', 'status' => 'failed', 'failure_category' => 'delivery_failed']);
    }

    public function test_auto_mode_uses_a_verified_channel_and_ignores_unverified_ones(): void
    {
        $this->configure(['recovery_mode' => 'auto']);
        $this->customer(['phone_verified_at' => null]);

        $this->postJson('/api/v1/customers/password/forgot', ['email' => 'recovery@example.test'])->assertAccepted();
        Mail::assertSent(PasswordRecoveryMail::class);

        Mail::fake();
        $this->customer([
            'email' => 'unverified@example.test',
            'phone' => '0200000702',
            'email_verified_at' => null,
            'phone_verified_at' => null,
        ]);
        $this->postJson('/api/v1/customers/password/forgot', ['email' => 'unverified@example.test'])->assertAccepted();
        Mail::assertNothingSent();
        $this->assertSame(1, CommunicationDelivery::query()->count());
        $this->assertDatabaseHas('account_security_events', ['event' => 'password_recovery_channel_unavailable']);
    }

    public function test_email_code_reset_completes_the_recovery_flow(): void
    {
        $this->configure(['recovery_mode' => 'email']);
        $customer = $this->customer();
        $customer->createToken('customer-session');

        $this->postJson('/api/v1/customers/password/forgot', ['email' => 'recovery@example.test'])->assertAccepted();

        $mail = null;
        Mail::assertSent(PasswordRecoveryMail::class, function (PasswordRecoveryMail $sent) use (&$mail): bool {
            $mail = $sent;
            return true;
        });

        $this->postJson('/api/v1/customers/password/email-code/reset', [
            'challenge_id' => $mail->reference,
            'code' => '000000',
            'password' => 'brand-new-password', 'password_confirmation' => 'brand-new-password',
        ])->assertUnprocessable();

        $this->postJson('/api/v1/customers/password/email-code/reset', [
            'challenge_id' => $mail->reference,
            'code' => $mail->code,
            'password' => 'brand-new-password', 'password_confirmation' => 'brand-new-password',
        ])->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_type' => Customer::class, 'tokenable_id' => $customer->id]);
        $this->postJson('/api/v1/customers/login', ['email' => 'recovery@example.test', 'password' => 'brand-new-password'])->assertOk();

        $this->postJson('/api/v1/customers/password/email-code/reset', [
            'challenge_id' => $mail->reference,
            'code' => $mail->code,
            'password' => 'second-new-password', 'password_confirmation' => 'second-new-password',
        ])->assertUnprocessable();
    }

    public function test_disabled_channel_reports_configuration_error_without_delivery(): void
    {
        $this->configure(['recovery_mode' => 'sms', 'arkesel_enabled' => false, 'email_enabled' => false]);
        $this->customer();

        $this->postJson('/api/v1/customers/password/forgot', ['email' => 'recovery@example.test'])
            ->assertAccepted()->assertJsonMissingPath('data.challenge_id');

        Mail::assertNothingSent();
        $this->assertDatabaseCount('communication_deliveries', 0);
        $this->assertDatabaseHas('account_security_events', ['event' => 'password_recovery_channel_unavailable']);
    }

    public function test_test_sms_requires_an_enabled_provider_and_a_valid_number(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(self::ARKESEL_OK, 200)]);
        $this->configure(['arkesel_enabled' => true, 'arkesel_api_key' => 'ark-key']);

        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/communication-settings/test-sms', [
            'provider' => 'arkesel', 'phone' => 'not-a-number',
        ])->assertStatus(422);

        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/communication-settings/test-sms', [
            'provider' => 'arkesel', 'phone' => '0244000001',
        ])->assertOk()->assertJsonPath('data.provider_reference', 'ark-1');

        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/communication-settings/test-sms', [
            'provider' => 'hubtel', 'phone' => '0244000001',
        ])->assertStatus(422);
    }

    public function test_delivery_log_never_contains_the_otp_or_full_recipient(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(self::ARKESEL_OK, 200)]);
        $this->configure(['recovery_mode' => 'sms', 'arkesel_enabled' => true, 'arkesel_api_key' => 'ark-key']);
        $this->customer();

        $this->postJson('/api/v1/customers/password/forgot', ['email' => 'recovery@example.test'])->assertAccepted();

        $delivery = CommunicationDelivery::query()->firstOrFail();
        $this->assertStringNotContainsString('recovery@example.test', json_encode($delivery->toArray()));
        $this->assertStringNotContainsString('0200000701', json_encode($delivery->toArray()));
        $this->assertSame(64, strlen($delivery->recipient_hash));
    }

    public function test_smtp_port_465_and_draft_test_delivery_work_as_configured(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(self::ARKESEL_OK, 200)]);

        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/communication-settings/test-email', [
            'email' => 'admin@example.test',
            'email_enabled' => true,
            'smtp_host' => 'smtp.gmail.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'tls',
            'smtp_username' => 'sender@example.test',
            'smtp_password' => 'app-pass',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertSame('smtps', config('mail.mailers.smtp.scheme'));
        $this->assertSame('sender@example.test', config('mail.from.address'));

        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/communication-settings/test-sms', [
            'provider' => 'arkesel',
            'phone' => '0244000001',
            'arkesel_enabled' => true,
            'arkesel_api_key' => 'draft-key',
            'arkesel_sender_id' => 'SpecialDel',
            'arkesel_sandbox' => true,
        ])->assertOk()->assertJsonPath('data.provider_reference', 'ark-1');
    }
}
