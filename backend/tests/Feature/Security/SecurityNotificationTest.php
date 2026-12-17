<?php

namespace Tests\Feature\Security;

use App\Mail\AccountSecurityMail;
use App\Models\AccountLoginEvent;
use App\Models\AccountSecurityAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithLoginSecurity;
use Tests\TestCase;

class SecurityNotificationTest extends TestCase
{
    use InteractsWithLoginSecurity;
    use RefreshDatabase;

    public function test_a_new_device_email_is_queued_to_the_verified_address(): void
    {
        Mail::fake();
        config(['login-security.geolocation.provider' => 'none']);

        $customer = $this->makeCustomer();
        $this->signInCustomer($customer)->assertOk();

        Mail::assertQueued(AccountSecurityMail::class, function (AccountSecurityMail $mail) {
            return $mail->event === AccountSecurityMail::NEW_DEVICE
                && isset($mail->context['actions'][0]['url'])
                && str_contains($mail->context['actions'][0]['url'], '/security/login-confirmation/');
        });

        $event = AccountLoginEvent::query()->sole();
        $this->assertSame(AccountLoginEvent::CONFIRMATION_PENDING, $event->confirmation_status);

        $alert = AccountSecurityAlert::query()->where('type', AccountSecurityAlert::TYPE_NEW_DEVICE)->sole();
        $this->assertNotNull($alert->notified_at);
        $this->assertNull($alert->notification_error);
    }

    public function test_an_unverified_address_receives_no_security_email_and_the_alert_records_why(): void
    {
        Mail::fake();
        config(['login-security.geolocation.provider' => 'none']);

        $customer = $this->makeCustomer(['email_verified_at' => null]);
        $this->signInCustomer($customer)->assertOk();

        Mail::assertNothingQueued();

        $alert = AccountSecurityAlert::query()->where('type', AccountSecurityAlert::TYPE_NEW_DEVICE)->sole();
        $this->assertNull($alert->notified_at);
        $this->assertStringContainsString('not verified', (string) $alert->notification_error);

        $this->assertNull(AccountLoginEvent::query()->sole()->confirmation_status);
    }

    public function test_a_mail_outage_is_recorded_and_never_blocks_the_sign_in(): void
    {
        // No fake here: the mailer is resolved and fails, which the notification
        // service must catch.
        config([
            'login-security.geolocation.provider' => 'none',
            'mail.default' => 'mailer-that-does-not-exist',
        ]);

        $customer = $this->makeCustomer();
        $this->signInCustomer($customer)->assertOk();

        $this->assertSame(1, AccountLoginEvent::query()->count());

        $alert = AccountSecurityAlert::query()->where('type', AccountSecurityAlert::TYPE_NEW_DEVICE)->sole();
        $this->assertNotNull($alert->notification_error);
    }

    public function test_a_second_sign_in_from_a_known_device_sends_no_duplicate_email(): void
    {
        Mail::fake();
        config(['login-security.geolocation.provider' => 'none']);

        $customer = $this->makeCustomer();
        $first = $this->signInCustomer($customer)->assertOk();
        $cookie = $this->deviceCookie($first);

        $this->signInCustomer($customer, $cookie)->assertOk();

        // Only the first sign-in was a new device.
        Mail::assertQueued(AccountSecurityMail::class, 1);
        $this->assertSame(2, AccountLoginEvent::query()->count());
        $this->assertSame(1, AccountSecurityAlert::query()->where('type', AccountSecurityAlert::TYPE_NEW_DEVICE)->count());
    }

    public function test_a_revoked_session_notifies_the_account_owner(): void
    {
        Mail::fake();
        config(['login-security.geolocation.provider' => 'none']);

        $customer = $this->makeCustomer();
        $first = $this->signInCustomer($customer)->assertOk();
        $second = $this->signInCustomer($customer, $this->deviceCookie($first))->assertOk();

        Mail::fake();

        $sessions = $this->withToken($this->token($second))
            ->getJson('/api/v1/customer/security/sessions')
            ->assertOk()
            ->json('data.sessions');

        $other = collect($sessions)->firstWhere('is_current', false);

        $this->withToken($this->token($second))
            ->deleteJson('/api/v1/customer/security/sessions/'.$other['id'])
            ->assertOk();

        Mail::assertQueued(AccountSecurityMail::class, fn (AccountSecurityMail $mail) => $mail->event === AccountSecurityMail::SESSION_REVOKED);
    }
}
