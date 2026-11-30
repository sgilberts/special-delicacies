<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 14 (P14.5/P14.6) — school weekly meal order permissions.
 *
 * Additive: existing roles keep their current grants. Admin and super-admin
 * receive the full set; kitchen staff receive the production view only, with
 * no financial, student-record or menu-management permission.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View School Meal Orders', 'school_orders.view', 'View school weekly meal orders, service dates and allocations'],
        ['Manage School Meal Orders', 'school_orders.manage', 'Plan, invoice and adjust school weekly meal orders'],
        ['Approve School Meal Orders', 'school_orders.approve', 'Record restaurant-side decisions on school meal orders'],
        ['View School Production', 'school_orders.production.view', 'View the school kitchen production schedule and dietary warnings'],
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
            'weekly_menus.view', 'school_orders.production.view',
        ])->pluck('id')->all();
        Role::query()->where('slug', 'kitchen-staff')->each(function (Role $role) use ($kitchen): void {
            $role->permissions()->syncWithoutDetaching($kitchen);
        });
    }

    public function down(): void
    {
        $ids = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->get();
        DB::table('permission_role')->whereIn('permission_id', $ids->pluck('id'))->delete();
        Permission::query()->whereIn('id', $ids->pluck('id'))->delete();
    }
};
