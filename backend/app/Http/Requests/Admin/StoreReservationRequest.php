<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Stage 5.4 — create a reservation for an existing customer.
 *
 * Authorisation is the route's permission middleware; this class only shapes
 * and validates the payload. `table_ids` are the tables staff selected from the
 * advisory availability result — the lifecycle service re-proves them under
 * lock before writing anything.
 */
class StoreReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'organisation_id' => ['nullable', 'integer', 'exists:organisations,id'],
            'venue_id' => ['required', 'integer', 'exists:venues,id'],
            'reservation_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'guest_count' => ['required', 'integer', 'min:1', 'max:65535'],
            'table_ids' => ['required', 'array', 'min:1'],
            'table_ids.*' => ['integer', 'distinct', 'exists:restaurant_tables,id'],
            'special_instructions' => ['nullable', 'string', 'max:2000'],
            'internal_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'customer_id.exists' => 'The selected customer does not exist.',
            'venue_id.exists' => 'The selected venue does not exist.',
            'end_time.after' => 'The end time must be after the start time.',
            'table_ids.required' => 'Choose at least one table for this reservation.',
            'table_ids.*.exists' => 'One of the selected tables does not exist.',
        ];
    }
}
