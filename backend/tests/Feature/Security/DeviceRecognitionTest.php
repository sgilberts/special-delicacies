<?php

namespace Tests\Feature\Security;

use App\Models\AccountDevice;
use App\Models\AccountLoginEvent;
use App\Models\AccountLoginSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithLoginSecurity;
use Tests\TestCase;

class DeviceRecognitionTest extends TestCase
{
    use InteractsWithLoginSecurity;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_a_first_login_records_the_device_the_session_and_the_login_event(): void
    {
        $customer = $this->makeCustomer();

        $response = $this->signInCustomer($customer)->assertOk();

        $this->assertNotNull($this->deviceCookie($response), 'The login response must set the recognition cookie.');

        $device = AccountDevice::query()->sole();
        $this->assertSame($customer->getMorphClass(), $device->authenticatable_type);
        $this->assertSame($customer->id, $device->authenticatable_id);
        $this->assertSame('desktop', $device->device_category);
        $this->assertSame('windows', $device->os_family);
        $this->assertSame('chrome', $device->browser_family);
        $this->assertSame('web', $device->client_type);
        $this->assertNull($device->recognized_at);

        $event = AccountLoginEvent::query()->sole();
        $this->assertSame(AccountLoginEvent::RESULT_SUCCESS, $event->result);
        $this->assertTrue($event->is_new_device);
        $this->assertSame($device->id, $event->account_device_id);
        $this->assertSame('password', $event->auth_method);

        $session = AccountLoginSession::query()->sole();
        $this->assertSame($device->id, $session->account_device_id);
        $this->assertNotNull($session->personal_access_token_id);
        $this->assertFalse($session->remember_me);
    }

    public function test_a_second_login_from_the_same_device_is_recognised_and_reuses_the_record(): void
    {
        $customer = $this->makeCustomer();

        $first = $this->signInCustomer($customer)->assertOk();
        $cookie = $this->deviceCookie($first);

        $this->signInCustomer($customer, $cookie)->assertOk();

        $this->assertSame(1, AccountDevice::query()->count());
        $device = AccountDevice::query()->sole();
        $this->assertNotNull($device->recognized_at);

        $events = AccountLoginEvent::query()->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertTrue($events[0]->is_new_device);
        $this->assertFalse($events[1]->is_new_device);
    }

    public function test_two_sessions_from_one_browser_share_one_device_record(): void
    {
        $customer = $this->makeCustomer();

        $first = $this->signInCustomer($customer)->assertOk();
        $cookie = $this->deviceCookie($first);
        $this->signInCustomer($customer, $cookie)->assertOk();

        $this->assertSame(1, AccountDevice::query()->count());
        $this->assertSame(2, AccountLoginSession::query()->count());
    }

    public function test_a_different_browser_creates_a_second_device_record(): void
    {
        $customer = $this->makeCustomer();

        $this->signInCustomer($customer)->assertOk();

        // A second browser has its own recognition identifier, so it presents no
        // cookie and is recorded as a separate, unfamiliar device.
        $this->signInCustomer($customer, null, ['user_agent' => self::SAFARI_IPHONE])->assertOk();

        $this->assertSame(2, AccountDevice::query()->count());
        $this->assertSame(1, AccountDevice::query()->where('os_family', 'ios')->count());
    }

    public function test_an_unknown_user_agent_is_recorded_as_unknown_rather_than_guessed(): void
    {
        $customer = $this->makeCustomer();

        $this->signInCustomer($customer, null, ['user_agent' => ''])->assertOk();

        $device = AccountDevice::query()->sole();
        $this->assertSame('unknown', $device->device_category);
        $this->assertSame('unknown', $device->browser_family);
    }

    public function test_the_owner_can_rename_a_device(): void
    {
        $customer = $this->makeCustomer();
        $login = $this->signInCustomer($customer)->assertOk();
        $token = $this->token($login);
        $device = AccountDevice::query()->sole();

        $this->withToken($token)
            ->patchJson('/api/v1/customer/security/devices/'.$device->id, ['label' => 'My Office Laptop'])
            ->assertOk()
            ->assertJsonPath('data.label', 'My Office Laptop');

        $this->assertSame('My Office Laptop', $device->fresh()->label);
    }

    public function test_a_device_belonging_to_another_account_is_not_reachable(): void
    {
        $owner = $this->makeCustomer();
        $other = $this->makeCustomer();

        $this->signInCustomer($owner)->assertOk();
        $device = AccountDevice::query()->sole();

        $otherLogin = $this->signInCustomer($other)->assertOk();

        $this->withToken($this->token($otherLogin))
            ->patchJson('/api/v1/customer/security/devices/'.$device->id, ['label' => 'Hijacked'])
            ->assertNotFound();

        $this->assertNull($device->fresh()->label);
    }

    public function test_the_device_list_reports_the_current_device_and_the_summary(): void
    {
        $customer = $this->makeCustomer();
        $login = $this->signInCustomer($customer)->assertOk();

        $response = $this->withToken($this->token($login))
            ->getJson('/api/v1/customer/security/devices')
            ->assertOk()
            ->assertJsonPath('data.summary.total_devices', 1)
            ->assertJsonPath('data.summary.active_sessions', 1)
            ->assertJsonPath('data.devices.0.is_current', true)
            ->assertJsonPath('data.devices.0.is_recognized', false)
            ->assertJsonPath('data.devices.0.status', 'active');

        $this->assertSame('Chrome on Windows', $response->json('data.devices.0.label'));
        $this->assertStringContainsString('•••', (string) $response->json('data.devices.0.last_ip'));
    }
}
