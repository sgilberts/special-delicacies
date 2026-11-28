<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stage 5.2 remediation (D3) — grant the reservation configuration
 * permissions to the existing `admin` role.
 *
 * Migration 2026_11_28_000004 registered the six capabilities without
 * assigning them, which left every non-super-admin administrator unable to
 * open Venues & Booking. Venue and table configuration is restaurant
 * configuration rather than finance, so it belongs to `admin` — and
 * RoleAndPermissionSeeder now lists the same six permissions in its catalogue,
 * where the non-financial filter grants them to `admin` on every seed. This
 * migration brings already-migrated databases to the same state, and both
 * paths are idempotent (`syncWithoutDetaching` / `sync` of the same set).
 *
 * `super-admin` keeps unrestricted access through the middleware's role check
 * and the seeder's full-catalogue grant. No other staff role is touched.
 */
return new class extends Migration
{
    private const SLUGS = [
        'venues.view',
        'venues.create',
        'venues.update',
        'venues.delete',
        'venues.configuration.manage',
        'tables.availability.manage',
    ];

    public function up(): void
    {
        $ids = Permission::query()->whereIn('slug', self::SLUGS)->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        Role::query()->whereIn('slug', ['admin', 'super-admin'])->get()
            ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching($ids));
    }

    public function down(): void
    {
        $ids = Permission::query()->whereIn('slug', self::SLUGS)->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        $adminIds = Role::query()->where('slug', 'admin')->pluck('id')->all();
        DB::table('permission_role')
            ->whereIn('role_id', $adminIds)
            ->whereIn('permission_id', $ids)
            ->delete();
    }
};
