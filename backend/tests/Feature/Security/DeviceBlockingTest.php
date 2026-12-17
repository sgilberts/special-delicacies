<?php

namespace Tests\Feature\Security;

use App\Models\AccountBlockedDevice;
use App\Models\AccountDevice;
use App\Models\AccountLoginEvent;
use App\Models\AccountSecurityAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithLoginSecurity;
use Tests\TestCase;

class DeviceBlockingTest extends TestCase
{
    use InteractsWithLoginSecurity;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['login-security.geolocation.provider' => 'none']);
    }

    public function test_blocking_requires_the_account_password(): void
    {
        $customer = $this->makeCustomer();
        $login = $this->signInCustomer($customer)->assertOk();
        $device = AccountDevice::query()->sole();

        $this->withToken($this->token($login))
            ->postJson('/api/v1/customer/security/devices/'.$device->id.'/block', ['password' => 'wrong-password'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertSame(0, AccountBlockedDevice::query()->count());
    }

    public function test_blocking_revokes_the_device_sessions_and_refuses_the_next_sign_in(): void
    {
        $customer = $this->makeCustomer();
        $login = $this->signInCustomer($customer)->assertOk();
        $cookie = $this->deviceCookie($login);
        $token = $this->token($login);
        $device = AccountDevice::query()->sole();

        $this->withToken($token)
            ->postJson('/api/v1/customer/security/devices/'.$device->id.'/block', ['password' => 'correct-horse-2026', 'reason' => 'Not my phone'])
            ->assertOk()
            ->assertJsonPath('data.blocked', true);

        $this->assertDatabaseHas('account_blocked_devices', [
            'account_device_id' => $device->id,
            'reason' => 'Not my phone',
        ]);

        // The blocked device's session is gone at the backend.
        $this->withToken($token)->getJson('/api/v1/customer/profile')->assertUnauthorized();

        // A sign-in that presents the blocked recognition identifier is refused
        // after the password is verified, so the refusal reveals nothing.
        $this->signInCustomer($customer, $cookie)
            ->assertForbidden()
            ->assertJsonPath('code', 'device_blocked');

        $this->assertDatabaseHas('account_login_events', [
            'authenticatable_id' => $customer->id,
            'failure_reason' => 'blocked_device',
        ]);
        $this->assertDatabaseHas('account_security_alerts', [
            'authenticatable_id' => $customer->id,
            'type' => AccountSecurityAlert::TYPE_BLOCKED_DEVICE_ATTEMPT,
        ]);
    }

    public function test_a_block_is_account_scoped_and_does_not_affect_another_customer(): void
    {
        $owner = $this->makeCustomer();
        $other = $this->makeCustomer();

        $ownerLogin = $this->signInCustomer($owner)->assertOk();
        $cookie = $this->deviceCookie($ownerLogin);
        $device = AccountDevice::query()->sole();

        $this->withToken($this->token($ownerLogin))
            ->postJson('/api/v1/customer/security/devices/'.$device->id.'/block', ['password' => 'correct-horse-2026'])
            ->assertOk();

        // The same browser, signing in to a different account, is not blocked.
        $this->signInCustomer($other, $cookie)->assertOk();
    }

    public function test_a_spoofed_user_agent_does_not_bypass_the_block_but_still_needs_full_authentication(): void
    {
        $customer = $this->makeCustomer();
        $login = $this->signInCustomer($customer)->assertOk();
        $device = AccountDevice::query()->sole();
        $token = $this->token($login);

        $this->withToken($token)
            ->postJson('/api/v1/customer/security/devices/'.$device->id.'/block', ['password' => 'correct-horse-2026'])
            ->assertOk();

        // A different browser (no recognition identifier) that copies the
        // blocked device's user agent is a new, unrecognised device. It is
        // allowed only because the full password was verified, and it is
        // recorded as a new device.
        $this->signInCustomer($customer, '', ['user_agent' => self::CHROME_WINDOWS])->assertOk();

        $newEvent = AccountLoginEvent::query()->orderByDesc('id')->first();
        $this->assertTrue($newEvent->is_new_device);
        $this->assertNotSame($device->id, $newEvent->account_device_id);
        $this->assertDatabaseHas('account_blocked_devices', ['account_device_id' => $device->id, 'unblocked_at' => null]);
    }

    public function test_a_blocked_device_can_be_unblocked_after_re_authentication(): void
    {
        $customer = $this->makeCustomer();
        $login = $this->signInCustomer($customer)->assertOk();
        $cookie = $this->deviceCookie($login);
        $device = AccountDevice::query()->sole();

        $this->withToken($this->token($login))
            ->postJson('/api/v1/customer/security/devices/'.$device->id.'/block', ['password' => 'correct-horse-2026'])
            ->assertOk();

        // A new browser signs in with the full credentials and lifts the block.
        $newLogin = $this->signInCustomer($customer, '')->assertOk();

        $this->withToken($this->token($newLogin))
            ->postJson('/api/v1/customer/security/devices/'.$device->id.'/unblock', ['password' => 'correct-horse-2026'])
            ->assertOk()
            ->assertJsonPath('data.blocked', false);

        // The previously blocked browser can sign in again.
        $this->signInCustomer($customer, $cookie)->assertOk();

        $this->assertDatabaseHas('account_blocked_devices', ['account_device_id' => $device->id]);
        $this->assertNotNull(AccountBlockedDevice::query()->sole()->unblocked_at);
    }

    public function test_the_device_history_survives_a_block(): void
    {
        $customer = $this->makeCustomer();
        $login = $this->signInCustomer($customer)->assertOk();
        $device = AccountDevice::query()->sole();

        $this->withToken($this->token($login))
            ->postJson('/api/v1/customer/security/devices/'.$device->id.'/block', ['password' => 'correct-horse-2026'])
            ->assertOk();

        $this->assertNotNull(AccountDevice::query()->find($device->id));
        $this->assertSame(1, AccountLoginEvent::query()->where('account_device_id', $device->id)->count());
        $this->assertDatabaseHas('account_security_events', ['event' => 'device_blocked']);
    }
}
