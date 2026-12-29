<?php

namespace Tests\Feature;

use App\Events\CustomerAccountUpdated;
use App\Events\ProfileRecordUpdated;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/** A saved profile is what authorised staff read next, and only allowed fields change. */
class ProfileSynchronisationTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    public function test_a_customer_update_appears_in_every_staff_customer_view(): void
    {
        $customer = $this->reservationCustomer('0205000501');
        Sanctum::actingAs($customer);
        $saved = $this->patchJson('/api/v1/customer/profile', ['name' => 'Ama Updated', 'email' => 'AMA.Updated@example.test', 'phone' => '0205000599'])
            ->assertOk()->json('data');
        $this->assertSame(['Ama Updated', 'ama.updated@example.test', '0205000599'], [$saved['name'], $saved['email'], $saved['phone']]);
        $this->getJson('/api/v1/customer/profile')->assertJsonPath('data.name', 'Ama Updated');

        Sanctum::actingAs($this->staffWith(['customers.view', 'crm.view', 'crm.customers.view']));
        $this->getJson('/api/v1/admin/customers')->assertOk()
            ->assertJsonPath('data.0.id', $customer->id)
            ->assertJsonPath('data.0.name', 'Ama Updated')
            ->assertJsonPath('data.0.email', 'ama.updated@example.test')
            ->assertJsonPath('data.0.phone', '0205000599');
        $this->getJson('/api/v1/admin/customers/'.$customer->id)->assertJsonPath('data.customer.name', 'Ama Updated');
    }

    public function test_a_staff_update_appears_in_the_staff_directory(): void
    {
        $member = $this->staffWith(['orders.view']);
        Sanctum::actingAs($member);
        $this->postJson('/api/v1/auth/profile', ['name' => 'Kofi Updated', 'phone' => '0205000777'])
            ->assertOk()->assertJsonPath('data.name', 'Kofi Updated');
        $this->getJson('/api/v1/auth/me')->assertJsonPath('data.name', 'Kofi Updated');

        Sanctum::actingAs($this->staffWith(['staff.view']));
        $this->getJson('/api/v1/admin/staff/'.$member->id)->assertOk()
            ->assertJsonPath('data.name', 'Kofi Updated')->assertJsonPath('data.phone', '0205000777');
    }

    public function test_protected_fields_are_ignored_by_both_profile_endpoints(): void
    {
        $customer = $this->reservationCustomer('0205000502');
        Sanctum::actingAs($customer);
        $this->patchJson('/api/v1/customer/profile', [
            'name' => 'Still Me', 'is_active' => false, 'archived_at' => now()->toIso8601String(),
            'email_verified_at' => now()->toIso8601String(), 'phone_verified_at' => now()->toIso8601String(), 'loyalty_points' => 9999,
        ])->assertOk();
        $customer->refresh();
        $this->assertTrue((bool) $customer->is_active);
        $this->assertNull($customer->archived_at);
        $this->assertNull($customer->phone_verified_at);

        $member = $this->staffWith(['orders.view']);
        $superAdmin = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin']);
        Sanctum::actingAs($member);
        $this->postJson('/api/v1/auth/profile', [
            'name' => 'Still Staff', 'role' => 'super-admin', 'roles' => [$superAdmin->id], 'is_active' => false, 'permissions' => ['staff.manage'],
        ])->assertOk();
        $this->assertFalse($member->fresh()->hasRole('super-admin'));
        $this->assertFalse($member->fresh()->hasPermission('staff.manage'));
        $this->assertTrue((bool) $member->fresh()->is_active);
    }

    public function test_removing_or_changing_a_staff_contact_clears_its_verification(): void
    {
        $member = $this->staffWith(['orders.view']);
        $member->forceFill(['phone' => '0205000888', 'phone_verified_at' => now()])->save();
        Sanctum::actingAs($member);
        $this->postJson('/api/v1/auth/profile', ['phone' => ''])->assertOk();
        $this->assertSame([null, null], [$member->fresh()->phone, $member->fresh()->phone_verified_at]);

        $member->forceFill(['phone' => '0205000888', 'phone_verified_at' => now(), 'email_verified_at' => now()])->save();
        Sanctum::actingAs($this->staffWith(['staff.manage']));
        $change = ['name' => $member->name, 'email' => 'changed@example.test', 'phone' => '0205000889'];
        // Replacing a verified number is an audited override, not an ordinary edit.
        $this->putJson('/api/v1/admin/staff/'.$member->id, $change)->assertForbidden();
        $this->assertNotNull($member->fresh()->phone_verified_at);
        Sanctum::actingAs($this->staffWith(['staff.manage', 'security.phone_override']));
        $this->putJson('/api/v1/admin/staff/'.$member->id, $change + ['phone_change_reason' => 'New SIM issued'])->assertOk();
        $this->assertNull($member->fresh()->phone_verified_at);
        $this->assertNull($member->fresh()->email_verified_at);
    }

    public function test_saves_announce_only_the_record_id_on_permissioned_channels(): void
    {
        Event::fake([ProfileRecordUpdated::class, CustomerAccountUpdated::class]);
        $customer = $this->reservationCustomer('0205000503');

        Sanctum::actingAs($customer);
        $this->patchJson('/api/v1/customer/profile', ['name' => 'Announced'])->assertOk();
        Event::assertDispatched(ProfileRecordUpdated::class, fn (ProfileRecordUpdated $event) => $event->broadcastWith() === ['id' => $customer->id]
            && $event->broadcastOn()[0]->name === 'private-profiles.customers');

        // A staff correction reaches the customer's own open pages.
        Sanctum::actingAs($this->staffWith(['customers.view', 'customers.update']));
        $this->putJson('/api/v1/admin/customers/'.$customer->id, ['name' => 'Corrected'])->assertOk();
        Event::assertDispatched(CustomerAccountUpdated::class, fn (CustomerAccountUpdated $event) => $event->customerId === $customer->id && $event->resource === 'profile');
    }

    public function test_the_profile_channels_require_the_page_permission(): void
    {
        $channels = \Illuminate\Support\Facades\Broadcast::driver()->getChannels();
        $allowed = fn (string $channel, Customer|User $user): bool => (bool) $channels[$channel]($user);

        $this->assertTrue($allowed('profiles.customers', $this->staffWith(['customers.view'])));
        $this->assertFalse($allowed('profiles.customers', $this->staffWith(['staff.view'])));
        $this->assertFalse($allowed('profiles.staff', $this->staffWith(['customers.view'])));
        $this->assertFalse($allowed('profiles.customers', $this->reservationCustomer('0205000504')));
    }
}
