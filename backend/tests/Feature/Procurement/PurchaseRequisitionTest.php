<?php

namespace Tests\Feature\Procurement;

use App\Exceptions\InventoryRuleException;
use App\Models\PurchaseRequisition;
use App\Services\Procurement\PurchaseRequisitionService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Phase 21 (P1/P2, owner approved) — requisition workflow with enforced
 * separation between requester and approver.
 */
class PurchaseRequisitionTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_a_requisition_is_created_submitted_and_independently_approved(): void
    {
        $requester = $this->staffWith(['procurement.view', 'procurement.create_requisitions']);
        $approver = $this->staffWith(['procurement.view', 'procurement.approve_requisitions']);
        $item = $this->item();

        $this->actingAs($requester, 'sanctum');
        $created = $this->postJson('/api/v1/admin/purchase-requisitions', [
            'requesting_location_id' => $this->location('main-store')->id,
            'reason' => 'Rice for next week',
            'lines' => [[
                'stock_item_id' => $item->id,
                'quantity' => '25',
                'unit_id' => $this->unit('kg')->id,
            ]],
        ])->assertCreated()->json('data');

        $this->assertSame('draft', $created['status']);
        $this->assertSame(1, $created['lines_count']);

        $this->postJson('/api/v1/admin/purchase-requisitions/'.$created['id'].'/submit')->assertOk()
            ->assertJsonPath('data.status', 'submitted');

        // The requester holds no approval permission at all.
        $this->postJson('/api/v1/admin/purchase-requisitions/'.$created['id'].'/approve')->assertForbidden();

        $this->actingAs($approver, 'sanctum');
        $approved = $this->postJson('/api/v1/admin/purchase-requisitions/'.$created['id'].'/approve', [
            'review_notes' => 'Approved for the week',
        ])->assertOk()->json('data');

        $this->assertSame('approved', $approved['status']);
        $this->assertSame($approver->name, $approved['reviewer']);
    }

    public function test_a_requester_with_approval_permission_still_cannot_approve_their_own_requisition(): void
    {
        $actor = $this->staffWith([
            'procurement.view',
            'procurement.create_requisitions',
            'procurement.approve_requisitions',
        ]);
        $item = $this->item();

        $service = app(PurchaseRequisitionService::class);
        $requisition = $service->create($actor, [
            'reason' => 'Self approval attempt',
            'lines' => [['stock_item_id' => $item->id, 'quantity' => '5', 'unit_id' => $item->base_unit_id]],
        ]);
        $requisition = $service->submit($requisition, $actor);

        try {
            $service->approve($requisition, $actor);
            $this->fail('The requester approved their own requisition.');
        } catch (InventoryRuleException $exception) {
            $this->assertStringContainsString('cannot approve or reject their own', $exception->getMessage());
        }

        $this->assertSame(PurchaseRequisition::STATUS_SUBMITTED, $requisition->fresh()->status);
    }

    public function test_a_requisition_is_rejected_with_a_reason_and_preserved(): void
    {
        $requester = $this->superAdmin();
        $reviewer = $this->superAdmin();
        $item = $this->item();

        $service = app(PurchaseRequisitionService::class);
        $requisition = $service->create($requester, [
            'reason' => 'Extra stock',
            'lines' => [['stock_item_id' => $item->id, 'quantity' => '5', 'unit_id' => $item->base_unit_id]],
        ]);
        $requisition = $service->submit($requisition, $requester);
        $requisition = $service->reject($requisition, $reviewer, 'Budget not available');

        $this->assertSame(PurchaseRequisition::STATUS_REJECTED, $requisition->status);
        $this->assertSame('Budget not available', $requisition->review_notes);
        $this->assertSame(3, $requisition->events()->count());
    }

    public function test_only_a_draft_requisition_can_be_edited_or_cancelled(): void
    {
        $requester = $this->superAdmin();
        $item = $this->item();

        $service = app(PurchaseRequisitionService::class);
        $requisition = $service->create($requester, [
            'reason' => 'Draft edit',
            'lines' => [['stock_item_id' => $item->id, 'quantity' => '5', 'unit_id' => $item->base_unit_id]],
        ]);

        $updated = $service->update($requisition, $requester, ['reason' => 'Draft edit updated']);
        $this->assertSame('Draft edit updated', $updated->reason);

        $service->submit($updated, $requester);

        $this->expectException(InventoryRuleException::class);
        $service->update($updated->fresh(), $requester, ['reason' => 'Too late']);
    }
}
