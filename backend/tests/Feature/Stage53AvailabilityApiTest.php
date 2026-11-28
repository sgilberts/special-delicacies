<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Reservation;
use App\Models\ReservationTableAllocation;
use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueOperatingHour;
use Database\Seeders\RestaurantSettingSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Stage 5.3 — availability API, permissions and input validation (9G).
 */
class Stage53AvailabilityApiTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/admin/reservations/availability';
    private const DATE = '2026-12-24';

    private User $admin;
    private User $waiter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(RestaurantSettingSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('slug', 'admin')->first());

        $this->waiter = User::factory()->create();
        $this->waiter->roles()->attach(Role::where('slug', 'waiter-waitress')->first());
    }

    private function venue(array $overrides = []): Venue
    {
        $venue = Venue::create($overrides + [
            'name' => 'Main Dining Room',
            'code' => 'MAIN',
            'venue_type' => Venue::TYPE_DINING_AREA,
            'operational_status' => Venue::STATUS_ACTIVE,
            'reservation_enabled' => true,
        ]);

        for ($day = 0; $day <= 6; $day++) {
            VenueOperatingHour::create([
                'venue_id' => $venue->id,
                'day_of_week' => $day,
                'opens_at' => '11:00',
                'closes_at' => '22:00',
                'is_closed' => false,
            ]);
        }

        return $venue;
    }

    private function table(Venue $venue, string $number = 'T1', int $capacity = 4): RestaurantTable
    {
        return RestaurantTable::create([
            'table_number' => $number,
            'venue_id' => $venue->id,
            'capacity' => $capacity,
            'is_active' => true,
        ]);
    }

    private function availabilityQuery(array $overrides = []): array
    {
        return $overrides + [
            'venue_id' => 1,
            'date' => self::DATE,
            'start_time' => '19:00',
            'end_time' => '21:00',
            'party_size' => 4,
        ];
    }

    public function test_unauthenticated_access_is_rejected(): void
    {
        $this->getJson(self::ENDPOINT.'?'.http_build_query($this->availabilityQuery()))->assertStatus(401);
    }

    public function test_staff_without_the_availability_permission_are_denied(): void
    {
        $venue = $this->venue();
        $this->table($venue);

        Sanctum::actingAs($this->waiter);

        $this->getJson(self::ENDPOINT.'?'.http_build_query($this->availabilityQuery(['venue_id' => $venue->id])))
            ->assertStatus(403);
    }

    public function test_authorised_staff_can_retrieve_availability(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        Sanctum::actingAs($this->admin);

        $response = $this->getJson(self::ENDPOINT.'?'.http_build_query($this->availabilityQuery(['venue_id' => $venue->id])))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.counts.eligible', 1)
            ->assertJsonPath('data.party_size', 4)
            ->assertJsonPath('data.period.date', self::DATE);

        $this->assertSame($table->id, $response->json('data.eligible_tables.0.id'));
    }

    public function test_invalid_input_is_rejected(): void
    {
        $venue = $this->venue();
        Sanctum::actingAs($this->admin);

        $cases = [
            'missing venue' => ['venue_id' => null],
            'unknown venue' => ['venue_id' => 999999],
            'malformed date' => ['date' => '24-12-2026'],
            'malformed start time' => ['start_time' => '7pm'],
            'malformed end time' => ['end_time' => '25:00'],
            'zero party size' => ['party_size' => 0],
            'negative party size' => ['party_size' => -2],
            'non numeric party size' => ['party_size' => 'four'],
        ];

        foreach ($cases as $label => $overrides) {
            $query = array_filter(
                array_merge($this->availabilityQuery(['venue_id' => $venue->id]), $overrides),
                fn ($value) => $value !== null
            );

            $this->getJson(self::ENDPOINT.'?'.http_build_query($query))
                ->assertStatus(422, "Case [{$label}] should be rejected.");
        }
    }

    public function test_end_time_not_after_start_time_is_rejected(): void
    {
        $venue = $this->venue();
        Sanctum::actingAs($this->admin);

        $this->getJson(self::ENDPOINT.'?'.http_build_query($this->availabilityQuery([
            'venue_id' => $venue->id,
            'start_time' => '21:00',
            'end_time' => '19:00',
        ])))->assertStatus(422)->assertJsonValidationErrors('end_time');

        $this->getJson(self::ENDPOINT.'?'.http_build_query($this->availabilityQuery([
            'venue_id' => $venue->id,
            'start_time' => '19:00',
            'end_time' => '19:00',
        ])))->assertStatus(422)->assertJsonValidationErrors('end_time');
    }

    public function test_ineligible_venue_is_rejected(): void
    {
        $venue = $this->venue(['reservation_enabled' => false]);
        Sanctum::actingAs($this->admin);

        $this->getJson(self::ENDPOINT.'?'.http_build_query($this->availabilityQuery(['venue_id' => $venue->id])))
            ->assertStatus(422)
            ->assertJsonPath('code', 'venue_not_eligible');
    }

    public function test_response_does_not_expose_customer_or_order_information(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        $reservation = Reservation::create([
            'reference' => 'RES-SECRET-1',
            'venue_id' => $venue->id,
            'category' => Reservation::CATEGORY_SINGLE_TABLE,
            'reservation_date' => self::DATE,
            'start_time' => '19:00',
            'end_time' => '21:00',
            'guest_count' => 4,
            'requested_table_count' => 1,
            'status' => Reservation::STATUS_CONFIRMED,
        ]);

        ReservationTableAllocation::create([
            'reservation_id' => $reservation->id,
            'restaurant_table_id' => $table->id,
            'occupancy_start' => self::DATE.' 19:00:00',
            'occupancy_end' => self::DATE.' 21:00:00',
        ]);

        Order::create([
            'order_number' => 'ORD-SECRET-1',
            'order_type' => Order::TYPE_DINE_IN,
            'restaurant_table_id' => $table->id,
            'customer_name' => 'Confidential Guest',
            'customer_phone' => '0209000777',
            'status' => Order::STATUS_PREPARING,
            'subtotal' => 50,
            'total' => 50,
        ]);

        Sanctum::actingAs($this->admin);

        $response = $this->getJson(self::ENDPOINT.'?'.http_build_query($this->availabilityQuery(['venue_id' => $venue->id])))
            ->assertOk();

        $body = $response->getContent();

        $this->assertIsString($body);
        $this->assertStringNotContainsString('ORD-SECRET-1', $body);
        $this->assertStringNotContainsString('RES-SECRET-1', $body);
        $this->assertStringNotContainsString('Confidential Guest', $body);
        $this->assertStringNotContainsString('0209000777', $body);

        // Only stable reason codes and generic messages explain an exclusion.
        $reasons = $response->json('data.unavailable_tables.0.reasons');
        $this->assertIsArray($reasons);
        foreach ($reasons as $reason) {
            $this->assertSame(['code', 'message'], array_keys($reason));
        }
    }
}
