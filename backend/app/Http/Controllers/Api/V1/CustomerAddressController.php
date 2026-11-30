<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Customer-owned delivery addresses.
 *
 * Every operation is scoped to the authenticated customer: an address that
 * belongs to somebody else is reported as "not found" so ownership cannot be
 * probed. Organisation membership and staff records are never involved.
 */
class CustomerAddressController extends Controller
{
    private const RULES = [
        'label' => ['nullable', 'string', 'max:60'],
        'recipient_name' => ['required', 'string', 'min:2', 'max:120'],
        'phone' => ['required', 'string', 'min:5', 'max:30', 'regex:/^[0-9+().\-\s]+$/'],
        'address_line' => ['required', 'string', 'max:500'],
        'area' => ['nullable', 'string', 'max:120'],
        'city' => ['required', 'string', 'max:120'],
        'region' => ['nullable', 'string', 'max:120'],
        'delivery_instructions' => ['nullable', 'string', 'max:500'],
        'is_default' => ['sometimes', 'boolean'],
        'is_active' => ['sometimes', 'boolean'],
    ];

    public function index(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $addresses = $customer->addresses()->orderByDesc('is_default')->orderByDesc('id')->get();

        return response()->json(['success' => true, 'data' => $addresses->map(fn (CustomerAddress $address) => $this->addressData($address))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $validator = Validator::make($request->all(), $this->rules(false));
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $values = $validator->validated();
        $address = DB::transaction(function () use ($customer, $values): CustomerAddress {
            $this->lockCustomer($customer);
            $isFirstAddress = ! CustomerAddress::query()->where('customer_id', $customer->id)->exists();

            $address = new CustomerAddress();
            $address->fill($this->normalise($values));
            $address->customer_id = $customer->id;
            $address->is_active = (bool) ($values['is_active'] ?? true);
            $address->is_default = $address->is_active && ((bool) ($values['is_default'] ?? false) || $isFirstAddress);
            if ($address->is_default) {
                $this->clearDefault($customer);
            }
            $address->save();

            return $address;
        });

        return response()->json(['success' => true, 'message' => 'Address saved.', 'data' => $this->addressData($address)], 201);
    }

    public function update(Request $request, CustomerAddress $address): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        if ((int) $address->customer_id !== (int) $customer->id) {
            return response()->json(['success' => false, 'message' => 'Address not found.'], 404);
        }

        $validator = Validator::make($request->all(), $this->rules(true));
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $values = $validator->validated();
        $address = DB::transaction(function () use ($customer, $address, $values): CustomerAddress {
            $this->lockCustomer($customer);
            $locked = CustomerAddress::query()->lockForUpdate()->findOrFail($address->id);
            $locked->fill($this->normalise($values));
            if (array_key_exists('is_active', $values)) {
                $locked->is_active = (bool) $values['is_active'];
            }
            if (array_key_exists('is_default', $values)) {
                $locked->is_default = (bool) $values['is_default'];
            }
            // An inactive address can never remain the default delivery address.
            if (! $locked->is_active) {
                $locked->is_default = false;
            }
            if ($locked->is_default) {
                $this->clearDefault($customer, (int) $locked->id);
            }
            $locked->save();

            return $locked;
        });

        return response()->json(['success' => true, 'message' => 'Address updated.', 'data' => $this->addressData($address)]);
    }

    public function destroy(Request $request, CustomerAddress $address): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        if ((int) $address->customer_id !== (int) $customer->id) {
            return response()->json(['success' => false, 'message' => 'Address not found.'], 404);
        }

        $address->delete();

        return response()->json(['success' => true, 'message' => 'Address removed.']);
    }

    private function rules(bool $partial): array
    {
        $rules = self::RULES;
        if (! $partial) {
            return $rules;
        }
        foreach ($rules as $field => $fieldRules) {
            array_unshift($rules[$field], 'sometimes');
        }

        return $rules;
    }

    /**
     * Serialise every address write for one customer so two concurrent requests
     * cannot both leave a default address behind.
     */
    private function lockCustomer(Customer $customer): void
    {
        Customer::query()->lockForUpdate()->find($customer->id);
    }

    private function clearDefault(Customer $customer, ?int $exceptId = null): void
    {
        CustomerAddress::query()
            ->where('customer_id', $customer->id)
            ->where('is_default', true)
            ->when($exceptId !== null, fn ($query) => $query->where('id', '!=', $exceptId))
            ->update(['is_default' => false]);
    }

    private function normalise(array $values): array
    {
        foreach (['label', 'recipient_name', 'phone', 'address_line', 'area', 'city', 'region', 'delivery_instructions'] as $field) {
            if (array_key_exists($field, $values)) {
                $values[$field] = is_string($values[$field]) ? trim($values[$field]) : $values[$field];
                if ($values[$field] === '') {
                    $values[$field] = null;
                }
            }
        }
        unset($values['is_default'], $values['is_active']);

        return $values;
    }

    private function addressData(CustomerAddress $address): array
    {
        return [
            'id' => $address->id,
            'label' => $address->label,
            'recipient_name' => $address->recipient_name,
            'phone' => $address->phone,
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
}
