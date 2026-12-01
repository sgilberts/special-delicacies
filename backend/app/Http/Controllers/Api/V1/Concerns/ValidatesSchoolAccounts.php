<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\OrganisationMembership;
use Illuminate\Validation\Rule;

/**
 * Phase 14 — validation rules shared by the school portal and the restaurant
 * administration endpoints, so both accept exactly the same payload shape.
 */
trait ValidatesSchoolAccounts
{
    /** @return array<string, array<int, mixed>> */
    protected function schoolAccountRules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'business_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'business_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[0-9+().\-\s]+$/'],
            'address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'requires_order_approval' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, array<int, mixed>> */
    protected function schoolProfileRules(): array
    {
        return [
            'registration_reference' => ['sometimes', 'nullable', 'string', 'max:120'],
            'student_population' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'meal_coordinator_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'meal_coordinator_email' => ['sometimes', 'nullable', 'email', 'max:180'],
            'meal_coordinator_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[0-9+().\-\s]+$/'],
            'meal_service_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'packaging_instructions' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'operational_preferences' => ['sometimes', 'nullable', 'array'],
        ];
    }

    /** @return array<string, array<int, mixed>> */
    protected function schoolLocationRules(bool $partial = false): array
    {
        $presence = $partial ? 'sometimes' : 'required';

        return [
            'label' => [$presence, 'string', 'min:2', 'max:120'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[0-9+().\-\s]+$/'],
            'address_line' => [$presence, 'string', 'max:500'],
            'area' => ['sometimes', 'nullable', 'string', 'max:120'],
            'city' => [$presence, 'string', 'max:120'],
            'region' => ['sometimes', 'nullable', 'string', 'max:120'],
            'delivery_zone_id' => ['sometimes', 'nullable', 'integer', 'exists:delivery_zones,id'],
            'delivery_instructions' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, array<int, mixed>> */
    protected function schoolRepresentativeRules(): array
    {
        return [
            'email' => ['required_without:phone', 'nullable', 'email', 'max:255'],
            'phone' => ['required_without:email', 'nullable', 'string', 'max:30'],
            'role' => ['required', 'string', Rule::in(OrganisationMembership::SCHOOL_ROLES)],
        ];
    }

    /** @return array<string, mixed> */
    protected function schoolMembershipData(OrganisationMembership $membership): array
    {
        return [
            'id' => $membership->id,
            'customer' => $membership->customer ? [
                'id' => $membership->customer->id,
                'name' => $membership->customer->name,
                'email' => $membership->customer->email,
                'phone' => $membership->customer->phone,
            ] : null,
            'role' => $membership->role,
            'status' => $membership->status,
            'joined_at' => $membership->joined_at,
        ];
    }
}
