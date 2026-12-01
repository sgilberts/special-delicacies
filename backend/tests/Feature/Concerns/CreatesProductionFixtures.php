<?php

namespace Tests\Feature\Concerns;

use App\Models\CateringOrderDetail;
use App\Models\CateringRequest;
use App\Models\CateringRequestItem;
use App\Models\CorporateMealOrder;
use App\Models\CorporateMealOrderDay;
use App\Models\CorporateMealOrderItem;
use App\Models\Customer;
use App\Models\Organisation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolMealGroup;
use App\Models\SchoolMealOrder;
use App\Models\SchoolMealOrderDay;
use App\Models\SchoolMealOrderItem;
use App\Models\SchoolMealOrderItemDietaryInstruction;
use App\Models\SchoolStudent;
use App\Models\User;
use App\Models\WeeklyMenu;
use App\Services\OrderService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Phase 17 test fixtures: one accepted source order of each type plus the staff
 * accounts the production permissions are granted to.
 */
trait CreatesProductionFixtures
{
    protected function productionStaff(array $permissionSlugs, ?string $roleName = null): User
    {
        $role = Role::create([
            'name' => $roleName ?? 'Production Role '.Str::random(6),
            'slug' => 'production-role-'.Str::random(8),
        ]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissionSlugs)->pluck('id'));

        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    protected function productionCustomer(string $phone): Customer
    {
        return tap(Customer::create([
            'name' => 'Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]), fn (Customer $model) => $model->forceFill([
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
        ])->save());
    }

    protected function productionOrganisation(Customer $owner, string $name, string $type = Organisation::TYPE_CORPORATE): Organisation
    {
        return Organisation::create([
            'reference' => 'ORG-'.strtoupper(Str::random(8)),
            'owner_customer_id' => $owner->id,
            'name' => $name,
            'type' => $type,
            'status' => Organisation::STATUS_ACTIVE,
        ]);
    }

    protected function productionMenu(string $programme = WeeklyMenu::PROGRAMME_CORPORATE): WeeklyMenu
    {
        return WeeklyMenu::create([
            'reference' => 'WM-'.strtoupper(Str::random(8)),
            'title' => 'Production menu',
            'programme' => $programme,
            'week_start' => Carbon::today()->startOfWeek()->toDateString(),
            'week_end' => Carbon::today()->startOfWeek()->addDays(4)->toDateString(),
            'status' => WeeklyMenu::STATUS_PUBLISHED,
            'visibility' => WeeklyMenu::VISIBILITY_ALL,
            'published_at' => now(),
        ]);
    }

    /** @param  array<int, array<string, mixed>>  $items */
    protected function productionOrder(array $overrides = [], ?array $items = null): Order
    {
        $customer = $overrides['_customer'] ?? $this->productionCustomer('020'.random_int(1000000, 9999999));

        $order = Order::create(array_merge([
            'order_number' => OrderService::generateOrderNumber(),
            'customer_id' => $customer->id,
            'order_type' => Order::TYPE_DELIVERY,
            'customer_name' => 'Ama Mensah',
            'customer_phone' => '0244000111',
            'delivery_address' => '12 Liberation Road, Accra',
            'status' => Order::STATUS_CONFIRMED,
            'subtotal' => '120.00',
            'delivery_fee' => '20.00',
            'total' => '140.00',
            'grand_total' => '140.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ], collect($overrides)->except('_customer')->all()));

        foreach ($items ?? [['item_name' => 'Jollof Rice', 'quantity' => 2]] as $item) {
            OrderItem::create([
                'order_id' => $order->id,
                'item_name' => $item['item_name'],
                'unit_price' => $item['unit_price'] ?? '60.00',
                'quantity' => $item['quantity'] ?? 1,
                'line_total' => $item['line_total'] ?? '60.00',
                'special_instructions' => $item['special_instructions'] ?? null,
            ]);
        }

        return $order->fresh(['items']);
    }

    protected function productionCateringRequest(array $overrides = []): CateringRequest
    {
        $customer = $this->productionCustomer('020'.random_int(1000000, 9999999));
        $order = $this->productionOrder(['_customer' => $customer, 'status' => Order::STATUS_CONFIRMED]);

        $request = CateringRequest::create(array_merge([
            'reference' => 'CAT-'.strtoupper(Str::random(8)),
            'request_type' => CateringRequest::TYPE_EVENT,
            'status' => CateringRequest::STATUS_CONFIRMED,
            'customer_id' => $customer->id,
            'event_name' => 'Wedding reception',
            'event_type' => 'wedding',
            'event_date' => Carbon::today()->addDays(3)->toDateString(),
            'service_time' => '18:30',
            'guest_count' => 60,
            'venue_name' => 'Achimota Gardens',
            'venue_address' => 'Achimota, Accra',
            'fulfilment_method' => CateringRequest::FULFILMENT_DELIVERY,
            'contact_name' => 'Kojo Owusu',
            'contact_phone' => '0244000222',
            'contact_email' => 'kojo@example.test',
            'order_id' => $order->id,
            'confirmed_at' => now(),
        ], $overrides));

        CateringRequestItem::create([
            'catering_request_id' => $request->id,
            'description' => 'Grilled tilapia platter',
            'unit_price' => '80.00',
            'quantity' => 30,
            'special_instructions' => 'Serve hot',
            'position' => 1,
        ]);

        CateringOrderDetail::create([
            'catering_request_id' => $request->id,
            'order_id' => $order->id,
            'stage' => CateringOrderDetail::STAGE_SCHEDULED,
        ]);

        $order->forceFill(['catering_request_id' => $request->id])->save();

        return $request->fresh(['items', 'detail', 'order']);
    }

    protected function productionCorporateOrder(array $overrides = [], int $dayCount = 1): CorporateMealOrder
    {
        $owner = $this->productionCustomer('020'.random_int(1000000, 9999999));
        $organisation = $this->productionOrganisation($owner, 'Acme Ghana Ltd');
        $menu = $this->productionMenu();
        $order = $this->productionOrder([
            '_customer' => $owner,
            'organisation_id' => $organisation->id,
            'status' => Order::STATUS_CONFIRMED,
        ]);

        $corporate = CorporateMealOrder::create(array_merge([
            'reference' => 'COR-'.strtoupper(Str::random(8)),
            'organisation_id' => $organisation->id,
            'weekly_menu_id' => $menu->id,
            'submitted_by_customer_id' => $owner->id,
            'status' => CorporateMealOrder::STATUS_APPROVED,
            'fulfilment_method' => CorporateMealOrder::FULFILMENT_DELIVERY,
            'contact_name' => 'Yaa Asantewaa',
            'contact_phone' => '0244000333',
            'subtotal' => '200.00',
            'delivery_fee' => '20.00',
            'total' => '220.00',
            'order_id' => $order->id,
            'approved_at' => now(),
        ], $overrides));

        for ($i = 0; $i < $dayCount; $i++) {
            $day = CorporateMealOrderDay::create([
                'corporate_meal_order_id' => $corporate->id,
                'service_date' => Carbon::today()->addDays($i + 1)->toDateString(),
                'fulfilment_method' => CorporateMealOrder::FULFILMENT_DELIVERY,
                'delivery_address' => 'Acme Ghana Ltd, Airport City',
                'delivery_fee' => '20.00',
                'position' => $i + 1,
                'occurrence_key' => CorporateMealOrderDay::occurrenceKey(
                    Carbon::today()->addDays($i + 1)->toDateString(),
                    CorporateMealOrder::FULFILMENT_DELIVERY,
                    null,
                    'Acme Ghana Ltd, Airport City',
                ),
            ]);

            CorporateMealOrderItem::create([
                'corporate_meal_order_day_id' => $day->id,
                'item_name' => 'Waakye Special',
                'unit_price' => '40.00',
                'quantity' => 5,
                'line_total' => '200.00',
                'recipient_name' => 'Desk '.($i + 1),
                'position' => 1,
            ]);
        }

        $order->forceFill(['corporate_meal_order_id' => $corporate->id])->save();

        return $corporate->fresh(['days.items', 'organisation', 'order']);
    }

    protected function productionSchoolOrder(array $overrides = [], bool $withCriticalAllergy = true): SchoolMealOrder
    {
        $owner = $this->productionCustomer('020'.random_int(1000000, 9999999));
        $school = $this->productionOrganisation($owner, 'Ridge School', Organisation::TYPE_SCHOOL);
        $menu = $this->productionMenu(WeeklyMenu::PROGRAMME_SCHOOL);
        $order = $this->productionOrder([
            '_customer' => $owner,
            'organisation_id' => $school->id,
            'order_type' => Order::TYPE_DELIVERY,
            'status' => Order::STATUS_CONFIRMED,
        ]);

        $group = SchoolMealGroup::create([
            'organisation_id' => $school->id,
            'label' => 'Primary 3',
            'grade_level' => '3',
            'headcount' => 12,
            'is_active' => true,
        ]);

        $student = SchoolStudent::create([
            'organisation_id' => $school->id,
            'meal_group_id' => $group->id,
            'school_reference' => 'STU-001',
            'display_label' => 'A.M.',
            'grade_level' => '3',
            'is_active' => true,
        ]);

        $schoolOrder = SchoolMealOrder::create(array_merge([
            'reference' => 'SCH-'.strtoupper(Str::random(8)),
            'organisation_id' => $school->id,
            'weekly_menu_id' => $menu->id,
            'submitted_by_customer_id' => $owner->id,
            'status' => SchoolMealOrder::STATUS_APPROVED,
            'contact_name' => 'School Coordinator',
            'contact_phone' => '0244000444',
            'subtotal' => '300.00',
            'delivery_fee' => '25.00',
            'total' => '325.00',
            'order_id' => $order->id,
            'approved_at' => now(),
        ], $overrides));

        $day = SchoolMealOrderDay::create([
            'school_meal_order_id' => $schoolOrder->id,
            'service_date' => Carbon::today()->addDays(1)->toDateString(),
            'fulfilment_method' => SchoolMealOrder::FULFILMENT_DELIVERY,
            'delivery_address' => 'Ridge School, Junior Block',
            'delivery_fee' => '25.00',
            'delivery_instructions' => 'Hand to the school coordinator',
            'position' => 1,
            'occurrence_key' => SchoolMealOrderDay::occurrenceKey(
                Carbon::today()->addDays(1)->toDateString(),
                SchoolMealOrder::FULFILMENT_DELIVERY,
                null,
                null,
                'Ridge School, Junior Block',
            ),
        ]);

        $item = SchoolMealOrderItem::create([
            'school_meal_order_day_id' => $day->id,
            'item_name' => 'Jollof Rice with Chicken',
            'meal_type' => 'lunch',
            'unit_price' => '25.00',
            'quantity' => 12,
            'line_total' => '300.00',
            'dietary_profile' => SchoolMealOrderItem::DIETARY_STANDARD,
            'meal_group_id' => $group->id,
            'position' => 1,
        ]);

        if ($withCriticalAllergy) {
            SchoolMealOrderItemDietaryInstruction::create([
                'school_meal_order_item_id' => $item->id,
                'source_type' => SchoolMealOrderItemDietaryInstruction::SOURCE_STUDENT,
                'source_id' => $student->id,
                'student_id' => $student->id,
                'subject_label' => 'A.M.',
                'restriction_type' => 'allergy',
                'allergen' => 'peanuts',
                'severity' => SchoolMealOrderItemDietaryInstruction::SEVERITY_SAFETY_CRITICAL,
                'ingredients_to_avoid' => 'peanuts, groundnut oil',
                'preparation_instructions' => 'Use a separate pan',
                'packaging_instructions' => 'Seal and label separately',
                'cross_contact_instructions' => 'Clean the surface before packing',
            ]);
        }

        $order->forceFill(['school_meal_order_id' => $schoolOrder->id])->save();

        return $schoolOrder->fresh(['days.items.dietaryInstructions', 'organisation', 'order']);
    }
}
