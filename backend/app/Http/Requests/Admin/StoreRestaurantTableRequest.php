<?php
namespace App\Http\Requests\Admin;
use Illuminate\Foundation\Http\FormRequest;
class StoreRestaurantTableRequest extends FormRequest {
    public function authorize(): bool { return true; }
    public function rules(): array {
        return [
            'table_number' => ['required', 'string', 'max:20', 'unique:restaurant_tables,table_number'],
            'display_name' => ['nullable', 'string', 'max:120'],
            'capacity' => ['required', 'integer', 'min:1', 'max:50'],
            'seating_area_id' => ['nullable', 'integer', 'exists:seating_areas,id'],
            'is_active' => ['boolean'],
            'booking_eligible' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ];
    }
    public function messages(): array {
        return [
            'table_number.unique' => 'A table with this number already exists.',
            'capacity.min' => 'Capacity must be at least 1 seat.',
            'capacity.max' => 'Capacity cannot exceed 50 seats.',
            'seating_area_id.exists' => 'The selected seating area does not exist.',
        ];
    }
}
