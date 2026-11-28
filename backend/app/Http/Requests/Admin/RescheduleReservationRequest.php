<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Stage 5.4 — move a reservation onto a new period, venue or set of tables.
 *
 * Every field is optional so staff can move only the time, only the tables, or
 * the whole booking. At least one must be present, otherwise the request would
 * be a silent no-op.
 */
class RescheduleReservationRequest extends FormRequest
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
            'venue_id' => ['sometimes', 'integer', 'exists:venues,id'],
            'reservation_date' => ['sometimes', 'date_format:Y-m-d'],
            'start_time' => ['sometimes', 'date_format:H:i'],
            'end_time' => ['sometimes', 'date_format:H:i'],
            'guest_count' => ['sometimes', 'integer', 'min:1', 'max:65535'],
            'table_ids' => ['sometimes', 'array', 'min:1'],
            'table_ids.*' => ['integer', 'distinct', 'exists:restaurant_tables,id'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'venue_id.exists' => 'The selected venue does not exist.',
            'table_ids.*.exists' => 'One of the selected tables does not exist.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $fields = ['venue_id', 'reservation_date', 'start_time', 'end_time', 'guest_count', 'table_ids'];

            if (array_intersect($fields, array_keys($this->all())) === []) {
                $validator->errors()->add(
                    'reservation_date',
                    'Change the date, time, venue, party size or tables to reschedule this reservation.'
                );
            }
        });
    }
}
