<?php

namespace Tests\Feature;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 11B.6.4 — quotation-to-invoice promotion, document versioning and
 * order-to-commercial-document integration.
 */
class CommercialDocumentPromotionTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = $this->staffWith([
            'commercial_documents.view', 'commercial_documents.manage',
            'commercial_documents.issue', 'commercial_documents.void',
        ]);
    }

    public function test_accepted_quotation_is_promoted_into_a_linked_draft_invoice(): void
    {
        $customer = $this->customer('0203000001');
        $quotation = $this->acceptedQuotation($customer, [
            $this->line('Catering service', '2', '100.00'),
            $this->line('Service charge', '1', '50.00'),
        ], ['discount_amount' => '50.00']);

        Sanctum::actingAs($this->staff);
        $response = $this->postJson("/api/v1/admin/commercial-documents/{$quotation->id}/promote")
            ->assertOk()
            ->assertJsonPath('data.document_type', 'invoice')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.related_document_id', $quotation->id);

        $invoice = CommercialDocument::findOrFail($response->json('data.id'));
        $this->assertStringStartsWith('INV-', $invoice->document_number);
        $this->assertSame($quotation->id, $invoice->related_document_id);
        $this->assertSame($quotation->customer_id, $invoice->customer_id);
        $this->assertSame($quotation->total, $invoice->total);
        $this->assertSame($quotation->subtotal, $invoice->subtotal);
        $this->assertSame($quotation->discount_amount, $invoice->discount_amount);
        $this->assertSame(2, $invoice->lines()->count());
        $this->assertSame($this->staff->id, $invoice->created_by);
        $this->assertNull($invoice->issued_at);

        // The original quotation keeps its status, amounts and line snapshots.
        $quotation->refresh();
        $this->assertSame(CommercialDocument::STATUS_ACCEPTED, $quotation->status);
        $this->assertSame('200.00', $quotation->total);
        $this->assertSame(2, $quotation->lines()->count());

        $this->assertDatabaseHas('commercial_document_histories', [
            'commercial_document_id' => $invoice->id,
            'action' => 'promoted_from_quotation',
            'user_id' => $this->staff->id,
        ]);
        $this->assertDatabaseHas('commercial_document_histories', [
            'commercial_document_id' => $quotation->id,
            'action' => 'promoted_to_invoice',
            'user_id' => $this->staff->id,
        ]);
    }

    public function test_repeated_promotion_returns_the_existing_invoice_without_duplicates(): void
    {
        $customer = $this->customer('0203000002');
        $quotation = $this->acceptedQuotation($customer, [$this->line('Lunch', '1', '80.00')]);

        Sanctum::actingAs($this->staff);
        $first = $this->postJson("/api/v1/admin/commercial-documents/{$quotation->id}/promote")->assertOk()->json('data.id');
        $second = $this->postJson("/api/v1/admin/commercial-documents/{$quotation->id}/promote")->assertOk()->json('data.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, CommercialDocument::where('document_type', CommercialDocument::TYPE_INVOICE)->count());
        $this->assertSame(1, CommercialDocument::where('related_document_id', $quotation->id)->count());
    }

    public function test_only_accepted_quotations_can_be_promoted(): void
    {
        $customer = $this->customer('0203000003');

        $draft = $this->quotation($customer, [$this->line('Draft item', '1', '10.00')]);
        Sanctum::actingAs($this->staff);
        $this->postJson("/api/v1/admin/commercial-documents/{$draft->id}/promote")
            ->assertStatus(409);

        $issued = $this->quotation($customer, [$this->line('Issued item', '1', '10.00')]);
        $this->postJson("/api/v1/admin/commercial-documents/{$issued->id}/issue")->assertOk();
        $this->postJson("/api/v1/admin/commercial-documents/{$issued->id}/promote")->assertStatus(409);

        $declined = $this->quotation($customer, [$this->line('Declined item', '1', '10.00')]);
        Sanctum::actingAs($this->staff);
        $this->postJson("/api/v1/admin/commercial-documents/{$declined->id}/issue")->assertOk();
        // A customer declines through the customer API.
        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/customer/quotations/{$declined->id}/decline")->assertOk();
        Sanctum::actingAs($this->staff);
        $this->postJson("/api/v1/admin/commercial-documents/{$declined->id}/promote")->assertStatus(409);

        $invoice = $this->issuedInvoice($customer, [$this->line('Invoice item', '1', '10.00')]);
        $this->postJson("/api/v1/admin/commercial-documents/{$invoice->id}/promote")->assertStatus(409);

        $this->assertSame(0, CommercialDocument::where('related_document_id', '!=', null)->count());
    }

    public function test_promoted_organisation_invoice_keeps_organisation_ownership_and_isolation(): void
    {
        $owner = $this->customer('0203000004');
        $member = $this->customer('0203000005');
        $outsider = $this->customer('0203000006');
        $organisation = $this->organisation($owner, 'Promotion Org');
        $organisation->memberships()->create([
            'customer_id' => $member->id,
            'role' => OrganisationMembership::ROLE_MANAGER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $quotation = $this->acceptedQuotation($owner, [$this->line('Corporate lunch', '4', '50.00')], [
            'organisation_id' => $organisation->id,
        ]);

        Sanctum::actingAs($this->staff);
        $invoiceId = $this->postJson("/api/v1/admin/commercial-documents/{$quotation->id}/promote")->assertOk()->json('data.id');
        $invoice = CommercialDocument::findOrFail($invoiceId);
        $this->assertSame($organisation->id, $invoice->organisation_id);
        $this->postJson("/api/v1/admin/commercial-documents/{$invoiceId}/issue")->assertOk();

        // The organisation member with documents.view can read the invoice.
        Sanctum::actingAs($member);
        $this->getJson("/api/v1/customer/invoices/{$invoiceId}")->assertOk();

        // An unrelated customer sees nothing, even with a guessed identifier.
        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/customer/invoices/{$invoiceId}")->assertNotFound();
        $this->getJson("/api/v1/customer/invoices/{$invoiceId}/history")->assertNotFound();
    }

    public function test_promotion_requires_commercial_document_manage_permission(): void
    {
        $customer = $this->customer('0203000007');
        $quotation = $this->acceptedQuotation($customer, [$this->line('Guarded item', '1', '10.00')]);

        $viewer = $this->staffWith(['commercial_documents.view']);
        Sanctum::actingAs($viewer);
        $this->postJson("/api/v1/admin/commercial-documents/{$quotation->id}/promote")->assertForbidden();
    }

    public function test_issuing_an_invoice_records_an_append_only_snapshot(): void
    {
        $customer = $this->customer('0203000008');
        $invoice = $this->issuedInvoice($customer, [$this->line('Snapshot item', '3', '12.50')]);

        Sanctum::actingAs($this->staff);
        $this->postJson("/api/v1/admin/commercial-documents/{$invoice->id}/issue")->assertOk();

        $issued = $invoice->histories()->where('action', 'issued')->latest('id')->firstOrFail();
        $this->assertSame('37.50', $issued->metadata['snapshot']['total']);
        $this->assertSame('Snapshot item', $issued->metadata['snapshot']['lines'][0]['description']);
        $this->assertSame('12.50', $issued->metadata['snapshot']['lines'][0]['unit_price']);

        // An issued document cannot be edited afterwards, so the snapshot stays authoritative.
        $this->patchJson("/api/v1/admin/commercial-documents/{$invoice->id}", [
            'customer_id' => $customer->id,
            'lines' => [$this->line('Changed', '1', '1.00')],
        ])->assertStatus(409);
    }

    private function acceptedQuotation(Customer $customer, array $lines, array $extra = []): CommercialDocument
    {
        $quotation = $this->quotation($customer, $lines, $extra);
        Sanctum::actingAs($this->staff);
        $this->postJson("/api/v1/admin/commercial-documents/{$quotation->id}/issue")->assertOk();
        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/customer/quotations/{$quotation->id}/accept")->assertOk();
        Sanctum::actingAs($this->staff);

        return $quotation->fresh();
    }

    private function quotation(Customer $customer, array $lines, array $extra = []): CommercialDocument
    {
        Sanctum::actingAs($this->staff);
        $id = $this->postJson('/api/v1/admin/commercial-documents', array_merge([
            'document_type' => 'quotation',
            'customer_id' => $customer->id,
            'lines' => $lines,
        ], $extra))->assertCreated()->json('data.id');

        return CommercialDocument::findOrFail($id);
    }

    private function issuedInvoice(Customer $customer, array $lines, array $extra = []): CommercialDocument
    {
        Sanctum::actingAs($this->staff);
        $id = $this->postJson('/api/v1/admin/commercial-documents', array_merge([
            'document_type' => 'invoice',
            'customer_id' => $customer->id,
            'lines' => $lines,
        ], $extra))->assertCreated()->json('data.id');

        return CommercialDocument::findOrFail($id);
    }

    private function line(string $description, string $quantity, string $unitPrice): array
    {
        return ['description' => $description, 'quantity' => $quantity, 'unit_price' => $unitPrice];
    }

    private function staffWith(array $permissionSlugs): User
    {
        $role = Role::create(['name' => 'Document Role '.str()->random(6), 'slug' => 'document-role-'.str()->random(8)]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissionSlugs)->pluck('id'));
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function customer(string $phone): Customer
    {
        $customer = Customer::create([
            'name' => 'Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);

        return tap($customer, fn (Customer $model) => $model->forceFill([
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
        ])->save());
    }

    private function organisation(Customer $owner, string $name): Organisation
    {
        $organisation = Organisation::create([
            'reference' => 'ORG-'.strtoupper(bin2hex(random_bytes(8))),
            'owner_customer_id' => $owner->id,
            'name' => $name,
            'status' => Organisation::STATUS_ACTIVE,
        ]);
        $organisation->memberships()->create([
            'customer_id' => $owner->id,
            'role' => OrganisationMembership::ROLE_OWNER,
            'status' => OrganisationMembership::STATUS_ACTIVE,
            'joined_at' => now(),
            'approved_at' => now(),
        ]);

        return $organisation;
    }
}
