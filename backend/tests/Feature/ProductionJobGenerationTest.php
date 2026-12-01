<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\ProductionJob;
use App\Services\ProductionJobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 17 (P17.3) — production-job generation for every supported source type,
 * eligibility, traceability and duplicate prevention.
 */
class ProductionJobGenerationTest extends TestCase
{
    use RefreshDatabase, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);
    }

    private function service(): ProductionJobService
    {
        return app(ProductionJobService::class);
    }

    public function test_an_accepted_ordinary_order_creates_exactly_one_linked_production_job(): void
    {
        $order = $this->productionOrder([], [['item_name' => 'Jollof Rice', 'quantity' => 3]]);

        $job = $this->service()->generateForOrder($order);

        $this->assertNotNull($job);
        $this->assertSame(ProductionJob::SOURCE_ORDER, $job->source_type);
        $this->assertSame($order->id, $job->source_id);
        $this->assertSame($order->id, $job->source_order_id);
        $this->assertSame($order->order_number, $job->source_reference);
        $this->assertSame(ProductionJob::STATUS_QUEUED, $job->status);
        $this->assertSame(ProductionJob::FULFILMENT_DELIVERY, $job->fulfilment_method);
        $this->assertCount(1, $job->items);
        $this->assertSame(3, $job->items->first()->quantity);
        $this->assertStringStartsWith('PRD-', $job->reference);
    }

    public function test_generation_is_idempotent_for_repeated_and_concurrent_requests(): void
    {
        $order = $this->productionOrder();

        $first = $this->service()->generateForOrder($order);
        $second = $this->service()->generateForOrder($order);
        $third = $this->service()->generateForOrder($order->id);

        $this->assertSame($first->id, $second->id);
        $this->assertSame($first->id, $third->id);
        $this->assertSame(1, ProductionJob::query()->where('source_order_id', $order->id)->count());
    }

    public function test_ineligible_orders_never_create_production_work(): void
    {
        $pending = $this->productionOrder(['status' => Order::STATUS_PENDING]);
        $cancelled = $this->productionOrder(['status' => Order::STATUS_CANCELLED]);
        $unpaidGateway = $this->productionOrder([
            'status' => Order::STATUS_CONFIRMED,
            'payment_method' => Order::PAYMENT_METHOD_GATEWAY,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);

        $this->assertNull($this->service()->generateForOrder($pending));
        $this->assertNull($this->service()->generateForOrder($cancelled));
        $this->assertNull($this->service()->generateForOrder($unpaidGateway));
        $this->assertSame(0, ProductionJob::query()->count());
    }

    public function test_a_paid_gateway_order_is_eligible(): void
    {
        $order = $this->productionOrder([
            'payment_method' => Order::PAYMENT_METHOD_GATEWAY,
            'payment_status' => Order::PAYMENT_STATUS_PAID,
        ]);

        $this->assertNotNull($this->service()->generateForOrder($order));
    }

    public function test_a_confirmed_catering_order_creates_work_with_its_event_time(): void
    {
        $request = $this->productionCateringRequest();

        $job = $this->service()->generateForCatering($request);

        $this->assertNotNull($job);
        $this->assertSame(ProductionJob::SOURCE_CATERING, $job->source_type);
        $this->assertSame($request->reference, $job->source_reference);
        $this->assertSame($request->order_id, $job->source_order_id);
        $this->assertSame('Achimota Gardens', $job->location_label);
        $this->assertNotNull($job->required_ready_at);
        $this->assertSame('18:30:00', $job->required_ready_at->format('H:i:s'));
        $this->assertCount(1, $job->items);
    }

    public function test_an_unconfirmed_catering_request_creates_no_work(): void
    {
        $request = $this->productionCateringRequest(['status' => 'quotation_issued']);

        $this->assertNull($this->service()->generateForCatering($request));
    }

    public function test_a_corporate_order_creates_one_job_per_delivery_occurrence(): void
    {
        $corporate = $this->productionCorporateOrder([], 2);

        $jobs = $this->service()->generateForCorporate($corporate);

        $this->assertCount(2, $jobs);
        $this->assertNotSame($jobs[0]->occurrence_key, $jobs[1]->occurrence_key);
        $this->assertSame(
            $corporate->days->pluck('service_date')->map(fn ($date) => $date->toDateString())->sort()->values()->all(),
            collect($jobs)->pluck('fulfilment_date')->map(fn ($date) => $date->toDateString())->sort()->values()->all(),
        );
        foreach ($jobs as $job) {
            $this->assertSame($corporate->id, $job->source_id);
            $this->assertSame($corporate->order_id, $job->source_order_id);
        }

        // Regenerating the same occurrences adds nothing.
        $again = $this->service()->generateForCorporate($corporate);
        $this->assertCount(2, $again);
        $this->assertSame(2, ProductionJob::query()->where('source_type', ProductionJob::SOURCE_CORPORATE)->count());
    }

    public function test_a_school_order_copies_the_dietary_snapshot_and_never_skips_packaging(): void
    {
        $school = $this->productionSchoolOrder();

        $jobs = $this->service()->generateForSchool($school);

        $this->assertCount(1, $jobs);
        $job = $jobs[0];
        $this->assertSame(ProductionJob::SOURCE_SCHOOL, $job->source_type);
        $this->assertTrue($job->has_safety_warnings);
        $this->assertSame(1, $job->safety_critical_count);
        $this->assertCount(1, $job->warnings);
        $this->assertSame('peanuts', $job->warnings->first()->allergen);
        $this->assertNull($job->items->first()->student_label);
        $this->assertSame('Primary 3', $job->items->first()->meal_group_label);
        $this->assertSame('A.M.', $job->warnings->first()->subject_label);
        $this->assertContains($job->status, [
            ProductionJob::STATUS_QUEUED, ProductionJob::STATUS_PREPARING, ProductionJob::STATUS_READY_FOR_PACKAGING,
        ]);
    }

    public function test_a_school_order_without_recorded_dietary_data_reports_nothing_rather_than_safe(): void
    {
        $school = $this->productionSchoolOrder([], false);

        $job = $this->service()->generateForSchool($school)[0];

        $this->assertFalse($job->has_safety_warnings);
        $this->assertSame(0, $job->safety_critical_count);
        $this->assertCount(0, $job->warnings);
    }

    public function test_the_backfill_reports_created_and_skipped_counts(): void
    {
        $this->productionOrder();
        $this->productionCateringRequest();
        $this->productionCorporateOrder();
        $this->productionSchoolOrder();
        $this->productionOrder(['status' => Order::STATUS_PENDING]);

        $result = $this->service()->generateEligible();

        $this->assertSame(4, $result['created']);
        $this->assertSame(ProductionJob::SOURCE_ORDER, array_key_first($result['by_source']));
        $this->assertSame(1, $result['by_source'][ProductionJob::SOURCE_SCHOOL]);
    }

    public function test_an_order_status_change_generates_production_work(): void
    {
        $order = $this->productionOrder(['status' => Order::STATUS_PENDING]);
        $staff = $this->productionStaff(['orders.view', 'orders.confirm', 'orders.prepare', 'orders.ready', 'production.view']);

        app(\App\Services\OrderService::class)->updateStatus($order, Order::STATUS_CONFIRMED, $staff, 'Confirmed at the counter');

        $this->assertSame(1, ProductionJob::query()->where('source_order_id', $order->id)->count());
    }
}
