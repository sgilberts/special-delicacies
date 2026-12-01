<?php

namespace Tests\Feature;

use App\Events\ProductionJobCreated;
use App\Events\ProductionJobUpdated;
use App\Events\ProductionProgressUpdated;
use App\Models\Order;
use App\Models\ProductionJob;
use App\Models\Role;
use App\Models\User;
use App\Services\ProductionChannelAccess;
use App\Services\ProductionJobService;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Feature\Concerns\CreatesProductionFixtures;
use Tests\TestCase;

/**
 * Phase 17 (P17.10–P17.12) — real-time publication rules, private channel
 * authorization and the staff/customer permission boundary.
 */
class ProductionBroadcastAndAuthorizationTest extends TestCase
{
    use RefreshDatabase, CreatesProductionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);
    }

    private function roleUser(string $slug): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach(Role::query()->where('slug', $slug)->firstOrFail());

        return $user;
    }

    public function test_production_events_only_publish_after_a_successful_commit(): void
    {
        $this->assertInstanceOf(ShouldDispatchAfterCommit::class, new ProductionJobCreated(new ProductionJob()));
        $this->assertInstanceOf(ShouldDispatchAfterCommit::class, new ProductionJobUpdated(new ProductionJob()));

        $order = $this->productionOrder();
        $fired = [];
        Event::listen(ProductionJobCreated::class, function () use (&$fired): void {
            $fired[] = 'created';
        });

        try {
            DB::transaction(function () use ($order): void {
                app(ProductionJobService::class)->generateForOrder($order->id);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // Expected: the whole unit of work is rolled back.
        }

        $this->assertCount(0, $fired);
        $this->assertSame(0, ProductionJob::query()->count());

        app(ProductionJobService::class)->generateForOrder($order->id);
        $this->assertCount(1, $fired);
    }

    public function test_repeated_generation_does_not_duplicate_the_record_or_the_event(): void
    {
        $order = $this->productionOrder();
        $fired = [];
        Event::listen(ProductionJobCreated::class, function () use (&$fired): void {
            $fired[] = 'created';
        });

        app(ProductionJobService::class)->generateForOrder($order->id);
        app(ProductionJobService::class)->generateForOrder($order->id);
        app(ProductionJobService::class)->generateForOrder($order->id);

        $this->assertSame(1, ProductionJob::query()->count());
        $this->assertCount(1, $fired);
    }

    public function test_private_channels_are_authorised_by_operational_role(): void
    {
        $access = app(ProductionChannelAccess::class);
        $kitchen = $this->roleUser('kitchen-staff');
        $delivery = $this->roleUser('delivery-staff');
        $admin = $this->roleUser('super-admin');
        $schoolOrder = $this->productionSchoolOrder();
        $schoolJob = app(ProductionJobService::class)->generateForSchool($schoolOrder)[0];

        $this->assertTrue($access->kitchen($kitchen));
        $this->assertTrue($access->packaging($kitchen));
        $this->assertFalse($access->dispatch($kitchen));

        $this->assertFalse($access->kitchen($delivery));
        $this->assertFalse($access->packaging($delivery));
        $this->assertTrue($access->dispatch($delivery));

        // A delivery worker may subscribe to delivery work from any source (the
        // payload is minimal), but never to a collection job of another module.
        $this->assertTrue($access->job($delivery, $schoolJob));
        $schoolJob->forceFill(['fulfilment_method' => ProductionJob::FULFILMENT_COLLECTION])->save();
        $this->assertFalse($access->job($delivery, $schoolJob->fresh()));
        $this->assertTrue($access->job($kitchen, $schoolJob->fresh()));

        // The broadcast payload carries no student, dietary or contact detail.
        $payload = (new ProductionJobCreated($schoolJob->fresh()))->broadcastWith();
        $this->assertSame([
            'reference', 'source_type', 'fulfilment_method', 'fulfilment_date',
            'required_ready_at', 'status', 'safety_warning_count',
        ], array_keys($payload));

        $this->assertTrue($access->kitchen($admin));
        $this->assertTrue($access->dispatch($admin));
        $this->assertTrue($access->job($admin, $schoolJob));
    }

    public function test_an_inactive_staff_member_can_never_subscribe(): void
    {
        $user = $this->roleUser('kitchen-staff');
        $user->forceFill(['is_active' => false])->save();

        $this->assertFalse(app(ProductionChannelAccess::class)->kitchen($user));
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/v1/admin/production')->assertStatus(401);
        $this->getJson('/api/v1/admin/production/summary')->assertStatus(401);
    }

    public function test_a_customer_cannot_reach_the_staff_production_api(): void
    {
        $customer = $this->productionCustomer('0205550001');
        Sanctum::actingAs($customer, ['*'], 'sanctum');

        $this->getJson('/api/v1/admin/production')->assertStatus(403);
    }

    public function test_kitchen_staff_see_only_the_source_types_their_permissions_cover(): void
    {
        $this->productionOrder();
        $this->productionCorporateOrder();
        $this->productionSchoolOrder();
        app(ProductionJobService::class)->generateEligible();

        $kitchen = $this->roleUser('kitchen-staff');
        Sanctum::actingAs($kitchen);

        $rows = $this->getJson('/api/v1/admin/production')->assertOk()->json('data');
        $sources = collect($rows)->pluck('source_type')->unique()->values()->all();

        $this->assertContains(ProductionJob::SOURCE_ORDER, $sources);
        $this->assertContains(ProductionJob::SOURCE_SCHOOL, $sources);
        $this->assertContains(ProductionJob::SOURCE_CORPORATE, $sources);
        // Kitchen staff hold no catering permission in the seeded role.
        $this->assertNotContains(ProductionJob::SOURCE_CATERING, $sources);
    }

    public function test_delivery_staff_see_only_delivery_fulfilment_work(): void
    {
        $delivery = app(ProductionJobService::class)->generateForOrder($this->productionOrder());
        $pickup = app(ProductionJobService::class)->generateForOrder($this->productionOrder(['order_type' => Order::TYPE_PICKUP]));

        $driver = $this->roleUser('delivery-staff');
        Sanctum::actingAs($driver);

        $rows = $this->getJson('/api/v1/admin/production')->assertOk()->json('data');
        $references = collect($rows)->pluck('reference')->all();

        $this->assertContains($delivery->reference, $references);
        $this->assertNotContains($pickup->reference, $references);
    }

    public function test_delivery_staff_cannot_change_a_production_status_or_read_dietary_detail(): void
    {
        $school = $this->productionSchoolOrder();
        $job = app(ProductionJobService::class)->generateForSchool($school)[0];

        $driver = $this->roleUser('delivery-staff');
        Sanctum::actingAs($driver);

        $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => ProductionJob::STATUS_ACCEPTED])
            ->assertStatus(403);
        $this->postJson("/api/v1/admin/production/{$job->id}/acknowledge", [])->assertStatus(403);

        // A delivery worker can open the delivery job, but the payload carries no
        // dietary, student or customer detail.
        $payload = $this->getJson("/api/v1/admin/production/{$job->id}")->assertOk()->json('data');
        $this->assertNull($payload['dietary']);
        $this->assertArrayNotHasKey('dietary', array_filter($payload, fn ($value) => $value !== null));
    }

    public function test_a_super_administrator_sees_every_source(): void
    {
        $this->productionOrder();
        $this->productionCateringRequest();
        $this->productionCorporateOrder();
        $this->productionSchoolOrder();
        app(ProductionJobService::class)->generateEligible();

        $admin = $this->roleUser('super-admin');
        Sanctum::actingAs($admin);

        $sources = collect($this->getJson('/api/v1/admin/production')->assertOk()->json('data'))
            ->pluck('source_type')->unique()->sort()->values()->all();

        $this->assertSame([
            ProductionJob::SOURCE_CATERING, ProductionJob::SOURCE_CORPORATE,
            ProductionJob::SOURCE_ORDER, ProductionJob::SOURCE_SCHOOL,
        ], $sources);
    }

    public function test_a_viewer_without_module_permissions_sees_nothing(): void
    {
        app(ProductionJobService::class)->generateForOrder($this->productionOrder());

        $viewer = $this->productionStaff(['production.view']);
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/admin/production')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_customer_tracking_receives_only_the_coarse_milestone(): void
    {
        $order = $this->productionOrder();
        app(ProductionJobService::class)->generateForOrder($order);

        $payload = $this->getJson('/api/v1/orders/track/'.$order->order_number)->assertOk()->json('data');

        $this->assertArrayHasKey('production_progress', $payload);
        $this->assertSame('production_queued', $payload['production_progress']['milestones'][0]['milestone']);
        $serialised = json_encode($payload['production_progress']);
        foreach (['kitchen_station', 'assigned_staff', 'student', 'peanuts', 'payment_status', 'delivery_address'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $serialised);
        }
    }

    public function test_the_customer_milestone_mapping_never_exposes_internal_states(): void
    {
        $this->assertSame('preparation_started', ProductionProgressUpdated::milestone(ProductionJob::STATUS_PREPARING));
        $this->assertSame('ready_for_dispatch', ProductionProgressUpdated::milestone(ProductionJob::STATUS_READY_FOR_DISPATCH));
        $this->assertSame('fulfilled', ProductionProgressUpdated::milestone(ProductionJob::STATUS_COMPLETED));
        $this->assertSame('production_queued', ProductionProgressUpdated::milestone(ProductionJob::STATUS_QUEUED));
    }
}
