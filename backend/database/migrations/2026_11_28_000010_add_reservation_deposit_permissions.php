<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stage 5.5 — reservation deposit permissions.
 *
 * These slugs are created so the policy-administration endpoints can be
 * authorised server-side, but NO role grant is written here. Deposits stay
 * disabled until the owner approves a policy and the role mapping; only
 * `super-admin` (implicit access) can reach them today. The intended grant —
 * `super-admin` only, because a deposit policy is a financial policy — is
 * recorded in D-5J of the Stage 5 decision register and must be approved before
 * any `permission_role` row is added.
 *
 * Viewing a reservation's deposit position is deliberately gated on the
 * existing `reservations.view` permission rather than a new slug: it is part of
 * the reservation record, and adding a grant would widen existing staff access.
 *
 * Idempotent: re-running re-uses the permission rows and never duplicates them.
 *
 * These slugs are intentionally absent from RoleAndPermissionSeeder's catalogue:
 * that seeder grants `admin` every non-financial catalogue slug, so listing them
 * there would widen access on a re-seed. `super-admin` still receives them
 * because the seeder syncs it with every permission row in the database.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{name: string, description: string}>
     */
    private const PERMISSIONS = [
        'reservations.deposits.policy.view' => [
            'name' => 'View Reservation Deposit Policies',
            'description' => 'View reservation deposit policy configuration and its change history',
        ],
        'reservations.deposits.policy.manage' => [
            'name' => 'Manage Reservation Deposit Policies',
            'description' => 'Create, edit, activate and deactivate reservation deposit policies',
        ],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $slug => $attributes) {
            Permission::updateOrCreate(['slug' => $slug], $attributes);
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
