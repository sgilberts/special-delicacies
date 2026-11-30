<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 12 — narrowly scoped catering permissions. Additive: existing roles keep
 * their current grants; only the roles listed below receive the new slugs.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View Catering Requests', 'catering.requests.view', 'View incoming catering and bulk-order requests'],
        ['Manage Catering Requests', 'catering.requests.manage', 'Review, clarify, decline and link catering requests'],
        ['Manage Catering Quotations', 'catering.quotations.manage', 'Prepare, issue, revise catering quotations and their payment schedules'],
        ['View Catering Orders', 'catering.orders.view', 'View confirmed catering orders and their payment readiness'],
        ['Confirm Catering Orders', 'catering.orders.confirm', 'Confirm an approved and paid catering quotation into a production order'],
        ['View Catering Production', 'catering.production.view', 'View the catering production planning board'],
        ['Manage Catering Production', 'catering.production.manage', 'Update catering production planning notes and assignments'],
        ['Manage Catering Fulfilment', 'catering.fulfilment.manage', 'Advance catering preparation, packing, dispatch, delivery and completion'],
        ['View Catering Reports', 'catering.reports.view', 'View catering operational and verified financial summaries'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$name, $slug, $description]) {
            Permission::updateOrCreate(['slug' => $slug], compact('name', 'description'));
        }

        $ids = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id')->all();

        Role::query()->whereIn('slug', ['admin', 'super-admin'])->each(function (Role $role) use ($ids): void {
            $role->permissions()->syncWithoutDetaching($ids);
        });

        $kitchen = Permission::query()->whereIn('slug', [
            'catering.production.view', 'catering.production.manage', 'catering.fulfilment.manage', 'catering.orders.view',
        ])->pluck('id')->all();
        Role::query()->where('slug', 'kitchen-staff')->each(function (Role $role) use ($kitchen): void {
            $role->permissions()->syncWithoutDetaching($kitchen);
        });

        $delivery = Permission::query()->whereIn('slug', [
            'catering.production.view', 'catering.fulfilment.manage', 'catering.orders.view',
        ])->pluck('id')->all();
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
