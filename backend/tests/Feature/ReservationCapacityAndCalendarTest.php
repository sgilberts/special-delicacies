<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\ReservationAllocation;
use App\Models\ReservationCategory;
use App\Models\RestaurantSetting;
use App\Models\SeatingArea;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/**
 * Phase 28 — multiple seating areas, authoritative capacity, whole-venue
 * capacity, the venue calendar and the reference/contact lookup.
 */
class ReservationCapacityAndCalendarTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $this->reservationCategory(ReservationCategory::CODE_SEATING_AREA);
        $this->reservationCategory(ReservationCategory::CODE_WHOLE_VENUE, ['requires_approval' => false]);
        RestaurantSetting::setValue('operating_hours', '11:00 - 22:00', 'operations');
    }

    public function test_multiple_seating_areas_are_booked_with_their_combined_capacity(): void
    {
        $areas = collect([
            $this->seatingArea('Indoor Dining', 4),
            $this->seatingArea('Garden Area', 4),
            $this->seatingArea('VIP Area', 4),
        ]);

        $response = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_ids' => $areas->pluck('id')->all(),
            'party_size' => 12,
        ]))->assertCreated();

        $reservation = Reservation::where('reference', $response->json('data.reference'))->firstOrFail();
        $this->assertSame(3, ReservationAllocation::where('reservation_id', $reservation->id)->count());
        $this->assertCount(3, $response->json('data.reservation.seating_areas'));
    }

    public function test_a_party_larger_than_the_combined_capacity_is_rejected(): void
    {
        $areas = collect([
            $this->seatingArea('Indoor Dining', 4),
            $this->seatingArea('Garden Area', 4),
            $this->seatingArea('VIP Area', 4),
        ]);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_ids' => $areas->pluck('id')->all(),
            'party_size' => 13,
        ]))->assertStatus(409);

        $this->assertSame(0, Reservation::count());
    }

    public function test_capacity_submitted_by_the_client_is_ignored(): void
    {
        $area = $this->seatingArea('Terrace', 4);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_ids' => [$area->id],
            'party_size' => 9,
            'capacity' => 40,
            'combined_capacity' => 40,
        ]))->assertStatus(409);
    }

    public function test_inactive_and_unknown_areas_are_rejected(): void
    {
        $active = $this->seatingArea('Indoor', 6);
        $inactive = $this->seatingArea('Closed Room', 6, ['is_active' => false]);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_ids' => [$active->id, $inactive->id],
            'party_size' => 4,
        ]))->assertStatus(409);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_ids' => [$active->id, 999999],
            'party_size' => 4,
        ]))->assertStatus(409);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_ids' => [],
            'party_size' => 4,
        ]))->assertStatus(409);
    }

    public function test_the_single_legacy_area_field_still_works(): void
    {
        $area = $this->seatingArea('Indoor', 6);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_id' => $area->id,
            'party_size' => 4,
        ]))->assertCreated();
    }

    public function test_whole_venue_capacity_is_enforced_from_persisted_configuration(): void
    {
        $this->reservationPolicy([
            'venue_capacity' => 80,
            'venue_booking_enabled' => '1',
        ]);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'party_size' => 81,
        ]))->assertStatus(409);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'party_size' => 80,
        ]))->assertCreated();
    }

    public function test_whole_venue_booking_can_be_closed_by_staff(): void
    {
        $this->reservationPolicy(['venue_booking_enabled' => '0']);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'party_size' => 10,
        ]))->assertStatus(409);
    }

    public function test_the_venue_calendar_distinguishes_partial_and_full_days(): void
    {
        $partialDate = now()->addDays(5)->toDateString();
        $fullDate = now()->addDays(6)->toDateString();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => $partialDate,
            'start_time' => '18:00',
            'end_time' => '20:00',
            'party_size' => 30,
        ]))->assertCreated();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => $fullDate,
            'start_time' => '11:00',
            'end_time' => '22:00',
            'party_size' => 30,
        ]))->assertCreated();

        $calendar = $this->getJson('/api/v1/reservations/venue-calendar?from='.$partialDate.'&to='.$fullDate)
            ->assertOk()
            ->json('data');

        $this->assertSame('11:00', $calendar['opening_hours']['open']);
        $byDate = collect($calendar['dates'])->keyBy('date');
        $this->assertSame('partially_booked', $byDate[$partialDate]['status']);
        $this->assertSame('booked', $byDate[$fullDate]['status']);
        $this->assertCount(1, $byDate[$partialDate]['bookings']);
    }

    public function test_the_venue_day_lists_occupied_and_available_periods(): void
    {
        $date = now()->addDays(7)->toDateString();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => $date,
            'start_time' => '15:00',
            'end_time' => '18:00',
            'party_size' => 20,
        ]))->assertCreated();

        $day = $this->getJson('/api/v1/reservations/venue-day?date='.$date)->assertOk()->json('data');

        $this->assertCount(1, $day['occupied']);
        $this->assertNotEmpty($day['available']);
        // 11:00–15:00 and 18:00–22:00 remain available around the booking.
        $this->assertSame('11:00', substr($day['available'][0]['starts_at'], 11, 5));
    }

    public function test_a_cancelled_booking_releases_the_venue_calendar(): void
    {
        $date = now()->addDays(8)->toDateString();
        $staff = $this->staffWith(['reservations.cancel']);

        $created = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => $date,
            'start_time' => '11:00',
            'end_time' => '22:00',
            'party_size' => 20,
        ]))->assertCreated();

        $reservation = Reservation::where('reference', $created->json('data.reference'))->firstOrFail();
        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/v1/admin/reservations/{$reservation->id}/cancel", ['reason' => 'Owner event'])
            ->assertOk();

        $calendar = $this->getJson('/api/v1/reservations/venue-calendar?from='.$date.'&to='.$date)->json('data');
        $this->assertSame('available', $calendar['dates'][0]['status']);
    }

    public function test_lookup_requires_the_reference_and_matching_contact(): void
    {
        $area = $this->seatingArea('Indoor', 10);
        $created = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_ids' => [$area->id],
            'contact_email' => 'Guest@Example.test',
            'contact_phone' => '+233 24 400 0001',
        ]))->assertCreated();

        $reference = $created->json('data.reference');

        $this->postJson('/api/v1/reservations/lookup', ['reference' => $reference, 'contact' => 'guest@example.test'])
            ->assertOk()
            ->assertJsonPath('data.reference', $reference);

        $this->postJson('/api/v1/reservations/lookup', ['reference' => $reference, 'contact' => '0244000001'])
            ->assertOk();

        $this->postJson('/api/v1/reservations/lookup', ['reference' => $reference, 'contact' => 'someone@else.test'])
            ->assertNotFound();

        $this->postJson('/api/v1/reservations/lookup', ['reference' => $reference])
            ->assertStatus(422);
    }

    public function test_configuration_exposes_area_images_and_venue_capacity(): void
    {
        $area = $this->seatingArea('Garden', 8, ['image_path' => 'seating-areas/garden.jpg']);
        $this->reservationPolicy(['venue_capacity' => 120, 'venue_name' => 'The Pavilion']);

        $config = $this->getJson('/api/v1/reservations/config')->assertOk()->json('data');

        $this->assertSame('The Pavilion', $config['venue']['name']);
        $this->assertSame(120, $config['venue']['capacity']);
        $payload = collect($config['areas'])->firstWhere('id', $area->id);
        $this->assertStringContainsString('seating-areas/garden.jpg', $payload['image_url']);
    }
}
