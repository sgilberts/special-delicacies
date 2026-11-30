<?php

namespace Tests\Feature;

use App\Models\CateringRequest;
use App\Models\CommercialDocument;
use App\Models\OrganisationMembership;
use App\Services\CommercialDocumentService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCateringFixtures;
use Tests\TestCase;

/** Phase 12 — catering quotation preparation, revisions and customer approval. */
class CateringQuotationTest extends TestCase
{
    use RefreshDatabase, CreatesCateringFixtures;

    private function staff(): \App\Models\User
    {
        return $this->staffWith([
            'catering.requests.view', 'catering.requests.manage', 'catering.quotations.manage',
            'commercial_documents.view', 'commercial_documents.manage', 'commercial_documents.issue',
        ]);
    }

    public function test_quotation_prices_come_from_the_server_catalogue(): void
    {
        $customer = $this->cateringCustomer('0204000301');
        $staff = $this->staff();
        $item = $this->menuItem('Waakye Special', '80.00');
        $request = $this->submitRequest($customer, [
            '_item' => $item,
            'items' => [['menu_item_id' => $item->id, 'quantity' => 5]],
        ]);

        Sanctum::actingAs($staff);
        $response = $this->postJson('/api/v1/admin/catering/'.$request->id.'/quotation', [
            'lines' => [['menu_item_id' => $item->id, 'quantity' => 5, 'unit_price' => '1.00']],
        ])->assertCreated();

        $response->assertJsonPath('data.quotation.total', '400.00')
            ->assertJsonPath('data.quotation.lines.0.unit_price', '80.00');
    }

    public function test_delivery_charge_uses_the_existing_zone_fee_and_collection_does_not(): void
    {
        $customer = $this->cateringCustomer('0204000302');
        $staff = $this->staff();
        $item = $this->menuItem('Jollof', '100.00');
        $zone = $this->zone('East Legon', '60.00');

        $delivery = $this->submitRequest($customer, [
            '_item' => $item,
            'items' => [['menu_item_id' => $item->id, 'quantity' => 2]],
            'fulfilment_method' => CateringRequest::FULFILMENT_DELIVERY,
            'delivery_zone_id' => $zone->id,
        ]);

        Sanctum::actingAs($staff);
        $this->postJson('/api/v1/admin/catering/'.$delivery->id.'/quotation', [])
            ->assertCreated()
            ->assertJsonPath('data.quotation.total', '260.00');

        $collection = $this->submitRequest($customer, [
            '_item' => $item,
            'items' => [['menu_item_id' => $item->id, 'quantity' => 2]],
        ]);
        $this->postJson('/api/v1/admin/catering/'.$collection->id.'/quotation', [])
            ->assertCreated()
            ->assertJsonPath('data.quotation.total', '200.00');
    }

    public function test_issued_quotation_is_immutable_when_menu_prices_change(): void
    {
        $customer = $this->cateringCustomer('0204000303');
        $staff = $this->staff();
        $item = $this->menuItem('Banku', '70.00');
        $request = $this->quotedRequest($customer, $staff, [
            '_item' => $item,
            'items' => [['menu_item_id' => $item->id, 'quantity' => 4]],
        ]);

        $item->update(['price' => '200.00']);

        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/admin/catering/'.$request->id)
            ->assertOk()
            ->assertJsonPath('data.quotation.total', '280.00')
            ->assertJsonPath('data.quotation.status', 'issued');
    }

    public function test_revising_an_issued_quotation_preserves_the_previous_version(): void
    {
        $customer = $this->cateringCustomer('0204000304');
        $staff = $this->staff();
        $request = $this->quotedRequest($customer, $staff);

        Sanctum::actingAs($staff);
        $this->postJson('/api/v1/admin/catering/'.$request->id.'/quotation', [
            'expiry_date' => today()->addDays(10)->toDateString(),
        ])->assertCreated();

        $documents = CommercialDocument::where('catering_request_id', $request->id)->orderBy('id')->get();
        $this->assertCount(2, $documents);
        $this->assertSame(CommercialDocument::STATUS_CANCELLED, $documents[0]->status);
        $this->assertSame(1, $documents[0]->catering_revision);
        $this->assertSame(CommercialDocument::STATUS_DRAFT, $documents[1]->status);
        $this->assertSame(2, $documents[1]->catering_revision);
        $this->assertSame($documents[1]->id, $request->fresh()->quotation_id);
    }

    public function test_customer_approval_moves_the_request_to_awaiting_payment_and_raises_an_invoice(): void
    {
        $customer = $this->cateringCustomer('0204000305');
        $staff = $this->staff();
        $request = $this->quotedRequest($customer, $staff);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/catering/'.$request->reference.'/approve', ['comment' => 'Approved, thank you'])
            ->assertOk()
            ->assertJsonPath('data.status', 'awaiting_payment');

        $this->assertNotNull($request->fresh()->approved_at);
        $this->assertSame(CommercialDocument::STATUS_ACCEPTED, $request->fresh()->quotation->status);

        Sanctum::actingAs($staff);
        $this->postJson('/api/v1/admin/catering/'.$request->id.'/invoice/issue')->assertOk();
        $invoice = CommercialDocument::where('related_document_id', $request->quotation_id)
            ->where('document_type', CommercialDocument::TYPE_INVOICE)->first();
        $this->assertNotNull($invoice);
        $this->assertSame(CommercialDocument::STATUS_ISSUED, $invoice->status);
        $this->assertSame($invoice->id, $request->fresh()->invoice_id);
    }

    public function test_customer_can_decline_a_quotation(): void
    {
        $customer = $this->cateringCustomer('0204000306');
        $staff = $this->staff();
        $request = $this->quotedRequest($customer, $staff);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/catering/'.$request->reference.'/decline', ['comment' => 'Too expensive'])
            ->assertOk()
            ->assertJsonPath('data.status', 'declined');

        $this->assertSame(CommercialDocument::STATUS_DECLINED, $request->fresh()->quotation->status);
    }

    public function test_an_expired_quotation_cannot_be_approved(): void
    {
        $customer = $this->cateringCustomer('0204000307');
        $staff = $this->staff();
        $request = $this->quotedRequest($customer, $staff, [], ['expiry_date' => today()->toDateString()]);

        $this->travel(1)->days();

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/catering/'.$request->reference.'/approve')->assertStatus(409);
        $this->assertSame(CommercialDocument::STATUS_EXPIRED, $request->fresh()->quotation->status);
    }

    public function test_an_obsolete_quotation_version_cannot_be_approved(): void
    {
        $customer = $this->cateringCustomer('0204000308');
        $staff = $this->staff();
        $request = $this->quotedRequest($customer, $staff);
        $oldQuotation = $request->quotation;

        Sanctum::actingAs($staff);
        $this->postJson('/api/v1/admin/catering/'.$request->id.'/quotation', [])->assertCreated();
        $this->postJson('/api/v1/admin/catering/'.$request->id.'/quotation/issue')->assertOk();

        $this->assertSame(CommercialDocument::STATUS_CANCELLED, $oldQuotation->fresh()->status);
        $this->expectException(DomainException::class);
        app(CommercialDocumentService::class)->customerTransition($customer, $oldQuotation->fresh(), 'accept', null, request());
    }

    public function test_duplicate_approval_is_rejected(): void
    {
        $customer = $this->cateringCustomer('0204000309');
        $staff = $this->staff();
        $request = $this->quotedRequest($customer, $staff);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/catering/'.$request->reference.'/approve')->assertOk();
        $this->postJson('/api/v1/customer/catering/'.$request->reference.'/approve')->assertStatus(409);
    }

    public function test_organisation_approval_requires_the_accept_permission(): void
    {
        $owner = $this->cateringCustomer('0204000310');
        $organisation = $this->organisationFor($owner, 'Grace Chapel');
        $manager = $this->cateringCustomer('0204000311');
        $organisation->memberships()->create([
            'customer_id' => $manager->id,
            'role' => OrganisationMembership::ROLE_MANAGER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
            'approved_at' => now(),
        ]);
        $staff = $this->staff();

        $request = $this->quotedRequest($owner, $staff, ['organisation_id' => $organisation->id]);

        Sanctum::actingAs($manager);
        $this->postJson('/api/v1/customer/catering/'.$request->reference.'/approve')->assertStatus(404);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/customer/catering/'.$request->reference.'/approve')->assertOk();
    }

    public function test_a_guest_request_must_be_linked_to_a_customer_before_quoting(): void
    {
        $staff = $this->staff();
        $request = $this->submitRequest(null);

        Sanctum::actingAs($staff);
        $this->postJson('/api/v1/admin/catering/'.$request->id.'/quotation', [])
            ->assertStatus(409)
            ->assertJsonPath('success', false);
    }
}
