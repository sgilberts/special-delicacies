<?php

namespace Tests\Feature\Security;

use App\Mail\AccountSecurityMail;
use App\Models\AccountLoginEvent;
use App\Models\AccountSecurityAlert;
use App\Models\AccountSecurityConfirmation;
use App\Models\StaffNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithLoginSecurity;
use Tests\TestCase;

class ConfirmationFlowTest extends TestCase
{
    use InteractsWithLoginSecurity;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);
        Mail::fake();
        config(['login-security.geolocation.provider' => 'none']);

        // The security team's notification centre needs an entitled recipient.
        $admin = \App\Models\User::factory()->create([
            'email' => 'security-admin@example.test',
            'password' => bcrypt('correct-horse-2026'),
            'is_active' => true,
        ]);
        $admin->roles()->attach(\App\Models\Role::query()->where('slug', 'super-admin')->sole());
    }

    public function test_the_confirmation_page_describes_the_sign_in_without_creating_a_session(): void
    {
        $customer = $this->makeCustomer();
        $login = $this->signInCustomer($customer)->assertOk();
        $links = $this->linksFromLatestMail();

        $this->app['auth']->forgetGuards();

        $response = $this->getJson('/api/v1/security/confirmations/'.$links['public_id'].'?token='.$links['token'])
            ->assertOk()
            ->assertJsonPath('data.event.device_category', 'desktop')
            ->assertJsonPath('data.used', false);

        $this->assertStringContainsString('•', (string) $response->json('data.account.email'));
        $this->assertSame(1, \App\Models\AccountLoginSession::query()->count(), 'The public page must not issue a session.');
        $this->assertSame(AccountLoginEvent::CONFIRMATION_PENDING, AccountLoginEvent::query()->sole()->confirmation_status);

        // The token only reads: it never turns into an authenticated request.
        $this->withToken($this->token($login))->getJson('/api/v1/customer/profile')->assertOk();
    }

    public function test_confirming_a_sign_in_records_the_response_and_the_token_cannot_be_reused(): void
    {
        $customer = $this->makeCustomer();
        $this->signInCustomer($customer)->assertOk();
        $links = $this->linksFromLatestMail();

        $this->postJson('/api/v1/security/confirmations/'.$links['public_id'], [
            'token' => $links['token'],
            'action' => 'confirm',
        ])->assertOk()->assertJsonPath('data.status', 'confirmed');

        $event = AccountLoginEvent::query()->sole();
        $this->assertSame(AccountLoginEvent::CONFIRMATION_CONFIRMED, $event->confirmation_status);
        $this->assertNotNull($event->confirmed_at);
        $this->assertSame('email_link', $event->confirmation_method);

        Mail::assertQueued(AccountSecurityMail::class, fn (AccountSecurityMail $mail) => $mail->event === AccountSecurityMail::LOGIN_CONFIRMED);

        $this->postJson('/api/v1/security/confirmations/'.$links['public_id'], [
            'token' => $links['token'],
            'action' => 'confirm',
        ])->assertStatus(422);
    }

    public function test_reporting_a_sign_in_revokes_the_session_and_alerts_the_security_team(): void
    {
        $customer = $this->makeCustomer();
        $login = $this->signInCustomer($customer)->assertOk();
        $token = $this->token($login);
        $links = $this->linksFromLatestMail();

        $this->postJson('/api/v1/security/confirmations/'.$links['public_id'], [
            'token' => $links['token'],
            'action' => 'report',
        ])->assertOk()->assertJsonPath('data.status', 'reported');

        // The reported session is revoked at the backend.
        $this->withToken($token)->getJson('/api/v1/customer/profile')->assertUnauthorized();

        $event = AccountLoginEvent::query()->sole();
        $this->assertSame(AccountLoginEvent::CONFIRMATION_REPORTED, $event->confirmation_status);

        $this->assertDatabaseHas('account_security_alerts', [
            'account_login_event_id' => $event->id,
            'type' => AccountSecurityAlert::TYPE_LOGIN_REPORTED,
        ]);
        $this->assertNotNull($event->device?->revoked_at);

        Mail::assertQueued(AccountSecurityMail::class, fn (AccountSecurityMail $mail) => $mail->event === AccountSecurityMail::LOGIN_REPORTED);

        $this->assertDatabaseHas('staff_notifications', [
            'event' => 'security.login_reported',
            'category' => StaffNotification::CATEGORY_SUPPORT,
        ]);
    }

    public function test_a_wrong_expired_or_mismatched_token_is_refused(): void
    {
        $customer = $this->makeCustomer();
        $this->signInCustomer($customer)->assertOk();
        $links = $this->linksFromLatestMail();

        $this->getJson('/api/v1/security/confirmations/'.$links['public_id'].'?token=not-the-token')
            ->assertStatus(422);

        // Bound to one event: another event's token does not open this one.
        $other = $this->makeCustomer();
        $this->signInCustomer($other)->assertOk();
        $otherLinks = $this->linksFromLatestMail();

        $this->getJson('/api/v1/security/confirmations/'.$links['public_id'].'?token='.$otherLinks['token'])
            ->assertStatus(422);

        // Expired.
        AccountSecurityConfirmation::query()
            ->where('public_id', $links['public_id'])
            ->update(['expires_at' => now()->subMinute()]);

        $this->getJson('/api/v1/security/confirmations/'.$links['public_id'].'?token='.$links['token'])
            ->assertStatus(422);
    }

    /** @return array{public_id:string, token:string, action:string} */
    private function linksFromLatestMail(): array
    {
        $mail = Mail::queued(AccountSecurityMail::class)->last();
        $url = (string) $mail->context['actions'][0]['url'];

        $parts = parse_url($url);
        $segments = array_values(array_filter(explode('/', (string) ($parts['path'] ?? ''))));
        parse_str((string) ($parts['query'] ?? ''), $query);

        return [
            'public_id' => (string) end($segments),
            'token' => (string) ($query['token'] ?? ''),
            'action' => (string) ($query['action'] ?? ''),
        ];
    }
}
