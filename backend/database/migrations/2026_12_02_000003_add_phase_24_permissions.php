<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 24 — fleet, dispatch and driver-operations permissions.
 *
 * Additive and non-destructive: existing grants are never removed and no
 * ordinary administrator is broadened automatically. Fleet configuration,
 * dispatch authority and driver self-service are separate slugs so a driver
 * can operate their own deliveries without gaining dispatch or fleet access.
 * None of these slugs grants financial authority.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View Delivery Fleet', 'fleet.view', 'Open the fleet dashboard, driver list and vehicle list'],
        ['Manage Drivers', 'fleet.manage_drivers', 'Create and edit driver profiles and change driver status'],
        ['Manage Vehicles', 'fleet.manage_vehicles', 'Create and edit delivery vehicles'],
        ['Manage Driver Availability', 'fleet.manage_availability', 'Change a driver operational availability'],
        ['Reassign Delivery', 'delivery.dispatch.reassign', 'Move an active delivery to another driver, recording the reason'],
        ['Cancel Delivery Assignment', 'delivery.dispatch.cancel_assignment', 'Cancel an active delivery assignment'],
        ['View Delivery Operations', 'deliveries.view', 'Open the delivery operations dashboard and delivery records'],
        ['View Own Deliveries', 'driver.deliveries.view_own', 'See only the deliveries assigned to the signed-in driver'],
        ['Accept Delivery', 'driver.deliveries.accept', 'Accept an assigned delivery'],
        ['Collect Delivery', 'driver.deliveries.collect', 'Confirm collection of an order from the restaurant'],
        ['Update Delivery Progress', 'driver.deliveries.update', 'Record arrival, start of delivery and progress updates'],
        ['Complete Delivery', 'driver.deliveries.complete', 'Confirm successful delivery with the approved evidence'],
        ['Report Delivery Exception', 'driver.deliveries.report_exception', 'Report a delivery problem or failed delivery'],
        ['Submit Proof of Delivery', 'driver.deliveries.submit_proof', 'Record recipient confirmation for a completed delivery'],
        ['Confirm Cash Delivery Fee', 'deliveries.confirm_cash_collection', 'Confirm that a cash delivery fee was received'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$name, $slug, $description]) {
            Permission::updateOrCreate(['slug' => $slug], compact('name', 'description'));
        }

        $all = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id')->all();

        Role::query()->where('slug', 'super-admin')->each(function (Role $role) use ($all): void {
            $role->permissions()->syncWithoutDetaching($all);
        });

        // Drivers operate their own deliveries only.
        $driverSlugs = [
            'driver.deliveries.view_own', 'driver.deliveries.accept', 'driver.deliveries.collect',
            'driver.deliveries.update', 'driver.deliveries.complete', 'driver.deliveries.report_exception',
            'driver.deliveries.submit_proof', 'fleet.view',
        ];
        $driverIds = Permission::query()->whereIn('slug', $driverSlugs)->pluck('id')->all();

        Role::query()->where('slug', 'delivery-staff')->each(function (Role $role) use ($driverIds): void {
            $role->permissions()->syncWithoutDetaching($driverIds);
        });

        // Dispatch managers run the board and the fleet. Cash confirmation stays
        // a separate grant so dispatch never implies financial authority.
        $dispatchSlugs = [
            'fleet.view', 'fleet.manage_drivers', 'fleet.manage_vehicles', 'fleet.manage_availability',
            'delivery.dispatch.view', 'delivery.dispatch.manage', 'delivery.dispatch.assign',
            'delivery.dispatch.reassign', 'delivery.dispatch.cancel_assignment',
            'delivery.dispatch.update_status', 'delivery.dispatch.complete',
            'deliveries.view', 'reports.delivery.view',
        ];
        $dispatchIds = Permission::query()->whereIn('slug', $dispatchSlugs)->pluck('id')->all();

        Role::query()->where('slug', 'dispatch-manager')->each(function (Role $role) use ($dispatchIds): void {
            $role->permissions()->syncWithoutDetaching($dispatchIds);
        });
    }

    public function down(): void
    {
        $slugs = array_column(self::PERMISSIONS, 1);
        $ids = Permission::query()->whereIn('slug', $slugs)->pluck('id')->all();

        foreach (Role::query()->whereIn('slug', ['super-admin', 'delivery-staff', 'dispatch-manager'])->get() as $role) {
            $role->permissions()->detach($ids);
        }

        Permission::query()->whereIn('slug', $slugs)->delete();
    }
};
