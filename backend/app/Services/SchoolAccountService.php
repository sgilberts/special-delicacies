<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerAuditLog;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\SchoolDeliveryLocation;
use App\Models\SchoolProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Phase 14 (P14.2) — school account foundation.
 *
 * A school is an ordinary `Organisation` with `type = 'school'`; this service
 * owns the school-only parts: the operational profile, the delivery locations
 * and the representative memberships. It never creates a customer account, a
 * password or a student record, and it never prices anything.
 *
 * Every mutation is transactional and audited: staff actions land in the admin
 * audit log, school actions in the organisation-scoped customer audit log.
 */
class SchoolAccountService
{
    public function __construct(private readonly AuditService $audit) {}

    /** Staff: create a school account with its owner representative. */
    public function create(User $actor, array $values, Request $request): Organisation
    {
        return DB::transaction(function () use ($actor, $values, $request): Organisation {
            $owner = $this->resolveOwnerCustomer($values);

            $organisation = Organisation::create([
                'reference' => 'SCH-'.Str::upper((string) Str::ulid()),
                'owner_customer_id' => $owner->id,
                'name' => trim($values['name']),
                'type' => Organisation::TYPE_SCHOOL,
                'description' => $this->trimOrNull($values['description'] ?? null),
                'business_email' => isset($values['business_email']) ? mb_strtolower(trim($values['business_email'])) : null,
                'business_phone' => $this->trimOrNull($values['business_phone'] ?? null),
                'address' => $this->trimOrNull($values['address'] ?? null),
                'status' => Organisation::STATUS_ACTIVE,
                'requires_order_approval' => (bool) ($values['requires_order_approval'] ?? false),
            ]);

            $organisation->schoolProfile()->create($this->profileValues($values));

            $organisation->memberships()->create([
                'customer_id' => $owner->id,
                'role' => OrganisationMembership::ROLE_OWNER,
                'status' => OrganisationMembership::STATUS_ACTIVE,
                'joined_at' => now(),
                'approved_at' => now(),
            ]);

            $this->record($actor, 'school.account.created', 'Created school account '.$organisation->name, $organisation, null, [
                'name' => $organisation->name,
                'owner_customer_id' => $owner->id,
            ], $request, $organisation);

            return $organisation->fresh(['schoolProfile', 'deliveryLocations', 'memberships.customer']);
        });
    }

    /** Staff: update the account fields a school may also maintain. */
    public function update(User $actor, Organisation $school, array $values, Request $request): Organisation
    {
        return DB::transaction(function () use ($actor, $school, $values, $request): Organisation {
            /** @var Organisation $locked */
            $locked = Organisation::query()->lockForUpdate()->findOrFail($school->id);
            $this->assertSchool($locked);
            $before = $locked->only(['name', 'business_email', 'business_phone', 'address', 'description', 'requires_order_approval']);

            foreach (['name', 'description', 'business_email', 'business_phone', 'address'] as $field) {
                if (! array_key_exists($field, $values)) {
                    continue;
                }
                $value = $this->trimOrNull($values[$field]);
                $locked->{$field} = $field === 'business_email' && $value !== null ? mb_strtolower($value) : $value;
            }
            if (array_key_exists('requires_order_approval', $values)) {
                $locked->requires_order_approval = (bool) $values['requires_order_approval'];
            }
            $locked->save();

            $this->saveProfile($locked, $values);
            $this->record($actor, 'school.account.updated', 'Updated school account '.$locked->name, $locked,
                $before, $locked->only(array_keys($before)), $request, $locked);

            return $locked->fresh(['schoolProfile', 'deliveryLocations', 'memberships.customer']);
        });
    }

    /** Staff or school: change the account status. */
    public function updateStatus(User|Customer $actor, Organisation $school, string $status, Request $request): Organisation
    {
        return DB::transaction(function () use ($actor, $school, $status, $request): Organisation {
            /** @var Organisation $locked */
            $locked = Organisation::query()->lockForUpdate()->findOrFail($school->id);
            $this->assertSchool($locked);
            $previous = $locked->status;
            if ($previous !== $status) {
                $locked->status = $status;
                $locked->save();
                $this->record($actor, 'school.account.status_changed', 'Changed school account status', $locked,
                    ['status' => $previous], ['status' => $status], $request, $locked);
            }

            return $locked->fresh(['schoolProfile', 'deliveryLocations', 'memberships.customer']);
        });
    }

    /** School: update its own profile and contact details. */
    public function updateProfile(Customer $actor, Organisation $school, array $values, Request $request): Organisation
    {
        return DB::transaction(function () use ($actor, $school, $values, $request): Organisation {
            /** @var Organisation $locked */
            $locked = Organisation::query()->lockForUpdate()->findOrFail($school->id);
            $this->assertSchool($locked);
            $before = $locked->only(['name', 'business_email', 'business_phone', 'address', 'description']);

            foreach (['name', 'description', 'business_email', 'business_phone', 'address'] as $field) {
                if (! array_key_exists($field, $values)) {
                    continue;
                }
                $value = $this->trimOrNull($values[$field]);
                $locked->{$field} = $field === 'business_email' && $value !== null ? mb_strtolower($value) : $value;
            }
            $locked->save();

            $this->saveProfile($locked, $values);
            $this->record($actor, 'school.profile_updated', 'Updated school profile', $locked,
                $before, $locked->only(array_keys($before)), $request, $locked);

            return $locked->fresh(['schoolProfile', 'deliveryLocations']);
        });
    }

    /** Staff or school: add a delivery location. */
    public function createLocation(User|Customer $actor, Organisation $school, array $values, Request $request): SchoolDeliveryLocation
    {
        return DB::transaction(function () use ($actor, $school, $values, $request): SchoolDeliveryLocation {
            /** @var Organisation $locked */
            $locked = Organisation::query()->lockForUpdate()->findOrFail($school->id);
            $this->assertSchool($locked);

            $location = $locked->deliveryLocations()->create($this->locationValues($values) + [
                'is_default' => (bool) ($values['is_default'] ?? false),
                'is_active' => (bool) ($values['is_active'] ?? true),
            ]);

            if ($location->is_default) {
                $this->clearOtherDefaults($locked, $location);
            }

            $this->record($actor, 'school.location_created', 'Added school delivery location', $location, null, [
                'label' => $location->label,
            ], $request, $locked);

            return $location->fresh('deliveryZone');
        });
    }

    public function updateLocation(User|Customer $actor, Organisation $school, SchoolDeliveryLocation $location, array $values, Request $request): SchoolDeliveryLocation
    {
        if ((int) $location->organisation_id !== (int) $school->id) {
            abort(404);
        }

        return DB::transaction(function () use ($actor, $school, $location, $values, $request): SchoolDeliveryLocation {
            /** @var Organisation $locked */
            $locked = Organisation::query()->lockForUpdate()->findOrFail($school->id);
            /** @var SchoolDeliveryLocation $lockedLocation */
            $lockedLocation = SchoolDeliveryLocation::query()->lockForUpdate()->findOrFail($location->id);
            $before = $lockedLocation->only(['label', 'address_line', 'city', 'delivery_zone_id', 'is_default', 'is_active']);

            $lockedLocation->fill($this->locationValues($values));
            if (array_key_exists('is_default', $values)) {
                $lockedLocation->is_default = (bool) $values['is_default'];
            }
            if (array_key_exists('is_active', $values)) {
                $lockedLocation->is_active = (bool) $values['is_active'];
            }
            $lockedLocation->save();

            if ($lockedLocation->is_default) {
                $this->clearOtherDefaults($locked, $lockedLocation);
            }

            $this->record($actor, 'school.location_updated', 'Updated school delivery location', $lockedLocation,
                $before, $lockedLocation->only(array_keys($before)), $request, $locked);

            return $lockedLocation->fresh('deliveryZone');
        });
    }

    /**
     * A location is deactivated, never deleted: historical orders reference it.
     */
    public function deactivateLocation(User|Customer $actor, Organisation $school, SchoolDeliveryLocation $location, Request $request): SchoolDeliveryLocation
    {
        if ((int) $location->organisation_id !== (int) $school->id) {
            abort(404);
        }

        return DB::transaction(function () use ($actor, $school, $location, $request): SchoolDeliveryLocation {
            /** @var SchoolDeliveryLocation $locked */
            $locked = SchoolDeliveryLocation::query()->lockForUpdate()->findOrFail($location->id);
            $previous = $locked->is_active;
            $locked->is_active = false;
            $locked->is_default = false;
            $locked->save();

            $this->record($actor, 'school.location_deactivated', 'Deactivated school delivery location', $locked,
                ['is_active' => $previous], ['is_active' => false], $request, $school);

            return $locked;
        });
    }

    /** Staff or school: attach an existing customer as a school representative. */
    public function addRepresentative(User|Customer $actor, Organisation $school, array $values, Request $request): OrganisationMembership
    {
        return DB::transaction(function () use ($actor, $school, $values, $request): OrganisationMembership {
            /** @var Organisation $locked */
            $locked = Organisation::query()->lockForUpdate()->findOrFail($school->id);
            $this->assertSchool($locked);

            $role = (string) $values['role'];
            $this->assertRoleFits($locked, $role);

            $customer = $this->resolveOwnerCustomer($values);
            $existing = $locked->memberships()->where('customer_id', $customer->id)->first();
            if ($existing && $existing->status !== OrganisationMembership::STATUS_REMOVED) {
                throw ValidationException::withMessages([
                    'email' => 'This person is already a representative of this school.',
                ]);
            }

            if ($existing) {
                $existing->fill([
                    'role' => $role,
                    'status' => OrganisationMembership::STATUS_ACTIVE,
                    'joined_at' => now(),
                    'approved_at' => now(),
                ])->save();
                $membership = $existing;
            } else {
                $membership = $locked->memberships()->create([
                    'customer_id' => $customer->id,
                    'role' => $role,
                    'status' => OrganisationMembership::STATUS_ACTIVE,
                    'joined_at' => now(),
                    'approved_at' => now(),
                ]);
            }

            $this->record($actor, 'school.representative_added', 'Added school representative', $membership, null, [
                'customer_id' => $customer->id, 'role' => $role,
            ], $request, $locked);

            return $membership->fresh('customer');
        });
    }

    public function updateRepresentativeRole(User|Customer $actor, Organisation $school, OrganisationMembership $membership, string $role, Request $request): OrganisationMembership
    {
        $this->assertMembershipBelongs($school, $membership);

        return DB::transaction(function () use ($actor, $school, $membership, $role, $request): OrganisationMembership {
            /** @var OrganisationMembership $locked */
            $locked = OrganisationMembership::query()->lockForUpdate()->findOrFail($membership->id);
            $this->assertSchool($school);
            $this->assertRoleFits($school, $role);
            $this->assertNotOwner($locked);

            $previous = $locked->role;
            $locked->role = $role;
            $locked->save();

            $this->record($actor, 'school.representative_role_changed', 'Changed school representative role', $locked,
                ['role' => $previous], ['role' => $role], $request, $school);

            return $locked->fresh('customer');
        });
    }

    public function updateRepresentativeStatus(User|Customer $actor, Organisation $school, OrganisationMembership $membership, string $status, Request $request): OrganisationMembership
    {
        $this->assertMembershipBelongs($school, $membership);

        return DB::transaction(function () use ($actor, $school, $membership, $status, $request): OrganisationMembership {
            /** @var OrganisationMembership $locked */
            $locked = OrganisationMembership::query()->lockForUpdate()->findOrFail($membership->id);
            $this->assertSchool($school);
            $this->assertNotOwner($locked);

            $previous = $locked->status;
            $locked->status = $status;
            $locked->save();

            $this->record($actor, 'school.representative_status_changed', 'Changed school representative status', $locked,
                ['status' => $previous], ['status' => $status], $request, $school);

            return $locked->fresh('customer');
        });
    }

    /** @return array<string, mixed> */
    public function present(Organisation $school): array
    {
        $profile = $school->schoolProfile;

        return [
            'id' => $school->id,
            'reference' => $school->reference,
            'name' => $school->name,
            'type' => $school->type,
            'description' => $school->description,
            'business_email' => $school->business_email,
            'business_phone' => $school->business_phone,
            'address' => $school->address,
            'status' => $school->status,
            'requires_order_approval' => (bool) $school->requires_order_approval,
            'profile' => $profile ? [
                'registration_reference' => $profile->registration_reference,
                'student_population' => $profile->student_population,
                'meal_coordinator_name' => $profile->meal_coordinator_name,
                'meal_coordinator_email' => $profile->meal_coordinator_email,
                'meal_coordinator_phone' => $profile->meal_coordinator_phone,
                'meal_service_notes' => $profile->meal_service_notes,
                'packaging_instructions' => $profile->packaging_instructions,
                'operational_preferences' => $profile->operational_preferences ?? [],
            ] : null,
            'locations' => $school->deliveryLocations->map(fn (SchoolDeliveryLocation $location) => $this->presentLocation($location))->values(),
            'representatives' => $school->memberships->map(fn (OrganisationMembership $membership) => [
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
            ])->values(),
            'created_at' => $school->created_at,
        ];
    }

    /** @return array<string, mixed> */
    public function presentLocation(SchoolDeliveryLocation $location): array
    {
        return [
            'id' => $location->id,
            'label' => $location->label,
            'contact_name' => $location->contact_name,
            'contact_phone' => $location->contact_phone,
            'address_line' => $location->address_line,
            'area' => $location->area,
            'city' => $location->city,
            'region' => $location->region,
            'delivery_zone_id' => $location->delivery_zone_id,
            'delivery_zone' => $location->deliveryZone?->name,
            'delivery_instructions' => $location->delivery_instructions,
            'is_default' => (bool) $location->is_default,
            'is_active' => (bool) $location->is_active,
        ];
    }

    private function saveProfile(Organisation $school, array $values): SchoolProfile
    {
        $attributes = $this->profileValues($values);

        /** @var SchoolProfile $profile */
        $profile = $school->schoolProfile()->firstOrNew(['organisation_id' => $school->id]);
        $profile->fill($attributes)->save();

        return $profile;
    }

    /** @return array<string, mixed> */
    private function profileValues(array $values): array
    {
        $fields = [
            'registration_reference', 'student_population', 'meal_coordinator_name',
            'meal_coordinator_email', 'meal_coordinator_phone', 'meal_service_notes',
            'packaging_instructions', 'operational_preferences',
        ];

        $attributes = [];
        foreach ($fields as $field) {
            if (! array_key_exists($field, $values)) {
                continue;
            }
            $value = $values[$field];
            $attributes[$field] = match ($field) {
                'student_population' => $value === null || $value === '' ? null : (int) $value,
                'operational_preferences' => $value ?? [],
                'meal_coordinator_email' => is_string($value) && $value !== '' ? mb_strtolower(trim($value)) : null,
                default => $this->trimOrNull($value),
            };
        }

        return $attributes;
    }

    /** @return array<string, mixed> */
    private function locationValues(array $values): array
    {
        $attributes = [];
        foreach (['label', 'contact_name', 'contact_phone', 'address_line', 'area', 'city', 'region', 'delivery_instructions'] as $field) {
            if (array_key_exists($field, $values)) {
                $attributes[$field] = $this->trimOrNull($values[$field]);
            }
        }
        if (array_key_exists('delivery_zone_id', $values)) {
            $attributes['delivery_zone_id'] = $values['delivery_zone_id'] === null || $values['delivery_zone_id'] === ''
                ? null
                : (int) $values['delivery_zone_id'];
        }

        return $attributes;
    }

    private function clearOtherDefaults(Organisation $school, SchoolDeliveryLocation $keep): void
    {
        SchoolDeliveryLocation::query()
            ->where('organisation_id', $school->id)
            ->whereKeyNot($keep->id)
            ->where('is_default', true)
            ->update(['is_default' => false]);
    }

    private function resolveOwnerCustomer(array $values): Customer
    {
        $customer = null;
        if (! empty($values['customer_id'])) {
            $customer = Customer::query()->whereKey($values['customer_id'])->where('is_active', true)->first();
        } elseif (! empty($values['email'])) {
            $customer = Customer::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $values['email']))])->where('is_active', true)->first();
        } elseif (! empty($values['phone'])) {
            $customer = Customer::query()->where('phone', trim((string) $values['phone']))->where('is_active', true)->first();
        }

        if (! $customer) {
            throw ValidationException::withMessages([
                'email' => 'No active customer account matches that email or phone. Ask the person to register first.',
            ]);
        }

        return $customer;
    }

    private function assertSchool(Organisation $organisation): void
    {
        if (! $organisation->isSchool()) {
            throw ValidationException::withMessages([
                'organisation' => 'This account is not a school account.',
            ]);
        }
    }

    private function assertRoleFits(Organisation $school, string $role): void
    {
        if (! app(OrganisationAuthorization::class)->roleFitsOrganisation($role, $school)) {
            throw ValidationException::withMessages([
                'role' => 'That role does not apply to a school account.',
            ]);
        }
    }

    private function assertNotOwner(OrganisationMembership $membership): void
    {
        if ($membership->role === OrganisationMembership::ROLE_OWNER) {
            throw ValidationException::withMessages([
                'membership' => 'The school owner cannot be re-roled or suspended here.',
            ]);
        }
    }

    private function assertMembershipBelongs(Organisation $school, OrganisationMembership $membership): void
    {
        if ((int) $membership->organisation_id !== (int) $school->id) {
            abort(404);
        }
    }

    private function trimOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function record(User|Customer $actor, string $action, string $description, Model $entity, ?array $old, ?array $new, Request $request, Organisation $school): void
    {
        if ($actor instanceof User) {
            $this->audit->log($actor, $action, $description, $entity, $old, $new, $request);

            return;
        }

        CustomerAuditLog::create([
            'customer_id' => $actor->id,
            'organisation_id' => $school->id,
            'action' => $action,
            'entity_type' => get_class($entity),
            'entity_id' => (string) $entity->getKey(),
            'changed_fields' => ['old' => $old, 'new' => $new],
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);
    }
}
