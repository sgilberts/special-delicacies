<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Models\StaffNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/**
 * Post-Phase-25 remediation — the public 1–24 hour selector, the reservation
 * lifecycle guard rails, staff awareness of inbound bookings, and the delivery
 * zone link on a saved customer address.
 */
class PostPhase25ReservationRemediationTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $this->reservationCategory(ReservationCategory::CODE_SEATING_AREA);
        $this->reservationCategory(ReservationCategory::CODE_WHOLE_VENUE);
    }

    // ---------------------------------------------------------------- duration

    public function test_a_one_hour_booking_uses_the_selected_duration(): void
    {
        $table = $this->bookableTable('REM-1', 4);

        $response = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => now()->addDays(4)->toDateString(),
            'start_time' => '18:00',
            'end_time' => null,
            'duration_minutes' => 60,
            'table_ids' => [$table->id],
        ]))->assertCreated();

        $reservation = Reservation::findOrFail($response->json('data.reservation.id'));
        $minutes = (int) Carbon::parse($reservation->starts_at)->diffInMinutes(Carbon::parse($reservation->ends_at));

        $this->assertSame(60, $minutes);
    }

    public function test_a_twenty_four_hour_table_booking_crosses_midnight(): void
    {
        $table = $this->bookableTable('REM-2', 4);
        $date = now()->addDays(5)->toDateString();

        $response = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'start_time' => '18:00',
            'end_time' => null,
            'duration_minutes' => 1440,
            'table_ids' => [$table->id],
        ]))->assertCreated();

        $reservation = Reservation::findOrFail($response->json('data.reservation.id'));
        $starts = Carbon::parse($reservation->starts_at);
        $ends = Carbon::parse($reservation->ends_at);

        $this->assertSame(1440, (int) $starts->diffInMinutes($ends));
        $this->assertSame($date, $starts->toDateString());
        $this->assertSame(Carbon::parse($date)->addDay()->toDateString(), $ends->toDateString());
    }

    public function test_a_duration_below_the_policy_minimum_is_rejected(): void
    {
        $table = $this->bookableTable('REM-3', 4);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => now()->addDays(3)->toDateString(),
            'start_time' => '18:00',
            'end_time' => null,
            'duration_minutes' => 30,
            'table_ids' => [$table->id],
        ]))->assertStatus(409)->assertJsonPath('message', 'Reservations must be at least 60 minutes.');
    }

    public function test_a_duration_longer_than_twenty_four_hours_fails_validation(): void
    {
        $table = $this->bookableTable('REM-4', 4);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => now()->addDays(3)->toDateString(),
            'start_time' => '18:00',
            'end_time' => null,
            'duration_minutes' => 1500,
            'table_ids' => [$table->id],
        ]))->assertStatus(422)->assertJsonValidationErrors('duration_minutes');
    }

    public function test_availability_derives_the_end_from_the_duration(): void
    {
        $response = $this->getJson('/api/v1/reservations/availability?'.http_build_query([
            'date' => now()->addDays(3)->toDateString(),
            'start_time' => '18:00',
            'duration_minutes' => 1440,
            'party_size' => 2,
            'reservation_category' => 'table',
        ]))->assertOk();

        $starts = Carbon::parse($response->json('data.window.starts_at'));
        $ends = Carbon::parse($response->json('data.window.ends_at'));

        $this->assertSame(1440, (int) $starts->diffInMinutes($ends));
    }

    // --------------------------------------------------------------- lifecycle

    public function test_a_pending_reservation_cannot_be_completed_directly(): void
    {
        $staff = $this->staffWith(['reservations.view', 'reservations.manage', 'reservations.approve']);
        $venue = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => now()->addDays(9)->toDateString(),
            'start_time' => '18:00',
            'end_time' => '23:00',
            'party_size' => 20,
        ]))->assertCreated();
        $this->assertSame(Reservation::STATUS_PENDING, $venue->json('data.status'));
        $id = (int) $venue->json('data.reservation.id');

        Sanctum::actingAs($staff);
        $this->postJson("/api/v1/admin/reservations/{$id}/complete")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Only a confirmed reservation can be completed.');

        $this->assertDatabaseHas('reservations', ['id' => $id, 'status' => Reservation::STATUS_PENDING]);
    }

    public function test_a_cancelled_booking_cannot_be_completed(): void
    {
        $staff = $this->staffWith(['reservations.view', 'reservations.manage', 'reservations.cancel']);
        $table = $this->bookableTable('REM-5', 4);
        $id = (int) $this->postJson('/api/v1/reservations', $this->reservationPayload(['table_ids' => [$table->id]]))
            ->assertCreated()->json('data.reservation.id');

        Sanctum::actingAs($staff);
        $this->postJson("/api/v1/admin/reservations/{$id}/cancel", ['reason' => 'Guest called to cancel'])
            ->assertOk()
            ->assertJsonPath('data.status', Reservation::STATUS_CANCELLED);

        $this->postJson("/api/v1/admin/reservations/{$id}/complete")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Only a confirmed reservation can be completed.');
    }

    public function test_the_transition_map_only_completes_from_confirmed(): void
    {
        $reservation = new Reservation(['status' => Reservation::STATUS_PENDING]);
        $this->assertFalse($reservation->canTransitionTo(Reservation::STATUS_COMPLETED));

        $reservation->status = Reservation::STATUS_AWAITING_PAYMENT;
        $this->assertFalse($reservation->canTransitionTo(Reservation::STATUS_COMPLETED));

        $reservation->status = Reservation::STATUS_CONFIRMED;
        $this->assertTrue($reservation->canTransitionTo(Reservation::STATUS_COMPLETED));

        $reservation->status = Reservation::STATUS_COMPLETED;
        $this->assertTrue($reservation->isTerminal());
        $this->assertFalse($reservation->canTransitionTo(Reservation::STATUS_CONFIRMED));
    }

    // ------------------------------------------------------------ notifications

    public function test_an_immediately_confirmed_booking_notifies_the_reservations_desk(): void
    {
        $staff = $this->staffWith(['reservations.view']);
        $table = $this->bookableTable('REM-6', 4);

        $reference = $this->postJson('/api/v1/reservations', $this->reservationPayload(['table_ids' => [$table->id]]))
            ->assertCreated()->json('data.reference');

        $notification = StaffNotification::query()->where('user_id', $staff->id)->first();

        $this->assertNotNull($notification, 'A confirmed booking is still inbound work for the reservations desk.');
        $this->assertSame('reservation.submitted', $notification->event);
        $this->assertStringContainsString($reference, (string) $notification->title);
        $this->assertSame(1, StaffNotification::query()->where('user_id', $staff->id)->count());
    }

    public function test_a_pending_request_notifies_the_reservations_desk_once(): void
    {
        $staff = $this->staffWith(['reservations.view']);

        $reference = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => now()->addDays(10)->toDateString(),
            'start_time' => '18:00',
            'end_time' => '23:00',
            'party_size' => 20,
        ]))->assertCreated()->json('data.reference');

        $this->assertSame(1, StaffNotification::query()->where('user_id', $staff->id)->count());
        $this->assertSame(
            'reservation.submitted',
            StaffNotification::query()->where('user_id', $staff->id)->value('event'),
        );
        $this->assertStringContainsString($reference, (string) StaffNotification::query()->where('user_id', $staff->id)->value('title'));
    }

    public function test_a_seating_area_booking_notifies_the_reservations_desk(): void
    {
        $staff = $this->staffWith(['reservations.view']);
        $area = $this->seatingArea('Garden Terrace', 20);

        $reference = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_ids' => [$area->id],
            'party_size' => 6,
        ]))->assertCreated()->json('data.reference');

        $this->assertSame(1, StaffNotification::query()->where('user_id', $staff->id)->count());
        $this->assertStringContainsString($reference, (string) StaffNotification::query()->where('user_id', $staff->id)->value('title'));
    }

    // ----------------------------------------------------------- address zones

    public function test_an_address_can_be_linked_to_an_active_delivery_zone(): void
    {
        $customer = $this->customer('0205000001');
        $zone = DeliveryZone::create(['name' => 'East Legon', 'delivery_fee' => 15, 'is_active' => true]);
        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/v1/customer/addresses', array_merge($this->addressPayload(), [
            'delivery_zone_id' => $zone->id,
        ]))->assertCreated()
            ->assertJsonPath('data.delivery_zone_id', $zone->id)
            ->assertJsonPath('data.zone_name', 'East Legon');

        $this->assertDatabaseHas('customer_addresses', [
            'id' => $response->json('data.id'),
            'customer_id' => $customer->id,
            'delivery_zone_id' => $zone->id,
        ]);

        $this->getJson('/api/v1/customer/addresses')
            ->assertOk()
            ->assertJsonPath('data.0.zone_name', 'East Legon');
    }

    public function test_an_inactive_delivery_zone_is_rejected(): void
    {
        $customer = $this->customer('0205000002');
        $zone = DeliveryZone::create(['name' => 'Closed Zone', 'delivery_fee' => 0, 'is_active' => false]);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/customer/addresses', array_merge($this->addressPayload(), [
            'delivery_zone_id' => $zone->id,
        ]))->assertStatus(422)->assertJsonValidationErrors('delivery_zone_id');
    }

    public function test_an_address_can_be_saved_without_a_delivery_zone(): void
    {
        $customer = $this->customer('0205000003');
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/customer/addresses', $this->addressPayload())
            ->assertCreated()
            ->assertJsonPath('data.delivery_zone_id', null)
            ->assertJsonPath('data.zone_name', null);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, mixed> */
    private function addressPayload(array $overrides = []): array
    {
        return array_merge([
            'label' => 'Home',
            'contact_name' => 'Amina Mensah',
            'contact_phone' => '0201234567',
            'address_line' => '12 Independence Avenue',
            'area' => 'Cantonments',
            'city' => 'Accra',
            'region' => 'Greater Accra',
        ], $overrides);
    }

    private function customer(string $phone): Customer
    {
        return Customer::create([
            'name' => 'Remediation Customer '.$phone,
            'phone' => $phone,
            'email' => $phone.'@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
    }
}
