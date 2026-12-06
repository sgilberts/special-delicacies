<?php

namespace Tests\Feature;

use App\Models\PaymentTransaction;
use App\Models\Reservation;
use App\Models\ReservationCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/**
 * Phase 15 follow-up — the staff reservation detail/history surface.
 *
 * The admin interface now reads `GET /admin/reservations/{id}`; these tests pin
 * the payload it depends on (status events, deposit changes, payment records)
 * and the permission matrix that protects it.
 */
class AdminReservationDetailTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $this->reservationCategory(ReservationCategory::CODE_WHOLE_VENUE, ['requires_approval' => true]);
    }

    public function test_authorized_staff_receive_the_detail_payload_with_history(): void
    {
        [$reservation, $staff] = $this->approvedVenueBooking();
        Sanctum::actingAs($staff);

        $response = $this->getJson("/api/v1/admin/reservations/{$reservation->id}")->assertOk();

        $response
            ->assertJsonPath('data.reference', $reservation->reference)
            ->assertJsonPath('data.contact.name', 'Ama Mensah')
            ->assertJsonPath('data.contact.phone', '0204000300')
            ->assertJsonPath('data.category.code', ReservationCategory::CODE_WHOLE_VENUE)
            ->assertJsonPath('data.resource_mode', 'venue')
            ->assertJsonPath('data.party_size', 40)
            ->assertJsonPath('data.status', Reservation::STATUS_CONFIRMED)
            ->assertJsonStructure(['data' => [
                'created_at', 'updated_at', 'confirmed_at',
                'events' => [['event_type', 'from_status', 'to_status', 'actor_type', 'actor_id', 'notes', 'created_at']],
                'deposit_changes', 'payments',
                'financials' => ['currency', 'deposit_required', 'amount_paid', 'balance'],
            ]]);

        $this->assertNotEmpty($response->json('data.events'));
        $this->assertNotNull($response->json('data.updated_at'));
    }

    public function test_history_records_the_real_transition_actor_and_timestamp(): void
    {
        [$reservation, $staff] = $this->approvedVenueBooking();
        Sanctum::actingAs($staff);

        $events = $this->getJson("/api/v1/admin/reservations/{$reservation->id}")
            ->assertOk()
            ->json('data.events');

        $approved = collect($events)->firstWhere('event_type', 'approved');
        $this->assertNotNull($approved, 'The approved lifecycle event is missing from the detail payload.');
        $this->assertSame('pending', $approved['from_status']);
        $this->assertSame('confirmed', $approved['to_status']);
        $this->assertSame('staff', $approved['actor_type']);
        $this->assertSame($staff->id, $approved['actor_id']);
        $this->assertSame('Approved after call', $approved['notes']);
        $this->assertNotNull($approved['created_at']);

        $submitted = collect($events)->firstWhere('event_type', 'submitted');
        $this->assertNotNull($submitted, 'The submission event is missing from the detail payload.');
        $this->assertNull($submitted['from_status']);
    }

    public function test_deposit_changes_and_payment_records_are_returned_for_authorized_staff(): void
    {
        [$reservation, $staff] = $this->approvedVenueBooking(extraPermissions: ['reservations.deposits.manage']);

        Sanctum::actingAs($staff);
        $this->putJson("/api/v1/admin/reservations/{$reservation->id}/deposit", [
            'deposit_percentage' => 25,
            'reason' => 'Large party policy',
        ])->assertOk();

        // A canonical ledger record; it stays pending until a verified provider
        // callback settles it, and the detail payload must say so.
        PaymentTransaction::create([
            'reservation_id' => $reservation->id,
            'transaction_reference' => 'RSVPAY-DETAIL-1',
            'provider' => 'paystack',
            'payment_method' => 'card',
            'amount' => '40.00',
            'currency' => 'GHS',
            'status' => 'pending',
            'reporting_date' => now()->toDateString(),
        ]);

        $response = $this->getJson("/api/v1/admin/reservations/{$reservation->id}")->assertOk();

        $response
            ->assertJsonPath('data.deposit_changes.0.new_percentage', '25.00')
            ->assertJsonPath('data.deposit_changes.0.reason', 'Large party policy')
            ->assertJsonPath('data.deposit_changes.0.actor_user_id', $staff->id)
            ->assertJsonPath('data.payments.0.transaction_reference', 'RSVPAY-DETAIL-1')
            ->assertJsonPath('data.payments.0.amount', '40.00')
            ->assertJsonPath('data.payments.0.currency', 'GHS')
            ->assertJsonPath('data.payments.0.payment_method', 'card')
            ->assertJsonPath('data.payments.0.status', 'pending')
            ->assertJsonPath('data.payments.0.verified_at', null);

        $this->assertNotEmpty($response->json('data.deposit_changes'));
        $this->assertNotEmpty($response->json('data.payments'));
    }

    public function test_detail_requires_authentication_and_the_reservation_permission(): void
    {
        $booking = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => now()->addDays(9)->toDateString(),
            'start_time' => '18:00',
            'end_time' => '21:00',
            'party_size' => 20,
        ]))->assertCreated();
        $reservation = Reservation::where('reference', $booking->json('data.reference'))->firstOrFail();

        // The guest check runs before any token is attached to the test guard.
        $this->getJson("/api/v1/admin/reservations/{$reservation->id}")->assertUnauthorized();

        Sanctum::actingAs($this->staffWith(['menu.view']));
        $this->getJson("/api/v1/admin/reservations/{$reservation->id}")->assertForbidden();

        Sanctum::actingAs($this->staffWith(['reservations.view']));
        $this->getJson('/api/v1/admin/reservations/999999')->assertNotFound();
    }

    public function test_financial_sections_are_hidden_without_the_financial_permission(): void
    {
        [$reservation] = $this->approvedVenueBooking();
        PaymentTransaction::create([
            'reservation_id' => $reservation->id,
            'transaction_reference' => 'RSVPAY-DETAIL-2',
            'payment_method' => 'cash',
            'amount' => '40.00',
            'currency' => 'GHS',
            'status' => 'succeeded',
            'verified_at' => now(),
            'reporting_date' => now()->toDateString(),
        ]);

        // View permission only — no reservations.financials.view.
        Sanctum::actingAs($this->staffWith(['reservations.view']));

        $response = $this->getJson("/api/v1/admin/reservations/{$reservation->id}")->assertOk();

        $response
            ->assertJsonMissingPath('data.financials')
            ->assertJsonMissingPath('data.deposit_changes')
            ->assertJsonMissingPath('data.payments')
            ->assertJsonPath('data.financials_restricted', true)
            ->assertJsonPath('data.reference', $reservation->reference);

        $this->assertNotEmpty($response->json('data.events'), 'Lifecycle history must remain visible without the financial permission.');
    }

    public function test_a_customer_token_cannot_reach_the_staff_detail_endpoint(): void
    {
        [$reservation] = $this->approvedVenueBooking();
        $customer = $this->reservationCustomer('0204000500');

        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/admin/reservations/{$reservation->id}")->assertForbidden();
    }

    public function test_detail_returns_only_the_requested_reservation(): void
    {
        [$first] = $this->approvedVenueBooking();

        $table = $this->bookableTable('D-9', 4);
        $secondReference = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'table_ids' => [$table->id],
            'contact_name' => 'Other Guest',
            'contact_phone' => '0204000999',
        ]))->assertCreated()->json('data.reference');
        $second = Reservation::where('reference', $secondReference)->firstOrFail();

        Sanctum::actingAs($this->staffWith(['reservations.view', 'reservations.financials.view']));

        $firstPayload = $this->getJson("/api/v1/admin/reservations/{$first->id}")->assertOk()->json('data');
        $secondPayload = $this->getJson("/api/v1/admin/reservations/{$second->id}")->assertOk()->json('data');

        $this->assertSame($first->reference, $firstPayload['reference']);
        $this->assertSame('Ama Mensah', $firstPayload['contact']['name']);
        $this->assertSame($second->reference, $secondPayload['reference']);
        $this->assertSame('Other Guest', $secondPayload['contact']['name']);
        $this->assertSame('0204000999', $secondPayload['contact']['phone']);
        $this->assertNotSame($firstPayload['contact']['phone'], $secondPayload['contact']['phone']);
    }

    /**
     * A pending whole-venue booking approved by a staff member, plus that staff
     * member's token for the detail reads.
     *
     * @return array{0: Reservation, 1: \App\Models\User}
     */
    private function approvedVenueBooking(array $extraPermissions = []): array
    {
        $booking = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => now()->addDays(8)->toDateString(),
            'start_time' => '18:00',
            'end_time' => '23:00',
            'party_size' => 40,
        ]))->assertCreated();

        $reservation = Reservation::where('reference', $booking->json('data.reference'))->firstOrFail();
        $staff = $this->staffWith(array_merge(
            ['reservations.view', 'reservations.approve', 'reservations.manage', 'reservations.financials.view'],
            $extraPermissions,
        ));

        Sanctum::actingAs($staff);
        $this->postJson("/api/v1/admin/reservations/{$reservation->id}/approve", ['note' => 'Approved after call'])
            ->assertOk()
            ->assertJsonPath('data.status', Reservation::STATUS_CONFIRMED);

        return [$reservation->fresh(), $staff];
    }
}
