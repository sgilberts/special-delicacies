<?php

namespace Tests\Feature;

use App\Models\CommercialDocument;
use App\Models\CorporateMealOrder;
use App\Models\OrganisationMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCorporateFixtures;
use Tests\TestCase;

/** Phase 13 — optional bespoke quotations on the existing commercial documents. */
class CorporateQuotationTest extends TestCase
{
    use RefreshDatabase, CreatesCorporateFixtures;

    /** @return array<string, mixed> */
    private function bootstrap(array $organisationOverrides = []): array
    {
        $staff = $this->corporateStaff([
            'weekly_menus.view', 'weekly_menus.manage',
            'corporate_orders.view', 'corporate_orders.manage',
        ]);
        $owner = $this->corporateCustomer('0245'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $approver = $this->corporateCustomer('0246'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $organisation = $this->corporateOrganisation($owner, 'Quoted Client Ltd', OrganisationMembership::ROLE_OWNER, $organisationOverrides);
        $this->addMember($organisation, $approver, OrganisationMembership::ROLE_ADMINISTRATOR);

        $jollof = $this->corporateMenuItem('Jollof Rice', '25.00');
        $menu = $this->publishedMenu($staff, [
            ['menu_item_id' => $jollof->id, 'unit_price' => '25.00', 'available_days' => [1, 2, 3, 4, 5]],
        ]);

        return [
            'staff' => $staff,
            'owner' => $owner,
            'approver' => $approver,
            'organisation' => $organisation,
            'menu' => $menu->fresh('items'),
            'jollof' => $menu->fresh('items')->items->firstWhere('name', 'Jollof Rice'),
            'monday' => $this->nextMonday(),
        ];
    }

    /** @param array<string, mixed> $fixture */
    private function createApprovedOrder(array $fixture, int $quantity = 10): CorporateMealOrder
    {
        Sanctum::actingAs($fixture['owner']);
        $this->postJson("/api/v1/customer/organisations/{$fixture['organisation']->id}/corporate-orders", [
            'weekly_menu_id' => $fixture['menu']->id,
            'fulfilment_method' => 'collection',
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0244000111',
            'contact_email' => 'ama@example.test',
            'days' => [[
                'service_date' => $fixture['monday']->toDateString(),
                'items' => [['weekly_menu_item_id' => $fixture['jollof']->id, 'quantity' => $quantity, 'recipient_name' => 'Kofi Boateng']],
            ]],
        ])->assertCreated();

        return CorporateMealOrder::query()->latest('id')->firstOrFail();
    }

    public function test_a_bespoke_quotation_is_prepared_issued_accepted_and_promoted(): void
    {
        $f = $this->bootstrap();
        $order = $this->createApprovedOrder($f);

        Sanctum::actingAs($f['staff']);
        $prepared = $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation", [
            'expiry_date' => now()->addDays(7)->toDateString(),
            'terms' => '50% deposit on acceptance.',
            'lines' => [
                ['description' => 'Jollof Rice (negotiated rate)', 'quantity' => 10, 'unit_price' => '22.50'],
                ['description' => 'Delivery — '.$f['monday']->toDateString().' — Airport Residential', 'quantity' => 1, 'unit_price' => '20.00'],
            ],
        ])->assertCreated();

        $quotationId = (int) $prepared->json('quotation.id');
        $this->assertSame('draft', $prepared->json('quotation.status'));
        // 10 × 22.50 + 20.00 = 245.00, recalculated by the document service.
        $this->assertSame('245.00', $prepared->json('quotation.total'));
        $this->assertSame($quotationId, (int) $order->fresh()->quotation_id);

        $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation/issue")
            ->assertOk()
            ->assertJsonPath('quotation.status', 'issued');

        // A direct invoice must not bypass the issued quotation.
        $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/invoice")
            ->assertStatus(409);

        Sanctum::actingAs($f['owner']);
        $this->getJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$order->reference}")
            ->assertOk()
            ->assertJsonPath('data.quotation.status', 'issued')
            ->assertJsonPath('data.abilities.respond_quotation', true);

        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$order->reference}/quotation/respond", [
            'action' => 'accept',
        ])->assertOk()->assertJsonPath('quotation.status', 'accepted');

        Sanctum::actingAs($f['staff']);
        $promoted = $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation/promote")
            ->assertCreated()
            ->assertJsonPath('invoice.total', '245.00');

        $invoiceId = (int) $promoted->json('invoice.id');
        $invoice = CommercialDocument::query()->findOrFail($invoiceId);
        $this->assertSame('invoice', $invoice->document_type);
        $this->assertSame('issued', $invoice->status);
        $this->assertSame($f['organisation']->id, $invoice->organisation_id);
        $this->assertSame('245.00', (string) $invoice->total);
        $this->assertSame($quotationId, (int) $invoice->related_document_id);
        $this->assertSame($invoiceId, (int) $order->fresh()->invoice_id);
        $this->assertSame($invoiceId, (int) $order->fresh()->order->commercial_document_id);

        // The issued quotation snapshot is preserved untouched.
        $this->assertSame('accepted', CommercialDocument::query()->findOrFail($quotationId)->status);
        $this->assertSame('22.50', (string) CommercialDocument::query()->findOrFail($quotationId)->lines()->first()->unit_price);

        // Repeated promotion returns the same invoice: no duplicate financial document.
        $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation/promote")
            ->assertCreated()
            ->assertJsonPath('invoice.id', $invoiceId);
        $this->assertSame(1, CommercialDocument::query()->where('related_document_id', $quotationId)->where('document_type', 'invoice')->count());
    }

    public function test_a_declined_quotation_is_revised_without_overwriting_the_original(): void
    {
        $f = $this->bootstrap();
        $order = $this->createApprovedOrder($f);

        Sanctum::actingAs($f['staff']);
        $first = $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation", [
            'lines' => [['description' => 'Jollof Rice', 'quantity' => 10, 'unit_price' => '25.00']],
        ])->assertCreated()->json('quotation.id');
        $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation/issue")->assertOk();

        Sanctum::actingAs($f['owner']);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$order->reference}/quotation/respond", [
            'action' => 'decline',
            'reason' => 'Please reduce the unit price.',
        ])->assertOk()->assertJsonPath('quotation.status', 'declined');

        Sanctum::actingAs($f['staff']);
        $revised = $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation", [
            'lines' => [['description' => 'Jollof Rice (revised)', 'quantity' => 10, 'unit_price' => '21.00']],
        ])->assertCreated();

        $this->assertSame(2, (int) $revised->json('quotation.revision'));
        $this->assertSame('210.00', $revised->json('quotation.total'));
        $this->assertSame('declined', CommercialDocument::query()->findOrFail($first)->status);
        $this->assertSame(2, CommercialDocument::query()->where('corporate_meal_order_id', $order->id)->count());

        // A promotion before acceptance is rejected.
        $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation/promote")->assertStatus(409);
    }

    public function test_expired_quotations_and_unauthorised_responders_are_rejected(): void
    {
        $f = $this->bootstrap();
        $order = $this->createApprovedOrder($f);

        Sanctum::actingAs($f['staff']);
        $quotationId = $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation", [
            'expiry_date' => now()->addDays(2)->toDateString(),
            'lines' => [['description' => 'Jollof Rice', 'quantity' => 10, 'unit_price' => '25.00']],
        ])->assertCreated()->json('quotation.id');
        $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation/issue")->assertOk();

        // A manager holds documents.view only, never documents.accept.
        $manager = $this->corporateCustomer('0247'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $this->addMember($f['organisation'], $manager, OrganisationMembership::ROLE_MANAGER);
        Sanctum::actingAs($manager);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$order->reference}/quotation/respond", [
            'action' => 'accept',
        ])->assertForbidden();

        // The expiry date passes before the representative answers.
        CommercialDocument::query()->whereKey($quotationId)->update(['expiry_date' => now()->subDay()->toDateString()]);
        Sanctum::actingAs($f['owner']);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$order->reference}/quotation/respond", [
            'action' => 'accept',
        ])->assertStatus(409);
        $this->assertSame('expired', CommercialDocument::query()->findOrFail($quotationId)->status);
    }

    public function test_staff_without_the_permission_cannot_quote_and_reasons_are_required(): void
    {
        $f = $this->bootstrap();
        $order = $this->createApprovedOrder($f);

        $viewer = $this->corporateStaff(['corporate_orders.view']);
        Sanctum::actingAs($viewer);
        $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation", [
            'lines' => [['description' => 'Jollof Rice', 'quantity' => 1, 'unit_price' => '25.00']],
        ])->assertForbidden();

        Sanctum::actingAs($f['staff']);
        $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation", [
            'lines' => [['description' => 'Jollof Rice', 'quantity' => 0, 'unit_price' => '25.00']],
        ])->assertStatus(422);
        $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation/issue")->assertStatus(409);

        $quotationId = $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation", [
            'lines' => [['description' => 'Jollof Rice', 'quantity' => 10, 'unit_price' => '25.00']],
        ])->assertCreated()->json('quotation.id');
        $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/quotation/issue")->assertOk();

        // Requesting a revision needs a recorded reason.
        Sanctum::actingAs($f['owner']);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$order->reference}/quotation/respond", [
            'action' => 'decline',
        ])->assertStatus(422);
        $this->assertSame('issued', CommercialDocument::query()->findOrFail($quotationId)->status);
    }
}
