<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\ProductionJob;
use App\Models\SchoolMealOrderDay;
use App\Models\User;
use App\Services\ProductionJobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 17 (P17.7–P17.8) — fulfilment, collection and delivery dispatch.
 *
 * The central financial rule under test: a delivery status change never marks an
 * order paid and never creates a financial transaction.
 */
class ProductionDispatchTest extends TestCase
{
    use RefreshDatabase, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);
    }

    private function kitchenLead(): User
    {
        return $this->productionStaff([
            'production.view', 'production.view_all', 'production.manage', 'production.update_status',
            'production.view_dietary_warnings', 'production.acknowledge_safety_warnings',
            'production.packaging.view', 'production.packaging.manage', 'production.packaging.verify',
            'production.labels.generate', 'production.labels.reprint',
            'orders.prepare', 'orders.ready',
            // Kitchen lead supervises dispatch assignment in this suite.
            'delivery.dispatch.view', 'delivery.dispatch.assign', 'delivery.dispatch.update_status',
            'delivery.dispatch.complete',
        ]);
    }

    private function driver(): User
    {
        return $this->productionStaff([
            'production.view', 'delivery.dispatch.view', 'delivery.dispatch.manage',
            'delivery.dispatch.assign', 'delivery.dispatch.update_status', 'delivery.dispatch.complete',
            'delivery.orders.deliver', 'orders.complete',
        ]);
    }

    private function advance(ProductionJob $job, string $status): void
    {
        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => $status])->assertOk();
    }

    private function packaged(ProductionJob $job): ProductionJob
    {
        $this->advance($job, ProductionJob::STATUS_ACCEPTED);
        $this->advance($job, ProductionJob::STATUS_PREPARING);
        if ($job->safety_critical_count > 0) {
            $this->postJson("/api/v1/admin/production/{$job->id}/acknowledge", [])->assertOk();
        }
        $this->advance($job, ProductionJob::STATUS_PREPARATION_COMPLETED);
        $this->advance($job, ProductionJob::STATUS_QUALITY_CHECK);
        $this->postJson("/api/v1/admin/production/{$job->id}/quality-check", ['passed' => true])->assertOk();
        $this->advance($job, ProductionJob::STATUS_READY_FOR_PACKAGING);
        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/start")->assertOk();

        if ($job->source_type === ProductionJob::SOURCE_SCHOOL) {
            $this->postJson("/api/v1/admin/production/{$job->id}/labels", [])->assertOk();
        }
        foreach ($job->fresh()->items as $item) {
            $this->postJson("/api/v1/admin/production/{$job->id}/packaging/items/{$item->id}/verify")->assertOk();
        }
        $this->advance($job, ProductionJob::STATUS_PACKAGED);

        return $job->fresh();
    }

    public function test_a_delivery_enters_dispatch_only_after_packaging(): void
    {
        Sanctum::actingAs($this->kitchenLead());
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder());
        $driver = $this->driver();

        $this->postJson("/api/v1/admin/production/{$job->id}/dispatch/assign", ['assigned_to' => $driver->id])
            ->assertStatus(422);

        $this->packaged($job);

        $this->assertSame(ProductionJob::DISPATCH_AWAITING, $job->fresh()->dispatch_status);
        $this->postJson("/api/v1/admin/production/{$job->id}/dispatch/assign", ['assigned_to' => $driver->id])
            ->assertOk()
            ->assertJsonPath('data.dispatch_status', ProductionJob::DISPATCH_ASSIGNED);
    }

    public function test_the_dispatch_queue_lists_only_ready_deliveries(): void
    {
        $lead = $this->kitchenLead();
        Sanctum::actingAs($lead);

        $ready = app(ProductionJobService::class)->generateForOrder($this->productionOrder());
        $this->packaged($ready);
        $notReady = app(ProductionJobService::class)->generateForOrder($this->productionOrder());
        $pickup = app(ProductionJobService::class)->generateForOrder($this->productionOrder(['order_type' => Order::TYPE_PICKUP]));

        $driver = $this->driver();
        Sanctum::actingAs($driver);

        $rows = $this->getJson('/api/v1/admin/production/dispatch')->assertOk()->json('data');
        $references = collect($rows)->pluck('reference')->all();

        $this->assertContains($ready->reference, $references);
        $this->assertNotContains($notReady->reference, $references);
        $this->assertNotContains($pickup->reference, $references);
        $this->assertSame(1, $this->getJson('/api/v1/admin/production/dispatch')->json('counts.awaiting_dispatch'));
    }

    public function test_multiple_delivery_occurrences_stay_independently_traceable(): void
    {
        $lead = $this->kitchenLead();
        Sanctum::actingAs($lead);
        $corporate = $this->productionCorporateOrder([], 2);
        $jobs = app(ProductionJobService::class)->generateForCorporate($corporate);
        $this->assertCount(2, $jobs);

        [$first, $second] = $jobs;
        $this->packaged($first);

        $driver = $this->driver();
        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/admin/production/{$first->id}/dispatch/assign", ['assigned_to' => $driver->id])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$first->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_COLLECTED])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$first->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_IN_TRANSIT])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$first->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_DELIVERED])->assertOk();

        $this->assertSame(ProductionJob::STATUS_COMPLETED, $first->fresh()->status);
        $this->assertSame(ProductionJob::STATUS_QUEUED, $second->fresh()->status);
        $this->assertNotSame($first->fresh()->occurrence_key, $second->fresh()->occurrence_key);
        $this->assertSame(2, ProductionJob::query()->where('source_type', ProductionJob::SOURCE_CORPORATE)->count());
    }

    public function test_delivery_completion_never_marks_the_order_paid_or_creates_a_payment(): void
    {
        $lead = $this->kitchenLead();
        Sanctum::actingAs($lead);
        $order = $this->productionOrder();
        $job = app(ProductionJobService::class)->generateForOrder($order);
        $this->packaged($job);

        $paymentsBefore = PaymentTransaction::query()->count();

        $driver = $this->driver();
        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/admin/production/{$job->id}/dispatch/assign", ['assigned_to' => $driver->id])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_COLLECTED])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_IN_TRANSIT])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_DELIVERED])
            ->assertOk()
            ->assertJsonPath('data.status', ProductionJob::STATUS_COMPLETED);

        $this->assertSame($paymentsBefore, PaymentTransaction::query()->count());
        $this->assertSame(Order::PAYMENT_STATUS_PENDING, $order->fresh()->payment_status);
        $this->assertNotNull($job->fresh()->delivery_completed_at);

        // The order is only moved through its own approved transition map; when
        // the acting delivery worker lacks the legacy dispatch permission the
        // mirror is recorded as skipped rather than bypassed.
        // Both the readiness and the completion milestone are refused for this
        // unpaid order / unauthorised actor, and each refusal is recorded.
        $this->assertNotContains($order->fresh()->status, [Order::STATUS_READY, Order::STATUS_COMPLETED]);
        $this->assertGreaterThanOrEqual(1, $job->events()->where('event_type', 'source_mirror_skipped')->count());
    }

    public function test_a_failed_delivery_needs_a_reason_and_has_no_financial_effect(): void
    {
        $lead = $this->kitchenLead();
        Sanctum::actingAs($lead);
        $order = $this->productionOrder();
        $job = app(ProductionJobService::class)->generateForOrder($order);
        $this->packaged($job);

        $driver = $this->driver();
        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/admin/production/{$job->id}/dispatch/assign", ['assigned_to' => $driver->id])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_COLLECTED])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_IN_TRANSIT])->assertOk();

        $paymentsBefore = PaymentTransaction::query()->count();

        $this->patchJson("/api/v1/admin/production/{$job->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_FAILED])
            ->assertStatus(422);
        $this->patchJson("/api/v1/admin/production/{$job->id}/dispatch/status", [
            'dispatch_status' => ProductionJob::DISPATCH_FAILED,
            'reason' => 'Customer unreachable at the gate',
        ])->assertOk();

        $fresh = $job->fresh();
        $this->assertSame(ProductionJob::DISPATCH_FAILED, $fresh->dispatch_status);
        $this->assertSame('Customer unreachable at the gate', $fresh->delivery_failure_reason);
        $this->assertSame($paymentsBefore, PaymentTransaction::query()->count());
        $this->assertSame(Order::PAYMENT_STATUS_PENDING, $order->fresh()->payment_status);
        $this->assertSame(ProductionJob::STATUS_READY_FOR_DISPATCH, $fresh->status);

        // A failed delivery can be rescheduled back to awaiting dispatch.
        $this->patchJson("/api/v1/admin/production/{$job->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_AWAITING])
            ->assertOk();
        $this->assertSame(ProductionJob::DISPATCH_AWAITING, $job->fresh()->dispatch_status);
    }

    public function test_delivery_staff_cannot_leave_the_kitchen_without_an_assignment(): void
    {
        $lead = $this->kitchenLead();
        Sanctum::actingAs($lead);
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder());
        $this->packaged($job);

        Sanctum::actingAs($this->driver());
        $this->patchJson("/api/v1/admin/production/{$job->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_COLLECTED])
            ->assertStatus(422);
    }

    public function test_a_school_delivery_mirrors_its_occurrence_status(): void
    {
        $lead = $this->kitchenLead();
        Sanctum::actingAs($lead);
        $school = $this->productionSchoolOrder();
        $job = app(ProductionJobService::class)->generateForSchool($school)[0];
        $this->packaged($job);
        $this->advance($job, ProductionJob::STATUS_READY_FOR_DISPATCH);

        $driver = $this->driver();
        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/admin/production/{$job->id}/dispatch/assign", ['assigned_to' => $driver->id])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_COLLECTED])->assertOk();
        $this->patchJson("/api/v1/admin/production/{$job->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_IN_TRANSIT])->assertOk();

        $day = SchoolMealOrderDay::query()->firstOrFail();
        $this->assertSame(SchoolMealOrderDay::STATUS_DISPATCHED, $day->fresh()->status);

        $this->patchJson("/api/v1/admin/production/{$job->id}/dispatch/status", ['dispatch_status' => ProductionJob::DISPATCH_DELIVERED])->assertOk();
        $this->assertSame(SchoolMealOrderDay::STATUS_COMPLETED, $day->fresh()->status);
        $this->assertSame(ProductionJob::STATUS_COMPLETED, $job->fresh()->status);
    }

    public function test_a_pickup_job_never_creates_a_dispatch_record(): void
    {
        $lead = $this->kitchenLead();
        Sanctum::actingAs($lead);
        $job = app(ProductionJobService::class)->generateForOrder($this->productionOrder(['order_type' => Order::TYPE_PICKUP]));
        $this->packaged($job);

        $this->advance($job, ProductionJob::STATUS_READY_FOR_COLLECTION);
        $this->postJson("/api/v1/admin/production/{$job->id}/collect")->assertOk();

        $fresh = $job->fresh();
        $this->assertNull($fresh->dispatch_status);
        $this->assertNull($fresh->dispatch_assigned_to);
        $this->assertNull($fresh->dispatched_at);
        $this->assertSame(ProductionJob::STATUS_COMPLETED, $fresh->status);
    }
}
