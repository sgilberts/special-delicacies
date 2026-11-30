<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Models\RestaurantTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/** Phase 15 (P15.3) — availability, conflicts, exclusivity and multi-day rules. */
class ReservationAvailabilityTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $this->reservationCategory(ReservationCategory::CODE_SEATING_AREA);
        $this->reservationCategory(ReservationCategory::CODE_WHOLE_VENUE);
    }

    private function availability(string $date, string $start, string $end, int $party = 2, array $extra = []): array
    {
        return $this->getJson('/api/v1/reservations/availability?'.http_build_query(array_merge([
            'date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'party_size' => $party,
        ], $extra)))->assertOk()->json('data');
    }

    public function test_availability_marks_overlapping_and_non_overlapping_windows(): void
    {
        $first = $this->bookableTable('A-1', 4);
        $second = $this->bookableTable('A-2', 2);
        $date = now()->addDays(3)->toDateString();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$first->id],
        ]))->assertCreated();

        $data = $this->availability($date, '18:00', '20:00');
        $tables = collect($data['tables'])->keyBy('id');
        $this->assertFalse($tables[$first->id]['available']);
        $this->assertTrue($tables[$second->id]['available']);

        $later = collect($this->availability($date, '20:30', '21:30')['tables'])->keyBy('id');
        $this->assertTrue($later[$first->id]['available']);
    }

    public function test_multiple_tables_are_validated_as_one_atomic_allocation(): void
    {
        $large = $this->bookableTable('B-1', 4);
        $small = $this->bookableTable('B-2', 2);
        $date = now()->addDays(3)->toDateString();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$large->id, $small->id],
            'party_size' => 6,
        ]))->assertCreated();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$large->id, $small->id],
            'party_size' => 6,
        ]))->assertStatus(409);

        // A combination that individually looks free but includes one blocked
        // table must be rejected as a whole.
        $extra = $this->bookableTable('B-3', 4);
        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$large->id, $extra->id],
            'party_size' => 8,
        ]))->assertStatus(409);
    }

    public function test_insufficient_combined_capacity_is_rejected(): void
    {
        $table = $this->bookableTable('C-1', 2);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'table_ids' => [$table->id],
            'party_size' => 3,
        ]))->assertStatus(409);
    }

    public function test_a_seating_area_booking_conflicts_with_its_tables_and_vice_versa(): void
    {
        $area = $this->seatingArea('Main Dining', 20);
        $inside = $this->bookableTable('D-1', 4, $area);
        $outside = $this->bookableTable('D-2', 4);
        $date = now()->addDays(3)->toDateString();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_id' => $area->id,
            'date' => $date,
            'party_size' => 10,
        ]))->assertCreated();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$inside->id],
        ]))->assertStatus(409);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$outside->id],
        ]))->assertCreated();
    }

    public function test_a_table_booking_blocks_the_area_booking_for_its_area(): void
    {
        $area = $this->seatingArea('Garden', 20);
        $inside = $this->bookableTable('E-1', 4, $area);
        $date = now()->addDays(3)->toDateString();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$inside->id],
        ]))->assertCreated();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_id' => $area->id,
            'date' => $date,
            'party_size' => 8,
        ]))->assertStatus(409);
    }

    public function test_whole_venue_exclusivity_blocks_every_other_allocation(): void
    {
        $staff = $this->staffWith(['reservations.approve', 'reservations.view']);
        $area = $this->seatingArea('Terrace', 20);
        $table = $this->bookableTable('F-1', 4, $area);
        $date = now()->addDays(5)->toDateString();

        // A pending venue request does not hold the venue.
        $venue = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => $date,
            'start_time' => '18:00',
            'end_time' => '23:00',
            'party_size' => 40,
        ]))->assertCreated();
        $this->assertSame('pending', $venue->json('data.status'));

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$table->id],
        ]))->assertCreated();

        Sanctum::actingAs($staff);
        $venueId = $venue->json('data.reservation.id');
        // The venue is no longer free because of the table booking.
        $this->postJson("/api/v1/admin/reservations/{$venueId}/approve")->assertStatus(409);
    }

    public function test_approved_whole_venue_booking_blocks_tables_and_other_venues(): void
    {
        $staff = $this->staffWith(['reservations.approve', 'reservations.view']);
        $table = $this->bookableTable('G-1', 4);
        $date = now()->addDays(6)->toDateString();

        $venue = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => $date,
            'start_time' => '18:00',
            'end_time' => '23:00',
            'party_size' => 40,
        ]))->assertCreated();

        Sanctum::actingAs($staff);
        $this->postJson('/api/v1/admin/reservations/'.$venue->json('data.reservation.id').'/approve')->assertOk();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$table->id],
        ]))->assertStatus(409);

        $second = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => $date,
            'start_time' => '19:00',
            'end_time' => '22:00',
            'party_size' => 30,
        ]))->assertCreated();
        $this->postJson('/api/v1/admin/reservations/'.$second->json('data.reservation.id').'/approve')->assertStatus(409);

        $this->assertFalse($this->availability($date, '19:00', '21:00', 2, ['reservation_category' => 'whole_venue'])['venue']['available']);
    }

    public function test_multi_day_venue_booking_covers_every_affected_date(): void
    {
        $staff = $this->staffWith(['reservations.approve', 'reservations.view']);
        $table = $this->bookableTable('H-1', 4);
        $start = now()->addDays(10)->toDateString();
        $end = now()->addDays(12)->toDateString();

        $venue = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => $start,
            'start_time' => '18:00',
            'end_date' => $end,
            'end_time' => '23:00',
            'party_size' => 50,
        ]))->assertCreated();
        $this->assertTrue($venue->json('data.reservation.is_multi_day'));

        Sanctum::actingAs($staff);
        $this->postJson('/api/v1/admin/reservations/'.$venue->json('data.reservation.id').'/approve')->assertOk();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => now()->addDays(11)->toDateString(),
            'table_ids' => [$table->id],
        ]))->assertStatus(409);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => now()->addDays(13)->toDateString(),
            'table_ids' => [$table->id],
        ]))->assertCreated();
    }

    public function test_setup_and_cleanup_buffer_is_enforced(): void
    {
        $this->reservationPolicy(['reservation_buffer_minutes' => 30]);
        $table = $this->bookableTable('I-1', 4);
        $date = now()->addDays(3)->toDateString();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$table->id],
        ]))->assertCreated();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'start_time' => '20:00',
            'end_time' => '21:00',
            'table_ids' => [$table->id],
        ]))->assertStatus(409);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'start_time' => '21:00',
            'end_time' => '22:00',
            'table_ids' => [$table->id],
        ]))->assertCreated();
    }

    public function test_an_expired_hold_no_longer_blocks_and_the_sweep_expires_it(): void
    {
        $this->reservationPolicy(['reservation_hold_minutes' => 30]);
        ReservationCategory::where('code', ReservationCategory::CODE_TABLE)->update([
            'pricing_mode' => ReservationCategory::PRICING_PER_GUEST,
            'price_per_guest' => '100.00',
            'deposit_percentage' => '10.00',
        ]);
        $table = $this->bookableTable('J-1', 4);
        $date = now()->addDays(3)->toDateString();

        $response = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$table->id],
        ]))->assertCreated();
        $this->assertSame('awaiting_payment', $response->json('data.status'));

        $reservation = Reservation::where('reference', $response->json('data.reference'))->firstOrFail();
        $reservation->forceFill(['hold_expires_at' => now()->subMinute()])->save();

        $tables = collect($this->availability($date, '18:00', '20:00')['tables'])->keyBy('id');
        $this->assertTrue($tables[$table->id]['available']);

        $this->artisan('reservations:expire-holds')->assertExitCode(0);
        $this->assertSame('expired', $reservation->fresh()->status);
    }

    public function test_cancellation_releases_the_table(): void
    {
        $table = $this->bookableTable('K-1', 4);
        $date = now()->addDays(3)->toDateString();

        $response = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$table->id],
        ]))->assertCreated();

        $this->postJson('/api/v1/reservations/'.$response->json('data.reference').'/cancel?token='.$response->json('data.access_token'))
            ->assertOk();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'table_ids' => [$table->id],
        ]))->assertCreated();
    }
}
