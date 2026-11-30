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
use App\Models\SchoolDeliveryLocation;
use App\Models\SchoolDietaryRequirement;
use App\Models\SchoolMealGroup;
use App\Models\SchoolProfile;
use App\Models\SchoolStudent;
use App\Models\SchoolStudentDietaryRequirement;
use App\Models\User;
use App\Models\WeeklyMenu;
use App\Services\WeeklyMenuService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Phase 14 fixtures. Everything is built through the real services/models so a
 * test exercises the same records production does.
 */
trait CreatesSchoolFixtures
{
    protected function schoolStaff(array $permissionSlugs): User
    {
        $role = Role::create(['name' => 'School Role '.Str::random(6), 'slug' => 'school-role-'.Str::random(8)]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissionSlugs)->pluck('id'));
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    protected function schoolCustomer(string $phone, array $overrides = []): Customer
    {
        $customer = Customer::create(array_merge([
            'name' => 'School User '.$phone,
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

    protected function schoolAccount(Customer $owner, string $name, array $overrides = []): Organisation
    {
        $school = Organisation::create(array_merge([
            'reference' => 'SCH-'.strtoupper(Str::random(10)),
            'owner_customer_id' => $owner->id,
            'name' => $name,
            'type' => Organisation::TYPE_SCHOOL,
            'status' => Organisation::STATUS_ACTIVE,
            'requires_order_approval' => false,
        ], $overrides));

        SchoolProfile::create([
            'organisation_id' => $school->id,
            'student_population' => 240,
            'packaging_instructions' => 'Label every meal with the class and the child label.',
        ]);

        $school->memberships()->create([
            'customer_id' => $owner->id,
            'role' => OrganisationMembership::ROLE_OWNER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
            'approved_at' => now(),
        ]);

        return $school;
    }

    protected function addSchoolMember(Organisation $school, Customer $customer, string $role): OrganisationMembership
    {
        return $school->memberships()->create([
            'customer_id' => $customer->id,
            'role' => $role,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
            'approved_at' => now(),
        ]);
    }

    protected function schoolDeliveryLocation(Organisation $school, DeliveryZone $zone, string $label = 'Junior Block'): SchoolDeliveryLocation
    {
        return SchoolDeliveryLocation::create([
            'organisation_id' => $school->id,
            'label' => $label,
            'contact_name' => 'School office',
            'contact_phone' => '0302000111',
            'address_line' => '12 School Road',
            'area' => 'Cantonments',
            'city' => 'Accra',
            'delivery_zone_id' => $zone->id,
            'is_default' => true,
            'is_active' => true,
        ]);
    }

    protected function schoolZone(string $fee = '25.00'): DeliveryZone
    {
        return DeliveryZone::create(['name' => 'School Zone '.Str::random(4), 'delivery_fee' => $fee, 'is_active' => true]);
    }

    protected function schoolMenuItem(string $name, string $price): MenuItem
    {
        $category = MenuCategory::firstOrCreate(
            ['slug' => 'school-main'],
            ['name' => 'School Main', 'description' => 'School dishes', 'sort_order' => 1, 'is_active' => true]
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

    /**
     * Publish a school weekly menu through the real service.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function publishedSchoolMenu(User $staff, array $items, array $overrides = []): WeeklyMenu
    {
        $monday = $this->nextMonday();

        $menu = app(WeeklyMenuService::class)->create($staff, array_merge([
            'title' => 'School week of '.$monday->toDateString(),
            'programme' => WeeklyMenu::PROGRAMME_SCHOOL,
            'week_start' => $monday->toDateString(),
            'week_end' => $monday->copy()->addDays(4)->toDateString(),
            'service_dates' => [
                $monday->toDateString(),
                $monday->copy()->addDay()->toDateString(),
                $monday->copy()->addDays(2)->toDateString(),
                $monday->copy()->addDays(3)->toDateString(),
                $monday->copy()->addDays(4)->toDateString(),
            ],
            'visibility' => WeeklyMenu::VISIBILITY_ALL,
            'items' => $items,
        ], $overrides), request());

        return app(WeeklyMenuService::class)->publish($staff, $menu, request());
    }

    protected function schoolGroup(Organisation $school, string $label = 'Primary 3', array $overrides = []): SchoolMealGroup
    {
        return SchoolMealGroup::create(array_merge([
            'organisation_id' => $school->id,
            'label' => $label,
            'grade_level' => '3',
            'headcount' => 30,
            'is_active' => true,
        ], $overrides));
    }

    protected function schoolStudent(Organisation $school, SchoolMealGroup $group, string $label = 'A.M.', array $overrides = []): SchoolStudent
    {
        return SchoolStudent::create(array_merge([
            'organisation_id' => $school->id,
            'meal_group_id' => $group->id,
            'school_reference' => 'REF-'.strtoupper(Str::random(6)),
            'display_label' => $label,
            'is_active' => true,
        ], $overrides));
    }

    protected function studentAllergy(Organisation $school, SchoolStudent $student, string $allergen = 'peanuts', array $overrides = []): SchoolStudentDietaryRequirement
    {
        return SchoolStudentDietaryRequirement::create(array_merge([
            'organisation_id' => $school->id,
            'student_id' => $student->id,
            'restriction_type' => SchoolStudentDietaryRequirement::TYPE_ALLERGY,
            'allergen' => $allergen,
            'ingredients_to_avoid' => 'Peanut butter, satay sauce',
            'preparation_instructions' => 'Prepare on a separate board.',
            'packaging_instructions' => 'Seal in a labelled box.',
            'cross_contact_instructions' => 'Wash hands and utensils first.',
            'severity' => SchoolStudentDietaryRequirement::SEVERITY_SAFETY_CRITICAL,
            'is_active' => true,
        ], $overrides));
    }

    protected function schoolRequirement(Organisation $school, string $type, string $description, array $overrides = []): SchoolDietaryRequirement
    {
        return SchoolDietaryRequirement::create(array_merge([
            'organisation_id' => $school->id,
            'requirement_type' => $type,
            'description' => $description,
            'is_active' => true,
        ], $overrides));
    }

    /** Next Monday so the service week is always in the future. */
    protected function nextMonday(): Carbon
    {
        return now()->startOfWeek()->addWeek();
    }
}
