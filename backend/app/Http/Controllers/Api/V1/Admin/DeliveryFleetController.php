<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\Concerns\DeliveryResponses;
use App\Http\Controllers\Controller;
use App\Models\DeliveryVehicle;
use App\Models\DriverProfile;
use App\Models\User;
use App\Services\Delivery\DeliveryFleetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 24 (P24.3) — delivery fleet administration.
 *
 * Every route is permission-gated. Driver profiles attach to existing staff
 * accounts; no credential, role or permission is created or changed here.
 */
class DeliveryFleetController extends Controller
{
    use DeliveryResponses;

    public function __construct(private readonly DeliveryFleetService $fleet) {}

    public function dashboard(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->fleet->dashboard()]);
    }

    public function drivers(Request $request): JsonResponse
    {
        $drivers = $this->fleet->drivers(
            $request->query('status'),
            $request->query('availability'),
        );

        return response()->json([
            'success' => true,
            'data' => $drivers->map(fn (DriverProfile $driver) => $this->presentDriver($driver))->values(),
            'labels' => [
                'statuses' => DriverProfile::STATUS_LABELS,
                'availabilities' => DriverProfile::AVAILABILITY_LABELS,
            ],
        ]);
    }

    /** Active staff accounts that do not yet have a driver profile. */
    public function candidates(): JsonResponse
    {
        $users = User::query()
            ->where('is_active', true)
            ->whereDoesntHave('driverProfile')
            ->with('roles:id,name,slug')
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        return response()->json(['success' => true, 'data' => $users]);
    }

    public function storeDriver(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'display_name' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'string', 'in:'.implode(',', DriverProfile::STATUSES)],
            'availability' => ['nullable', 'string', 'in:'.implode(',', DriverProfile::AVAILABILITIES)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(function () use ($request, $validator) {
            $driver = $this->fleet->createDriver($request->user(), $validator->validated());

            return $this->presentDriver($driver);
        });
    }

    public function updateDriver(Request $request, DriverProfile $driver): JsonResponse
    {
        $validator = validator($request->all(), [
            'display_name' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(function () use ($request, $validator, $driver) {
            return $this->presentDriver($this->fleet->updateDriver($request->user(), $driver, $validator->validated()));
        });
    }

    public function driverStatus(Request $request, DriverProfile $driver): JsonResponse
    {
        $validator = validator($request->all(), [
            'status' => ['required', 'string', 'in:'.implode(',', DriverProfile::STATUSES)],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(function () use ($request, $validator, $driver) {
            return $this->presentDriver($this->fleet->changeStatus($request->user(), $driver, $validator->validated()['status']));
        });
    }

    public function driverAvailability(Request $request, DriverProfile $driver): JsonResponse
    {
        $validator = validator($request->all(), [
            'availability' => ['required', 'string', 'in:'.implode(',', DriverProfile::AVAILABILITIES)],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(function () use ($request, $validator, $driver) {
            return $this->presentDriver($this->fleet->changeAvailability($request->user(), $driver, $validator->validated()['availability']));
        });
    }

    public function vehicles(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->fleet->vehicles()->map(fn (DeliveryVehicle $vehicle) => $this->presentVehicle($vehicle))->values(),
            'labels' => ['statuses' => DeliveryVehicle::STATUS_LABELS],
        ]);
    }

    public function storeVehicle(Request $request): JsonResponse
    {
        $validator = validator($request->all(), [
            'vehicle_type' => ['required', 'string', 'max:60'],
            'registration_number' => ['required', 'string', 'max:40'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
            'operational_status' => ['nullable', 'string', 'in:'.implode(',', DeliveryVehicle::STATUSES)],
            'assigned_driver_id' => ['nullable', 'integer', 'exists:driver_profiles,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(function () use ($request, $validator) {
            return $this->presentVehicle($this->fleet->createVehicle($request->user(), $validator->validated()));
        });
    }

    public function updateVehicle(Request $request, DeliveryVehicle $vehicle): JsonResponse
    {
        $validator = validator($request->all(), [
            'vehicle_type' => ['nullable', 'string', 'max:60'],
            'registration_number' => ['nullable', 'string', 'max:40'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
            'operational_status' => ['nullable', 'string', 'in:'.implode(',', DeliveryVehicle::STATUSES)],
            'assigned_driver_id' => ['nullable', 'integer', 'exists:driver_profiles,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(function () use ($request, $validator, $vehicle) {
            return $this->presentVehicle($this->fleet->updateVehicle($request->user(), $vehicle, $validator->validated()));
        });
    }

    /** @return array<string, mixed> */
    private function presentDriver(DriverProfile $driver): array
    {
        return [
            'id' => $driver->id,
            'reference' => $driver->reference,
            'display_name' => $driver->display_name,
            'contact_phone' => $driver->contact_phone,
            'status' => $driver->status,
            'status_label' => DriverProfile::STATUS_LABELS[$driver->status] ?? $driver->status,
            'availability' => $driver->availability,
            'availability_label' => DriverProfile::AVAILABILITY_LABELS[$driver->availability] ?? $driver->availability,
            'notes' => $driver->notes,
            'archived_at' => $driver->archived_at,
            'active_deliveries' => $driver->active_deliveries_count ?? 0,
            'staff' => $driver->user ? [
                'id' => $driver->user->id,
                'name' => $driver->user->name,
                'email' => $driver->user->email,
                'is_active' => $driver->user->is_active,
            ] : null,
            'vehicles' => $driver->relationLoaded('vehicles')
                ? $driver->vehicles->map(fn (DeliveryVehicle $v) => [
                    'id' => $v->id, 'reference' => $v->reference, 'registration_number' => $v->registration_number,
                ])->values()
                : [],
            'created_at' => $driver->created_at,
            'updated_at' => $driver->updated_at,
        ];
    }

    /** @return array<string, mixed> */
    private function presentVehicle(DeliveryVehicle $vehicle): array
    {
        return [
            'id' => $vehicle->id,
            'reference' => $vehicle->reference,
            'vehicle_type' => $vehicle->vehicle_type,
            'registration_number' => $vehicle->registration_number,
            'description' => $vehicle->description,
            'is_active' => $vehicle->is_active,
            'operational_status' => $vehicle->operational_status,
            'status_label' => DeliveryVehicle::STATUS_LABELS[$vehicle->operational_status] ?? $vehicle->operational_status,
            'assigned_driver' => $vehicle->assignedDriver ? [
                'id' => $vehicle->assignedDriver->id,
                'display_name' => $vehicle->assignedDriver->display_name,
                'reference' => $vehicle->assignedDriver->reference,
            ] : null,
            'notes' => $vehicle->notes,
            'created_at' => $vehicle->created_at,
        ];
    }
}
