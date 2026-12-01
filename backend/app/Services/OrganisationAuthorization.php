<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationMembership;

class OrganisationAuthorization
{
    /**
     * Phase 11B.6 adds two organisation permissions on top of the accepted
     * Phase 11B.5 set, using the established additive permission model:
     *
     * - orders.view  — read organisation order history (owner, administrator, manager)
     * - orders.place — place orders on behalf of the organisation (owner, administrator)
     *
     * Phase 13 adds the corporate weekly-meal responsibilities:
     *
     * - weekly_menus.view — browse the organisation's published weekly menus
     * - orders.approve    — approve or reject a corporate meal order
     *
     * Approval is a functional responsibility, never implied by the ability to
     * place an order: a representative may hold both, and the service still
     * requires the approver to be a different person from the submitter.
     *
     * Ordinary members keep their existing permissions and place personal orders only.
     */
    private const PERMISSIONS = [
        OrganisationMembership::ROLE_OWNER => ['view', 'profile.update', 'status.manage', 'members.view', 'members.manage', 'members.roles.manage', 'documents.view', 'documents.manage', 'documents.accept', 'orders.view', 'orders.place', 'orders.approve', 'weekly_menus.view', 'contracts.view', 'contracts.confirm'],
        OrganisationMembership::ROLE_ADMINISTRATOR => ['view', 'profile.update', 'members.view', 'members.manage', 'members.roles.manage', 'documents.view', 'documents.manage', 'documents.accept', 'orders.view', 'orders.place', 'orders.approve', 'weekly_menus.view', 'contracts.view', 'contracts.confirm'],
        OrganisationMembership::ROLE_MANAGER => ['view', 'members.view', 'documents.view', 'orders.view', 'weekly_menus.view', 'contracts.view'],
        OrganisationMembership::ROLE_MEMBER => ['view', 'members.view', 'documents.view'],
    ];

    /**
     * Phase 14 — school programme responsibilities.
     *
     * Selected by organisation type, so the corporate map above is untouched.
     * A role that is not a school role (for example a `manager` left behind by
     * a corporate→school reclassification) falls back to the corporate map and
     * keeps working exactly as before.
     *
     * Student and dietary permissions are declared here with the role model so
     * the account foundation is complete; the records they gate arrive in
     * P14.3 and the endpoints never ship without them.
     */
    private const SCHOOL_PERMISSIONS = [
        OrganisationMembership::ROLE_OWNER => ['view', 'profile.update', 'status.manage', 'locations.manage', 'members.view', 'members.manage', 'members.roles.manage', 'documents.view', 'documents.manage', 'documents.accept', 'orders.view', 'orders.place', 'orders.approve', 'weekly_menus.view', 'students.view', 'students.manage', 'dietary.view', 'dietary.manage', 'contracts.view', 'contracts.confirm'],
        OrganisationMembership::ROLE_SCHOOL_ADMINISTRATOR => ['view', 'profile.update', 'locations.manage', 'members.view', 'members.manage', 'members.roles.manage', 'documents.view', 'documents.manage', 'documents.accept', 'orders.view', 'orders.place', 'orders.approve', 'weekly_menus.view', 'students.view', 'students.manage', 'dietary.view', 'dietary.manage', 'contracts.view', 'contracts.confirm'],
        OrganisationMembership::ROLE_MEAL_COORDINATOR => ['view', 'profile.update', 'locations.manage', 'members.view', 'documents.view', 'orders.view', 'orders.place', 'weekly_menus.view', 'students.view', 'students.manage', 'dietary.view', 'dietary.manage', 'contracts.view', 'contracts.confirm'],
        OrganisationMembership::ROLE_SCHOOL_REPRESENTATIVE => ['view', 'documents.view', 'orders.view', 'weekly_menus.view', 'students.view', 'dietary.view', 'contracts.view'],
    ];

    /**
     * Phase 14 — a representative role must match the organisation's programme.
     * `owner` is shared, because a school account is owned like any other.
     */
    public function roleFitsOrganisation(string $role, Organisation $organisation): bool
    {
        return in_array($role, $organisation->isSchool() ? OrganisationMembership::SCHOOL_ROLES : OrganisationMembership::CORPORATE_ROLES, true);
    }

    public function membership(Customer $customer, Organisation $organisation): ?OrganisationMembership
    {
        if (! $customer->is_active) {
            return null;
        }

        return OrganisationMembership::query()
            ->where('organisation_id', $organisation->id)
            ->where('customer_id', $customer->id)
            ->where('status', OrganisationMembership::STATUS_ACTIVE)
            ->first();
    }

    public function allows(Customer $customer, Organisation $organisation, string $permission): bool
    {
        $membership = $this->membership($customer, $organisation);
        if (! $membership) {
            return false;
        }

        // Suspended organisations are visible to members; only their owner can manage status.
        if ($organisation->status === Organisation::STATUS_SUSPENDED) {
            $isOwner = $membership->role === OrganisationMembership::ROLE_OWNER
                && (int) $organisation->owner_customer_id === (int) $customer->id;
            return $isOwner && in_array($permission, ['view', 'status.manage'], true);
        }

        if ($permission === 'status.manage') {
            return $membership->role === OrganisationMembership::ROLE_OWNER
                && (int) $organisation->owner_customer_id === (int) $customer->id;
        }

        if ($permission === 'financials.view') {
            return $membership->permissions()->where('permission', 'financials.view')->exists();
        }

        $map = $organisation->isSchool() && isset(self::SCHOOL_PERMISSIONS[$membership->role])
            ? self::SCHOOL_PERMISSIONS
            : self::PERMISSIONS;

        return in_array($permission, $map[$membership->role] ?? [], true);
    }
}
