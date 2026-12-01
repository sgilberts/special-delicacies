<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingConsentEvent;
use App\Models\NotificationPreference;
use App\Services\Marketing\MarketingConsentService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Phase 20 — marketing consent (decision M1, unresolved; explicit opt-in applied).
 *
 * Consent must stay separate from the transactional notification preferences.
 */
class MarketingConsentTest extends TestCase
{
    use CreatesCrmFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_no_consent_exists_until_an_event_is_recorded(): void
    {
        $customer = $this->customer('0244008001');

        $this->assertFalse(app(MarketingConsentService::class)->hasConsent($customer, 'email'));

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/customer/marketing-consent')
            ->assertOk()
            ->assertJsonPath('data.channels.email.consented', false)
            ->assertJsonPath('data.transactional_preferences_are_separate', true);
    }

    public function test_a_customer_grants_and_withdraws_consent_from_the_portal(): void
    {
        $customer = $this->customer('0244008002');
        Sanctum::actingAs($customer);

        $this->patchJson('/api/v1/customer/marketing-consent', ['email' => true])
            ->assertOk()
            ->assertJsonPath('data.channels.email.consented', true);

        $event = MarketingConsentEvent::query()->firstOrFail();
        $this->assertSame('portal', $event->source);
        $this->assertSame('granted', $event->state);
        $this->assertNotNull($event->recorded_at);

        $this->patchJson('/api/v1/customer/marketing-consent', ['email' => false])
            ->assertOk()
            ->assertJsonPath('data.channels.email.consented', false);

        $this->assertSame(2, MarketingConsentEvent::query()->count());
        $this->assertSame('withdrawn', MarketingConsentEvent::query()->orderByDesc('id')->firstOrFail()->state);
    }

    public function test_withdrawing_marketing_consent_does_not_change_transactional_preferences(): void
    {
        $customer = $this->customer('0244008003');
        NotificationPreference::forCustomer($customer->id);

        Sanctum::actingAs($customer);
        $this->patchJson('/api/v1/customer/marketing-consent', ['email' => true])->assertOk();
        $this->patchJson('/api/v1/customer/marketing-consent', ['email' => false])->assertOk();

        $preference = NotificationPreference::forCustomer($customer->id);
        $this->assertTrue((bool) $preference->email_enabled);
        $this->assertTrue((bool) $preference->sms_enabled);
    }

    public function test_granting_marketing_consent_does_not_enable_a_transactional_opt_out(): void
    {
        $customer = $this->customer('0244008004');
        NotificationPreference::forCustomer($customer->id)->forceFill(['email_enabled' => false])->save();

        Sanctum::actingAs($customer);
        $this->patchJson('/api/v1/customer/marketing-consent', ['email' => true])->assertOk();

        $this->assertFalse((bool) NotificationPreference::forCustomer($customer->id)->email_enabled);
    }

    public function test_staff_record_consent_only_with_the_consent_permission(): void
    {
        $customer = $this->customer('0244008005');

        $this->actingAs($this->staffWith(['marketing.view']), 'sanctum')
            ->postJson('/api/v1/admin/marketing/consent/'.$customer->id, ['channel' => 'email', 'state' => 'granted'])
            ->assertForbidden();

        $this->actingAs($this->staffWith(['marketing.manage_consent']), 'sanctum')
            ->postJson('/api/v1/admin/marketing/consent/'.$customer->id, ['channel' => 'email', 'state' => 'granted'])
            ->assertOk()
            ->assertJsonPath('data.email.consented', true);
    }

    public function test_an_unavailable_channel_is_rejected(): void
    {
        $customer = $this->customer('0244008006');

        $this->actingAs($this->staffWith(['marketing.manage_consent']), 'sanctum')
            ->postJson('/api/v1/admin/marketing/consent/'.$customer->id, ['channel' => 'sms', 'state' => 'granted'])
            ->assertStatus(422);
    }

    public function test_the_consented_audience_excludes_unverified_and_withdrawn_customers(): void
    {
        $consented = $this->customer('0244008007');
        $withdrawn = $this->customer('0244008008');
        $unverified = $this->customer('0244008009', verified: false);
        $unverified->forceFill(['email_verified_at' => null])->save();

        $service = app(MarketingConsentService::class);
        foreach ([$consented, $withdrawn] as $customer) {
            $service->record($customer, ['channel' => 'email', 'state' => 'granted'], 'staff', $this->superAdmin());
        }
        $service->record($withdrawn, ['channel' => 'email', 'state' => 'withdrawn'], 'staff', $this->superAdmin());
        $service->record($unverified, ['channel' => 'email', 'state' => 'granted'], 'staff', $this->superAdmin());

        $ids = $service->consentedQuery('email')->pluck('id')->all();

        $this->assertContains($consented->id, $ids);
        $this->assertNotContains($withdrawn->id, $ids);
        $this->assertNotContains($unverified->id, $ids);
    }

    public function test_the_consent_register_lists_recorded_consent(): void
    {
        $customer = $this->customer('0244008010');
        app(MarketingConsentService::class)->record($customer, ['channel' => 'email', 'state' => 'granted'], 'staff', $this->superAdmin());

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/marketing/consent')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.channels.email.state', 'granted')
            ->assertJsonPath('transactional_preferences_are_separate', true);
    }
}
