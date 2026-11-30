<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Customer-owned address book. Every operation is scoped to the signed-in
 * customer: an address belonging to somebody else is reported as not found so
 * its existence is never disclosed.
 */
class CustomerAddressController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $addresses = $customer->addresses()
            ->orderByDesc('is_default')
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['success' => true, 'data' => $addresses->map(fn (CustomerAddress $address) => $this->addressData($address))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $validator = Validator::make($request->all(), $this->rules());
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $values = $validator->validated();
        $address = DB::transaction(function () use ($request, $customer, $values): CustomerAddress {
            // Locking the customer row serialises concurrent address writes so two
            // requests cannot both create a default address for the same customer.
            Customer::query()->whereKey($customer->id)->lockForUpdate()->first();
            $hasAddresses = $customer->addresses()->exists();
            $makeDefault = (bool) ($values['is_default'] ?? false) || ! $hasAddresses;
            if ($makeDefault) {
                $customer->addresses()->where('is_default', true)->update(['is_default' => false]);
            }

            $address = $customer->addresses()->create([
                ...$this->normalise($values),
                'is_default' => $makeDefault,
                'is_active' => (bool) ($values['is_active'] ?? true),
            ]);
            $this->audit($request, $customer, $address, 'address.created', array_keys($values));

            return $address;
        });

        return response()->json(['success' => true, 'message' => 'Address saved.', 'data' => $this->addressData($address)], 201);
    }

    public function update(Request $request, CustomerAddress $address): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $address = $this->ownedAddress($customer, $address);
        $validator = Validator::make($request->all(), $this->rules(true));
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $values = $validator->validated();
        $address = DB::transaction(function () use ($request, $customer, $address, $values): CustomerAddress {
            Customer::query()->whereKey($customer->id)->lockForUpdate()->first();
            $locked = CustomerAddress::query()->lockForUpdate()->findOrFail($address->id);
            if ((int) $locked->customer_id !== (int) $customer->id) {
                abort(404);
            }

            if (array_key_exists('is_default', $values) && $values['is_default'] === true) {
                $customer->addresses()->whereKeyNot($locked->id)->where('is_default', true)->update(['is_default' => false]);
                $locked->is_default = true;
            }
            if (array_key_exists('is_active', $values)) {
                $locked->is_active = (bool) $values['is_active'];
            }
            $locked->fill($this->normalise($values));
            $locked->save();
            $this->audit($request, $customer, $locked, 'address.updated', array_keys($values));

            return $locked;
        });

        return response()->json(['success' => true, 'message' => 'Address updated.', 'data' => $this->addressData($address)]);
    }

    public function destroy(Request $request, CustomerAddress $address): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $address = $this->ownedAddress($customer, $address);

        DB::transaction(function () use ($request, $customer, $address): void {
            Customer::query()->whereKey($customer->id)->lockForUpdate()->first();
            $locked = CustomerAddress::query()->lockForUpdate()->findOrFail($address->id);
            if ((int) $locked->customer_id !== (int) $customer->id) {
                abort(404);
            }

            $wasDefault = (bool) $locked->is_default;
            $locked->delete();
            $this->audit($request, $customer, $locked, 'address.deleted', ['label']);

            // Keep the address book usable: deleting the default promotes the most
            // recent remaining address so the customer never silently loses it.
            if ($wasDefault) {
                $replacement = $customer->addresses()->orderByDesc('created_at')->first();
                if ($replacement) {
                    $replacement->is_default = true;
                    $replacement->save();
                }
            }
        });

        return response()->json(['success' => true, 'message' => 'Address removed.']);
    }

    public function setDefault(Request $request, CustomerAddress $address): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $address = $this->ownedAddress($customer, $address);

        $address = DB::transaction(function () use ($request, $customer, $address): CustomerAddress {
            Customer::query()->whereKey($customer->id)->lockForUpdate()->first();
            $locked = CustomerAddress::query()->lockForUpdate()->findOrFail($address->id);
            if ((int) $locked->customer_id !== (int) $customer->id) {
                abort(404);
            }

            $customer->addresses()->whereKeyNot($locked->id)->where('is_default', true)->update(['is_default' => false]);
            $locked->is_default = true;
            $locked->save();
            $this->audit($request, $customer, $locked, 'address.default_changed', ['is_default']);

            return $locked;
        });

        return response()->json(['success' => true, 'message' => 'Default address updated.', 'data' => $this->addressData($address)]);
    }

    private function ownedAddress(Customer $customer, CustomerAddress $address): CustomerAddress
    {
        $owned = $customer->addresses()->whereKey($address->getKey())->first();
        if (! $owned) {
            abort(404);
        }

        return $owned;
    }

    private function rules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'label' => [$required, 'string', 'min:1', 'max:60'],
            'contact_name' => [$required, 'string', 'min:2', 'max:120'],
            'contact_phone' => [$required, 'string', 'min:5', 'max:30', 'regex:/^[0-9+().\-\s]+$/'],
            'address_line' => [$required, 'string', 'min:3', 'max:500'],
            'area' => ['sometimes', 'nullable', 'string', 'max:120'],
            'city' => [$required, 'string', 'min:2', 'max:120'],
            'region' => ['sometimes', 'nullable', 'string', 'max:120'],
            'delivery_instructions' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function normalise(array $values): array
    {
        $data = [];
        foreach (['label', 'contact_name', 'contact_phone', 'address_line', 'city'] as $field) {
            if (array_key_exists($field, $values)) {
                $data[$field] = trim((string) $values[$field]);
            }
        }
        foreach (['area', 'region', 'delivery_instructions'] as $field) {
            if (array_key_exists($field, $values)) {
                $value = is_string($values[$field]) ? trim($values[$field]) : $values[$field];
                $data[$field] = $value === '' ? null : $value;
            }
        }

        return $data;
    }

    private function addressData(CustomerAddress $address): array
    {
        return [
            'id' => $address->id,
            'label' => $address->label,
            'contact_name' => $address->contact_name,
            'contact_phone' => $address->contact_phone,
            'address_line' => $address->address_line,
            'area' => $address->area,
            'city' => $address->city,
            'region' => $address->region,
            'delivery_instructions' => $address->delivery_instructions,
            'is_default' => (bool) $address->is_default,
            'is_active' => (bool) $address->is_active,
            'created_at' => $address->created_at,
            'updated_at' => $address->updated_at,
        ];
    }

    private function audit(Request $request, Customer $customer, CustomerAddress $address, string $action, array $changedFields): void
    {
        CustomerAuditLog::create([
            'customer_id' => $customer->id,
            'action' => $action,
            'entity_type' => CustomerAddress::class,
            'entity_id' => (string) $address->getKey(),
            'changed_fields' => array_values($changedFields),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);
    }
}
