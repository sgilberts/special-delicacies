<?php

namespace Tests\Feature;

use App\Contracts\SmsOtpDelivery;
use App\Exceptions\OtpDeliveryUnavailable;
use App\Models\AccountSecurityChallenge;
use App\Models\Customer;
use App\Services\Sms\ArkeselSmsOtpDelivery;
use App\Services\UnavailableSmsOtpDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * DEC-08 — Arkesel SMS OTP delivery and customer phone verification.
 */
class SmsOtpDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const SUCCESS = ['status' => 'success', 'data' => [['recipient' => '233244000001', 'id' => 'msg-0001']]];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.sms.provider' => 'arkesel',
            'services.sms.endpoint' => 'https://sms.arkesel.com/api/v2/sms/send',
            'services.sms.arkesel.api_key' => 'test-api-key',
            'services.sms.arkesel.sender_id' => 'SpecialDel',
            'services.sms.arkesel.sandbox' => false,
        ]);
    }

    public function test_adapter_constructs_the_documented_arkesel_request(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(self::SUCCESS, 200)]);

        app(SmsOtpDelivery::class)->send('+233244000001', 'Your code is 123456.');

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://sms.arkesel.com/api/v2/sms/send'
                && $request->method() === 'POST'
                && $request->hasHeader('api-key', 'test-api-key')
                && $request['sender'] === 'SpecialDel'
                && $request['recipients'] === ['233244000001']
                && $request['message'] === 'Your code is 123456.'
                && ! isset($request['sandbox']);
        });
        Http::assertSentCount(1);
    }

    public function test_sandbox_flag_is_forwarded_when_configured(): void
    {
        config(['services.sms.arkesel.sandbox' => true]);
        Http::fake(['sms.arkesel.com/*' => Http::response(self::SUCCESS, 200)]);

        app(SmsOtpDelivery::class)->send('0244000001', 'Code 111111');

        Http::assertSent(fn (Request $request): bool => $request['sandbox'] === true
            && $request['recipients'] === ['233244000001']);
    }

    public function test_provider_rejection_and_http_failures_raise_delivery_unavailable(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(['status' => 'error', 'message' => 'Invalid sender ID'], 200)]);
        $this->expectException(OtpDeliveryUnavailable::class);
        app(SmsOtpDelivery::class)->send('+233244000001', 'Code 222222');
    }

    public function test_http_error_status_raises_delivery_unavailable(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(['message' => 'Server error'], 500)]);
        $this->expectException(OtpDeliveryUnavailable::class);
        app(SmsOtpDelivery::class)->send('+233244000001', 'Code 333333');
    }

    public function test_network_timeout_raises_delivery_unavailable(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });
        $this->expectException(OtpDeliveryUnavailable::class);
        app(SmsOtpDelivery::class)->send('+233244000001', 'Code 444444');
    }

    public function test_unconfigured_provider_refuses_to_send_instead_of_faking_success(): void
    {
        config(['services.sms.provider' => 'none']);

        $delivery = app(SmsOtpDelivery::class);
        $this->expectException(RuntimeException::class);
        $delivery->send('+233244000001', 'Code 555555');
    }

    public function test_missing_credentials_keep_delivery_refused(): void
    {
        config(['services.sms.provider' => 'arkesel', 'services.sms.arkesel.api_key' => '']);

        $this->expectException(RuntimeException::class);
        app(SmsOtpDelivery::class)->send('+233244000001', 'Code 666666');
    }

    public function test_configured_credentials_dispatch_through_the_arkesel_adapter(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(self::SUCCESS, 200)]);

        app(SmsOtpDelivery::class)->send('+233244000001', 'Code 777777');

        Http::assertSentCount(1);
    }

    public function test_phone_verification_dispatches_an_otp_and_verifies_on_the_server(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(self::SUCCESS, 200)]);
        $customer = $this->customer('0244000001');
        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/v1/customer/verification/phone/request')->assertStatus(202);
        $challengeId = $response->json('data.challenge_id');
        $this->assertNotEmpty($challengeId);
        $this->assertArrayNotHasKey('code', $response->json('data'));
        $this->assertArrayNotHasKey('otp', $response->json('data'));

        $code = $this->codeFromLastSms();
        $challenge = AccountSecurityChallenge::where('public_id', $challengeId)->firstOrFail();
        $this->assertNotNull($challenge->sent_at);
        $this->assertNotSame($code, $challenge->secret_hash);

        $this->postJson('/api/v1/customer/verification/phone/verify', ['challenge_id' => $challengeId, 'code' => $code])
            ->assertOk();
        $this->assertNotNull($customer->fresh()->phone_verified_at);

        // A consumed challenge cannot be replayed.
        $this->postJson('/api/v1/customer/verification/phone/verify', ['challenge_id' => $challengeId, 'code' => $code])
            ->assertUnprocessable();
    }

    public function test_provider_failure_never_verifies_a_phone_number(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(['status' => 'error', 'message' => 'Rejected'], 200)]);
        $customer = $this->customer('0244000002');
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/customer/verification/phone/request')->assertStatus(503);

        $this->assertNull($customer->fresh()->phone_verified_at);
        $challenge = AccountSecurityChallenge::where('customer_id', $customer->id)->firstOrFail();
        $this->assertNotNull($challenge->consumed_at);
    }

    public function test_invalid_and_exhausted_codes_are_rejected(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(self::SUCCESS, 200)]);
        $customer = $this->customer('0244000003');
        Sanctum::actingAs($customer);

        $challengeId = $this->postJson('/api/v1/customer/verification/phone/request')->assertStatus(202)->json('data.challenge_id');
        $code = $this->codeFromLastSms();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/customer/verification/phone/verify', ['challenge_id' => $challengeId, 'code' => $wrong])
                ->assertUnprocessable();
        }
        $this->assertNull($customer->fresh()->phone_verified_at);

        // The challenge is consumed after the attempt limit, so the real code no longer works.
        $this->postJson('/api/v1/customer/verification/phone/verify', ['challenge_id' => $challengeId, 'code' => $code])
            ->assertUnprocessable();
        $this->assertNull($customer->fresh()->phone_verified_at);
    }

    public function test_duplicate_sends_are_prevented_by_the_resend_cooldown(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(self::SUCCESS, 200)]);
        $customer = $this->customer('0244000004');
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/customer/verification/phone/request')->assertStatus(202);
        $this->postJson('/api/v1/customer/verification/phone/request')->assertStatus(429);

        Http::assertSentCount(1);
        $this->assertSame(1, AccountSecurityChallenge::where('customer_id', $customer->id)->count());
    }

    public function test_email_verification_stays_independent_of_phone_verification(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(self::SUCCESS, 200)]);
        $customer = $this->customer('0244000005');
        $customer->forceFill(['phone_verified_at' => now()])->save();
        Sanctum::actingAs($customer);

        // A verified phone does not unlock full features while the email is unverified.
        $this->getJson('/api/v1/customer/deposits')
            ->assertForbidden()
            ->assertJsonPath('code', 'customer_verification_required')
            ->assertJsonPath('missing', ['email']);

        // The email channel still delivers through email, never through SMS.
        $this->postJson('/api/v1/customer/verification/email/request')->assertStatus(202);
        Http::assertNothingSent();

        $customer->forceFill(['email_verified_at' => now()])->save();
        $this->getJson('/api/v1/customer/deposits')->assertOk();
    }

    public function test_a_verified_email_does_not_unlock_features_without_a_verified_phone(): void
    {
        $customer = $this->customer('0244000006');
        $customer->forceFill(['email_verified_at' => now()])->save();
        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/customer/deposits')
            ->assertForbidden()
            ->assertJsonPath('missing', ['phone']);
    }

    public function test_direct_api_requests_cannot_bypass_phone_verification(): void
    {
        Http::fake(['sms.arkesel.com/*' => Http::response(self::SUCCESS, 200)]);
        $customer = $this->customer('0244000007');
        Sanctum::actingAs($customer);

        // A guessed challenge identifier is rejected without disclosing anything.
        $this->postJson('/api/v1/customer/verification/phone/verify', [
            'challenge_id' => str_repeat('a', 48),
            'code' => '123456',
        ])->assertNotFound();

        // A client-supplied success flag is ignored; only the server-side code counts.
        $challengeId = $this->postJson('/api/v1/customer/verification/phone/request')->assertStatus(202)->json('data.challenge_id');
        $this->postJson('/api/v1/customer/verification/phone/verify', [
            'challenge_id' => $challengeId,
            'code' => '123456',
            'verified' => true,
            'phone_verified' => true,
        ])->assertUnprocessable();

        $this->assertNull($customer->fresh()->phone_verified_at);
    }

    private function codeFromLastSms(): string
    {
        $recorded = Http::recorded();
        $this->assertNotEmpty($recorded, 'No SMS request was recorded.');
        $message = (string) $recorded[count($recorded) - 1][0]['message'];
        $this->assertSame(1, preg_match('/code is (\d{6})/', $message, $matches), 'The OTP was not present in the delivered message.');

        return $matches[1];
    }

    private function customer(string $phone): Customer
    {
        return Customer::create([
            'name' => 'Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
    }
}
