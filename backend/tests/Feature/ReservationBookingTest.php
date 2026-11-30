<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Models\ReservationStatusEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/** Phase 15 (P15.4/P15.5/P15.8) — booking journey, guest security and staff workflow. */
class ReservationBookingTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $this->reservationCategory(ReservationCategory::CODE_SEATING_AREA);
        $this->reservationCategory(ReservationCategory::CODE_WHOLE_VENUE);
    }

    public function test_a_guest_can_book_a_table_and_receive_a_secure_reference(): void
    {
        $table = $this->bookableTable('T-1', 4);

        $response = $this->postJson('/api/v1/reservations', $this->reservationPayload(['table_ids' => [$table->id]]))
            ->assertCreated();

        $reference = $response->json('data.reference');
        $token = $response->json('data.access_token');

        $this->assertStringStartsWith('RSV-', $reference);
        $this->assertSame(48, strlen($token));
        $this->assertSame('confirmed', $response->json('data.status'));
        $this->assertFalse($response->json('data.signed_in'));

        $reservation = Reservation::where('reference', $reference)->firstOrFail();
        $this->assertNull($reservation->customer_id);
        $this->assertSame(hash('sha256', $token), $reservation->access_token_hash);
        $this->assertNotSame($token, $reservation->access_token_hash);
    }

    public function test_guest_lookup_requires_the_exact_access_token(): void
    {
        $table = $this->bookableTable('T-2', 4);
        $response = $this->postJson('/api/v1/reservations', $this->reservationPayload(['table_ids' => [$table->id]]))->assertCreated();
        $reference = $response->json('data.reference');
        $token = $response->json('data.access_token');

        $this->getJson("/api/v1/reservations/{$reference}?token={$token}")->assertOk();
        $this->getJson("/api/v1/reservations/{$reference}")->assertNotFound();
        $this->getJson("/api/v1/reservations/{$reference}?token=wrong-token")->assertNotFound();
    }

    public function test_a_signed_in_customer_booking_is_linked_to_the_account(): void
    {
        $table = $this->bookableTable('T-3', 4);
        $customer = $this->reservationCustomer('0204000401');
        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/v1/reservations', $this->reservationPayload(['table_ids' => [$table->id]]))
            ->assertCreated();

        $this->assertTrue($response->json('data.signed_in'));
        $this->assertDatabaseHas('reservations', [
            'reference' => $response->json('data.reference'),
            'customer_id' => $customer->id,
        ]);
    }

    public function test_customers_only_see_their_own_reservations(): void
    {
        $table = $this->bookableTable('T-4', 4);
        $owner = $this->reservationCustomer('0204000402');
        Sanctum::actingAs($owner);
        $reference = $this->postJson('/api/v1/reservations', $this->reservationPayload(['table_ids' => [$table->id]]))
            ->assertCreated()->json('data.reference');

        $this->getJson('/api/v1/customer/reservations')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/customer/reservations/{$reference}")->assertOk();

        $outsider = $this->reservationCustomer('0204000403');
        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/customer/reservations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/customer/reservations/{$reference}")->assertNotFound();
    }

    public function test_customer_can_request_a_modification_and_cancel(): void
    {
        $table = $this->bookableTable('T-5', 4);
        $customer = $this->reservationCustomer('0204000404');
        Sanctum::actingAs($customer);
        $reference = $this->postJson('/api/v1/reservations', $this->reservationPayload(['table_ids' => [$table->id]]))
            ->assertCreated()->json('data.reference');

        $this->postJson("/api/v1/customer/reservations/{$reference}/modification-request", [
            'message' => 'Could we move to 19:00?',
        ])->assertOk();
        $this->assertDatabaseHas('reservation_status_events', ['event_type' => 'modification_requested']);

        $this->postJson("/api/v1/customer/reservations/{$reference}/cancel", ['reason' => 'Plans changed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_staff_approve_decline_and_complete_reservations(): void
    {
        $staff = $this->staffWith(['reservations.view', 'reservations.approve', 'reservations.manage']);
        $date = now()->addDays(8)->toDateString();

        $venue = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => $date,
            'start_time' => '18:00',
            'end_time' => '23:00',
            'party_size' => 40,
        ]))->assertCreated();
        $venueId = $venue->json('data.reservation.id');

        Sanctum::actingAs($staff);
        $this->postJson("/api/v1/admin/reservations/{$venueId}/approve", ['note' => 'Approved after call'])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');
        $this->assertDatabaseHas('reservation_status_events', ['event_type' => 'approved', 'to_status' => 'confirmed']);

        $table = $this->bookableTable('T-6', 4);
        $second = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => now()->addDays(11)->toDateString(),
            'table_ids' => [$table->id],
        ]))->assertCreated();
        $secondId = $second->json('data.reservation.id');
        $this->postJson("/api/v1/admin/reservations/{$secondId}/complete")->assertOk()->assertJsonPath('data.status', 'completed');

        $third = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => now()->addDays(9)->toDateString(),
            'start_time' => '18:00',
            'end_time' => '23:00',
            'party_size' => 20,
        ]))->assertCreated();
        $this->postJson('/api/v1/admin/reservations/'.$third->json('data.reservation.id').'/decline', ['reason' => 'Already booked'])
            ->assertOk()
            ->assertJsonPath('data.status', 'declined');
        $this->assertDatabaseHas('reservations', ['id' => $third->json('data.reservation.id'), 'decision_reason' => 'Already booked']);
    }

    public function test_staff_can_reallocate_tables_and_record_internal_notes(): void
    {
        $staff = $this->staffWith(['reservations.view', 'reservations.manage']);
        $first = $this->bookableTable('T-7', 4);
        $second = $this->bookableTable('T-8', 4);
        $reference = $this->postJson('/api/v1/reservations', $this->reservationPayload(['table_ids' => [$first->id]]))
            ->assertCreated()->json('data.reference');
        $id = Reservation::where('reference', $reference)->value('id');

        Sanctum::actingAs($staff);
        $this->putJson("/api/v1/admin/reservations/{$id}/tables", ['table_ids' => [$second->id]])
            ->assertOk()
            ->assertJsonPath('data.tables.0.id', $second->id);

        $this->patchJson("/api/v1/admin/reservations/{$id}/notes", ['internal_notes' => 'VIP guest'])
            ->assertOk()
            ->assertJsonPath('data.internal_notes', 'VIP guest');
    }

    public function test_repeated_submission_with_the_same_idempotency_key_creates_one_reservation(): void
    {
        $table = $this->bookableTable('T-9', 4);
        $payload = $this->reservationPayload(['table_ids' => [$table->id], 'idempotency_key' => 'booking-attempt-1']);

        $first = $this->postJson('/api/v1/reservations', $payload)->assertCreated();
        $second = $this->postJson('/api/v1/reservations', $payload)->assertOk();

        $this->assertSame($first->json('data.reference'), $second->json('data.reference'));
        $this->assertSame(1, Reservation::count());
    }

    public function test_invalid_booking_windows_are_rejected(): void
    {
        $table = $this->bookableTable('T-10', 4);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => now()->subDay()->toDateString(),
            'table_ids' => [$table->id],
        ]))->assertStatus(409);

        $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'start_time' => '20:00',
            'end_time' => '18:00',
            'table_ids' => [$table->id],
        ]))->assertStatus(409);
    }

    public function test_customer_cancellation_respects_the_configured_deadline_but_staff_can_override(): void
    {
        $this->reservationPolicy(['reservation_cancellation_deadline_hours' => 100]);
        $table = $this->bookableTable('T-11', 4);
        $customer = $this->reservationCustomer('0204000405');
        Sanctum::actingAs($customer);
        $reference = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'date' => now()->addDays(3)->toDateString(),
            'table_ids' => [$table->id],
        ]))->assertCreated()->json('data.reference');

        $this->postJson("/api/v1/customer/reservations/{$reference}/cancel")->assertStatus(409);

        $staff = $this->staffWith(['reservations.view', 'reservations.cancel']);
        Sanctum::actingAs($staff);
        $id = Reservation::where('reference', $reference)->value('id');
        $this->postJson("/api/v1/admin/reservations/{$id}/cancel", ['reason' => 'Owner request'])->assertOk();
    }

    public function test_reservation_history_is_preserved_with_events(): void
    {
        $table = $this->bookableTable('T-12', 4);
        $reference = $this->postJson('/api/v1/reservations', $this->reservationPayload(['table_ids' => [$table->id]]))
            ->assertCreated()->json('data.reference');
        $reservation = Reservation::where('reference', $reference)->firstOrFail();

        $this->assertGreaterThanOrEqual(1, ReservationStatusEvent::where('reservation_id', $reservation->id)->count());
        $this->assertSame('submitted', ReservationStatusEvent::where('reservation_id', $reservation->id)->value('event_type'));
    }
}
