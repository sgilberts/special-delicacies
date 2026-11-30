<?php

namespace Tests\Feature\Concerns;

use App\Models\Customer;
use App\Models\Permission;
use App\Models\ReservationCategory;
use App\Models\RestaurantSetting;
use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\SeatingArea;
use App\Models\User;
use App\Services\ReservationSettings;
use Illuminate\Support\Str;

trait CreatesReservationFixtures
{
    protected function staffWith(array $permissionSlugs): User
    {
        $role = Role::create(['name' => 'Reservation Role '.Str::random(6), 'slug' => 'reservation-role-'.Str::random(8)]);
        $permissionIds = collect($permissionSlugs)->map(fn (string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => Str::headline($slug), 'description' => $slug],
        )->id);
        $role->permissions()->sync($permissionIds);
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    protected function reservationCustomer(string $phone, array $overrides = []): Customer
    {
        return Customer::create(array_merge([
            'name' => 'Reservation Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ], $overrides));
    }

    protected function reservationCategory(string $code, array $overrides = []): ReservationCategory
    {
        return ReservationCategory::create(array_merge([
            'code' => $code,
            'name' => Str::headline($code),
            'pricing_mode' => ReservationCategory::PRICING_QUOTE,
            'deposit_percentage' => '0.00',
            'requires_approval' => $code === ReservationCategory::CODE_WHOLE_VENUE,
            'is_active' => true,
        ], $overrides));
    }

    protected function seatingArea(string $name, int $capacity = 20, array $overrides = []): SeatingArea
    {
        return SeatingArea::create(array_merge([
            'name' => $name,
            'capacity' => $capacity,
            'is_bookable' => true,
            'is_active' => true,
        ], $overrides));
    }

    protected function bookableTable(string $number, int $capacity, ?SeatingArea $area = null, array $overrides = []): RestaurantTable
    {
        return RestaurantTable::create(array_merge([
            'table_number' => $number,
            'display_name' => 'Table '.$number,
            'capacity' => $capacity,
            'seating_area_id' => $area?->id,
            'is_active' => true,
            'booking_eligible' => true,
        ], $overrides));
    }

    protected function reservationPolicy(array $values): void
    {
        foreach ($values as $key => $value) {
            RestaurantSetting::setValue($key, (string) $value, ReservationSettings::GROUP);
        }
    }

    /** @return array<string, mixed> */
    protected function reservationPayload(array $overrides = []): array
    {
        return array_merge([
            'reservation_category' => ReservationCategory::CODE_TABLE,
            'date' => now()->addDays(3)->toDateString(),
            'start_time' => '18:00',
            'end_time' => '20:00',
            'party_size' => 4,
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0204000300',
            'contact_email' => 'ama@example.test',
            'special_requests' => 'Window seat if possible.',
        ], $overrides);
    }
}
