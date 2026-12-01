<?php

namespace Tests\Feature\Concerns;

use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\PaymentTransactionService;
use Illuminate\Support\Str;

/**
 * Phase 20 fixtures: a staff account with exactly the permissions a test needs,
 * a customer account and an order with a verified receipt.
 */
trait CreatesCrmFixtures
{
    protected function superAdmin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());

        return $user;
    }

    protected function staffWith(array $permissionSlugs): User
    {
        $role = Role::create([
            'name' => 'CRM Role '.Str::random(6),
            'slug' => 'crm-role-'.Str::random(8),
        ]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissionSlugs)->pluck('id'));

        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    protected function customer(string $phone, bool $verified = true, array $overrides = []): Customer
    {
        $customer = Customer::create(array_merge([
            'name' => 'Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ], $overrides));

        if ($verified) {
            $customer->forceFill(['email_verified_at' => now(), 'phone_verified_at' => now()])->save();
        }

        // Mirrors the production paths (registration and administrative
        // creation), which record `individual` explicitly (C1).
        app(\App\Services\Crm\CustomerCategoryService::class)->assignIndividualOnCreation($customer);

        return $customer->refresh();
    }

    protected function orderFor(?Customer $customer, array $overrides = []): Order
    {
        static $sequence = 0;
        $sequence++;

        return Order::create(array_merge([
            'order_number' => 'SD-20261202-CRM'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'order_type' => Order::TYPE_PICKUP,
            'customer_id' => $customer?->id,
            'customer_name' => $customer?->name ?? 'Test Guest',
            'customer_phone' => $customer?->phone ?? '0244000999',
            'customer_email' => $customer?->email ?? 'guest@example.test',
            'status' => Order::STATUS_CONFIRMED,
            'subtotal' => '20.00',
            'delivery_fee' => '0.00',
            'total' => '20.00',
            'grand_total' => '20.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ], $overrides));
    }

    /** Record a verified cash receipt through the real payment service. */
    protected function paidReceipt(Order $order, ?User $actor = null): PaymentTransaction
    {
        return app(PaymentTransactionService::class)->confirmCash($order, $actor ?? $this->superAdmin());
    }
}
