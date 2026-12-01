<?php

namespace Tests\Feature\Loyalty;

use App\Models\AdminAuditLog;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Phase 20 — decision L2 (owner approved): 10 points per GHS 1.00 by default,
 * changeable by authorised administrators and staff, audited and prospective.
 */
class LoyaltySettingsTest extends TestCase
{
    use CreatesCrmFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_the_approved_default_rate_is_active(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/loyalty/settings')
            ->assertOk()
            ->assertJsonPath('data.points_per_unit', '10.0000')
            ->assertJsonPath('data.earning_basis', 'verified_receipt')
            ->assertJsonPath('data.is_enabled', true)
            ->assertJsonPath('data.rounding_mode', 'floor')
            ->assertJsonPath('data.redemption.enabled', false);
    }

    public function test_an_authorised_change_is_saved_and_audited_with_both_values(): void
    {
        $actor = $this->superAdmin();

        $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/admin/loyalty/settings', ['points_per_unit' => 12.5])
            ->assertOk()
            ->assertJsonPath('data.points_per_unit', '12.5000')
            ->assertJsonPath('data.updated_by', $actor->name);

        $log = AdminAuditLog::query()->where('action', 'loyalty.settings.updated')->firstOrFail();
        $this->assertSame('10.0000', $log->old_values['points_per_unit']);
        $this->assertSame('12.5000', $log->new_values['points_per_unit']);
        $this->assertSame($actor->id, $log->user_id);

        $this->actingAs($actor, 'sanctum')
            ->getJson('/api/v1/admin/loyalty/settings')
            ->assertOk()
            ->assertJsonPath('data.history.0.changed_by', $actor->name);
    }

    public function test_viewing_loyalty_does_not_allow_changing_the_rate(): void
    {
        $this->actingAs($this->staffWith(['loyalty.view']), 'sanctum')
            ->putJson('/api/v1/admin/loyalty/settings', ['points_per_unit' => 100])
            ->assertForbidden();
    }

    public function test_an_invalid_rate_is_rejected(): void
    {
        $actor = $this->superAdmin();

        $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/admin/loyalty/settings', ['points_per_unit' => -1])
            ->assertStatus(422);

        $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/admin/loyalty/settings', ['points_per_unit' => 5000])
            ->assertStatus(422);

        $this->actingAs($actor, 'sanctum')
            ->putJson('/api/v1/admin/loyalty/settings', ['points_per_unit' => 'many'])
            ->assertStatus(422);
    }

    public function test_the_earning_basis_cannot_be_changed_from_a_request(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->putJson('/api/v1/admin/loyalty/settings', ['earning_basis' => 'allocated_payment'])
            ->assertStatus(422);
    }

    public function test_the_ledger_requires_its_own_permission(): void
    {
        $customer = $this->customer('0244005001');

        $this->actingAs($this->staffWith(['loyalty.view']), 'sanctum')
            ->getJson('/api/v1/admin/loyalty/accounts/'.$customer->id)
            ->assertForbidden();

        $this->actingAs($this->staffWith(['loyalty.view_ledger']), 'sanctum')
            ->getJson('/api/v1/admin/loyalty/accounts/'.$customer->id)
            ->assertOk()
            ->assertJsonPath('data.summary.points_balance', 0);
    }

    public function test_the_account_list_is_searchable_and_reports_balances(): void
    {
        $customer = $this->customer('0244005002');
        $this->paidReceipt($this->orderFor($customer));

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/loyalty/accounts?search=0244005002')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.points_balance', 200);
    }
}
