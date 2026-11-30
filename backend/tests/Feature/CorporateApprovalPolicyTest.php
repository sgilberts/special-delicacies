<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\CorporateMealOrder;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCorporateFixtures;
use Tests\TestCase;

/**
 * Phase 13 — staff management of `organisations.requires_order_approval`, the
 * approval-required vs direct-order workflows, and suspended organisations.
 */
class CorporateApprovalPolicyTest extends TestCase
{
    use RefreshDatabase, CreatesCorporateFixtures;

    /** @return array<string, mixed> */
    private function bootstrap(array $organisationOverrides = []): array
    {
        $staff = $this->corporateStaff([
            'weekly_menus.view', 'weekly_menus.manage',
            'corporate_orders.view', 'corporate_orders.manage',
        ]);
        $owner = $this->corporateCustomer('0250'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $approver = $this->corporateCustomer('0251'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $organisation = $this->corporateOrganisation($owner, 'Policy Client Ltd', OrganisationMembership::ROLE_OWNER, $organisationOverrides);
        $this->addMember($organisation, $approver, OrganisationMembership::ROLE_ADMINISTRATOR);

        $jollof = $this->corporateMenuItem('Jollof Rice', '25.00');
        $menu = $this->publishedMenu($staff, [
            ['menu_item_id' => $jollof->id, 'unit_price' => '25.00', 'available_days' => [1, 2, 3, 4, 5]],
        ]);

        return [
            'staff' => $staff,
            'owner' => $owner,
            'approver' => $approver,
            'organisation' => $organisation,
            'menu' => $menu->fresh('items'),
            'jollof' => $menu->fresh('items')->items->firstWhere('name', 'Jollof Rice'),
            'monday' => $this->nextMonday(),
        ];
    }

    /** @param array<string, mixed> $fixture */
    private function submit(array $fixture)
    {
        Sanctum::actingAs($fixture['owner']);

        return $this->postJson("/api/v1/customer/organisations/{$fixture['organisation']->id}/corporate-orders", [
            'weekly_menu_id' => $fixture['menu']->id,
            'fulfilment_method' => 'collection',
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0244000111',
            'days' => [[
                'service_date' => $fixture['monday']->toDateString(),
                'items' => [['weekly_menu_item_id' => $fixture['jollof']->id, 'quantity' => 10]],
            ]],
        ]);
    }

    public function test_staff_toggle_the_policy_and_the_change_is_audited(): void
    {
        $f = $this->bootstrap();
        $this->assertFalse((bool) $f['organisation']->fresh()->requires_order_approval, 'Existing organisations default to direct ordering.');

        Sanctum::actingAs($f['staff']);
        $this->getJson('/api/v1/admin/organisations')
            ->assertOk()
            ->assertJsonPath('data.0.id', $f['organisation']->id)
            ->assertJsonPath('data.0.requires_order_approval', false);

        $this->putJson("/api/v1/admin/organisations/{$f['organisation']->id}/approval-policy", [
            'requires_order_approval' => true,
        ])->assertOk()
            ->assertJsonPath('data.requires_order_approval', true)
            ->assertJsonPath('data.approval_policy_updated_by', $f['staff']->name);

        $organisation = $f['organisation']->fresh();
        $this->assertTrue((bool) $organisation->requires_order_approval);
        $this->assertSame($f['staff']->id, (int) $organisation->approval_policy_updated_by);
        $this->assertNotNull($organisation->approval_policy_updated_at);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'corporate.approval_policy.updated')->count());

        // Unchanged values do not create a second audit entry.
        $this->putJson("/api/v1/admin/organisations/{$f['organisation']->id}/approval-policy", [
            'requires_order_approval' => true,
        ])->assertOk();
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'corporate.approval_policy.updated')->count());

        $this->putJson("/api/v1/admin/organisations/{$f['organisation']->id}/approval-policy", [])
            ->assertStatus(422);
    }

    public function test_only_staff_with_the_manage_permission_can_change_the_policy(): void
    {
        $f = $this->bootstrap();
        $viewer = $this->corporateStaff(['corporate_orders.view']);

        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/admin/organisations')->assertForbidden();
        $this->putJson("/api/v1/admin/organisations/{$f['organisation']->id}/approval-policy", [
            'requires_order_approval' => true,
        ])->assertForbidden();
        $this->assertFalse((bool) $f['organisation']->fresh()->requires_order_approval);
    }

    public function test_the_policy_is_enforced_on_the_backend_for_both_workflows(): void
    {
        $f = $this->bootstrap();

        // Direct ordering when the organisation does not require approval.
        $direct = $this->submit($f)->assertCreated()->assertJsonPath('data.status', 'approved');
        $this->assertNotNull(CorporateMealOrder::query()->latest('id')->firstOrFail()->order_id);

        // Approval-required ordering: pending until a different representative decides.
        Sanctum::actingAs($f['staff']);
        $this->putJson("/api/v1/admin/organisations/{$f['organisation']->id}/approval-policy", ['requires_order_approval' => true])->assertOk();

        $pending = $this->submit($f)->assertCreated()->assertJsonPath('data.status', 'pending_approval');
        $this->assertNull(CorporateMealOrder::query()->latest('id')->firstOrFail()->order_id);

        // The submitter cannot approve their own order.
        Sanctum::actingAs($f['owner']);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$pending->json('data.reference')}/approve")
            ->assertStatus(409);

        Sanctum::actingAs($f['approver']);
        $approved = $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$pending->json('data.reference')}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $this->assertNotNull(CorporateMealOrder::query()->latest('id')->firstOrFail()->order_id);
        $this->assertSame($f['approver']->id, (int) CorporateMealOrder::query()->latest('id')->firstOrFail()->approved_by_customer_id);
        $this->assertNotNull($approved->json('data.order.order_number'));
    }

    public function test_a_suspended_organisation_cannot_order_or_approve_but_keeps_history(): void
    {
        $f = $this->bootstrap(['requires_order_approval' => true]);
        $pending = $this->submit($f)->assertCreated();
        $reference = $pending->json('data.reference');

        $f['organisation']->forceFill(['status' => Organisation::STATUS_SUSPENDED])->save();

        // No new corporate orders.
        $this->submit($f)->assertStatus(403);

        // No approvals while suspended.
        Sanctum::actingAs($f['approver']);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$reference}/approve")
            ->assertForbidden();

        // Existing organisation rules grant a suspended organisation's owner
        // only `view` and `status.manage`, so corporate order history is not
        // readable while suspended — no new lifecycle rule is invented here.
        Sanctum::actingAs($f['owner']);
        $this->getJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$reference}")
            ->assertForbidden();

        // Other representatives lose access under the same existing rules.
        Sanctum::actingAs($f['approver']);
        $this->getJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$reference}")
            ->assertForbidden();

        // The historical record itself is preserved for staff.
        Sanctum::actingAs($f['staff']);
        $this->getJson("/api/v1/admin/corporate-orders/{$pending->json('data.id')}")
            ->assertOk()
            ->assertJsonPath('data.reference', $reference);
    }
}
