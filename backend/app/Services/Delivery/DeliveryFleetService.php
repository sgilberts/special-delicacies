<?php

namespace App\Services\Delivery;

use App\Models\DeliveryVehicle;
use App\Models\DriverProfile;
use App\Models\ProductionJob;
use App\Models\User;
use App\Services\AuditService;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 24 (P24.3) — delivery fleet administration.
 *
 * Driver profiles attach operational state to an existing staff account; staff
 * authentication, roles and permissions are never duplicated. Archiving keeps
 * the profile and its delivery history instead of deleting it.
 */
class DeliveryFleetService
{
    public function __construct(private readonly AuditService $audit) {}

    /** @return Collection<int, DriverProfile> */
    public function drivers(?string $status = null, ?string $availability = null): Collection
    {
        return DriverProfile::query()
            ->with(['user:id,name,email,is_active', 'vehicles:id,reference,registration_number,assigned_driver_id'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($availability, fn ($q) => $q->where('availability', $availability))
            ->withCount(['assignments as active_deliveries_count' => fn ($q) => $q->whereIn('dispatch_status', DeliveryDispatchService::ACTIVE_DISPATCH_STATES)])
            ->orderBy('display_name')
            ->get();
    }

    public function createDriver(User $actor, array $data): DriverProfile
    {
        $user = User::query()->whereKey($data['user_id'])->first();
        if (! $user) {
            throw new DomainException('Select an existing staff account for this driver.');
        }
        if (! $user->is_active) {
            throw new DomainException('That staff account is not active.');
        }
        if (DriverProfile::query()->where('user_id', $user->id)->exists()) {
            throw new DomainException('That staff account already has a driver profile.');
        }

        $profile = DriverProfile::create([
            'user_id' => $user->id,
            'reference' => $this->nextReference(),
            'display_name' => $data['display_name'] ?? $user->name,
            'contact_phone' => $data['contact_phone'] ?? null,
            'status' => $data['status'] ?? DriverProfile::STATUS_ACTIVE,
            'availability' => $data['availability'] ?? DriverProfile::AVAILABILITY_AVAILABLE,
            'notes' => $data['notes'] ?? null,
        ]);

        $this->audit->log($actor, 'fleet.driver.created', 'Created driver profile '.$profile->reference, $profile,
            null, ['user_id' => $profile->user_id, 'status' => $profile->status]);

        return $profile->fresh(['user:id,name,email']);
    }

    public function updateDriver(User $actor, DriverProfile $profile, array $data): DriverProfile
    {
        $before = $profile->only(['display_name', 'contact_phone', 'notes']);

        $profile->fill(array_filter([
            'display_name' => $data['display_name'] ?? null,
            'contact_phone' => $data['contact_phone'] ?? null,
            'notes' => $data['notes'] ?? null,
        ], fn ($value) => $value !== null))->save();

        $this->audit->log($actor, 'fleet.driver.updated', 'Updated driver profile '.$profile->reference, $profile,
            $before, $profile->only(['display_name', 'contact_phone', 'notes']));

        return $profile->fresh(['user:id,name,email']);
    }

    public function changeStatus(User $actor, DriverProfile $profile, string $status): DriverProfile
    {
        if (! in_array($status, DriverProfile::STATUSES, true)) {
            throw new DomainException('Unsupported driver status.');
        }

        $before = $profile->status;
        $attributes = ['status' => $status];

        if ($status === DriverProfile::STATUS_ARCHIVED) {
            // An archived driver keeps every past delivery but takes no new work.
            if ($profile->assignments()->whereIn('dispatch_status', DeliveryDispatchService::ACTIVE_DISPATCH_STATES)->exists()) {
                throw new DomainException('Complete or cancel this driver\'s active deliveries before archiving.');
            }
            $attributes['archived_at'] = now();
            $attributes['availability'] = DriverProfile::AVAILABILITY_UNAVAILABLE;
        } else {
            $attributes['archived_at'] = null;
            if ($status !== DriverProfile::STATUS_ACTIVE) {
                $attributes['availability'] = DriverProfile::AVAILABILITY_UNAVAILABLE;
            }
        }

        $profile->forceFill($attributes)->save();

        $this->audit->log($actor, 'fleet.driver.status', 'Driver '.$profile->reference.' set to '.$status, $profile,
            ['status' => $before], ['status' => $status]);

        return $profile->fresh(['user:id,name,email']);
    }

    public function changeAvailability(User $actor, DriverProfile $profile, string $availability): DriverProfile
    {
        if (! in_array($availability, DriverProfile::AVAILABILITIES, true)) {
            throw new DomainException('Unsupported driver availability.');
        }
        if ($profile->status !== DriverProfile::STATUS_ACTIVE) {
            throw new DomainException('Only an active driver can have their availability changed.');
        }
        // Operational availability follows the deliveries in progress; a
        // dispatcher may still mark a driver as on break or unavailable.
        if (in_array($availability, [DriverProfile::AVAILABILITY_ASSIGNED, DriverProfile::AVAILABILITY_ON_DELIVERY], true)) {
            throw new DomainException('Assigned and on-delivery availability is set automatically by the dispatch board.');
        }

        $before = $profile->availability;
        $profile->update(['availability' => $availability]);

        $this->audit->log($actor, 'fleet.driver.availability', 'Driver '.$profile->reference.' availability set to '.$availability, $profile,
            ['availability' => $before], ['availability' => $availability]);

        return $profile->fresh(['user:id,name,email']);
    }

    /** Recompute a driver's operational availability from their live deliveries. */
    public function refreshAvailability(DriverProfile $profile): void
    {
        if (in_array($profile->availability, [DriverProfile::AVAILABILITY_ON_BREAK, DriverProfile::AVAILABILITY_UNAVAILABLE], true)) {
            return;
        }
        if ($profile->status !== DriverProfile::STATUS_ACTIVE) {
            return;
        }

        $active = ProductionJob::query()
            ->where('driver_profile_id', $profile->id)
            ->whereIn('dispatch_status', DeliveryDispatchService::ACTIVE_DISPATCH_STATES);

        $onDelivery = (clone $active)->whereIn('dispatch_status', [
            ProductionJob::DISPATCH_COLLECTED, ProductionJob::DISPATCH_IN_TRANSIT,
        ])->exists();

        $availability = $onDelivery
            ? DriverProfile::AVAILABILITY_ON_DELIVERY
            : ((clone $active)->exists() ? DriverProfile::AVAILABILITY_ASSIGNED : DriverProfile::AVAILABILITY_AVAILABLE);

        if ($profile->availability !== $availability) {
            $profile->update(['availability' => $availability]);
        }
    }

    /** Recompute the availability of the driver holding this delivery, if any. */
    public function refreshAvailabilityForJob(ProductionJob $job): void
    {
        if (! $job->driver_profile_id) {
            return;
        }

        $driver = DriverProfile::query()->find($job->driver_profile_id);
        if ($driver) {
            $this->refreshAvailability($driver);
        }
    }

    /** @return Collection<int, DeliveryVehicle> */
    public function vehicles(?string $status = null): Collection
    {
        return DeliveryVehicle::query()
            ->with('assignedDriver:id,display_name,reference')
            ->when($status, fn ($q) => $q->where('operational_status', $status))
            ->orderBy('reference')
            ->get();
    }

    public function createVehicle(User $actor, array $data): DeliveryVehicle
    {
        $this->assertRegistrationFree($data['registration_number']);

        $vehicle = DeliveryVehicle::create([
            'reference' => $this->nextVehicleReference(),
            'vehicle_type' => $data['vehicle_type'],
            'registration_number' => $data['registration_number'],
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'operational_status' => $data['operational_status'] ?? DeliveryVehicle::STATUS_AVAILABLE,
            'assigned_driver_id' => $data['assigned_driver_id'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        $this->audit->log($actor, 'fleet.vehicle.created', 'Created vehicle '.$vehicle->reference, $vehicle);

        return $vehicle->fresh('assignedDriver:id,display_name,reference');
    }

    public function updateVehicle(User $actor, DeliveryVehicle $vehicle, array $data): DeliveryVehicle
    {
        if (isset($data['registration_number']) && $data['registration_number'] !== $vehicle->registration_number) {
            $this->assertRegistrationFree($data['registration_number']);
        }

        $before = $vehicle->only(['vehicle_type', 'registration_number', 'operational_status', 'is_active', 'assigned_driver_id']);

        $vehicle->fill(array_filter([
            'vehicle_type' => $data['vehicle_type'] ?? null,
            'registration_number' => $data['registration_number'] ?? null,
            'description' => $data['description'] ?? null,
            'operational_status' => $data['operational_status'] ?? null,
            'notes' => $data['notes'] ?? null,
            'assigned_driver_id' => $data['assigned_driver_id'] ?? null,
        ], fn ($value) => $value !== null));

        if (array_key_exists('is_active', $data)) {
            $vehicle->is_active = (bool) $data['is_active'];
        }
        $vehicle->save();

        $this->audit->log($actor, 'fleet.vehicle.updated', 'Updated vehicle '.$vehicle->reference, $vehicle,
            $before, $vehicle->only(['vehicle_type', 'registration_number', 'operational_status', 'is_active', 'assigned_driver_id']));

        return $vehicle->fresh('assignedDriver:id,display_name,reference');
    }

    /** Database-backed fleet overview; every figure is scoped by the caller's permissions. */
    public function dashboard(): array
    {
        $activeStates = DeliveryDispatchService::ACTIVE_DISPATCH_STATES;

        return [
            'drivers' => [
                'total' => DriverProfile::query()->where('status', '!=', DriverProfile::STATUS_ARCHIVED)->count(),
                'active' => DriverProfile::query()->where('status', DriverProfile::STATUS_ACTIVE)->count(),
                'available' => DriverProfile::query()->where('status', DriverProfile::STATUS_ACTIVE)
                    ->where('availability', DriverProfile::AVAILABILITY_AVAILABLE)->count(),
                'assigned' => DriverProfile::query()->where('status', DriverProfile::STATUS_ACTIVE)
                    ->where('availability', DriverProfile::AVAILABILITY_ASSIGNED)->count(),
                'on_delivery' => DriverProfile::query()->where('status', DriverProfile::STATUS_ACTIVE)
                    ->where('availability', DriverProfile::AVAILABILITY_ON_DELIVERY)->count(),
                'unavailable' => DriverProfile::query()->where('status', DriverProfile::STATUS_ACTIVE)
                    ->whereIn('availability', [DriverProfile::AVAILABILITY_ON_BREAK, DriverProfile::AVAILABILITY_UNAVAILABLE])->count(),
                'suspended' => DriverProfile::query()->where('status', DriverProfile::STATUS_SUSPENDED)->count(),
                'archived' => DriverProfile::query()->where('status', DriverProfile::STATUS_ARCHIVED)->count(),
            ],
            'vehicles' => [
                'total' => DeliveryVehicle::query()->count(),
                'active' => DeliveryVehicle::query()->where('is_active', true)->count(),
                'available' => DeliveryVehicle::query()->where('is_active', true)
                    ->where('operational_status', DeliveryVehicle::STATUS_AVAILABLE)->count(),
                'in_use' => DeliveryVehicle::query()->where('is_active', true)
                    ->where('operational_status', DeliveryVehicle::STATUS_IN_USE)->count(),
                'maintenance' => DeliveryVehicle::query()->where('operational_status', DeliveryVehicle::STATUS_MAINTENANCE)->count(),
            ],
            'workload' => [
                'active_deliveries' => ProductionJob::query()
                    ->where('fulfilment_method', ProductionJob::FULFILMENT_DELIVERY)
                    ->whereIn('dispatch_status', $activeStates)->count(),
                'awaiting_dispatch' => ProductionJob::query()
                    ->where('fulfilment_method', ProductionJob::FULFILMENT_DELIVERY)
                    ->where('dispatch_status', ProductionJob::DISPATCH_AWAITING)->count(),
            ],
        ];
    }

    private function assertRegistrationFree(string $registration): void
    {
        if (DeliveryVehicle::query()->where('registration_number', $registration)->exists()) {
            throw new DomainException('That registration number is already recorded on another vehicle.');
        }
    }

    private function nextReference(): string
    {
        return $this->nextSequentialReference('DRV-', fn (string $like) => DriverProfile::query()->where('reference', 'like', $like)->pluck('reference')->all());
    }

    private function nextVehicleReference(): string
    {
        return $this->nextSequentialReference('VEH-', fn (string $like) => DeliveryVehicle::query()->where('reference', 'like', $like)->pluck('reference')->all());
    }

    /** @param  callable(string): array<int, string>  $existing */
    private function nextSequentialReference(string $prefix, callable $existing): string
    {
        return DB::transaction(function () use ($prefix, $existing): string {
            $numbers = collect($existing($prefix.'%'))
                ->map(fn (string $reference) => (int) substr($reference, strlen($prefix)))
                ->filter(fn (int $number) => $number > 0);
            $next = ($numbers->max() ?? 0) + 1;

            return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
        });
    }
}
