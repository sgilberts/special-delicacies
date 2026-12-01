<?php
namespace App\Http\Requests\Admin;
use Illuminate\Foundation\Http\FormRequest;
class UpdateRestaurantTableRequest extends FormRequest {
    public function authorize(): bool { return true; }
    public function rules(): array {
        $id = $this->route('id');
        return [
            'table_number' => ['sometimes', 'string', 'max:20', "unique:restaurant_tables,table_number,{$id}"],
            'display_name' => ['nullable', 'string', 'max:120'],
            'capacity' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'seating_area_id' => ['nullable', 'integer', 'exists:seating_areas,id'],
            'is_active' => ['sometimes', 'boolean'],
            'booking_eligible' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ];
    }
}
