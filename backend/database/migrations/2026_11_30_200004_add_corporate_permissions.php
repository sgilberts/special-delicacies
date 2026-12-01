<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 13 — narrowly scoped corporate weekly ordering permissions.
 *
 * Additive: existing roles keep their current grants. Only the roles listed
 * below receive the new slugs, and no broad financial permission is granted.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View Weekly Menus', 'weekly_menus.view', 'View corporate weekly menus'],
        ['Manage Weekly Menus', 'weekly_menus.manage', 'Create, edit, publish and archive corporate weekly menus'],
        ['View Corporate Orders', 'corporate_orders.view', 'View corporate weekly meal orders, recipients and balances'],
        ['Manage Corporate Orders', 'corporate_orders.manage', 'Update corporate order planning, internal notes and invoices'],
        ['Approve Corporate Orders', 'corporate_orders.approve', 'Record restaurant-side approval decisions on corporate orders'],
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
            'weekly_menus.view', 'corporate_orders.view',
        ])->pluck('id')->all();
        Role::query()->where('slug', 'kitchen-staff')->each(function (Role $role) use ($kitchen): void {
            $role->permissions()->syncWithoutDetaching($kitchen);
        });
    }

    public function down(): void
    {
        // Rollback fix: pluck already returns a Collection; calling ->get() on it
        // threw an ArgumentCountError and blocked `migrate:rollback`.
        $ids = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids->pluck('id'))->delete();
        Permission::query()->whereIn('id', $ids->pluck('id'))->delete();
    }
};
