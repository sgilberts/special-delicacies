<?php

namespace Tests\Feature;

use App\Models\CommercialDocument;
use App\Models\CorporateMealOrder;
use App\Models\CorporateMealOrderItem;
use App\Models\OrganisationMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCorporateFixtures;
use Tests\TestCase;

/**
 * Phase 13 — delivery charges per actual delivery occurrence and recipient
 * persistence across service dates, meals and locations.
 */
class CorporateDeliveryAndRecipientTest extends TestCase
{
    use RefreshDatabase, CreatesCorporateFixtures;

    /** @return array<string, mixed> */
    private function bootstrap(): array
    {
        $staff = $this->corporateStaff([
            'weekly_menus.view', 'weekly_menus.manage',
            'corporate_orders.view', 'corporate_orders.manage',
        ]);
        $owner = $this->corporateCustomer('0248'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $organisation = $this->corporateOrganisation($owner, 'Delivery Client Ltd', OrganisationMembership::ROLE_OWNER);

        $jollof = $this->corporateMenuItem('Jollof Rice', '25.00');
        $salad = $this->corporateMenuItem('Garden Salad', '10.00');
        $menu = $this->publishedMenu($staff, [
            ['menu_item_id' => $jollof->id, 'unit_price' => '25.00', 'available_days' => [1, 2, 3, 4, 5]],
            ['menu_item_id' => $salad->id, 'unit_price' => '10.00', 'available_days' => [1, 2, 3, 4, 5]],
        ]);

        return [
            'staff' => $staff,
            'owner' => $owner,
            'organisation' => $organisation,
            'menu' => $menu->fresh('items'),
            'jollof' => $menu->fresh('items')->items->firstWhere('name', 'Jollof Rice'),
            'salad' => $menu->fresh('items')->items->firstWhere('name', 'Garden Salad'),
            'monday' => $this->nextMonday(),
            'tuesday' => $this->nextMonday()->addDay(),
        ];
    }

    public function test_each_delivered_service_date_at_its_own_location_is_one_charge(): void
    {
        $f = $this->bootstrap();
        $east = $this->corporateZone('20.00');
        $airport = $this->corporateZone('35.00');

        Sanctum::actingAs($f['owner']);
        $response = $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", [
            'weekly_menu_id' => $f['menu']->id,
            'fulfilment_method' => 'delivery',
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0244000111',
            'days' => [
                [
                    'service_date' => $f['monday']->toDateString(),
                    'fulfilment_method' => 'delivery',
                    'delivery_zone_id' => $east->id,
                    'delivery_address' => '12 East Legon Road',
                    'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 10, 'recipient_name' => 'Kofi Boateng']],
                ],
                [
                    'service_date' => $f['tuesday']->toDateString(),
                    'fulfilment_method' => 'delivery',
                    'delivery_zone_id' => $airport->id,
                    'delivery_address' => '5 Airport Residential Close',
                    'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 10, 'recipient_name' => 'Kofi Boateng']],
                ],
            ],
        ])->assertCreated();

        // 2 × (10 × 25.00) meals + 20.00 + 35.00 deliveries = 555.00.
        $response->assertJsonPath('data.subtotal', '500.00')
            ->assertJsonPath('data.delivery_fee', '55.00')
            ->assertJsonPath('data.total', '555.00')
            ->assertJsonCount(2, 'data.delivery_breakdown')
            ->assertJsonPath('data.delivery_breakdown.0.delivery_zone', $east->name)
            ->assertJsonPath('data.delivery_breakdown.1.delivery_zone', $airport->name);

        $order = CorporateMealOrder::query()->latest('id')->firstOrFail();
        $this->assertSame('55.00', (string) $order->delivery_fee);
        $this->assertSame('555.00', (string) $order->order->total);

        Sanctum::actingAs($f['staff']);
        $invoiceId = $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/invoice")->assertCreated()->json('invoice.id');
        $invoice = CommercialDocument::query()->with('lines')->findOrFail($invoiceId);

        $deliveryLines = $invoice->lines->filter(fn ($line) => str_starts_with((string) $line->description, 'Delivery —'));
        $this->assertCount(2, $deliveryLines);
        $this->assertSame(5500, (int) round($deliveryLines->sum(fn ($line) => (float) $line->line_total) * 100));
        $this->assertSame('555.00', (string) $invoice->total);
    }

    public function test_many_recipients_on_one_date_share_a_single_delivery_charge(): void
    {
        $f = $this->bootstrap();
        $zone = $this->corporateZone('20.00');

        Sanctum::actingAs($f['owner']);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", [
            'weekly_menu_id' => $f['menu']->id,
            'fulfilment_method' => 'delivery',
            'delivery_zone_id' => $zone->id,
            'delivery_address' => '1 Consolidated Avenue',
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0244000111',
            'days' => [[
                'service_date' => $f['monday']->toDateString(),
                'items' => [
                    ['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 1, 'recipient_name' => 'Yaw Owusu'],
                    ['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 1, 'recipient_name' => 'Akosua Asante'],
                    ['weekly_menu_item_id' => $f['salad']->id, 'quantity' => 1, 'recipient_name' => 'Kwame Adjei'],
                ],
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.delivery_fee', '20.00')
            ->assertJsonCount(1, 'data.delivery_breakdown')
            ->assertJsonPath('data.subtotal', '60.00')
            ->assertJsonPath('data.total', '80.00');
    }

    public function test_collection_orders_carry_no_delivery_charge(): void
    {
        $f = $this->bootstrap();

        Sanctum::actingAs($f['owner']);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", [
            'weekly_menu_id' => $f['menu']->id,
            'fulfilment_method' => 'collection',
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0244000111',
            'days' => [[
                'service_date' => $f['monday']->toDateString(),
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 4]],
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.delivery_fee', '0.00')
            ->assertJsonCount(0, 'data.delivery_breakdown')
            ->assertJsonPath('data.total', '100.00');
    }

    public function test_recipients_dates_and_quantities_are_persisted_and_scoped(): void
    {
        $f = $this->bootstrap();
        $zone = $this->corporateZone('20.00');

        Sanctum::actingAs($f['owner']);
        $this->postJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders", [
            'weekly_menu_id' => $f['menu']->id,
            'fulfilment_method' => 'delivery',
            'delivery_zone_id' => $zone->id,
            'delivery_address' => '9 Recipient Road',
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0244000111',
            'days' => [
                [
                    'service_date' => $f['monday']->toDateString(),
                    'items' => [
                        ['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 2, 'recipient_name' => 'Kofi Boateng', 'recipient_phone' => '0201234567'],
                        ['weekly_menu_item_id' => $f['salad']->id, 'quantity' => 1, 'recipient_name' => 'Kofi Boateng'],
                    ],
                ],
                [
                    'service_date' => $f['tuesday']->toDateString(),
                    'items' => [
                        ['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 3, 'recipient_name' => 'Adjoa Mensah'],
                    ],
                ],
            ],
        ])->assertCreated();

        $order = CorporateMealOrder::query()->latest('id')->firstOrFail();
        $this->assertSame($f['organisation']->id, $order->organisation_id);

        $rows = CorporateMealOrderItem::query()->with('day')->whereIn('corporate_meal_order_day_id', $order->days()->pluck('id'))->get();
        $this->assertCount(3, $rows);
        $this->assertSame(2, $rows->firstWhere('recipient_name', 'Kofi Boateng')->quantity);
        $this->assertSame('0201234567', $rows->firstWhere('recipient_name', 'Kofi Boateng')->recipient_phone);
        $this->assertSame(3, $rows->firstWhere('recipient_name', 'Adjoa Mensah')->quantity);
        $this->assertSame($f['tuesday']->toDateString(), $rows->firstWhere('recipient_name', 'Adjoa Mensah')->day->service_date->toDateString());
        $this->assertSame(2, $order->days()->count());

        Sanctum::actingAs($f['owner']);
        $this->getJson("/api/v1/customer/organisations/{$f['organisation']->id}/corporate-orders/{$order->reference}")
            ->assertOk()
            ->assertJsonPath('data.days.0.items.0.recipient_name', 'Kofi Boateng')
            ->assertJsonPath('data.days.1.items.0.recipient_name', 'Adjoa Mensah')
            ->assertJsonMissingPath('data.internal_notes');

        Sanctum::actingAs($f['staff']);
        $this->getJson("/api/v1/admin/corporate-orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.days.0.items.0.recipient_name', 'Kofi Boateng');

        // Another organisation's representative never sees this order.
        $stranger = $this->corporateCustomer('0249'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $other = $this->corporateOrganisation($stranger, 'Other Client Ltd', OrganisationMembership::ROLE_OWNER);
        Sanctum::actingAs($stranger);
        $this->getJson("/api/v1/customer/organisations/{$other->id}/corporate-orders/{$order->reference}")->assertNotFound();
    }
}
