<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stage 5.4 — reservation lifecycle permissions.
 *
 * These are restaurant-operations capabilities, not finance, so `admin`
 * receives them (matching the Stage 5.2/5.3 pattern) and `super-admin` keeps
 * full access. No other staff role is granted anything here, so existing staff
 * access is not broadened; widening it stays an owner decision.
 *
 * Idempotent: re-running the migration re-uses the existing permission rows and
 * never duplicates a grant.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{name: string, description: string}>
     */
    private const PERMISSIONS = [
        'reservations.view' => [
            'name' => 'View Reservations',
            'description' => 'View the reservation register and reservation details',
        ],
        'reservations.create' => [
            'name' => 'Create Reservations',
            'description' => 'Create a reservation on behalf of an existing customer',
        ],
        'reservations.update' => [
            'name' => 'Update Reservations',
            'description' => 'Edit permitted reservation details such as party size and notes',
        ],
        'reservations.review' => [
            'name' => 'Review Reservations',
            'description' => 'Move a reservation request into review',
        ],
        'reservations.confirm' => [
            'name' => 'Confirm Reservations',
            'description' => 'Confirm an eligible reservation',
        ],
        'reservations.allocate.modify' => [
            'name' => 'Reschedule Reservations',
            'description' => 'Reschedule a reservation or change its table allocation',
        ],
        'reservations.cancel' => [
            'name' => 'Cancel Reservations',
            'description' => 'Cancel a reservation with a recorded reason',
        ],
        'reservations.complete' => [
            'name' => 'Complete Reservations',
            'description' => 'Mark a reservation completed or as a no-show',
        ],
    ];

    public function up(): void
    {
        $roles = Role::query()->whereIn('slug', ['admin', 'super-admin'])->get();

        foreach (self::PERMISSIONS as $slug => $attributes) {
            $permission = Permission::updateOrCreate(
                ['slug' => $slug],
                $attributes
            );

            $roles->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching([$permission->id]));
        }
    }

    public function down(): void
    {
        $ids = Permission::query()->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        Permission::query()->whereIn('id', $ids)->delete();
    }
};
