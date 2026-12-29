<?php

namespace Tests\Feature;

use App\Contracts\SmsOtpDelivery;
use App\Events\RestaurantBrandingUpdated;
use App\Mail\AccountOtpMail;
use App\Mail\AccountSecurityMail;
use App\Mail\CustomerNotificationMail;
use App\Mail\PasskeySecurityAlertMail;
use App\Mail\PasswordRecoveryMail;
use App\Mail\TwoFactorSecurityAlertMail;
use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\RestaurantSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\CommercialDocumentNotifier;
use App\Services\Communication\CommunicationSettings;
use App\Services\MailBranding;
use App\Services\RestaurantBranding;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * One stored restaurant name brands every channel, and a rename reaches the
 * next message on each of them. Mail goes through the real mailer into the
 * in-memory `array` transport, so headers are asserted as they would be sent.
 */
class RestaurantBrandingTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = 'Akwaaba Kitchen';

    private const NEW = "Nana's Table";

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        RestaurantSetting::setValue('restaurant_name', self::OLD);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function rename(string $name = self::NEW): void
    {
        $this->putJson('/api/v1/admin/settings', ['settings' => [['key' => 'restaurant_name', 'value' => $name]]])->assertOk();
    }

    private function customer(): Customer
    {
        $customer = Customer::create([
            'name' => 'Ama Mensah', 'email' => 'ama@example.test', 'phone' => '0200000911',
            'password' => 'original-password', 'is_active' => true,
        ]);
        $customer->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now()])->save();

        return $customer;
    }

    /** @return array<int, Email> */
    private function sentMail(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn ($sent) => $sent->getOriginalMessage())->all();
    }

    private function lastMail(): Email
    {
        $sent = $this->sentMail();
        $this->assertNotEmpty($sent, 'No e-mail reached the transport.');

        return end($sent);
    }

    public function test_every_branding_reader_uses_the_stored_restaurant_record(): void
    {
        $this->assertSame(self::OLD, app(RestaurantBranding::class)->name());
        $this->assertSame(self::OLD, app(MailBranding::class)->data()['name']);
        $this->getJson('/api/v1/content')->assertOk()->assertJsonPath('data.restaurant_name', self::OLD);

        $this->assertSame(1, RestaurantSetting::where('key', RestaurantBranding::SETTING_KEY)->count());
    }

    public function test_saving_a_new_name_changes_later_responses_and_announces_it(): void
    {
        $this->admin();
        // Fill the per-request copies first: the save must invalidate them.
        app(MailBranding::class)->data();
        Event::fake([RestaurantBrandingUpdated::class]);

        $this->rename();

        $this->getJson('/api/v1/content')->assertOk()->assertJsonPath('data.restaurant_name', self::NEW);
        $this->getJson('/api/v1/admin/content')->assertOk()->assertJsonPath('data.restaurant_name', self::NEW);
        $this->assertSame(self::NEW, app(MailBranding::class)->data()['name']);
        Event::assertDispatched(RestaurantBrandingUpdated::class, fn ($event) => $event->name === self::NEW);
        $this->assertSame(1, RestaurantSetting::where('key', RestaurantBranding::SETTING_KEY)->count());
    }

    public function test_saving_other_settings_does_not_announce_a_rename(): void
    {
        $this->admin();
        Event::fake([RestaurantBrandingUpdated::class]);

        $this->putJson('/api/v1/admin/settings', ['settings' => [['key' => 'restaurant_phone', 'value' => '+233 30 000 0000']]])->assertOk();

        Event::assertNotDispatched(RestaurantBrandingUpdated::class);
    }

    public function test_the_cached_name_is_dropped_when_the_record_is_saved_or_deleted(): void
    {
        $this->assertSame(self::OLD, app(RestaurantBranding::class)->name());

        RestaurantSetting::setValue('restaurant_name', self::NEW);
        $this->assertSame(self::NEW, app(RestaurantBranding::class)->name());

        RestaurantSetting::where('key', 'restaurant_name')->firstOrFail()->delete();
        $this->assertSame(RestaurantBranding::DEFAULT_NAME, app(RestaurantBranding::class)->name());
    }

    public function test_missing_blank_or_unavailable_identity_falls_back_without_failing(): void
    {
        RestaurantSetting::setValue('restaurant_name', '   ');
        $this->assertSame(RestaurantBranding::DEFAULT_NAME, app(RestaurantBranding::class)->name());
        $this->getJson('/api/v1/content')->assertOk()->assertJsonPath('data.restaurant_name', RestaurantBranding::DEFAULT_NAME);

        RestaurantSetting::where('key', 'restaurant_name')->delete();
        Mail::to('ama@example.test')->send(new AccountOtpMail('123456', 'login'));
        $this->assertStringContainsString(RestaurantBranding::DEFAULT_NAME, (string) $this->lastMail()->getSubject());

        Schema::drop('restaurant_settings');
        app()->forgetScopedInstances();
        $this->assertSame(RestaurantBranding::DEFAULT_NAME, app(RestaurantBranding::class)->name());
    }

    public function test_every_mailable_subject_and_visible_body_follow_a_rename(): void
    {
        $notification = (new CustomerNotification([
            'category' => CustomerNotification::CATEGORY_ORDER, 'title' => 'Order confirmed',
            'body' => 'We are cooking.', 'action_path' => '/account',
        ]))->forceFill(['created_at' => now()]);

        /** @var array<string, callable(): Mailable> $mailables */
        $mailables = [
            'otp' => fn () => new AccountOtpMail('123456', 'login'),
            'recovery' => fn () => new PasswordRecoveryMail('https://shop.example.test/reset', '731905', 15, 'challenge-1'),
            'notification' => fn () => new CustomerNotificationMail($notification),
            'security' => fn () => new AccountSecurityMail(AccountSecurityMail::NEW_DEVICE, []),
            'two-factor' => fn () => new TwoFactorSecurityAlertMail('two_factor_enabled', []),
            'passkey' => fn () => new PasskeySecurityAlertMail('registered', []),
        ];

        foreach ([self::OLD, self::NEW] as $name) {
            RestaurantSetting::setValue('restaurant_name', $name);
            $other = $name === self::OLD ? self::NEW : self::OLD;

            foreach ($mailables as $label => $make) {
                Mail::to('ama@example.test')->send($make());
                $mail = $this->lastMail();
                $html = html_entity_decode((string) $mail->getHtmlBody(), ENT_QUOTES);

                $this->assertStringContainsString($name, (string) $mail->getSubject(), "{$label} subject");
                $this->assertStringContainsString($name, $html, "{$label} body");
                $this->assertStringNotContainsString($other, $mail->getSubject().$html, $label);
                $this->assertStringNotContainsString(RestaurantBranding::DEFAULT_NAME, $mail->getSubject().$html, $label);
            }
        }
    }

    public function test_the_sender_display_name_follows_the_restaurant_unless_deliberately_overridden(): void
    {
        $settings = app(CommunicationSettings::class);
        $settings->applyMailConfiguration();
        $this->assertSame(self::OLD, config('mail.from.name'));

        RestaurantSetting::setValue('restaurant_name', self::NEW);
        app(CommunicationSettings::class)->applyMailConfiguration();
        Mail::forgetMailers();
        Mail::to('ama@example.test')->send(new AccountOtpMail('123456', 'login'));
        $this->assertSame(self::NEW, $this->lastMail()->getFrom()[0]->getName());

        app(CommunicationSettings::class)->put('mail_from_name', 'Reservations Desk');
        app(CommunicationSettings::class)->applyMailConfiguration();
        $this->assertSame('Reservations Desk', config('mail.from.name'));
    }

    public function test_saving_the_mail_form_does_not_freeze_the_sender_name(): void
    {
        $this->admin();
        $this->getJson('/api/v1/admin/communication-settings')->assertOk()
            ->assertJsonPath('data.settings.mail_from_name', '');

        // The form shows the current restaurant name; saving it is not an override.
        $this->putJson('/api/v1/admin/communication-settings', [
            'recovery_mode' => 'email', 'sms_provider' => 'arkesel',
            'recovery_otp_expiry_minutes' => 15, 'mail_from_name' => self::OLD,
        ])->assertOk()->assertJsonPath('data.settings.mail_from_name', '');

        $this->rename();
        $this->getJson('/api/v1/content')->assertOk();
        $this->assertSame(self::NEW, config('mail.from.name'));
    }

    /** The same daemon loop production runs, stopped once the queue is empty. */
    private function runWorker(): void
    {
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);
    }

    /** Policy: a queued e-mail is branded when the worker sends it, not when it was queued. */
    public function test_queued_mail_uses_the_name_current_when_a_running_worker_sends_it(): void
    {
        config(['queue.default' => 'database']);

        // The worker process is already warm: it has sent mail under the old name.
        app(CommunicationSettings::class)->applyMailConfiguration();
        Mail::to('ama@example.test')->queue(new AccountSecurityMail(AccountSecurityMail::NEW_DEVICE, []));
        $this->runWorker();
        $this->assertSame(self::OLD, $this->lastMail()->getFrom()[0]->getName());

        Mail::to('ama@example.test')->queue(new AccountSecurityMail(AccountSecurityMail::NEW_DEVICE, []));
        $this->assertDatabaseCount('jobs', 1);

        // Another process renames the restaurant, so no model event fires here.
        RestaurantSetting::query()->where('key', 'restaurant_name')->update(['value' => self::NEW]);
        $this->runWorker();

        $mail = $this->lastMail();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame(self::NEW, $mail->getFrom()[0]->getName());
        $this->assertStringContainsString(self::NEW, (string) $mail->getSubject());
        $this->assertStringNotContainsString(self::OLD, html_entity_decode((string) $mail->getHtmlBody(), ENT_QUOTES));
    }

    public function test_document_email_uses_current_branding_and_keeps_document_facts(): void
    {
        $document = CommercialDocument::forceCreate([
            'document_type' => CommercialDocument::TYPE_INVOICE, 'document_number' => 'INV-000042',
            'customer_id' => $this->customer()->id, 'status' => 'issued', 'currency' => 'GHS',
            'subtotal' => '120.00', 'total' => '120.00', 'issue_date' => today(),
        ]);

        foreach ([self::OLD, self::NEW] as $name) {
            RestaurantSetting::setValue('restaurant_name', $name);
            $this->assertTrue(app(CommercialDocumentNotifier::class)->issued($document->fresh('customer')));

            $mail = $this->lastMail();
            $this->assertSame($name.' — Invoice INV-000042', $mail->getSubject());
            $this->assertStringEndsWith($name, trim((string) $mail->getTextBody()));
            $this->assertStringContainsString('120.00', (string) $mail->getTextBody());
        }
    }

    public function test_sms_body_uses_the_current_name_while_the_provider_sender_id_stays_fixed(): void
    {
        $this->customer();
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => [['id' => 'ark-1']]])]);
        foreach ([
            'recovery_mode' => 'sms', 'sms_provider' => 'arkesel', 'arkesel_enabled' => 'true',
            'arkesel_api_key' => 'test-key', 'arkesel_sender_id' => 'AKWAABA',
        ] as $key => $value) {
            app(CommunicationSettings::class)->put($key, $value);
        }

        foreach ([self::OLD, self::NEW] as $name) {
            RestaurantSetting::setValue('restaurant_name', $name);
            $this->travel(20)->minutes();
            $this->postJson('/api/v1/customers/password/forgot', ['email' => 'ama@example.test'])->assertSuccessful();
        }

        $requests = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values();
        $this->assertCount(2, $requests);
        $this->assertStringContainsString('Your '.self::OLD.' password reset code is', $requests[0]['message']);
        $this->assertStringContainsString('Your '.self::NEW.' password reset code is', $requests[1]['message']);
        // Sender IDs are registered with the provider; a rename cannot change them.
        $this->assertSame(['AKWAABA', 'AKWAABA'], $requests->pluck('sender')->all());
    }
}
