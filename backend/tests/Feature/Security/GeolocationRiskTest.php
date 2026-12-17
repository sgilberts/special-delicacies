<?php

namespace Tests\Feature\Security;

use App\Mail\AccountSecurityMail;
use App\Models\AccountLoginEvent;
use App\Models\AccountSecurityAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithLoginSecurity;
use Tests\TestCase;

class GeolocationRiskTest extends TestCase
{
    use InteractsWithLoginSecurity;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_a_configured_fixture_provider_records_the_approximate_location(): void
    {
        $this->useFixtures();

        $customer = $this->makeCustomer();
        $this->fromAddress('8.8.8.8');
        $login = $this->signInCustomer($customer)->assertOk();

        $event = AccountLoginEvent::query()->sole();
        $this->assertSame('Accra', $event->geo_city);
        $this->assertSame('Greater Accra', $event->geo_region);
        $this->assertSame('GH', $event->geo_country_code);

        $this->withToken($this->token($login))
            ->getJson('/api/v1/customer/security/devices')
            ->assertOk()
            ->assertJsonPath('data.devices.0.location.available', true)
            ->assertJsonPath('data.devices.0.location.city', 'Accra')
            ->assertJsonPath('data.geolocation.configured', true);
    }

    public function test_a_private_address_is_never_looked_up_and_the_login_still_succeeds(): void
    {
        $this->useFixtures();

        $customer = $this->makeCustomer();
        $this->fromAddress('127.0.0.1');
        $login = $this->signInCustomer($customer)->assertOk();

        $event = AccountLoginEvent::query()->sole();
        $this->assertNull($event->geo_city);
        $this->assertNull($event->geo_country_code);

        $this->withToken($this->token($login))
            ->getJson('/api/v1/customer/security/devices')
            ->assertOk()
            ->assertJsonPath('data.devices.0.location.available', false)
            ->assertJsonPath('data.devices.0.location.label', 'Location unavailable');
    }

    public function test_with_no_provider_the_location_is_reported_as_unavailable(): void
    {
        config(['login-security.geolocation.provider' => 'none']);

        $customer = $this->makeCustomer();
        $this->fromAddress('8.8.8.8');
        $login = $this->signInCustomer($customer)->assertOk();

        $this->assertNull(AccountLoginEvent::query()->sole()->geo_city);

        $this->withToken($this->token($login))
            ->getJson('/api/v1/customer/security/devices')
            ->assertOk()
            ->assertJsonPath('data.geolocation.configured', false);
    }

    public function test_an_unreachable_geolocation_endpoint_never_blocks_a_sign_in(): void
    {
        config([
            'login-security.geolocation.provider' => 'http',
            'login-security.geolocation.endpoint' => 'http://127.0.0.1:1/{ip}',
            'login-security.geolocation.timeout_seconds' => 1,
        ]);

        $customer = $this->makeCustomer();
        $this->fromAddress('8.8.8.8');

        $this->signInCustomer($customer)->assertOk();

        $this->assertNull(AccountLoginEvent::query()->sole()->geo_city);
    }

    public function test_impossible_travel_raises_a_high_risk_alert_and_one_email_per_login(): void
    {
        $this->useFixtures();

        $customer = $this->makeCustomer();

        $this->fromAddress('8.8.8.8');
        $this->signInCustomer($customer)->assertOk();

        $this->fromAddress('9.9.9.9');
        $second = $this->signInCustomer($customer)->assertOk();

        $event = AccountLoginEvent::query()->orderByDesc('id')->first();
        $this->assertSame('critical', $event->risk_level);
        $this->assertSame('London', $event->geo_city);

        $this->assertDatabaseHas('account_security_alerts', [
            'account_login_event_id' => $event->id,
            'type' => AccountSecurityAlert::TYPE_IMPOSSIBLE_TRAVEL,
        ]);

        // One message for the first (new device) sign-in and exactly one for the
        // second, even though it is both a new device and suspicious.
        Mail::assertQueued(AccountSecurityMail::class, 2);
        $last = Mail::queued(AccountSecurityMail::class)->last();
        $this->assertSame(AccountSecurityMail::SUSPICIOUS_LOGIN, $last->event);
        $this->assertStringContainsString('km', (string) $last->context['distance']);

        $this->withToken($this->token($second))
            ->getJson('/api/v1/customer/security/login-events?per_page=1')
            ->assertOk()
            ->assertJsonPath('data.events.0.risk_level', 'critical')
            ->assertJsonPath('data.events.0.risk_signals.0.key', 'new_device');
    }

    public function test_a_single_new_device_alone_is_not_classified_as_a_compromise(): void
    {
        config(['login-security.geolocation.provider' => 'none']);

        $customer = $this->makeCustomer();
        $this->signInCustomer($customer)->assertOk();

        $event = AccountLoginEvent::query()->sole();
        $this->assertSame('low', $event->risk_level);
        $this->assertDatabaseMissing('account_security_alerts', ['type' => AccountSecurityAlert::TYPE_SUSPICIOUS_LOGIN]);
        $this->assertDatabaseHas('account_security_alerts', ['type' => AccountSecurityAlert::TYPE_NEW_DEVICE]);

        $mail = Mail::queued(AccountSecurityMail::class)->sole();
        $this->assertSame(AccountSecurityMail::NEW_DEVICE, $mail->event);
    }

    public function test_the_alert_threshold_is_configurable(): void
    {
        config([
            'login-security.geolocation.provider' => 'none',
            'login-security.risk.thresholds' => ['low' => 0, 'medium' => 10, 'high' => 60, 'critical' => 85],
        ]);

        $customer = $this->makeCustomer();
        $this->signInCustomer($customer)->assertOk();

        $event = AccountLoginEvent::query()->sole();
        $this->assertSame('medium', $event->risk_level);
        $this->assertDatabaseHas('account_security_alerts', [
            'account_login_event_id' => $event->id,
            'type' => AccountSecurityAlert::TYPE_SUSPICIOUS_LOGIN,
        ]);

        $mail = Mail::queued(AccountSecurityMail::class)->sole();
        $this->assertSame(AccountSecurityMail::SUSPICIOUS_LOGIN, $mail->event);
    }

    private function useFixtures(): void
    {
        config([
            'login-security.geolocation.provider' => 'fixture',
            'login-security.geolocation.fixture' => [
                '8.8.8.8' => [
                    'country_code' => 'GH',
                    'country' => 'Ghana',
                    'region' => 'Greater Accra',
                    'city' => 'Accra',
                    'latitude' => 5.6037,
                    'longitude' => -0.1870,
                    'accuracy' => 80,
                    'isp' => 'Accra Fibre',
                ],
                '9.9.9.9' => [
                    'country_code' => 'GB',
                    'country' => 'United Kingdom',
                    'region' => 'England',
                    'city' => 'London',
                    'latitude' => 51.5072,
                    'longitude' => -0.1276,
                    'accuracy' => 80,
                    'isp' => 'London Transit',
                ],
            ],
        ]);
    }

    private function fromAddress(string $ip): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }
}
