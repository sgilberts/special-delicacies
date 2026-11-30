<?php

namespace Tests\Feature;

use App\Models\ReservationCategory;
use App\Models\RestaurantTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/** Phase 15 (P15.2) — seating areas, table booking fields and resource permissions. */
class ReservationResourceTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    public function test_staff_can_create_and_manage_seating_areas(): void
    {
        $staff = $this->staffWith(['reservations.resources.manage']);
        Sanctum::actingAs($staff);

        $created = $this->postJson('/api/v1/admin/seating-areas', [
            'name' => 'Garden Terrace',
            'description' => 'Outdoor seating',
            'capacity' => 24,
        ])->assertCreated();

        $areaId = $created->json('data.id');
        $this->assertDatabaseHas('seating_areas', ['id' => $areaId, 'name' => 'Garden Terrace', 'is_bookable' => true]);

        $this->putJson("/api/v1/admin/seating-areas/{$areaId}", ['capacity' => 30])->assertOk();
        $this->assertDatabaseHas('seating_areas', ['id' => $areaId, 'capacity' => 30]);

        $this->patchJson("/api/v1/admin/seating-areas/{$areaId}/status")->assertOk();
        $this->assertDatabaseHas('seating_areas', ['id' => $areaId, 'is_active' => false]);
    }

    public function test_a_table_can_be_assigned_to_an_area_and_made_booking_eligible(): void
    {
        $staff = $this->staffWith(['reservations.resources.manage', 'tables.manage', 'tables.create', 'tables.update']);
        Sanctum::actingAs($staff);

        $area = $this->seatingArea('Main Dining', 40);

        $response = $this->postJson('/api/v1/admin/tables', [
            'table_number' => 'T-100',
            'display_name' => 'Window table',
            'capacity' => 6,
            'seating_area_id' => $area->id,
            'booking_eligible' => true,
            'display_order' => 2,
        ])->assertCreated();

        $table = RestaurantTable::findOrFail($response->json('data.id'));
        $this->assertSame($area->id, $table->seating_area_id);
        $this->assertSame('Window table', $table->display_name);
        $this->assertTrue($table->booking_eligible);
    }

    public function test_a_seating_area_with_tables_or_history_cannot_be_deleted(): void
    {
        $staff = $this->staffWith(['reservations.resources.manage']);
        Sanctum::actingAs($staff);

        $area = $this->seatingArea('Private Room');
        $this->bookableTable('P-1', 8, $area);

        $this->deleteJson("/api/v1/admin/seating-areas/{$area->id}")->assertStatus(422);
        $this->assertDatabaseHas('seating_areas', ['id' => $area->id]);
    }

    public function test_waiter_cannot_manage_reservation_resources(): void
    {
        $waiter = $this->staffWith(['reservations.view', 'reservations.manage']);
        Sanctum::actingAs($waiter);

        $this->postJson('/api/v1/admin/seating-areas', ['name' => 'Rooftop', 'capacity' => 10])->assertForbidden();
    }

    public function test_deactivated_table_is_not_offered_for_booking(): void
    {
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $this->bookableTable('T-200', 4, null, ['is_active' => false]);

        $response = $this->getJson('/api/v1/reservations/config')->assertOk();
        $this->assertCount(0, $response->json('data.tables'));

        $availability = $this->getJson('/api/v1/reservations/availability?date='.now()->addDays(2)->toDateString().'&start_time=18:00&end_time=20:00&party_size=2')
            ->assertOk();
        $this->assertCount(0, $availability->json('data.tables'));
    }
}
