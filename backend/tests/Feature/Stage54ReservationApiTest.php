<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Reservation;
use App\Models\ReservationTableAllocation;
use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueOperatingHour;
use App\Services\ReservationAllocationGuard;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Stage 5.4 — lifecycle API, permissions and error mapping (items 2, 32–36).
 */
class Stage54ReservationApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/admin/reservations';
    private const DATE = '2026-12-24';

    private User $admin;

    private User $waiter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('slug', 'admin')->first());

        $this->waiter = User::factory()->create();
        $this->waiter->roles()->attach(Role::where('slug', 'waiter-waitress')->first());
    }

    private function venue(): Venue
    {
        $venue = Venue::create([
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

    private function table(Venue $venue, string $number = 'T1'): RestaurantTable
    {
        return RestaurantTable::create([
            'table_number' => $number,
            'venue_id' => $venue->id,
            'capacity' => 4,
            'is_active' => true,
            'operational_status' => RestaurantTable::OPERATIONAL_AVAILABLE,
            'reservation_eligible' => true,
        ]);
    }

    private function customer(string $phone = '0209000001', string $name = 'Ama Mensah'): Customer
    {
        return Customer::create([
            'name' => $name,
            'email' => $phone.'@example.test',
            'phone' => $phone,
            'password' => 'Secret123!',
        ]);
    }

    /**
     * @param  list<int>  $tableIds
     * @return array<string, mixed>
     */
    private function payload(Venue $venue, Customer $customer, array $tableIds, array $overrides = []): array
    {
        return $overrides + [
            'customer_id' => $customer->id,
            'venue_id' => $venue->id,
            'reservation_date' => self::DATE,
            'start_time' => '19:00',
            'end_time' => '21:00',
            'guest_count' => 4,
            'table_ids' => $tableIds,
        ];
    }

    // ----------------------------------------------------------- security

    public function test_32_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson(self::BASE)->assertStatus(401);
        $this->postJson(self::BASE, [])->assertStatus(401);
        $this->postJson(self::BASE.'/1/confirm')->assertStatus(401);
    }

    public function test_33_authenticated_staff_without_the_permission_are_denied(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        Sanctum::actingAs($this->waiter);

        $this->getJson(self::BASE)->assertStatus(403);
        $this->postJson(self::BASE, $this->payload($venue, $this->customer(), [$table->id]))->assertStatus(403);

        // Nothing was written by the refused attempt.
        $this->assertSame(0, Reservation::query()->count());
    }

    public function test_34_an_authorised_admin_can_run_the_lifecycle(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);
        $customer = $this->customer();

        Sanctum::actingAs($this->admin);

        $created = $this->postJson(self::BASE, $this->payload($venue, $customer, [$table->id]))
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', Reservation::STATUS_REQUESTED)
            ->assertJsonPath('data.customer.id', $customer->id)
            ->assertJsonPath('data.venue.id', $venue->id)
            ->assertJsonPath('data.tables.0.table_id', $table->id);

        $id = (int) $created->json('data.id');

        $this->getJson(self::BASE.'/'.$id)
            ->assertOk()
            ->assertJsonPath('data.allowed_transitions.0', Reservation::STATUS_UNDER_REVIEW)
            ->assertJsonPath('data.status_history.0.action', 'created');

        $this->postJson(self::BASE.'/'.$id.'/confirm', ['reason' => 'Confirmed by phone.'])
            ->assertOk()
            ->assertJsonPath('data.status', Reservation::STATUS_CONFIRMED)
            ->assertJsonPath('data.status_history.1.action', 'confirmed');

        $this->postJson(self::BASE.'/'.$id.'/reschedule', [
            'reservation_date' => '2026-12-26',
            'start_time' => '18:00',
            'end_time' => '20:00',
        ])->assertOk()->assertJsonPath('data.reservation_date', '2026-12-26');

        $this->putJson(self::BASE.'/'.$id, ['internal_notes' => 'Allergy: shellfish.'])
            ->assertOk()
            ->assertJsonPath('data.internal_notes', 'Allergy: shellfish.');

        $this->getJson(self::BASE.'?status=confirmed&search='.$customer->phone)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $id);

        $this->postJson(self::BASE.'/'.$id.'/cancel', ['reason' => 'Guest called to cancel.'])
            ->assertOk()
            ->assertJsonPath('data.status', Reservation::STATUS_CANCELLED)
            ->assertJsonPath('data.allocations.0.released_at', fn ($value) => $value !== null);

        // The rescheduled allocation was released and the cancelled replacement
        // released too: nothing on this reservation still holds a table.
        $this->assertSame(0, ReservationTableAllocation::query()->whereNull('released_at')->count());
        $this->assertSame(2, ReservationTableAllocation::query()->count());
    }

    public function test_35_a_customer_account_cannot_reach_the_staff_endpoints(): void
    {
        Sanctum::actingAs($this->customer('0209000777'));

        $this->getJson(self::BASE)->assertStatus(403);
    }

    // --------------------------------------------------------- validation

    public function test_2_missing_required_fields_are_rejected(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson(self::BASE, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer_id', 'venue_id', 'reservation_date', 'start_time', 'end_time', 'guest_count', 'table_ids']);
    }

    public function test_4_unknown_venue_and_customer_are_rejected(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);
        $customer = $this->customer();

        Sanctum::actingAs($this->admin);

        $this->postJson(self::BASE, $this->payload($venue, $customer, [$table->id], ['venue_id' => 999999]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('venue_id');

        $this->postJson(self::BASE, $this->payload($venue, $customer, [$table->id], ['customer_id' => 999999]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('customer_id');

        $this->postJson(self::BASE, $this->payload($venue, $customer, [$table->id], ['table_ids' => [999999]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('table_ids.0');
    }

    public function test_3_an_invalid_period_is_rejected(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        Sanctum::actingAs($this->admin);

        $this->postJson(self::BASE, $this->payload($venue, $this->customer(), [$table->id], [
            'start_time' => '21:00',
            'end_time' => '19:00',
        ]))->assertStatus(422)->assertJsonValidationErrors('end_time');
    }

    public function test_an_unknown_reservation_returns_a_json_404(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson(self::BASE.'/999999')
            ->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    // ------------------------------------------- conflict mapping (409) & 36

    public function test_a_lost_allocation_is_reported_as_409_with_a_stable_reason_code(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);
        $first = $this->customer('0209000001', 'First Guest');

        Sanctum::actingAs($this->admin);

        $this->postJson(self::BASE, $this->payload($venue, $first, [$table->id]))->assertStatus(201);

        $second = $this->customer('0209000002', 'Second Guest');

        $this->postJson(self::BASE, $this->payload($venue, $second, [$table->id]))
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', ReservationAllocationGuard::REASON_RESERVATION_CONFLICT);
    }

    public function test_36_a_conflict_response_does_not_expose_another_customers_reservation(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);
        $holder = $this->customer('0209111111', 'Confidential Holder');

        Sanctum::actingAs($this->admin);

        $existing = $this->postJson(self::BASE, $this->payload($venue, $holder, [$table->id]))
            ->assertStatus(201);

        $existingReference = (string) $existing->json('data.reference');

        $response = $this->postJson(
            self::BASE,
            $this->payload($venue, $this->customer('0209222222', 'Later Guest'), [$table->id])
        )->assertStatus(409);

        $body = (string) $response->getContent();

        $this->assertStringNotContainsString($existingReference, $body);
        $this->assertStringNotContainsString('Confidential Holder', $body);
        $this->assertStringNotContainsString('0209111111', $body);

        // The conflict payload carries only the stable code and a safe message.
        $this->assertSame(['success', 'code', 'message'], array_keys($response->json()));
    }

    public function test_a_terminal_reservation_cannot_be_confirmed_through_the_api(): void
    {
        $venue = $this->venue();
        $table = $this->table($venue);

        Sanctum::actingAs($this->admin);

        $id = (int) $this->postJson(self::BASE, $this->payload($venue, $this->customer(), [$table->id]))
            ->assertStatus(201)
            ->json('data.id');

        $this->postJson(self::BASE.'/'.$id.'/cancel', ['reason' => 'Cancelled before confirmation.'])
            ->assertOk();

        $this->postJson(self::BASE.'/'.$id.'/confirm')
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_transition')
            ->assertJsonPath('from_status', Reservation::STATUS_CANCELLED);
    }

    public function test_a_conflicting_reschedule_is_reported_as_409_and_keeps_the_original_allocation(): void
    {
        $venue = $this->venue();
        $original = $this->table($venue, 'T1');
        $taken = $this->table($venue, 'T2');

        Sanctum::actingAs($this->admin);

        $id = (int) $this->postJson(self::BASE, $this->payload($venue, $this->customer('0209000001', 'Mover'), [$original->id]))
            ->assertStatus(201)
            ->json('data.id');

        $this->postJson(self::BASE, $this->payload($venue, $this->customer('0209000002', 'Sitter'), [$taken->id]))
            ->assertStatus(201);

        $this->postJson(self::BASE.'/'.$id.'/reschedule', ['table_ids' => [$taken->id]])
            ->assertStatus(409)
            ->assertJsonPath('code', ReservationAllocationGuard::REASON_RESERVATION_CONFLICT);

        $detail = $this->getJson(self::BASE.'/'.$id)->assertOk();

        $this->assertSame($original->id, (int) $detail->json('data.tables.0.table_id'));
        $this->assertNull($detail->json('data.tables.0.released_at') ?? null);
        $this->assertCount(1, $detail->json('data.tables'));
    }
}
