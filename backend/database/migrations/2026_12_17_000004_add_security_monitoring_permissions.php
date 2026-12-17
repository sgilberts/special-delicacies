<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * Security-monitoring permissions.
 *
 * Granted to Super Admin only. Ordinary administrators are deliberately not
 * promoted: security monitoring, raw-IP visibility and session revocation are
 * separate capabilities that must be granted per role in Roles & Permissions.
 * The RoleAndPermissionSeeder excludes every `security.` slug from the default
 * administrator grant, so a re-seed never silently widens access.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View Login Activity', 'security.login_activity.view', 'Read account login activity and login history'],
        ['View Raw Login IP Addresses', 'security.login_activity.view_sensitive', 'Read unmasked IP addresses and full device detail in security monitoring'],
        ['View Active Sessions', 'security.active_sessions.view', 'Read the active authentication sessions of account holders'],
        ['Revoke Account Sessions', 'security.sessions.revoke', 'Terminate another account holder’s active authentication session'],
        ['View Account Devices', 'security.devices.view', 'Read the recognised login devices of account holders'],
        ['View Security Alerts', 'security.alerts.view', 'Read suspicious-login and account security alerts'],
        ['Manage Security Alerts', 'security.alerts.manage', 'Review security alerts and record an investigation note'],
        ['Block Account Devices', 'security.devices.block', 'Block a device from an account under the approved support procedure'],
        ['Unblock Account Devices', 'security.devices.unblock', 'Lift an account device block under the approved support procedure'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$name, $slug, $description]) {
            Permission::updateOrCreate(['slug' => $slug], compact('name', 'description'));
        }

        $ids = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id')->all();

        Role::query()->where('slug', 'super-admin')->each(function (Role $role) use ($ids): void {
            $role->permissions()->syncWithoutDetaching($ids);
        });
    }

    public function down(): void
    {
        $slugs = array_column(self::PERMISSIONS, 1);
        $ids = Permission::query()->whereIn('slug', $slugs)->pluck('id')->all();

        foreach (Role::query()->whereIn('slug', ['super-admin'])->get() as $role) {
            $role->permissions()->detach($ids);
        }

        Permission::query()->whereIn('slug', $slugs)->delete();
    }
};
