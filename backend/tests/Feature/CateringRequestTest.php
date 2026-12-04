<?php

namespace Tests\Feature;

use App\Models\CateringRequest;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCateringFixtures;
use Tests\TestCase;

/** Phase 12 — catering request intake, validation, secure lookup and access control. */
class CateringRequestTest extends TestCase
{
    use RefreshDatabase, CreatesCateringFixtures;

    public function test_a_guest_can_submit_a_catering_request_without_an_account(): void
    {
        $item = $this->menuItem('Jollof Rice', '120.00');

        $response = $this->postJson('/api/v1/catering/requests', $this->payload([
            '_item' => $item,
            'items' => [['menu_item_id' => $item->id, 'quantity' => 100]],
        ]))->assertCreated();

        $reference = $response->json('data.reference');
        $this->assertStringStartsWith('CAT-', $reference);
        $this->assertNotEmpty($response->json('data.access_token'));
        $this->assertFalse($response->json('data.signed_in'));

        $this->assertDatabaseHas('catering_requests', ['reference' => $reference, 'customer_id' => null, 'status' => 'received']);
        $this->assertDatabaseHas('catering_request_items', ['description' => 'Jollof Rice', 'unit_price' => '120.00', 'quantity' => '100.000']);
        $this->assertDatabaseHas('catering_request_events', ['action' => 'submitted', 'actor_type' => 'customer']);
    }

    public function test_an_enquiry_can_be_submitted_without_menu_items(): void
    {
        $payload = $this->payload();
        unset($payload['items']);

        $response = $this->postJson('/api/v1/catering/requests', $payload)->assertCreated();

        $reference = $response->json('data.reference');
        $this->assertStringStartsWith('CAT-', $reference);
        $this->assertDatabaseHas('catering_requests', ['reference' => $reference]);
        $this->assertDatabaseCount('catering_request_items', 0);

        // The enquiry is still visible through the secure guest lookup.
        $this->postJson('/api/v1/catering/lookup', [
            'reference' => $reference,
            'email' => 'adjoa@example.test',
        ])->assertOk()->assertJsonPath('data.reference', $reference);
    }

    public function test_required_fields_are_reported_as_field_errors(): void
    {
        $response = $this->postJson('/api/v1/catering/requests', [
            'request_type' => 'event',
            'contact_name' => '',
            'contact_phone' => 'abc',
            'contact_email' => 'not-an-email',
        ])->assertStatus(422);

        $response->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['event_date', 'contact_name', 'contact_phone', 'contact_email']);

        $this->assertSame(0, CateringRequest::count());
    }

    public function test_supplied_menu_items_are_still_validated(): void
    {
        $this->postJson('/api/v1/catering/requests', $this->payload([
            'items' => [['menu_item_id' => 999999, 'quantity' => 5]],
        ]))->assertStatus(422)->assertJsonValidationErrors(['items.0.menu_item_id']);

        $this->assertSame(0, CateringRequest::count());
    }

    public function test_a_registered_customer_request_is_linked_to_the_account(): void
    {
        $customer = $this->cateringCustomer('0204000201');
        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/v1/catering/requests', $this->payload())->assertCreated();
        $this->assertTrue($response->json('data.signed_in'));

        $this->assertDatabaseHas('catering_requests', [
            'reference' => $response->json('data.reference'),
            'customer_id' => $customer->id,
            'submitted_by_customer_id' => $customer->id,
        ]);
    }

    public function test_an_organisation_representative_submits_for_the_organisation(): void
    {
        $owner = $this->cateringCustomer('0204000202');
        $organisation = $this->organisationFor($owner, 'Acme Ghana Ltd');
        Sanctum::actingAs($owner);

        $response = $this->postJson('/api/v1/catering/requests', $this->payload(['organisation_id' => $organisation->id]))->assertCreated();

        $this->assertDatabaseHas('catering_requests', [
            'reference' => $response->json('data.reference'),
            'organisation_id' => $organisation->id,
            'customer_id' => $owner->id,
        ]);
    }

    public function test_a_non_member_cannot_submit_for_another_organisation(): void
    {
        $owner = $this->cateringCustomer('0204000203');
        $organisation = $this->organisationFor($owner, 'Acme Ghana Ltd');
        $outsider = $this->cateringCustomer('0204000204');
        Sanctum::actingAs($outsider);

        $this->postJson('/api/v1/catering/requests', $this->payload(['organisation_id' => $organisation->id]))
            ->assertStatus(409)
            ->assertJsonPath('success', false);
    }

    public function test_invalid_dates_unavailable_items_and_quantities_are_rejected(): void
    {
        $item = $this->menuItem('Waakye', '80.00');

        $this->postJson('/api/v1/catering/requests', $this->payload([
            '_item' => $item,
            'event_date' => today()->subDay()->toDateString(),
        ]))->assertStatus(409);

        $unavailable = $this->menuItem('Grilled Tilapia', '150.00', false);
        $this->postJson('/api/v1/catering/requests', $this->payload([
            '_item' => $unavailable,
            'items' => [['menu_item_id' => $unavailable->id, 'quantity' => 10]],
        ]))->assertStatus(409)->assertJsonPath('success', false);

        $this->postJson('/api/v1/catering/requests', $this->payload([
            '_item' => $item,
            'items' => [['menu_item_id' => $item->id, 'quantity' => 0]],
        ]))->assertStatus(422);

        $missingContact = $this->payload(['_item' => $item]);
        unset($missingContact['contact_name']);
        $this->postJson('/api/v1/catering/requests', $missingContact)->assertStatus(422);

        $this->assertSame(0, CateringRequest::count());
    }

    public function test_duplicate_submission_with_the_same_idempotency_key_returns_one_request(): void
    {
        $item = $this->menuItem('Fried Rice', '90.00');
        $payload = $this->payload([
            '_item' => $item,
            'items' => [['menu_item_id' => $item->id, 'quantity' => 20]],
            'idempotency_key' => 'guest-catering-request-0001',
        ]);

        $first = $this->postJson('/api/v1/catering/requests', $payload)->assertCreated();
        $second = $this->postJson('/api/v1/catering/requests', $payload)->assertCreated();

        $this->assertSame($first->json('data.reference'), $second->json('data.reference'));
        $this->assertSame(1, CateringRequest::count());
    }

    public function test_secure_lookup_requires_the_matching_contact_email(): void
    {
        $request = $this->submitRequest(null);

        $this->postJson('/api/v1/catering/lookup', [
            'reference' => $request->reference,
            'email' => 'adjoa@example.test',
        ])->assertOk()->assertJsonPath('data.reference', $request->reference);

        $this->postJson('/api/v1/catering/lookup', [
            'reference' => $request->reference,
            'email' => 'someone-else@example.test',
        ])->assertStatus(404);
    }

    public function test_a_customer_cannot_read_another_customers_request(): void
    {
        $owner = $this->cateringCustomer('0204000205');
        $other = $this->cateringCustomer('0204000206');
        $request = $this->submitRequest($owner);

        Sanctum::actingAs($other);
        $this->getJson('/api/v1/customer/catering/'.$request->reference)->assertStatus(404);

        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/customer/catering/'.$request->reference)->assertOk()
            ->assertJsonPath('data.reference', $request->reference);
    }

    public function test_a_representative_cannot_read_another_organisations_request(): void
    {
        $ownerA = $this->cateringCustomer('0204000207');
        $ownerB = $this->cateringCustomer('0204000208');
        $organisationA = $this->organisationFor($ownerA, 'Org A');
        $this->organisationFor($ownerB, 'Org B');
        $request = $this->submitRequest($ownerA, ['organisation_id' => $organisationA->id]);

        Sanctum::actingAs($ownerB);
        $this->getJson('/api/v1/customer/catering/'.$request->reference)->assertStatus(404);
    }

    public function test_a_guest_request_can_be_claimed_with_the_contact_email(): void
    {
        $request = $this->submitRequest(null);

        $response = $this->postJson('/api/v1/catering/requests/'.$request->reference.'/claim', [
            'email' => 'adjoa@example.test',
            'name' => 'Adjoa Mensah',
            'password' => 'long-enough-password',
            'password_confirmation' => 'long-enough-password',
        ])->assertCreated();

        $this->assertNotEmpty($response->json('data.token'));
        $this->assertNotNull($request->fresh()->customer_id);
        $this->assertSame(Customer::query()->where('email', 'adjoa@example.test')->value('id'), $request->fresh()->customer_id);
    }

    public function test_internal_notes_are_never_exposed_to_customers(): void
    {
        $customer = $this->cateringCustomer('0204000209');
        $request = $this->submitRequest($customer);
        $request->forceFill(['internal_notes' => 'Kitchen capacity concern'])->save();

        Sanctum::actingAs($customer);
        $payload = $this->getJson('/api/v1/customer/catering/'.$request->reference)->assertOk()->json('data');

        $this->assertArrayNotHasKey('internal_notes', $payload);
        $this->assertStringNotContainsString('Kitchen capacity concern', json_encode($payload));
    }
}
