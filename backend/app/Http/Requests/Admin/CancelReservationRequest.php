<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Stage 5.4 — cancel a reservation with a recorded reason.
 *
 * Cancellation never refunds, credits or reverses anything: this stage has no
 * financial behaviour. The reason is stored on the status history row.
 */
class CancelReservationRequest extends FormRequest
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
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
