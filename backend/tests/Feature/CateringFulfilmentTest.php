<?php

namespace Tests\Feature;

use App\Models\CateringRequest;
use App\Models\Order;
use App\Models\User;
use App\Services\CateringOrderService;
use App\Services\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCateringFixtures;
use Tests\TestCase;

/** Phase 12 — confirmation into production, planning, fulfilment and cancellation. */
class CateringFulfilmentTest extends TestCase
{
    use RefreshDatabase, CreatesCateringFixtures;

    private function staff(): User
    {
        return $this->staffWith([
            'catering.requests.view', 'catering.requests.manage', 'catering.quotations.manage',
            'catering.orders.view', 'catering.orders.confirm',
            'catering.production.view', 'catering.production.manage', 'catering.fulfilment.manage',
            'catering.reports.view',
            'commercial_documents.view', 'commercial_documents.manage', 'commercial_documents.issue',
        ]);
    }

    private function confirmedRequest(bool $delivery = false): array
    {
        $customer = $this->cateringCustomer($delivery ? '0204000502' : '0204000501');
        $staff = $this->staff();
        $item = $this->menuItem('Catering Jollof', '100.00');
        $overrides = [
            '_item' => $item,
            'items' => [['menu_item_id' => $item->id, 'quantity' => 5]],
        ];
        if ($delivery) {
            $overrides += [
                'fulfilment_method' => CateringRequest::FULFILMENT_DELIVERY,
                'delivery_zone_id' => $this->zone('Tema', '60.00')->id,
            ];
        }

        $request = $this->approvedRequest($customer, $staff, $overrides);
        $total = (string) $request->invoice->total;
        $payment = $this->invoicePayment($customer, $total, 'FULFIL-PAY-'.Str::upper(Str::random(8)));
        app(PaymentAllocationService::class)->allocate(
            $payment->id,
            [['commercial_document_id' => $request->invoice_id, 'amount' => $total]],
            'fulfil-alloc-'.Str::random(12),
            $staff
        );
        app(CateringOrderService::class)->confirm($staff, $request->fresh(), request());

        return [$staff, $request->fresh(['detail', 'order'])];
    }

    private function advance(CateringRequest $request, array $stages, User $staff): void
    {
        Sanctum::actingAs($staff);
        foreach ($stages as $stage) {
            $this->postJson('/api/v1/admin/catering/'.$request->id.'/stage', ['stage' => $stage])
                ->assertOk()
                ->assertJsonPath('stage', $stage);
        }
    }

    public function test_confirmed_catering_orders_appear_on_the_production_board(): void
    {
        [$staff, $request] = $this->confirmedRequest();

        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/admin/catering/production')
            ->assertOk()
            ->assertJsonPath('data.0.reference', $request->reference)
            ->assertJsonPath('data.0.stage', 'production_planning')
            ->assertJsonPath('data.0.items.0.quantity', '5.000');
    }

    public function test_production_planning_notes_and_assignment_are_recorded(): void
    {
        [$staff, $request] = $this->confirmedRequest();
        $kitchen = $this->staffWith(['catering.production.view']);

        Sanctum::actingAs($staff);
        $this->patchJson('/api/v1/admin/catering/'.$request->id.'/production', [
            'prep_notes' => 'Start jollof base at 14:00; pack in foil trays.',
            'assigned_staff_id' => $kitchen->id,
        ])->assertOk();

        $this->assertDatabaseHas('catering_order_details', [
            'catering_request_id' => $request->id,
            'assigned_staff_id' => $kitchen->id,
            'prep_notes' => 'Start jollof base at 14:00; pack in foil trays.',
        ]);
    }

    public function test_a_collection_order_moves_through_every_stage_to_completion(): void
    {
        [$staff, $request] = $this->confirmedRequest();

        $this->advance($request, [
            'scheduled_for_preparation', 'preparing', 'quality_check', 'packed',
            'ready_for_collection', 'collected', 'completed',
        ], $staff);

        $detail = $request->fresh('detail');
        $this->assertSame('completed', $detail->detail->stage);
        $this->assertNotNull($detail->detail->quality_checked_at);
        $this->assertNotNull($detail->detail->packed_at);
        $this->assertNotNull($detail->detail->collected_at);
        $this->assertSame(CateringRequest::STATUS_COMPLETED, $detail->status);
        $this->assertSame(Order::STATUS_COMPLETED, $detail->order->fresh()->status);
        $this->assertDatabaseHas('order_status_histories', ['order_id' => $detail->order_id, 'new_status' => 'completed']);
    }

    public function test_an_invalid_stage_transition_is_rejected(): void
    {
        [$staff, $request] = $this->confirmedRequest();

        Sanctum::actingAs($staff);
        $this->postJson('/api/v1/admin/catering/'.$request->id.'/stage', ['stage' => 'packed'])
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertSame('production_planning', $request->fresh()->detail->stage);
    }

    public function test_a_delivery_order_dispatches_and_is_delivered(): void
    {
        [$staff, $request] = $this->confirmedRequest(true);

        $this->advance($request, [
            'scheduled_for_preparation', 'preparing', 'quality_check', 'packed',
            'ready_for_dispatch', 'dispatched', 'delivered', 'completed',
        ], $staff);

        $detail = $request->fresh('detail');
        $this->assertSame('completed', $detail->detail->stage);
        $this->assertNotNull($detail->detail->dispatched_at);
        $this->assertNotNull($detail->detail->delivered_at);
        $this->assertSame(Order::STATUS_COMPLETED, $detail->order->fresh()->status);
    }

    public function test_a_collection_order_cannot_be_dispatched(): void
    {
        [$staff, $request] = $this->confirmedRequest();
        $this->advance($request, ['scheduled_for_preparation', 'preparing', 'quality_check', 'packed'], $staff);

        Sanctum::actingAs($staff);
        $this->postJson('/api/v1/admin/catering/'.$request->id.'/stage', ['stage' => 'ready_for_dispatch'])
            ->assertStatus(409);
    }

    public function test_staff_without_the_fulfilment_permission_cannot_advance_a_stage(): void
    {
        [, $request] = $this->confirmedRequest();
        $viewer = $this->staffWith(['catering.production.view']);

        Sanctum::actingAs($viewer);
        $this->postJson('/api/v1/admin/catering/'.$request->id.'/stage', ['stage' => 'scheduled_for_preparation'])
            ->assertStatus(403);
    }

    public function test_a_confirmed_catering_order_can_be_cancelled_before_packing(): void
    {
        [$staff, $request] = $this->confirmedRequest();
        $this->advance($request, ['scheduled_for_preparation'], $staff);

        Sanctum::actingAs($staff);
        $this->postJson('/api/v1/admin/catering/'.$request->id.'/cancel', ['reason' => 'Venue cancelled the event'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $fresh = $request->fresh(['detail', 'order']);
        $this->assertSame(CateringRequest::STATUS_CANCELLED, $fresh->status);
        $this->assertSame('cancelled', $fresh->detail->stage);
        $this->assertSame(Order::STATUS_CANCELLED, $fresh->order->fresh()->status);
    }

    public function test_the_catering_summary_reports_operational_counts(): void
    {
        [$staff] = $this->confirmedRequest();

        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/admin/catering/summary')
            ->assertOk()
            ->assertJsonPath('data.counts.confirmed_orders', 1)
            ->assertJsonPath('data.production_queue.0.stage', 'production_planning')
            ->assertJsonPath('data.currency', 'GHS');
    }
}
