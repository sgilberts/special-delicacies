<?php

namespace Tests\Feature\Concerns;

use App\Models\CateringRequest;
use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\CateringQuotationService;
use App\Services\CateringRequestService;
use Illuminate\Support\Str;

trait CreatesCateringFixtures
{
    protected function staffWith(array $permissionSlugs): User
    {
        $role = Role::create(['name' => 'Catering Role '.Str::random(6), 'slug' => 'catering-role-'.Str::random(8)]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissionSlugs)->pluck('id'));
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    protected function cateringCustomer(string $phone, array $overrides = []): Customer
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

    protected function organisationFor(Customer $owner, string $name, string $role = OrganisationMembership::ROLE_OWNER): Organisation
    {
        $organisation = Organisation::create([
            'reference' => 'ORG-'.strtoupper(Str::random(10)),
            'owner_customer_id' => $owner->id,
            'name' => $name,
            'status' => Organisation::STATUS_ACTIVE,
        ]);
        $organisation->memberships()->create([
            'customer_id' => $owner->id,
            'role' => $role,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
            'approved_at' => now(),
        ]);

        return $organisation;
    }

    protected function menuItem(string $name = 'Jollof Rice', string $price = '120.00', bool $available = true): MenuItem
    {
        $category = MenuCategory::firstOrCreate(
            ['slug' => 'catering-main'],
            ['name' => 'Catering Main', 'description' => 'Catering dishes', 'sort_order' => 1, 'is_active' => true]
        );

        return MenuItem::create([
            'category_id' => $category->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
            'description' => 'Freshly prepared',
            'price' => $price,
            'is_available' => $available,
            'sort_order' => 1,
        ]);
    }

    protected function zone(string $name = 'Airport Residential', string $fee = '50.00'): DeliveryZone
    {
        return DeliveryZone::create(['name' => $name, 'delivery_fee' => $fee, 'is_active' => true]);
    }

    protected function payload(array $overrides = []): array
    {
        $item = $overrides['_item'] ?? $this->menuItem();
        unset($overrides['_item']);

        return array_merge([
            'request_type' => CateringRequest::TYPE_EVENT,
            'event_name' => 'Adjoa and Kwame Wedding',
            'event_type' => 'wedding',
            'event_date' => today()->addDays(21)->toDateString(),
            'service_time' => '18:00',
            'guest_count' => 100,
            'venue_name' => 'Royal Palm Hall',
            'venue_address' => '12 Liberation Road',
            'area' => 'Airport Residential',
            'fulfilment_method' => CateringRequest::FULFILMENT_COLLECTION,
            'contact_name' => 'Adjoa Mensah',
            'contact_phone' => '0244000111',
            'contact_email' => 'adjoa@example.test',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 10]],
        ], $overrides);
    }

    protected function submitRequest(?Customer $customer, array $overrides = []): CateringRequest
    {
        return app(CateringRequestService::class)
            ->create($this->payload($overrides), $customer, request())['request'];
    }

    /**
     * Drive a request to an issued quotation.
     */
    protected function quotedRequest(Customer $customer, User $staff, array $overrides = [], array $quotationInput = []): CateringRequest
    {
        $catering = $this->submitRequest($customer, $overrides);
        app(CateringRequestService::class)->transition($staff, $catering, 'review', [], request());
        app(CateringQuotationService::class)->prepare($staff, $catering->fresh(), $quotationInput, request());
        app(CateringQuotationService::class)->issue($staff, $catering->fresh(), request());

        return $catering->fresh(['quotation', 'items']);
    }

    /** Drive a request to an issued invoice awaiting payment. */
    protected function approvedRequest(Customer $customer, User $staff, array $overrides = [], array $quotationInput = []): CateringRequest
    {
        $catering = $this->quotedRequest($customer, $staff, $overrides, $quotationInput);
        app(CateringQuotationService::class)->respond($customer, $catering, 'accept', null, request());
        app(CateringQuotationService::class)->issueInvoice($staff, $catering->fresh(), request());

        return $catering->fresh(['quotation', 'invoice.paymentSchedules']);
    }

    protected function invoicePayment(Customer $customer, string $amount, string $reference, string $status = 'succeeded'): PaymentTransaction
    {
        return PaymentTransaction::create([
            'order_id' => null,
            'customer_id' => $customer->id,
            'organisation_id' => null,
            'payment_purpose' => 'invoice',
            'transaction_reference' => $reference,
            'provider' => 'cash',
            'payment_method' => 'cash',
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => $status,
            'verified_at' => $status === 'succeeded' ? now() : null,
            'received_at' => $status === 'succeeded' ? now() : null,
            'reporting_date' => now()->toDateString(),
        ]);
    }
}
