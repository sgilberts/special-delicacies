<?php

namespace Tests\Feature;

use App\Models\CateringRequest;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StaffNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 28 — the public catering quote enquiry. The previous public form posted
 * a payload the intake endpoint never accepted, so every enquiry failed.
 */
class CateringEnquiryTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'contact_name' => 'Kwabena Boateng',
            'contact_email' => 'events@company.test',
            'contact_phone' => '+233 24 400 0002',
            'event_type' => 'Corporate Summit',
            'event_date' => now()->addDays(14)->toDateString(),
            'guest_count' => 50,
            'venue_address' => 'Conference hall, Accra',
            'additional_info' => "Service style: Buffet & Chafing Service\nVegetarian for 8 guests",
        ], $overrides);
    }

    private function staffWithCateringPermission(): User
    {
        $permission = Permission::firstOrCreate(
            ['slug' => 'catering.requests.view'],
            ['name' => 'View catering requests', 'description' => 'View catering requests'],
        );
        $role = Role::create(['name' => 'Catering Coordinator', 'slug' => 'catering-coordinator']);
        $role->permissions()->sync([$permission->id]);
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    public function test_a_guest_can_submit_a_quote_enquiry(): void
    {
        $response = $this->postJson('/api/v1/catering/enquiries', $this->payload())->assertCreated();

        $reference = $response->json('data.reference');
        $this->assertStringStartsWith('CAT-', $reference);
        $this->assertSame('received', $response->json('data.status'));
        $this->assertFalse($response->json('data.signed_in'));

        $catering = CateringRequest::where('reference', $reference)->firstOrFail();
        $this->assertNull($catering->customer_id);
        $this->assertSame('Corporate Summit', $catering->event_name);
        $this->assertSame(50, $catering->guest_count);
        $this->assertSame(CateringRequest::FULFILMENT_DELIVERY, $catering->fulfilment_method);
        $this->assertNotNull($catering->submitted_at);
        $this->assertSame(0, $catering->items()->count());
    }

    public function test_staff_receive_a_notification_that_opens_the_enquiry(): void
    {
        $coordinator = $this->staffWithCateringPermission();

        $reference = $this->postJson('/api/v1/catering/enquiries', $this->payload())->assertCreated()->json('data.reference');
        $catering = CateringRequest::where('reference', $reference)->firstOrFail();

        $notification = StaffNotification::where('user_id', $coordinator->id)->where('event', 'catering.submitted')->first();
        $this->assertNotNull($notification);
        $this->assertSame($catering->id, (int) $notification->subject_id);
        $this->assertSame('/admin/catering?request='.$catering->id, $notification->action_path);
    }

    public function test_required_fields_are_reported_individually(): void
    {
        $this->postJson('/api/v1/catering/enquiries', $this->payload([
            'contact_phone' => '',
            'contact_email' => 'not-an-email',
            'guest_count' => 0,
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contact_phone', 'contact_email', 'guest_count']);
    }

    public function test_a_past_event_date_is_rejected(): void
    {
        $this->postJson('/api/v1/catering/enquiries', $this->payload(['event_date' => now()->subDay()->toDateString()]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['event_date']);
    }

    public function test_repeating_an_idempotency_key_creates_one_enquiry(): void
    {
        $payload = $this->payload(['idempotency_key' => 'enquiry-abc-123']);

        $first = $this->postJson('/api/v1/catering/enquiries', $payload)->assertCreated()->json('data.reference');
        $second = $this->postJson('/api/v1/catering/enquiries', $payload)->assertCreated()->json('data.reference');

        $this->assertSame($first, $second);
        $this->assertSame(1, CateringRequest::count());
    }

    public function test_a_signed_in_customer_enquiry_is_linked_to_the_account(): void
    {
        $customer = Customer::create([
            'name' => 'Ama Mensah',
            'phone' => '0244000999',
            'email' => 'ama@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
        Sanctum::actingAs($customer);

        $reference = $this->postJson('/api/v1/catering/enquiries', $this->payload(['contact_email' => 'ama@example.test']))
            ->assertCreated()
            ->assertJsonPath('data.signed_in', true)
            ->json('data.reference');

        $this->assertSame($customer->id, CateringRequest::where('reference', $reference)->value('customer_id'));
    }

}
