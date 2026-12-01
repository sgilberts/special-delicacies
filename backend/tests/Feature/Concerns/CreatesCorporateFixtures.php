<?php

namespace Tests\Feature\Concerns;

use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\WeeklyMenu;
use App\Services\WeeklyMenuService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

trait CreatesCorporateFixtures
{
    protected function corporateStaff(array $permissionSlugs): User
    {
        $role = Role::create(['name' => 'Corporate Role '.Str::random(6), 'slug' => 'corporate-role-'.Str::random(8)]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissionSlugs)->pluck('id'));
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    protected function corporateCustomer(string $phone, array $overrides = []): Customer
    {
        $customer = Customer::create(array_merge([
            'name' => 'Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ], $overrides));

        return tap($customer, fn (Customer $model) => $model->forceFill([
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
        ])->save());
    }

    protected function corporateOrganisation(Customer $owner, string $name, string $role = OrganisationMembership::ROLE_OWNER, array $overrides = []): Organisation
    {
        $organisation = Organisation::create(array_merge([
            'reference' => 'ORG-'.strtoupper(Str::random(10)),
            'owner_customer_id' => $owner->id,
            'name' => $name,
            'status' => Organisation::STATUS_ACTIVE,
        ], $overrides));

        $organisation->memberships()->create([
            'customer_id' => $owner->id,
            'role' => $role,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
            'approved_at' => now(),
        ]);

        return $organisation;
    }

    protected function addMember(Organisation $organisation, Customer $customer, string $role): OrganisationMembership
    {
        return $organisation->memberships()->create([
            'customer_id' => $customer->id,
            'role' => $role,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
            'approved_at' => now(),
        ]);
    }

    protected function corporateMenuItem(string $name, string $price): MenuItem
    {
        $category = MenuCategory::firstOrCreate(
            ['slug' => 'corporate-main'],
            ['name' => 'Corporate Main', 'description' => 'Weekly corporate dishes', 'sort_order' => 1, 'is_active' => true]
        );

        return MenuItem::create([
            'category_id' => $category->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'description' => 'Freshly prepared',
            'price' => $price,
            'is_available' => true,
            'sort_order' => 1,
        ]);
    }

    protected function corporateZone(string $fee = '20.00'): DeliveryZone
    {
        return DeliveryZone::create(['name' => 'Corporate Zone '.Str::random(4), 'delivery_fee' => $fee, 'is_active' => true]);
    }

    /** Next Monday so the service week is always in the future. */
    protected function nextMonday(): Carbon
    {
        return now()->startOfWeek()->addWeek();
    }

    /**
     * Publish a weekly menu through the real service.
     *
     * @param  array<int, array{menu_item_id: int, unit_price: string, available_days: array<int, int>}>  $items
     */
    protected function publishedMenu(User $staff, array $items, array $overrides = []): WeeklyMenu
    {
        $monday = $this->nextMonday();

        $menu = app(WeeklyMenuService::class)->create($staff, array_merge([
            'title' => 'Week of '.$monday->toDateString(),
            'week_start' => $monday->toDateString(),
            'week_end' => $monday->copy()->addDays(6)->toDateString(),
            'visibility' => WeeklyMenu::VISIBILITY_ALL,
            'items' => $items,
        ], $overrides), request());

        return app(WeeklyMenuService::class)->publish($staff, $menu, request());
    }
}
