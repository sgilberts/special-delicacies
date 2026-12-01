<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Services\ReservationSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/**
 * Post-Phase-25 remediation — the approved booking length ceiling is 24 hours
 * (1440 minutes), raised from the provisional 4 hours (240 minutes) that
 * Phase 15 shipped pending owner approval.
 *
 * The ceiling is a policy value, not a schema constraint, so these tests cover
 * both the shipped default and the enforcement path that reads it.
 */
class PostPhase25ReservationDurationTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $this->reservationCategory(ReservationCategory::CODE_WHOLE_VENUE);
    }

    public function test_the_shipped_ceiling_is_twenty_four_hours(): void
    {
        $this->assertSame(1440, app(ReservationSettings::class)->maxDurationMinutes());
    }

    public function test_four_hour_and_twelve_hour_table_bookings_are_accepted(): void
    {
        $date = now()->addDays(3)->toDateString();

        $fourHourTable = $this->bookableTable('DUR-1', 4);
        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'start_time' => '18:00',
            'end_time' => '22:00',
            'table_ids' => [$fourHourTable->id],
        ]))->assertCreated();

        $twelveHourTable = $this->bookableTable('DUR-2', 4);
        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'start_time' => '10:00',
            'end_time' => '22:00',
            'table_ids' => [$twelveHourTable->id],
        ]))->assertCreated();
    }

    public function test_a_booking_longer_than_the_configured_ceiling_is_rejected(): void
    {
        // A ceiling the owner has configured still wins over the shipped default.
        $this->reservationPolicy([ReservationSettings::KEY_MAX_DURATION_MINUTES => 240]);

        $table = $this->bookableTable('DUR-3', 4);
        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => now()->addDays(3)->toDateString(),
            'start_time' => '10:00',
            'end_time' => '22:00',
            'table_ids' => [$table->id],
        ]))->assertStatus(409)->assertJsonPath('message', 'Reservations cannot exceed 240 minutes.');
    }

    public function test_a_table_booking_cannot_cross_midnight(): void
    {
        // Table and seating-area bookings stay inside one service day; the
        // approved ceiling does not change that pre-existing policy.
        $table = $this->bookableTable('DUR-4', 4);
        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => now()->addDays(3)->toDateString(),
            'start_time' => '22:00',
            'end_time' => '06:00',
            'table_ids' => [$table->id],
        ]))->assertStatus(409)->assertJsonPath('message', 'The end time must be after the start time.');
    }

    public function test_a_whole_venue_booking_of_exactly_twenty_four_hours_is_accepted(): void
    {
        $start = now()->addDays(6)->toDateString();
        $end = now()->addDays(7)->toDateString();

        $response = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => $start,
            'start_time' => '18:00',
            'end_date' => $end,
            'end_time' => '18:00',
            'party_size' => 40,
        ]))->assertCreated();

        $reservation = Reservation::findOrFail($response->json('data.reservation.id'));
        $minutes = abs(Carbon::parse($reservation->starts_at)->diffInMinutes(Carbon::parse($reservation->ends_at)));

        $this->assertSame(1440, (int) $minutes);
    }

    public function test_a_long_booking_blocks_conflicts_across_its_whole_interval(): void
    {
        $table = $this->bookableTable('DUR-5', 4);
        $date = now()->addDays(3)->toDateString();

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'start_time' => '11:00',
            'end_time' => '21:00',
            'table_ids' => [$table->id],
        ]))->assertCreated();

        // Overlaps only the last hour of the long booking.
        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => $date,
            'start_time' => '20:00',
            'end_time' => '22:00',
            'table_ids' => [$table->id],
        ]))->assertStatus(409);
    }
}
