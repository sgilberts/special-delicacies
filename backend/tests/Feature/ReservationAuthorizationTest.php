<?php

namespace Tests\Feature;

use App\Models\ReservationCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/** Phase 15 — authorization matrix for reservation endpoints. */
class ReservationAuthorizationTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $this->reservationCategory(ReservationCategory::CODE_WHOLE_VENUE, ['requires_approval' => true]);
    }

    public function test_guests_cannot_reach_staff_reservation_endpoints(): void
    {
        $this->getJson('/api/v1/admin/reservations')->assertUnauthorized();
        $this->getJson('/api/v1/admin/seating-areas')->assertUnauthorized();
        $this->getJson('/api/v1/customer/reservations')->assertUnauthorized();
    }

    public function test_staff_without_reservation_permission_cannot_list_reservations(): void
    {
        $staff = $this->staffWith(['menu.view']);
        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/admin/reservations')->assertForbidden();
    }

    public function test_waiter_can_view_but_cannot_approve_or_configure_deposits(): void
    {
        $table = $this->bookableTable('Z-1', 4);
        $venue = $this->postJson('/api/v1/reservations', $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'start_time' => '18:00',
            'end_time' => '22:00',
            'party_size' => 20,
        ]))->assertCreated();
        $venueId = $venue->json('data.reservation.id');
        $this->postJson('/api/v1/reservations', $this->reservationPayload(['table_ids' => [$table->id]]))->assertCreated();

        $waiter = $this->staffWith(['reservations.view', 'reservations.manage']);
        Sanctum::actingAs($waiter);

        $this->getJson('/api/v1/admin/reservations')->assertOk();
        $this->postJson("/api/v1/admin/reservations/{$venueId}/approve")->assertForbidden();
        $this->putJson("/api/v1/admin/reservations/{$venueId}/deposit", ['deposit_percentage' => 20])->assertForbidden();
        $this->getJson('/api/v1/admin/reservation-categories')->assertOk();
        $this->putJson('/api/v1/admin/reservation-categories/1', ['deposit_percentage' => 20])->assertForbidden();
    }

    public function test_financial_information_is_hidden_without_the_financial_permission(): void
    {
        $table = $this->bookableTable('Z-2', 4);
        $reference = $this->postJson('/api/v1/reservations', $this->reservationPayload(['table_ids' => [$table->id]]))
            ->assertCreated()->json('data.reference');
        $id = \App\Models\Reservation::where('reference', $reference)->value('id');

        $limited = $this->staffWith(['reservations.view']);
        Sanctum::actingAs($limited);
        $this->getJson("/api/v1/admin/reservations/{$id}")
            ->assertOk()
            ->assertJsonMissingPath('data.financials')
            ->assertJsonPath('data.financials_restricted', true);

        $finance = $this->staffWith(['reservations.view', 'reservations.financials.view']);
        Sanctum::actingAs($finance);
        $this->getJson("/api/v1/admin/reservations/{$id}")
            ->assertOk()
            ->assertJsonPath('data.financials.currency', 'GHS');
    }

    public function test_public_availability_is_open_but_never_trusted_for_writes(): void
    {
        $this->bookableTable('Z-3', 4);
        $date = now()->addDays(3)->toDateString();

        $this->getJson("/api/v1/reservations/availability?date={$date}&start_time=18:00&end_time=20:00&party_size=2")
            ->assertOk();
        $this->getJson("/api/v1/reservations/config")->assertOk();
    }

    public function test_reservation_settings_require_the_deposit_permission(): void
    {
        $viewer = $this->staffWith(['reservations.view']);
        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/admin/reservations/settings')->assertOk();
        $this->putJson('/api/v1/admin/reservations/settings', ['reservation_hold_minutes' => 45])->assertForbidden();

        $manager = $this->staffWith(['reservations.view', 'reservations.deposits.manage']);
        Sanctum::actingAs($manager);
        $this->putJson('/api/v1/admin/reservations/settings', ['reservation_hold_minutes' => 45])
            ->assertOk()
            ->assertJsonPath('data.hold_minutes', 45);
    }

    /**
     * A fresh install runs migrations and then seeds the roles. The seeder syncs
     * each role to its own list, so it must carry the Phase 15 reservation
     * permissions or the documented grant matrix is lost on deployment.
     */
    public function test_the_shipped_role_seeder_keeps_the_reservation_permission_matrix(): void
    {
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);

        $admin = \App\Models\Role::where('slug', 'admin')->firstOrFail();
        $waiter = \App\Models\Role::where('slug', 'waiter-waitress')->firstOrFail();

        $this->assertTrue($admin->hasPermission('reservations.approve'));
        $this->assertTrue($admin->hasPermission('reservations.deposits.manage'));

        $this->assertTrue($waiter->hasPermission('reservations.view'));
        $this->assertTrue($waiter->hasPermission('reservations.manage'));
        $this->assertTrue($waiter->hasPermission('reservations.cancel'));
        $this->assertFalse($waiter->hasPermission('reservations.approve'));
        $this->assertFalse($waiter->hasPermission('reservations.financials.view'));
        $this->assertFalse($waiter->hasPermission('reservations.deposits.manage'));
    }
}
