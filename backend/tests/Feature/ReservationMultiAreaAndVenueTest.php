<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\ReservationAllocation;
use App\Models\ReservationCategory;
use App\Models\SeatingAreaImage;
use App\Services\ReservationSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/**
 * Phase 15 follow-up — bookings that combine several seating areas, the
 * authoritative whole-venue capacity and the public venue calendar.
 */
class ReservationMultiAreaAndVenueTest extends TestCase
{
    use CreatesReservationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $this->reservationCategory(ReservationCategory::CODE_SEATING_AREA);
        $this->reservationCategory(ReservationCategory::CODE_WHOLE_VENUE);
    }

    /** @param array<int, int> $areaIds */
    private function areaBooking(array $areaIds, int $partySize, array $overrides = []): array
    {
        return $this->reservationPayload(array_merge([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_ids' => $areaIds,
            'party_size' => $partySize,
        ], $overrides));
    }

    /** @return array<string, mixed> */
    private function venueBooking(int $partySize, array $overrides = []): array
    {
        $date = now()->addDays(5)->toDateString();

        return $this->reservationPayload(array_merge([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => $date,
            'start_time' => '10:00',
            'end_date' => $date,
            'end_time' => '18:00',
            'party_size' => $partySize,
        ], $overrides));
    }

    public function test_combining_areas_records_one_allocation_per_area(): void
    {
        $lounge = $this->seatingArea('Lounge', 8);
        $terrace = $this->seatingArea('Terrace', 12);

        $response = $this->postJson('/api/v1/reservations', $this->areaBooking([$lounge->id, $terrace->id], 18))
            ->assertCreated();

        $reservation = Reservation::where('reference', $response->json('data.reference'))->firstOrFail();
        $this->assertSame(Reservation::MODE_SEATING_AREA, $reservation->resource_mode);

        $allocated = ReservationAllocation::where('reservation_id', $reservation->id)
            ->where('resource_type', ReservationAllocation::TYPE_AREA)
            ->pluck('seating_area_id')
            ->sort()
            ->values()
            ->all();
        $this->assertSame(collect([$lounge->id, $terrace->id])->sort()->values()->all(), $allocated);

        $this->assertCount(2, $response->json('data.reservation.seating_areas'));
    }

    public function test_combined_area_capacity_must_seat_the_party(): void
    {
        $lounge = $this->seatingArea('Lounge', 4);
        $terrace = $this->seatingArea('Terrace', 5);

        $this->postJson('/api/v1/reservations', $this->areaBooking([$lounge->id, $terrace->id], 12))
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'The selected seating areas seat up to 9 guests, fewer than the party size.');

        $this->assertSame(0, Reservation::count());
    }

    public function test_a_conflicting_area_blocks_the_whole_combination(): void
    {
        $lounge = $this->seatingArea('Lounge', 20);
        $terrace = $this->seatingArea('Terrace', 20);

        $this->postJson('/api/v1/reservations', $this->areaBooking([$lounge->id], 10))->assertCreated();

        $this->postJson('/api/v1/reservations', $this->areaBooking([$lounge->id, $terrace->id], 10))
            ->assertStatus(409)
            ->assertJsonPath('message', 'Seating area Lounge is already reserved for part of that period.');

        $this->assertSame(1, Reservation::count());
    }

    public function test_unknown_or_unbookable_areas_are_rejected(): void
    {
        $hidden = $this->seatingArea('Hidden Room', 20, ['is_bookable' => false]);

        $this->postJson('/api/v1/reservations', $this->areaBooking([$hidden->id], 6))
            ->assertStatus(409)
            ->assertJsonPath('message', 'One or more selected seating areas are not available.');

        $this->postJson('/api/v1/reservations', $this->areaBooking([999999], 6))
            ->assertStatus(409)
            ->assertJsonPath('message', 'One or more selected seating areas are not available.');
    }

    public function test_venue_bookings_respect_the_configured_capacity(): void
    {
        $this->reservationPolicy([
            ReservationSettings::KEY_VENUE_ENABLED => '1',
            ReservationSettings::KEY_VENUE_CAPACITY => '120',
        ]);

        $this->postJson('/api/v1/reservations', $this->venueBooking(150))
            ->assertStatus(409)
            ->assertJsonPath('message', 'The whole venue seats up to 120 guests.');

        $accepted = $this->postJson('/api/v1/reservations', $this->venueBooking(100))->assertCreated();
        $this->assertSame(Reservation::STATUS_PENDING, $accepted->json('data.status'));
    }

    public function test_venue_bookings_can_be_switched_off(): void
    {
        $this->reservationPolicy([ReservationSettings::KEY_VENUE_ENABLED => '0']);

        $this->postJson('/api/v1/reservations', $this->venueBooking(40))
            ->assertStatus(409)
            ->assertJsonPath('message', 'Whole-venue bookings are not currently open.');
    }

    public function test_venue_calendar_and_day_view_report_occupied_periods(): void
    {
        $partialDay = now()->addDays(10)->toDateString();
        $fullDay = now()->addDays(11)->toDateString();

        $this->venueAllocation($partialDay, '09:00', '12:00');
        $this->venueAllocation($fullDay, '00:00', '23:59');

        $calendar = $this->getJson('/api/v1/reservations/venue-calendar?from='.$partialDay.'&to='.$fullDay)
            ->assertOk();
        $calendar->assertJsonPath('data.dates.'.$partialDay.'.status', 'partially_booked')
            ->assertJsonPath('data.dates.'.$partialDay.'.booking_count', 1)
            ->assertJsonPath('data.dates.'.$fullDay.'.status', 'fully_booked');

        $day = $this->getJson('/api/v1/reservations/venue-day?date='.$partialDay)->assertOk();
        $day->assertJsonPath('data.occupied.0.start_time', '09:00')
            ->assertJsonPath('data.occupied.0.end_time', '12:00');
    }

    public function test_public_configuration_exposes_area_images_and_venue_settings(): void
    {
        $this->reservationPolicy([
            ReservationSettings::KEY_VENUE_ENABLED => '1',
            ReservationSettings::KEY_VENUE_CAPACITY => '200',
            ReservationSettings::KEY_VENUE_DESCRIPTION => 'Private garden venue',
        ]);

        $area = $this->seatingArea('Garden Terrace', 30);
        SeatingAreaImage::create([
            'seating_area_id' => $area->id,
            'path' => 'seating-areas/terrace.jpg',
            'display_order' => 1,
        ]);

        $response = $this->getJson('/api/v1/reservations/config')->assertOk();
        $response->assertJsonPath('data.venue.capacity', 200)
            ->assertJsonPath('data.venue.enabled', true)
            ->assertJsonPath('data.venue.description', 'Private garden venue')
            ->assertJsonPath('data.areas.0.name', 'Garden Terrace')
            ->assertJsonPath('data.areas.0.capacity', 30)
            ->assertJsonCount(1, 'data.areas.0.images');

        $this->assertStringEndsWith('storage/seating-areas/terrace.jpg', (string) $response->json('data.areas.0.primary_image_url'));
    }

    private function venueAllocation(string $date, string $start, string $end): Reservation
    {
        $category = ReservationCategory::query()->where('code', ReservationCategory::CODE_WHOLE_VENUE)->firstOrFail();
        $startsAt = Carbon::parse($date.' '.$start);
        $endsAt = Carbon::parse($date.' '.$end);

        $reservation = Reservation::create([
            'reference' => 'RSV-VENUE-'.strtoupper(substr(md5($date.$start), 0, 8)),
            'reservation_category_id' => $category->id,
            'resource_mode' => Reservation::MODE_VENUE,
            'status' => Reservation::STATUS_CONFIRMED,
            'payment_status' => Reservation::PAYMENT_NOT_REQUIRED,
            'party_size' => 50,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'contact_name' => 'Venue Client',
            'contact_phone' => '0204000999',
            'price_total' => '0.00',
            'deposit_percentage' => '0.00',
            'deposit_required' => '0.00',
            'amount_paid' => '0.00',
            'currency' => 'GHS',
            'submitted_at' => now(),
            'confirmed_at' => now(),
        ]);

        ReservationAllocation::create([
            'reservation_id' => $reservation->id,
            'resource_type' => ReservationAllocation::TYPE_VENUE,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0,
        ]);

        return $reservation;
    }
}
