<?php

namespace Tests\Feature;

use App\Events\PublicReservationAvailabilityChanged;
use App\Models\Reservation;
use App\Models\ReservationAllocation;
use App\Models\ReservationCategory;
use App\Models\SeatingAreaImage;
use App\Services\ReservationSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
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

    public function test_a_legacy_storage_prefix_is_collapsed_into_one_storage_segment(): void
    {
        $area = $this->seatingArea('Courtyard', 20);
        SeatingAreaImage::create([
            'seating_area_id' => $area->id,
            'path' => 'public/storage/seating-areas/legacy.jpg',
            'display_order' => 1,
        ]);

        $response = $this->getJson('/api/v1/reservations/config')->assertOk();

        $url = (string) $response->json('data.areas.0.primary_image_url');
        $this->assertStringEndsWith('/storage/seating-areas/legacy.jpg', $url);
        $this->assertStringNotContainsString('/storage/storage/', $url);
        $this->assertStringNotContainsString('public/storage', $url);
    }

    public function test_booking_and_cancelling_announce_the_affected_availability_date(): void
    {
        Event::fake([PublicReservationAvailabilityChanged::class]);
        $lounge = $this->seatingArea('Lounge', 10);
        $date = now()->addDays(4)->toDateString();

        $response = $this->postJson('/api/v1/reservations', $this->areaBooking([$lounge->id], 4, [
            'date' => $date,
            'start_time' => '18:00',
            'end_time' => '19:30',
        ]))->assertCreated();

        Event::assertDispatched(
            PublicReservationAvailabilityChanged::class,
            fn (PublicReservationAvailabilityChanged $event) => $event->date === $date,
        );

        $this->postJson('/api/v1/reservations/'.$response->json('data.reference').'/cancel', [
            'access_token' => $response->json('data.access_token'),
        ])->assertOk();

        // One signal when the booking consumed capacity, one when it released it.
        Event::assertDispatchedTimes(PublicReservationAvailabilityChanged::class, 2);
    }

    public function test_a_single_area_booking_accepts_a_party_at_exact_capacity(): void
    {
        $lounge = $this->seatingArea('Lounge', 10);

        $response = $this->postJson('/api/v1/reservations', $this->areaBooking([$lounge->id], 10))->assertCreated();

        $this->assertSame(10, $response->json('data.reservation.party_size'));
        $this->assertSame(1, ReservationAllocation::where('resource_type', ReservationAllocation::TYPE_AREA)->count());
    }

    public function test_a_party_below_the_combined_capacity_is_accepted(): void
    {
        $lounge = $this->seatingArea('Lounge', 8);
        $terrace = $this->seatingArea('Terrace', 12);

        $this->postJson('/api/v1/reservations', $this->areaBooking([$lounge->id, $terrace->id], 15))->assertCreated();
    }

    public function test_an_empty_area_selection_is_rejected(): void
    {
        $this->postJson('/api/v1/reservations', $this->areaBooking([], 4))
            ->assertStatus(409)
            ->assertJsonPath('message', 'Choose at least one seating area.');

        $this->assertSame(0, Reservation::count());
    }

    public function test_duplicate_area_identifiers_are_rejected(): void
    {
        $lounge = $this->seatingArea('Lounge', 8);

        $this->postJson('/api/v1/reservations', $this->areaBooking([$lounge->id, $lounge->id], 8))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['seating_area_ids.0']);

        $this->assertSame(0, ReservationAllocation::where('resource_type', ReservationAllocation::TYPE_AREA)->count());
    }

    public function test_capacity_is_recomputed_by_the_backend_from_the_stored_areas(): void
    {
        $lounge = $this->seatingArea('Lounge', 6);
        $terrace = $this->seatingArea('Terrace', 6);

        // The browser cannot claim a capacity: the party size is checked against
        // the stored capacities of the selected areas, not a posted total.
        $this->postJson('/api/v1/reservations', $this->areaBooking([$lounge->id, $terrace->id], 13, [
            'capacity' => 99,
            'combined_capacity' => 99,
        ]))
            ->assertStatus(409)
            ->assertJsonPath('message', 'The selected seating areas seat up to 12 guests, fewer than the party size.');
    }

    public function test_venue_party_size_equal_to_the_capacity_is_accepted(): void
    {
        $this->reservationPolicy([
            ReservationSettings::KEY_VENUE_ENABLED => '1',
            ReservationSettings::KEY_VENUE_CAPACITY => '80',
        ]);

        $this->postJson('/api/v1/reservations', $this->venueBooking(80))->assertCreated();
    }

    public function test_venue_without_configured_capacity_is_accepted_by_the_backend(): void
    {
        // Existing rule: venue capacity 0 means "not configured" and the backend
        // does not block the request; the public form disables submission in
        // that case. Recorded here so a future rule change is deliberate.
        $this->reservationPolicy([
            ReservationSettings::KEY_VENUE_ENABLED => '1',
            ReservationSettings::KEY_VENUE_CAPACITY => '0',
        ]);

        $this->postJson('/api/v1/reservations', $this->venueBooking(40))->assertCreated();
    }

    public function test_venue_booking_with_an_end_before_the_start_is_rejected(): void
    {
        $this->reservationPolicy([
            ReservationSettings::KEY_VENUE_ENABLED => '1',
            ReservationSettings::KEY_VENUE_CAPACITY => '80',
        ]);

        $date = now()->addDays(6)->toDateString();

        $this->postJson('/api/v1/reservations', $this->venueBooking(20, [
            'date' => $date,
            'start_time' => '14:00',
            'end_date' => $date,
            'end_time' => '12:00',
        ]))
            ->assertStatus(409)
            ->assertJsonPath('message', 'The booking must end after it starts.');
    }

    public function test_a_conflicting_venue_request_cannot_be_approved(): void
    {
        $this->reservationPolicy([
            ReservationSettings::KEY_VENUE_ENABLED => '1',
            ReservationSettings::KEY_VENUE_CAPACITY => '80',
        ]);

        $date = now()->addDays(7)->toDateString();
        $this->venueAllocation($date, '10:00', '16:00');

        // Whole-venue requests need approval, so the conflict is enforced when
        // staff approve rather than when the guest submits.
        $response = $this->postJson('/api/v1/reservations', $this->venueBooking(20, [
            'date' => $date,
            'start_time' => '12:00',
            'end_date' => $date,
            'end_time' => '18:00',
        ]))->assertCreated();
        $this->assertSame(Reservation::STATUS_PENDING, $response->json('data.status'));

        $reservation = Reservation::where('reference', $response->json('data.reference'))->firstOrFail();

        Sanctum::actingAs($this->staffWith(['reservations.approve']));
        $this->postJson('/api/v1/admin/reservations/'.$reservation->id.'/approve')
            ->assertStatus(409)
            ->assertJsonPath('message', 'The requested period is no longer available. Decline or propose another time.');

        $this->assertSame(Reservation::STATUS_PENDING, $reservation->fresh()->status);
    }

    public function test_venue_calendar_marks_free_dates_available(): void
    {
        $free = now()->addDays(20)->toDateString();
        $booked = now()->addDays(21)->toDateString();
        $this->venueAllocation($booked, '09:00', '11:00');

        $this->getJson('/api/v1/reservations/venue-calendar?from='.$free.'&to='.$booked)
            ->assertOk()
            ->assertJsonPath('data.dates.'.$free.'.status', 'available')
            ->assertJsonPath('data.dates.'.$free.'.booking_count', 0)
            ->assertJsonPath('data.dates.'.$booked.'.status', 'partially_booked');
    }

    public function test_venue_calendar_rejects_an_inverted_range(): void
    {
        $this->getJson('/api/v1/reservations/venue-calendar?from=2026-06-10&to=2026-06-01')
            ->assertStatus(422)
            ->assertJsonPath('message', 'The calendar range is invalid.');
    }

    public function test_admin_settings_reject_an_invalid_venue_capacity(): void
    {
        Sanctum::actingAs($this->staffWith(['reservations.deposits.manage']));

        $this->putJson('/api/v1/admin/reservations/settings', [
            ReservationSettings::KEY_VENUE_CAPACITY => -5,
        ])->assertStatus(422)->assertJsonValidationErrors([ReservationSettings::KEY_VENUE_CAPACITY]);

        $this->putJson('/api/v1/admin/reservations/settings', [
            ReservationSettings::KEY_VENUE_CAPACITY => 'many',
        ])->assertStatus(422)->assertJsonValidationErrors([ReservationSettings::KEY_VENUE_CAPACITY]);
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
