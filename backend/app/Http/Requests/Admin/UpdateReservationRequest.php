<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Stage 5.4 — modify the details of an existing reservation.
 *
 * The period, venue and table allocation are deliberately absent: those move
 * only through the protected reschedule operation, which re-runs the
 * availability engine and the allocation guard.
 */
class UpdateReservationRequest extends FormRequest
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
            'customer_id' => ['sometimes', 'integer', 'exists:customers,id'],
            'organisation_id' => ['sometimes', 'nullable', 'integer', 'exists:organisations,id'],
            'guest_count' => ['sometimes', 'integer', 'min:1', 'max:65535'],
            'special_instructions' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'internal_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'customer_id.exists' => 'The selected customer does not exist.',
        ];
    }
}
