<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 17 (P17.12) — production, packaging and dispatch permissions.
 *
 * Additive: existing grants are untouched. Kitchen staff receive production and
 * packaging authority but no financial permission; delivery staff receive only
 * the dispatch lane plus a read of the production queue.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View Production Queue', 'production.view', 'Open the unified production queue'],
        ['View All Production', 'production.view_all', 'See production work from every source type and organisation'],
        ['Manage Production', 'production.manage', 'Generate production jobs, edit kitchen notes and assign work'],
        ['Update Production Status', 'production.update_status', 'Move a production job through its lifecycle'],
        ['Assign Kitchen Station', 'production.assign_station', 'Assign or change a production job kitchen station'],
        ['View Dietary Warnings', 'production.view_dietary_warnings', 'View dietary, allergen and cross-contact instructions'],
        ['Acknowledge Safety Warnings', 'production.acknowledge_safety_warnings', 'Record a staff acknowledgement of a critical dietary warning'],
        ['View Packaging Queue', 'production.packaging.view', 'Open the packaging queue'],
        ['Manage Packaging', 'production.packaging.manage', 'Start packaging and confirm packaging completion'],
        ['Generate Meal Labels', 'production.labels.generate', 'Generate school and meal package labels'],
        ['Reprint Meal Labels', 'production.labels.reprint', 'Reprint an already issued meal label'],
        ['Verify Packages', 'production.packaging.verify', 'Record package verification checks'],
        ['View Dispatch Queue', 'delivery.dispatch.view', 'Open the fulfilment dispatch queue'],
        ['Manage Dispatch', 'delivery.dispatch.manage', 'Record dispatch operational changes and notes'],
        ['Assign Dispatch', 'delivery.dispatch.assign', 'Assign or reassign a delivery to delivery staff'],
        ['Update Dispatch Status', 'delivery.dispatch.update_status', 'Move a dispatch through its operational statuses'],
        ['Complete Dispatch', 'delivery.dispatch.complete', 'Record delivery completion or a failed delivery'],
    ];

    private const KITCHEN = [
        'production.view', 'production.manage', 'production.update_status', 'production.assign_station',
        'production.view_dietary_warnings', 'production.acknowledge_safety_warnings',
        'production.packaging.view', 'production.packaging.manage', 'production.labels.generate',
        'production.labels.reprint', 'production.packaging.verify',
    ];

    private const DELIVERY = [
        'production.view', 'delivery.dispatch.view', 'delivery.dispatch.manage',
        'delivery.dispatch.assign', 'delivery.dispatch.update_status', 'delivery.dispatch.complete',
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$name, $slug, $description]) {
            Permission::updateOrCreate(['slug' => $slug], compact('name', 'description'));
        }

        $all = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id')->all();

        Role::query()->whereIn('slug', ['admin', 'super-admin'])->each(function (Role $role) use ($all): void {
            $role->permissions()->syncWithoutDetaching($all);
        });

        $kitchen = Permission::query()->whereIn('slug', self::KITCHEN)->pluck('id')->all();
        Role::query()->where('slug', 'kitchen-staff')->each(function (Role $role) use ($kitchen): void {
            $role->permissions()->syncWithoutDetaching($kitchen);
        });

        $delivery = Permission::query()->whereIn('slug', self::DELIVERY)->pluck('id')->all();
        Role::query()->where('slug', 'delivery-staff')->each(function (Role $role) use ($delivery): void {
            $role->permissions()->syncWithoutDetaching($delivery);
        });
    }

    public function down(): void
    {
        $ids = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id')->all();
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        Permission::query()->whereIn('id', $ids)->delete();
    }
};
