<?php

namespace Tests\Feature;

use App\Mail\AccountOtpMail;
use App\Mail\CustomerNotificationMail;
use App\Mail\PasswordRecoveryMail;
use App\Mail\ReservationNotificationMail;
use App\Models\CustomerNotification;
use App\Models\Reservation;
use App\Models\RestaurantSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\MailBranding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The shared Stitch-derived e-mail design: one branded layout for every
 * customer-facing message, driven by the same RestaurantSetting rows the
 * application reads, with no secrets or localhost asset URLs leaking into it.
 */
class EmailTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://api.example.test',
            'app.frontend_url' => 'https://shop.example.test',
        ]);
    }

    private function brandSettings(): void
    {
        RestaurantSetting::setValue('restaurant_name', 'Delicacies Test Kitchen');
        RestaurantSetting::setValue('restaurant_logo', '/storage/branding/logo.png');
        RestaurantSetting::setValue('theme_accent_color', '#2BA6B8');
        RestaurantSetting::setValue('restaurant_phone', '+233 30 254 8890');
        RestaurantSetting::setValue('restaurant_email', 'concierge@example.test');
        RestaurantSetting::setValue('restaurant_address', '14 Boundary Rd, East Legon');
        RestaurantSetting::setValue('restaurant_city', 'Accra');
    }

    public function test_shared_branded_layout_renders_configured_logo_accent_and_otp_details(): void
    {
        $this->brandSettings();

        $html = (new AccountOtpMail('482913', 'verify your email address', 10))->render();

        $this->assertStringContainsString('https://api.example.test/storage/branding/logo.png', $html);
        $this->assertStringContainsString('#2ba6b8', $html);
        $this->assertStringContainsString('Delicacies Test Kitchen', $html);
        $this->assertStringContainsString('482913', $html);
        $this->assertStringContainsString('10 minutes', $html);
        $this->assertStringContainsString('Never share this code', $html);
        $this->assertStringNotContainsString('localhost', $html);
        // Email-safe markup: tables and inline styles, never a script.
        $this->assertStringContainsString('<table', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function test_password_recovery_email_uses_the_secure_reset_url_and_configured_branding(): void
    {
        $this->brandSettings();
        $resetUrl = 'https://shop.example.test/account/password/reset?challenge=abc123&token=secret-token';

        $html = (new PasswordRecoveryMail($resetUrl, '731905', 15, 'challenge-abc123'))->render();

        // The href is HTML-escaped in the markup, as an e-mail client expects.
        $this->assertStringContainsString($resetUrl, html_entity_decode($html));
        $this->assertStringContainsString('731905', $html);
        $this->assertStringContainsString('15 minutes', $html);
        $this->assertStringContainsString('challenge-abc123', $html);
        $this->assertStringContainsString('Didn’t request this password reset?', $html);
        $this->assertStringContainsString('https://api.example.test/storage/branding/logo.png', $html);
        $this->assertStringNotContainsString('localhost', $html);
    }

    public function test_customer_notification_email_renders_recorded_values_and_account_link(): void
    {
        $this->brandSettings();

        $notification = (new CustomerNotification([
            'category' => CustomerNotification::CATEGORY_ORDER,
            'title' => 'Your order is confirmed',
            'body' => 'Our kitchen is preparing order SD-4098.',
            'subject_reference' => 'SD-4098',
            'action_path' => '/account',
        ]))->forceFill(['created_at' => Carbon::parse('2026-12-04 19:00:00')]);

        $html = (new CustomerNotificationMail($notification))->render();

        $this->assertStringContainsString('Your order is confirmed', $html);
        $this->assertStringContainsString('Our kitchen is preparing order SD-4098.', $html);
        $this->assertStringContainsString('SD-4098', $html);
        $this->assertStringContainsString('https://shop.example.test/account', $html);
        $this->assertStringContainsString('Order', $html);
        $this->assertStringNotContainsString('localhost', $html);
    }

    public function test_reservation_email_renders_the_actual_booking_state_for_customer_and_staff(): void
    {
        $this->brandSettings();

        $reservation = new Reservation([
            'reference' => 'RSV-2048',
            'contact_name' => 'Ama Mensah',
            'party_size' => 4,
            'starts_at' => Carbon::parse('2026-12-06 19:00:00'),
            'ends_at' => Carbon::parse('2026-12-06 21:00:00'),
            'status' => Reservation::STATUS_CONFIRMED,
        ]);

        $customerHtml = (new ReservationNotificationMail($reservation, 'Reservation confirmed', 'Table held for 15 minutes.'))->render();
        $this->assertStringContainsString('RSV-2048', $customerHtml);
        $this->assertStringContainsString('Ama Mensah', $customerHtml);
        $this->assertStringContainsString('4 guests', $customerHtml);
        $this->assertStringContainsString('Confirmed', $customerHtml);
        $this->assertStringContainsString('https://shop.example.test/reservations/RSV-2048', $customerHtml);
        // The button must carry a token the public page can exchange for the
        // booking, otherwise the page opens as "not found".
        $this->assertMatchesRegularExpression('#/reservations/RSV-2048\?token=([0-9a-f]{64})#', $customerHtml);
        preg_match('#/reservations/RSV-2048\?token=([0-9a-f]{64})#', $customerHtml, $link);
        $this->assertTrue(app(\App\Services\ReservationAccess::class)->matches($reservation, $link[1]));

        $staffHtml = (new ReservationNotificationMail($reservation, 'Reservation confirmed', null, 'staff'))->render();
        $this->assertStringContainsString('Hello team,', $staffHtml);
        $this->assertStringContainsString('https://shop.example.test/admin/reservations', $staffHtml);
    }

    public function test_plain_text_alternatives_carry_the_same_security_details(): void
    {
        $this->brandSettings();
        $brand = app(MailBranding::class)->data();

        $otp = view('emails.text.account-otp', [
            'brand' => $brand,
            'code' => '482913',
            'purpose' => 'verify your email address',
            'expiresInMinutes' => 10,
        ])->render();
        $this->assertStringContainsString('482913', $otp);
        $this->assertStringContainsString('10 minutes', $otp);
        $this->assertStringContainsString('Never share this code', $otp);

        $recovery = view('emails.text.password-recovery', [
            'brand' => $brand,
            'resetUrl' => 'https://shop.example.test/account/password/reset?challenge=abc&token=tok',
            'code' => '731905',
            'expiresInMinutes' => 15,
            'reference' => 'challenge-abc',
        ])->render();
        $this->assertStringContainsString('https://shop.example.test/account/password/reset?challenge=abc&token=tok', $recovery);
        $this->assertStringContainsString('731905', $recovery);
        $this->assertStringNotContainsString('<html', $recovery);
    }

    public function test_public_content_exposes_a_branding_version_that_changes_with_the_logo(): void
    {
        $this->brandSettings();

        $first = $this->getJson('/api/v1/content')->assertOk()->json('data.branding_version');
        $this->assertNotEmpty($first);

        $same = $this->getJson('/api/v1/content')->assertOk()->json('data.branding_version');
        $this->assertSame($first, $same);

        RestaurantSetting::setValue('restaurant_logo', '/storage/branding/logo-v2.png');

        $second = $this->getJson('/api/v1/content')->assertOk()->json('data.branding_version');
        $this->assertNotSame($first, $second);
    }

    public function test_email_preview_requires_staff_permission_and_renders_sample_templates(): void
    {
        $this->brandSettings();
        $this->getJson('/api/v1/admin/content/email-preview/otp')->assertUnauthorized();

        $this->artisan('db:seed', ['--class' => 'RoleAndPermissionSeeder']);
        $admin = User::create([
            'name' => 'Preview Admin',
            'email' => 'preview@test.local',
            'password' => bcrypt('secret1234'),
            'is_active' => true,
        ]);
        $admin->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());

        foreach (['otp', 'password-recovery', 'notification', 'reservation'] as $template) {
            $response = $this->actingAs($admin, 'sanctum')
                ->get('/api/v1/admin/content/email-preview/'.$template)
                ->assertOk();
            $this->assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));
            $this->assertStringContainsString('https://api.example.test/storage/branding/logo.png', $response->getContent());
        }

        $this->actingAs($admin, 'sanctum')
            ->get('/api/v1/admin/content/email-preview/unknown')
            ->assertNotFound();
    }
}
