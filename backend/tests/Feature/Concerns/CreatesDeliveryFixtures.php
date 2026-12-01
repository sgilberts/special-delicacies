<?php

namespace Tests\Feature\Concerns;

use App\Models\DriverProfile;
use App\Models\Order;
use App\Models\ProductionJob;
use App\Models\User;
use App\Services\ProductionJobService;
use Laravel\Sanctum\Sanctum;

/**
 * Phase 24 fixtures: a packaged delivery ready for dispatch, a fleet driver and
 * the staff accounts that hold dispatch or driver permissions.
 */
trait CreatesDeliveryFixtures
{
    protected const KITCHEN_PERMISSIONS = [
        'production.view', 'production.view_all', 'production.manage', 'production.update_status',
        'production.view_dietary_warnings', 'production.acknowledge_safety_warnings',
        'production.packaging.view', 'production.packaging.manage', 'production.packaging.verify',
        'production.labels.generate', 'production.labels.reprint',
        'orders.prepare', 'orders.ready', 'orders.view',
    ];

    protected const DISPATCH_PERMISSIONS = [
        'fleet.view', 'fleet.manage_drivers', 'fleet.manage_vehicles', 'fleet.manage_availability',
        'delivery.dispatch.view', 'delivery.dispatch.manage', 'delivery.dispatch.assign',
        'delivery.dispatch.reassign', 'delivery.dispatch.cancel_assignment',
        'delivery.dispatch.update_status', 'delivery.dispatch.complete',
        'deliveries.view', 'reports.delivery.view',
        'production.view', 'orders.view',
    ];

    protected const DRIVER_PERMISSIONS = [
        'driver.deliveries.view_own', 'driver.deliveries.accept', 'driver.deliveries.collect',
        'driver.deliveries.update', 'driver.deliveries.complete',
        'driver.deliveries.report_exception', 'driver.deliveries.submit_proof', 'fleet.view',
        // Only the Phase 24 driver grants: the customer-visible order mirror
        // must work for a driver who holds no legacy order permission.
        'orders.view',
    ];

    protected function dispatcher(array $extra = []): User
    {
        return $this->productionStaff(array_merge(self::DISPATCH_PERMISSIONS, $extra));
    }

    /** A staff account with driver permissions and its fleet profile. */
    protected function driverProfile(array $overrides = [], ?User $user = null): DriverProfile
    {
        $user ??= $this->productionStaff(self::DRIVER_PERMISSIONS);

        return DriverProfile::create(array_merge([
            'user_id' => $user->id,
            'reference' => 'DRV-T'.str_pad((string) (DriverProfile::query()->count() + 1), 4, '0', STR_PAD_LEFT),
            'display_name' => $user->name,
            'contact_phone' => '0244000900',
            'status' => DriverProfile::STATUS_ACTIVE,
            'availability' => DriverProfile::AVAILABILITY_AVAILABLE,
        ], $overrides));
    }

    /**
     * Drive a delivery order's production job all the way to packaged, as the
     * kitchen would, and return the packaged job.
     */
    protected function packagedDelivery(array $orderOverrides = []): ProductionJob
    {
        $order = $this->productionOrder(array_merge([
            'order_type' => Order::TYPE_DELIVERY,
            'status' => Order::STATUS_CONFIRMED,
        ], $orderOverrides));

        $job = app(ProductionJobService::class)->generateForOrder($order);

        $kitchen = $this->productionStaff(self::KITCHEN_PERMISSIONS);
        Sanctum::actingAs($kitchen);

        $advance = function (string $status) use ($job): void {
            $this->patchJson("/api/v1/admin/production/{$job->id}/status", ['status' => $status])->assertOk();
        };

        $advance(ProductionJob::STATUS_ACCEPTED);
        $advance(ProductionJob::STATUS_PREPARING);
        if ($job->fresh()->safety_critical_count > 0) {
            $this->postJson("/api/v1/admin/production/{$job->id}/acknowledge", [])->assertOk();
        }
        $advance(ProductionJob::STATUS_PREPARATION_COMPLETED);
        $advance(ProductionJob::STATUS_QUALITY_CHECK);
        $this->postJson("/api/v1/admin/production/{$job->id}/quality-check", ['passed' => true])->assertOk();
        $advance(ProductionJob::STATUS_READY_FOR_PACKAGING);
        $this->postJson("/api/v1/admin/production/{$job->id}/packaging/start")->assertOk();
        foreach ($job->fresh()->items as $item) {
            $this->postJson("/api/v1/admin/production/{$job->id}/packaging/items/{$item->id}/verify")->assertOk();
        }
        $advance(ProductionJob::STATUS_PACKAGED);
        // The kitchen hands a delivery over to the dispatch lane.
        $advance(ProductionJob::STATUS_READY_FOR_DISPATCH);

        return $job->fresh();
    }
}
