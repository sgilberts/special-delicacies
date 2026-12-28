<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * Replacing a phone number its holder has verified. Granted to Super Admin
 * only; every other role must be given it deliberately in Roles & Permissions.
 */
return new class extends Migration
{
    private const SLUG = 'security.phone_override';

    public function up(): void
    {
        $permission = Permission::updateOrCreate(['slug' => self::SLUG], [
            'name' => 'Override Verified Phone Numbers',
            'description' => 'Replace a phone number an account holder has verified, with a recorded reason',
        ]);
        Role::query()->where('slug', 'super-admin')->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching([$permission->id]));
    }

    public function down(): void
    {
        $permission = Permission::query()->where('slug', self::SLUG)->first();
        $permission?->roles()->detach();
        $permission?->delete();
    }
};
