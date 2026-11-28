<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stage 5.3 — reservation availability permission.
 *
 * Availability evaluation is a distinct capability from venue configuration:
 * it reports live table occupancy and must be grantable on its own. It is
 * restaurant configuration, not finance, so `admin` receives it (matching the
 * Stage 5.2 pattern) and `super-admin` keeps full access. No other staff role
 * is granted it, so existing staff access is not broadened.
 */
return new class extends Migration
{
    private const SLUG = 'reservations.availability.view';

    public function up(): void
    {
        $permission = Permission::updateOrCreate(
            ['slug' => self::SLUG],
            [
                'name' => 'Check Reservation Availability',
                'description' => 'Evaluate table availability for a requested reservation period',
            ]
        );

        Role::query()->whereIn('slug', ['admin', 'super-admin'])->get()
            ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching([$permission->id]));
    }

    public function down(): void
    {
        $ids = Permission::query()->where('slug', self::SLUG)->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        Permission::query()->whereIn('id', $ids)->delete();
    }
};
