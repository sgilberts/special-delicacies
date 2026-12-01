<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 23 — kitchen display and operations permissions.
 *
 * Additive and non-destructive. The new slugs are granted to `super-admin` and
 * to the existing `kitchen-staff` role (whose purpose is kitchen operations);
 * no other role is changed, and no ordinary staff member is promoted. Kitchen
 * operations permissions stay separate from every financial slug.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View Kitchen Display', 'kitchen.view', 'Open the kitchen command centre, live queue and station queues'],
        ['Operate Kitchen Work', 'kitchen.operate', 'Acknowledge, start, progress and complete preparation work'],
        ['Manage Kitchen Stations', 'kitchen.stations.manage', 'Create, edit, activate and deactivate preparation stations'],
        ['Assign Kitchen Work', 'kitchen.assign', 'Assign or reassign preparation work and station staffing'],
        ['Manage Batch Production', 'kitchen.batches.manage', 'Create and complete traceable batch and bulk preparation runs'],
        ['Perform Kitchen Quality Checks', 'kitchen.quality_check', 'Record a quality-check result on prepared work'],
        ['Manage Kitchen Packaging', 'kitchen.packaging', 'Start packaging and confirm kitchen packaging completion'],
        ['Record Kitchen Handover', 'kitchen.handover', 'Hand prepared work over to collection or dispatch'],
        ['Manage Kitchen Alerts', 'kitchen.alerts.manage', 'Review and acknowledge delayed preparation alerts'],
        ['View Kitchen History', 'kitchen.history.view', 'Read the kitchen activity and handover history'],
        ['View Kitchen Dietary Detail', 'kitchen.dietary.view', 'Read dietary, allergen and special-meal instructions in the kitchen display'],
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

        // The kitchen role performs preparation, packaging, quality checks and
        // handover. Configuration, assignment, alert review and history remain
        // supervisor-level grants.
        $kitchenSlugs = [
            'kitchen.view', 'kitchen.operate', 'kitchen.batches.manage', 'kitchen.quality_check',
            'kitchen.packaging', 'kitchen.handover', 'kitchen.dietary.view',
        ];

        $kitchenIds = Permission::query()->whereIn('slug', $kitchenSlugs)->pluck('id')->all();

        Role::query()->where('slug', 'kitchen-staff')->each(function (Role $role) use ($kitchenIds): void {
            $role->permissions()->syncWithoutDetaching($kitchenIds);
        });
    }

    public function down(): void
    {
        $slugs = array_column(self::PERMISSIONS, 1);
        $ids = Permission::query()->whereIn('slug', $slugs)->pluck('id')->all();

        foreach (Role::query()->whereIn('slug', ['super-admin', 'kitchen-staff'])->get() as $role) {
            $role->permissions()->detach($ids);
        }

        Permission::query()->whereIn('slug', $slugs)->delete();
    }
};
