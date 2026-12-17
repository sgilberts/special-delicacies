<?php

namespace Tests\Feature\Security;

use App\Models\AccountLoginSession;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Concerns\InteractsWithLoginSecurity;
use Tests\TestCase;

class SessionRevocationTest extends TestCase
{
    use InteractsWithLoginSecurity;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['login-security.geolocation.provider' => 'none']);
    }

    public function test_signing_out_one_device_rejects_that_session_on_the_backend(): void
    {
        $customer = $this->makeCustomer();
        $first = $this->signInCustomer($customer)->assertOk();
        $cookie = $this->deviceCookie($first);
        $second = $this->signInCustomer($customer, $cookie)->assertOk();

        $tokenOne = $this->token($first);
        $tokenTwo = $this->token($second);

        $sessions = $this->withToken($tokenTwo)->getJson('/api/v1/customer/security/sessions')->assertOk()->json('data.sessions');
        $this->assertCount(2, $sessions);

        $other = collect($sessions)->firstWhere('is_current', false);

        $this->withToken($tokenTwo)
            ->deleteJson('/api/v1/customer/security/sessions/'.$other['id'])
            ->assertOk();

        // The revoked token is rejected by the backend on its next request.
        $this->withToken($tokenOne)->getJson('/api/v1/customer/profile')->assertUnauthorized();
        $this->withToken($tokenTwo)->getJson('/api/v1/customer/profile')->assertOk();

        $this->assertNotNull(AccountLoginSession::query()->find($other['id'])->revoked_at);
    }

    public function test_signing_out_all_other_devices_keeps_the_current_session(): void
    {
        $customer = $this->makeCustomer();
        $first = $this->signInCustomer($customer)->assertOk();
        $cookie = $this->deviceCookie($first);
        $second = $this->signInCustomer($customer, $cookie)->assertOk();

        $this->withToken($this->token($second))
            ->postJson('/api/v1/customer/security/sessions/revoke-others')
            ->assertOk()
            ->assertJsonPath('data.revoked', 1);

        $this->withToken($this->token($first))->getJson('/api/v1/customer/profile')->assertUnauthorized();
        $this->withToken($this->token($second))->getJson('/api/v1/customer/profile')->assertOk();
    }

    public function test_signing_out_everywhere_ends_the_current_session_too(): void
    {
        $customer = $this->makeCustomer();
        $login = $this->signInCustomer($customer)->assertOk();
        $token = $this->token($login);

        $this->withToken($token)
            ->postJson('/api/v1/customer/security/sessions/revoke-all')
            ->assertOk()
            ->assertJsonPath('data.signed_out_current', true);

        $this->withToken($token)->getJson('/api/v1/customer/profile')->assertUnauthorized();
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_revoking_a_remembered_session_stops_the_cookie_authenticating(): void
    {
        $customer = $this->makeCustomer();
        $remembered = $this->signInCustomer($customer, null, ['remember' => true])->assertOk();
        $rememberCookie = $this->rememberCookie($remembered, 'sd_customer_remember');
        $this->assertNotNull($rememberCookie);

        // The remembered cookie authenticates on its own.
        $this->withCredentials()
            ->withHeader('Authorization', '')
            ->withUnencryptedCookie('sd_customer_remember', $rememberCookie)
            ->getJson('/api/v1/customer/profile')
            ->assertOk();

        // A second, ordinary sign-in revokes the remembered session.
        $second = $this->signInCustomer($customer)->assertOk();

        $sessions = $this->withToken($this->token($second))
            ->getJson('/api/v1/customer/security/sessions')
            ->assertOk()
            ->json('data.sessions');

        $rememberedSession = collect($sessions)->firstWhere('remember_me', true);
        $this->assertNotNull($rememberedSession);

        $this->withToken($this->token($second))
            ->deleteJson('/api/v1/customer/security/sessions/'.$rememberedSession['id'])
            ->assertOk();

        $this->withCredentials()
            ->withHeader('Authorization', '')
            ->withUnencryptedCookie('sd_customer_remember', $rememberCookie)
            ->getJson('/api/v1/customer/profile')
            ->assertUnauthorized();
    }

    public function test_a_customer_session_cannot_reach_staff_endpoints_and_vice_versa(): void
    {
        $customer = $this->makeCustomer();
        $login = $this->signInCustomer($customer)->assertOk();

        $this->withToken($this->token($login))
            ->getJson('/api/v1/auth/security/devices')
            ->assertForbidden();

        $this->withToken($this->token($login))
            ->getJson('/api/v1/customer/security/devices')
            ->assertOk();
    }

    public function test_a_session_cannot_be_revoked_from_another_account(): void
    {
        $owner = $this->makeCustomer();
        $intruder = $this->makeCustomer();

        $ownerLogin = $this->signInCustomer($owner)->assertOk();
        $intruderLogin = $this->signInCustomer($intruder)->assertOk();

        $sessionId = AccountLoginSession::query()
            ->where('authenticatable_id', $owner->id)
            ->where('authenticatable_type', Customer::class)
            ->sole()
            ->id;

        $this->withToken($this->token($intruderLogin))
            ->deleteJson('/api/v1/customer/security/sessions/'.$sessionId)
            ->assertNotFound();

        $this->withToken($this->token($ownerLogin))
            ->getJson('/api/v1/customer/profile')
            ->assertOk();
    }
}
