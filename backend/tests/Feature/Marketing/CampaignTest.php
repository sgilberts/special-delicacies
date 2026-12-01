<?php

namespace Tests\Feature\Marketing;

use App\Models\MarketingCampaign;
use App\Services\Marketing\MarketingConsentService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Phase 20 — campaign foundation (decisions M1–M6, unresolved).
 *
 * Drafting and audience preview exist; sending is refused by the backend and no
 * live message is ever produced during testing.
 */
class CampaignTest extends TestCase
{
    use CreatesCrmFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        Mail::fake();
    }

    public function test_a_campaign_can_be_drafted_by_an_authorised_staff_member(): void
    {
        $this->actingAs($this->staffWith(['marketing.manage_campaigns']), 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns', [
                'subject' => 'Weekend specials',
                'body' => 'Our jollof is back this weekend.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft');
    }

    public function test_drafting_requires_its_permission(): void
    {
        $this->actingAs($this->staffWith(['marketing.view']), 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns', ['subject' => 'No', 'body' => 'No'])
            ->assertForbidden();
    }

    public function test_the_audience_preview_counts_only_consented_verified_customers(): void
    {
        $consented = $this->customer('0244009001');
        $this->customer('0244009002');

        app(MarketingConsentService::class)->record($consented, ['channel' => 'email', 'state' => 'granted'], 'staff', $this->superAdmin());

        $this->actingAs($this->staffWith(['marketing.manage_campaigns']), 'sanctum')
            ->getJson('/api/v1/admin/marketing/audience?channel=email')
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.channel', 'email');
    }

    public function test_a_campaign_cannot_be_approved_by_its_own_drafter(): void
    {
        $drafter = $this->staffWith(['marketing.manage_campaigns', 'marketing.send_campaigns']);

        $id = $this->actingAs($drafter, 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns', ['subject' => 'Subject', 'body' => 'Body'])
            ->json('data.id');

        $this->actingAs($drafter, 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns/'.$id.'/submit')->assertOk();

        $this->actingAs($drafter, 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns/'.$id.'/approve')
            ->assertStatus(409);
    }

    public function test_a_different_authorised_staff_member_can_approve(): void
    {
        $drafter = $this->staffWith(['marketing.manage_campaigns']);
        $sender = $this->staffWith(['marketing.send_campaigns']);

        $id = $this->actingAs($drafter, 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns', ['subject' => 'Subject', 'body' => 'Body'])
            ->json('data.id');

        $this->actingAs($drafter, 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns/'.$id.'/submit')->assertOk();

        $this->actingAs($sender, 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns/'.$id.'/approve')
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertSame(MarketingCampaign::STATUS_APPROVED, MarketingCampaign::query()->findOrFail($id)->status);
    }

    public function test_sending_is_refused_by_the_backend_and_no_message_is_sent(): void
    {
        $drafter = $this->staffWith(['marketing.manage_campaigns']);
        $sender = $this->staffWith(['marketing.send_campaigns']);

        $id = $this->actingAs($drafter, 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns', ['subject' => 'Subject', 'body' => 'Body'])
            ->json('data.id');

        $this->actingAs($drafter, 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns/'.$id.'/submit')->assertOk();
        $this->actingAs($sender, 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns/'.$id.'/approve')->assertOk();

        $this->actingAs($sender, 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns/'.$id.'/send')
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        Mail::assertNothingSent();
        $this->assertSame(MarketingCampaign::STATUS_APPROVED, MarketingCampaign::query()->findOrFail($id)->status);
        $this->assertSame(0, \App\Models\MarketingCampaignRecipient::query()->count());
    }

    public function test_sending_requires_the_send_permission(): void
    {
        $drafter = $this->staffWith(['marketing.manage_campaigns']);
        $id = $this->actingAs($drafter, 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns', ['subject' => 'Subject', 'body' => 'Body'])
            ->json('data.id');

        $this->actingAs($drafter, 'sanctum')
            ->postJson('/api/v1/admin/marketing/campaigns/'.$id.'/send')
            ->assertForbidden();
    }

    public function test_the_listing_reports_that_sending_is_disabled(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/marketing/campaigns')
            ->assertOk()
            ->assertJsonPath('sending.enabled', false);
    }
}
