<?php

namespace Tests\Feature;

use App\Models\CommercialDocument;
use App\Models\CorporateMealOrder;
use App\Models\CorporateMealOrderDay;
use App\Models\OrganisationMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCorporateFixtures;
use Tests\TestCase;

/**
 * Phase 13 — several actual delivery occurrences on the same service date.
 *
 * A delivery charge follows the actual trip, not the employee or the calendar
 * date: two locations on one Monday are two deliveries, while many employees at
 * one location on one Monday share a single delivery charge.
 */
class CorporateMultiLocationDeliveryTest extends TestCase
{
    use RefreshDatabase, CreatesCorporateFixtures;

    /** @return array<string, mixed> */
    private function bootstrap(): array
    {
        $staff = $this->corporateStaff([
            'weekly_menus.view', 'weekly_menus.manage',
            'corporate_orders.view', 'corporate_orders.manage',
        ]);
        $owner = $this->corporateCustomer('0247'.str_pad((string) random_int(0, 9999999), 7, '0'));
        $organisation = $this->corporateOrganisation($owner, 'Multi Site Ltd', OrganisationMembership::ROLE_OWNER);

        $jollof = $this->corporateMenuItem('Jollof Rice', '25.00');
        $menu = $this->publishedMenu($staff, [
            ['menu_item_id' => $jollof->id, 'unit_price' => '25.00', 'available_days' => [1, 2, 3, 4, 5]],
        ]);

        return [
            'staff' => $staff,
            'owner' => $owner,
            'organisation' => $organisation,
            'menu' => $menu->fresh('items'),
            'jollof' => $menu->fresh('items')->items->firstWhere('name', 'Jollof Rice'),
            'monday' => $this->nextMonday(),
            'tuesday' => $this->nextMonday()->addDay(),
        ];
    }

    /** @param array<string, mixed> $fixture */
    private function submit(array $fixture, array $days, array $overrides = [])
    {
        Sanctum::actingAs($fixture['owner']);

        return $this->postJson("/api/v1/customer/organisations/{$fixture['organisation']->id}/corporate-orders", array_merge([
            'weekly_menu_id' => $fixture['menu']->id,
            'fulfilment_method' => 'delivery',
            'contact_name' => 'Ama Mensah',
            'contact_phone' => '0244000111',
            'days' => $days,
        ], $overrides));
    }

    public function test_two_locations_on_one_date_are_two_delivery_occurrences(): void
    {
        $f = $this->bootstrap();
        $east = $this->corporateZone('20.00');
        $airport = $this->corporateZone('35.00');

        // Scenario C: Monday at Location A, Monday at Location B, Tuesday at A.
        $response = $this->submit($f, [
            [
                'service_date' => $f['monday']->toDateString(),
                'delivery_zone_id' => $east->id,
                'delivery_address' => '12 East Legon Road',
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 10, 'recipient_name' => 'Kofi Boateng']],
            ],
            [
                'service_date' => $f['monday']->toDateString(),
                'delivery_zone_id' => $airport->id,
                'delivery_address' => '5 Airport Residential Close',
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 5, 'recipient_name' => 'Adjoa Mensah']],
            ],
            [
                'service_date' => $f['tuesday']->toDateString(),
                'delivery_zone_id' => $east->id,
                'delivery_address' => '12 East Legon Road',
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 10, 'recipient_name' => 'Kofi Boateng']],
            ],
        ])->assertCreated();

        // 25 meals × 25.00 = 625.00 meals, plus 20.00 + 35.00 + 20.00 = 75.00 delivery.
        $response->assertJsonPath('data.subtotal', '625.00')
            ->assertJsonPath('data.delivery_fee', '75.00')
            ->assertJsonPath('data.total', '700.00')
            ->assertJsonPath('data.service_date_count', 2)
            ->assertJsonCount(3, 'data.days')
            ->assertJsonCount(3, 'data.delivery_breakdown')
            ->assertJsonPath('data.delivery_breakdown.0.delivery_address', '12 East Legon Road')
            ->assertJsonPath('data.delivery_breakdown.1.delivery_address', '5 Airport Residential Close')
            ->assertJsonPath('data.delivery_breakdown.2.delivery_address', '12 East Legon Road');

        $order = CorporateMealOrder::query()->latest('id')->firstOrFail();
        $this->assertSame('75.00', (string) $order->delivery_fee);
        $this->assertSame(3, $order->days()->count());
        $this->assertSame(2, $order->days()->distinct()->count('service_date'));
        $this->assertSame(3, $order->days()->distinct()->count('occurrence_key'));

        // Recipients stay attached to the delivery occurrence they belong to.
        $airportDay = CorporateMealOrderDay::query()
            ->where('corporate_meal_order_id', $order->id)
            ->where('delivery_address', '5 Airport Residential Close')
            ->with('items')
            ->firstOrFail();
        $this->assertSame('Adjoa Mensah', $airportDay->items->first()->recipient_name);
        $this->assertSame(5, $airportDay->items->first()->quantity);
        $this->assertSame('35.00', (string) $airportDay->delivery_fee);

        $eastDays = CorporateMealOrderDay::query()
            ->where('corporate_meal_order_id', $order->id)
            ->where('delivery_address', '12 East Legon Road')
            ->get();
        $this->assertCount(2, $eastDays);
        $this->assertSame(4000, (int) round($eastDays->sum(fn ($day) => (float) $day->delivery_fee) * 100));
    }

    public function test_each_occurrence_is_invoiced_as_its_own_traceable_delivery_line(): void
    {
        $f = $this->bootstrap();
        $east = $this->corporateZone('20.00');
        $airport = $this->corporateZone('35.00');

        $this->submit($f, [
            [
                'service_date' => $f['monday']->toDateString(),
                'delivery_zone_id' => $east->id,
                'delivery_address' => '12 East Legon Road',
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 4]],
            ],
            [
                'service_date' => $f['monday']->toDateString(),
                'delivery_zone_id' => $airport->id,
                'delivery_address' => '5 Airport Residential Close',
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 6]],
            ],
        ])->assertCreated();

        $order = CorporateMealOrder::query()->with('days')->latest('id')->firstOrFail();

        Sanctum::actingAs($f['staff']);
        $invoiceId = $this->postJson("/api/v1/admin/corporate-orders/{$order->id}/invoice")
            ->assertCreated()
            ->json('invoice.id');

        $invoice = CommercialDocument::query()->with('lines')->findOrFail($invoiceId);
        $deliveryLines = $invoice->lines->filter(fn ($line) => str_starts_with((string) $line->description, 'Delivery —'));

        $this->assertCount(2, $deliveryLines);
        $this->assertSame(5500, (int) round($deliveryLines->sum(fn ($line) => (float) $line->line_total) * 100));
        // 10 meals × 25.00 = 250.00 plus 20.00 + 35.00 delivery.
        $this->assertSame('305.00', (string) $invoice->total);

        // Each delivery charge names the occurrence it belongs to.
        foreach ($order->days as $day) {
            $matching = $deliveryLines->first(fn ($line) => str_contains((string) $line->detail, 'occurrence #'.$day->id));
            $this->assertNotNull($matching, 'Delivery occurrence '.$day->id.' has no invoice line.');
            $this->assertSame((string) $day->delivery_address, explode(' · occurrence', (string) $matching->detail)[0]);
        }
    }

    public function test_the_same_location_twice_on_one_date_is_rejected(): void
    {
        $f = $this->bootstrap();
        $zone = $this->corporateZone('20.00');

        $occurrence = [
            'service_date' => $f['monday']->toDateString(),
            'delivery_zone_id' => $zone->id,
            'delivery_address' => '12 East Legon Road',
            'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 2]],
        ];

        $this->submit($f, [$occurrence, $occurrence])
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertSame(0, CorporateMealOrder::query()->count());
    }

    public function test_collection_and_delivery_can_share_one_service_date(): void
    {
        $f = $this->bootstrap();
        $zone = $this->corporateZone('20.00');

        $this->submit($f, [
            [
                'service_date' => $f['monday']->toDateString(),
                'fulfilment_method' => 'delivery',
                'delivery_zone_id' => $zone->id,
                'delivery_address' => '12 East Legon Road',
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 3, 'recipient_name' => 'Kofi Boateng']],
            ],
            [
                'service_date' => $f['monday']->toDateString(),
                'fulfilment_method' => 'collection',
                'items' => [['weekly_menu_item_id' => $f['jollof']->id, 'quantity' => 2, 'recipient_name' => 'Adjoa Mensah']],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.subtotal', '125.00')
            ->assertJsonPath('data.delivery_fee', '20.00')
            ->assertJsonPath('data.total', '145.00')
            ->assertJsonCount(1, 'data.delivery_breakdown')
            ->assertJsonCount(2, 'data.days');

        $order = CorporateMealOrder::query()->latest('id')->firstOrFail();
        $this->assertSame(1, $order->days()->where('fulfilment_method', 'collection')->count());
        $this->assertSame(1, $order->days()->where('fulfilment_method', 'delivery')->count());
    }
}
