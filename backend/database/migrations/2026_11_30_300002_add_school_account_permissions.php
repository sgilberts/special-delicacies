<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 14 (P14.2) — school account permissions.
 *
 * Additive: existing roles keep their current grants. Only admin and
 * super-admin receive the new slugs. No kitchen or financial permission is
 * granted here; the production-only slug arrives with P14.6.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View School Accounts', 'school_accounts.view', 'View school accounts, profiles and delivery locations'],
        ['Manage School Accounts', 'school_accounts.manage', 'Create, edit and suspend school accounts and their delivery locations'],
        ['Manage School Representatives', 'school_representatives.manage', 'Add, re-role and suspend a school account representative'],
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
