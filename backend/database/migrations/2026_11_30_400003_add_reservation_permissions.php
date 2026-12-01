<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 15 — reservation and venue-booking permissions.
 *
 * Additive: no existing grant is removed. Administrators and super-admins get
 * the full set; waiters get day-to-day reservation handling without approval,
 * financial or deposit-configuration rights.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View Reservations', 'reservations.view', 'View reservations, allocations and the booking calendar'],
        ['Manage Reservations', 'reservations.manage', 'Create, modify, reallocate and complete reservations'],
        ['Approve Reservations', 'reservations.approve', 'Approve, decline and confirm reservation requests and whole-venue bookings'],
        ['Cancel Reservations', 'reservations.cancel', 'Cancel reservations and release their resources'],
        ['Manage Reservation Resources', 'reservations.resources.manage', 'Manage tables, seating areas and booking eligibility'],
        ['View Reservation Financials', 'reservations.financials.view', 'View reservation prices, deposits, payments and balances'],
        ['Manage Reservation Deposits', 'reservations.deposits.manage', 'Set category deposit defaults, override a reservation deposit and set reservation prices'],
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

        $waiter = Permission::query()->whereIn('slug', [
            'reservations.view', 'reservations.manage', 'reservations.cancel',
        ])->pluck('id')->all();
        Role::query()->where('slug', 'waiter-waitress')->each(function (Role $role) use ($waiter): void {
            $role->permissions()->syncWithoutDetaching($waiter);
        });
    }

    public function down(): void
    {
        $ids = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id')->all();
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        Permission::query()->whereIn('id', $ids)->delete();
    }
};
