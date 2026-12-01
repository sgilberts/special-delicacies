<?php

namespace Tests\Feature;

use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Models\ReservationDepositChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/** Phase 15 (P15.6/P15.7) — deposit configuration, calculation and verified payment. */
class ReservationDepositTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reservationCategory(ReservationCategory::CODE_TABLE, [
            'pricing_mode' => ReservationCategory::PRICING_PER_GUEST,
            'price_per_guest' => '100.00',
            'deposit_percentage' => '10.00',
        ]);
        PaymentGateway::create([
            'provider' => 'paystack',
            'display_name' => 'Paystack',
            'public_key' => 'pk_test_reservation',
            'secret_key' => 'sk_test_reservation',
            'is_enabled' => true,
            'is_default' => true,
        ]);
    }

    private function fakePaystack(bool $paid = true, ?int $amountMinor = null): void
    {
        Http::fake(function ($request) use ($paid, $amountMinor) {
            $url = $request->url();
            if (str_contains($url, '/transaction/initialize')) {
                return Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.test/abc']], 200);
            }
            if (str_contains($url, '/transaction/verify/')) {
                $reference = urldecode(substr($url, strrpos($url, '/') + 1));

                return Http::response(['status' => true, 'data' => [
                    'status' => $paid ? 'success' : 'failed',
                    'reference' => $reference,
                    'currency' => 'GHS',
                    'amount' => $amountMinor ?? 4000,
                    'id' => 98765,
                ]], 200);
            }

            return Http::response(['status' => false], 404);
        });
    }

    private function bookWithDeposit(array $overrides = []): array
    {
        $table = $this->bookableTable('D-'.random_int(100, 999), 4);

        return $this->postJson('/api/v1/reservations', $this->reservationPayload(array_merge([
            'table_ids' => [$table->id],
            'party_size' => 4,
        ], $overrides)))->assertCreated()->json('data');
    }

    public function test_the_category_default_is_snapshotted_on_the_reservation(): void
    {
        $data = $this->bookWithDeposit();

        $this->assertSame('awaiting_payment', $data['status']);
        $this->assertSame('400.00', $data['price_total']);
        $this->assertSame('10.00', $data['deposit_percentage']);
        $this->assertSame('40.00', $data['deposit_required']);
        $this->assertSame('pending', $data['payment_status']);

        // Changing the category later must not rewrite the existing booking.
        ReservationCategory::where('code', ReservationCategory::CODE_TABLE)->update(['deposit_percentage' => '25.00']);
        $reservation = Reservation::where('reference', $data['reference'])->firstOrFail();
        $this->assertSame('10.00', $reservation->deposit_percentage);
        $this->assertSame('40.00', $reservation->deposit_required);
    }

    public function test_authorized_staff_can_override_the_deposit_with_an_audit_trail(): void
    {
        $data = $this->bookWithDeposit();
        $id = $data['reservation']['id'];

        $staff = $this->staffWith(['reservations.view', 'reservations.deposits.manage', 'reservations.financials.view']);
        Sanctum::actingAs($staff);
        $this->putJson("/api/v1/admin/reservations/{$id}/deposit", [
            'deposit_percentage' => 12.5,
            'reason' => 'Large party policy',
        ])->assertOk()
            ->assertJsonPath('data.financials.deposit_percentage', '12.50')
            ->assertJsonPath('data.financials.deposit_required', '50.00');

        $this->assertDatabaseHas('reservation_deposit_changes', [
            'reservation_id' => $id,
            'old_percentage' => '10.00',
            'new_percentage' => '12.50',
            'new_deposit_required' => '50.00',
            'actor_user_id' => $staff->id,
            'reason' => 'Large party policy',
        ]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'reservation.deposit.updated']);
    }

    public function test_staff_without_deposit_permission_cannot_override(): void
    {
        $data = $this->bookWithDeposit();
        $waiter = $this->staffWith(['reservations.view', 'reservations.manage']);
        Sanctum::actingAs($waiter);

        $this->putJson('/api/v1/admin/reservations/'.$data['reservation']['id'].'/deposit', [
            'deposit_percentage' => 50,
        ])->assertForbidden();
    }

    public function test_deposit_rounding_uses_minor_units_and_never_exceeds_the_total(): void
    {
        ReservationCategory::where('code', ReservationCategory::CODE_TABLE)->update([
            'pricing_mode' => ReservationCategory::PRICING_QUOTE,
            'deposit_percentage' => '33.33',
        ]);
        $data = $this->bookWithDeposit(['party_size' => 2]);
        $id = $data['reservation']['id'];

        $staff = $this->staffWith(['reservations.view', 'reservations.deposits.manage', 'reservations.financials.view']);
        Sanctum::actingAs($staff);

        // 33.33 × 33.33% = 11.108889 → 11.11 (half-up to the pesewa).
        $this->putJson("/api/v1/admin/reservations/{$id}/price", ['price_total' => '33.33', 'reason' => 'Agreed estimate'])
            ->assertOk()
            ->assertJsonPath('data.financials.price_total', '33.33')
            ->assertJsonPath('data.financials.deposit_required', '11.11');
    }

    public function test_verified_deposit_confirms_the_reservation_once_only(): void
    {
        $this->fakePaystack(true, 4000);
        $data = $this->bookWithDeposit();
        $reference = $data['reference'];
        $token = $data['access_token'];

        $deposit = $this->postJson("/api/v1/reservations/{$reference}/deposit?token={$token}")->assertOk();
        $transactionReference = $deposit->json('data.transaction_reference');
        $this->assertSame('https://checkout.paystack.test/abc', $deposit->json('data.checkout_url'));

        $verified = $this->postJson("/api/v1/reservations/{$reference}/payment/verify?token={$token}&reference={$transactionReference}")
            ->assertOk();
        $this->assertSame('confirmed', $verified->json('data.reservation.status'));
        $this->assertSame('deposit_paid', $verified->json('data.reservation.payment_status'));
        $this->assertSame('40.00', $verified->json('data.reservation.financials.amount_paid'));
        $this->assertSame('0.00', $verified->json('data.reservation.financials.deposit_outstanding'));

        // A duplicated callback/verify must not credit the deposit twice.
        $this->postJson("/api/v1/reservations/{$reference}/payment/verify?token={$token}&reference={$transactionReference}")->assertOk();
        $reservation = Reservation::where('reference', $reference)->firstOrFail();
        $this->assertSame('40.00', $reservation->amount_paid);
        $this->assertSame(1, PaymentTransaction::where('reservation_id', $reservation->id)->where('status', 'succeeded')->count());
        $this->assertNull(PaymentTransaction::where('reservation_id', $reservation->id)->value('order_id'));
    }

    public function test_a_failed_provider_charge_never_reduces_the_balance(): void
    {
        $this->fakePaystack(false);
        $data = $this->bookWithDeposit();
        $reference = $data['reference'];
        $token = $data['access_token'];

        $transactionReference = $this->postJson("/api/v1/reservations/{$reference}/deposit?token={$token}")
            ->assertOk()->json('data.transaction_reference');

        $this->postJson("/api/v1/reservations/{$reference}/payment/verify?token={$token}&reference={$transactionReference}")
            ->assertOk()
            ->assertJsonPath('data.reservation.status', 'awaiting_payment')
            ->assertJsonPath('data.reservation.financials.amount_paid', '0.00')
            ->assertJsonPath('data.reservation.financials.deposit_outstanding', '40.00');

        $this->assertDatabaseHas('payment_transactions', ['transaction_reference' => $transactionReference, 'status' => 'failed']);
    }

    public function test_a_provider_amount_mismatch_is_not_credited(): void
    {
        $this->fakePaystack(true, 100);
        $data = $this->bookWithDeposit();
        $reference = $data['reference'];
        $token = $data['access_token'];

        $transactionReference = $this->postJson("/api/v1/reservations/{$reference}/deposit?token={$token}")
            ->assertOk()->json('data.transaction_reference');

        $this->postJson("/api/v1/reservations/{$reference}/payment/verify?token={$token}&reference={$transactionReference}")
            ->assertOk()
            ->assertJsonPath('data.reservation.status', 'awaiting_payment')
            ->assertJsonPath('data.reservation.financials.amount_paid', '0.00');
    }

    public function test_a_late_payment_is_recorded_but_never_auto_confirms_an_expired_hold(): void
    {
        $this->fakePaystack(true, 4000);
        $data = $this->bookWithDeposit();
        $reference = $data['reference'];
        $token = $data['access_token'];

        $transactionReference = $this->postJson("/api/v1/reservations/{$reference}/deposit?token={$token}")
            ->assertOk()->json('data.transaction_reference');

        Reservation::where('reference', $reference)->update(['hold_expires_at' => now()->subMinute()]);

        $verified = $this->postJson("/api/v1/reservations/{$reference}/payment/verify?token={$token}&reference={$transactionReference}")
            ->assertOk();
        $this->assertSame('expired', $verified->json('data.reservation.status'));
        $this->assertSame('40.00', $verified->json('data.reservation.financials.amount_paid'));
        $this->assertDatabaseHas('reservation_status_events', ['event_type' => 'late_payment']);
    }

    public function test_a_deposit_cannot_be_applied_to_a_different_reservation(): void
    {
        $this->fakePaystack(true, 4000);
        $first = $this->bookWithDeposit();
        $second = $this->bookWithDeposit();

        $transactionReference = $this->postJson('/api/v1/reservations/'.$first['reference'].'/deposit?token='.$first['access_token'])
            ->assertOk()->json('data.transaction_reference');

        $this->postJson('/api/v1/reservations/'.$second['reference'].'/payment/verify?token='.$second['access_token'].'&reference='.$transactionReference)
            ->assertStatus(409);

        $this->assertSame('0.00', Reservation::where('reference', $second['reference'])->value('amount_paid'));
        $this->assertSame('0.00', Reservation::where('reference', $first['reference'])->value('amount_paid'));
    }

    public function test_price_and_deposit_changes_are_recorded_as_history(): void
    {
        $data = $this->bookWithDeposit();
        $id = $data['reservation']['id'];
        $staff = $this->staffWith(['reservations.view', 'reservations.deposits.manage', 'reservations.financials.view']);
        Sanctum::actingAs($staff);

        $this->putJson("/api/v1/admin/reservations/{$id}/price", ['price_total' => '500.00', 'reason' => 'Extra course'])
            ->assertOk()
            ->assertJsonPath('data.financials.deposit_required', '50.00');

        $this->assertSame(1, ReservationDepositChange::where('reservation_id', $id)->count());
    }
}
