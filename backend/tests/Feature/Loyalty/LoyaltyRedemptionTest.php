<?php

namespace Tests\Feature\Loyalty;

use App\Models\LoyaltyReward;
use App\Services\Loyalty\LoyaltyRedemptionService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Phase 20 — decision L8 (owner approved): no redeemable rewards until the owner
 * approves the catalogue. The restriction is enforced by the backend, not by a
 * hidden button.
 */
class LoyaltyRedemptionTest extends TestCase
{
    use CreatesCrmFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_redemption_is_disabled_by_default(): void
    {
        $this->assertFalse(app(LoyaltyRedemptionService::class)->isEnabled());
        $this->assertSame([], app(LoyaltyRedemptionService::class)->availableRewards());
    }

    public function test_a_direct_redemption_attempt_is_rejected_by_the_backend(): void
    {
        $customer = $this->customer('0244006001');
        $reward = LoyaltyReward::create([
            'name' => 'Test reward', 'points_cost' => 100, 'is_active' => true, 'service_scope' => 'order',
        ]);

        $this->expectException(DomainException::class);
        app(LoyaltyRedemptionService::class)->redeem($customer, $reward, [], $this->superAdmin());
    }

    public function test_an_administrator_cannot_activate_an_unapproved_reward(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/v1/admin/loyalty/rewards', [
                'name' => 'Free dessert',
                'points_cost' => 500,
                'is_active' => true,
            ])
            ->assertStatus(409);

        $this->assertSame(0, LoyaltyReward::query()->count());
    }

    public function test_a_reward_can_be_recorded_but_stays_inactive(): void
    {
        $response = $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/v1/admin/loyalty/rewards', ['name' => 'Priority booking', 'points_cost' => 250])
            ->assertCreated()
            ->assertJsonPath('data.is_active', false);

        $this->assertFalse((bool) LoyaltyReward::query()->findOrFail($response->json('data.id'))->is_active);
    }

    public function test_the_customer_interface_reports_that_rewards_are_unavailable(): void
    {
        Sanctum::actingAs($this->customer('0244006002'));

        $this->getJson('/api/v1/customer/loyalty')
            ->assertOk()
            ->assertJsonPath('data.rewards.available', false)
            ->assertJsonPath('data.rewards.items', []);
    }
}
