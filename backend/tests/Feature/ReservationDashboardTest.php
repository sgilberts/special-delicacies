<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/**
 * The staff dashboard's reservation section and the reservations workspace.
 *
 * The regression this covers: the shared data table offers a 100-rows page
 * size, while the dashboard service endpoint rejected anything over 50, so
 * choosing 100 rows turned the reservation list into a 422 and the section
 * reported that its records could not be loaded.
 */
class ReservationDashboardTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $this->reservationCategory(ReservationCategory::CODE_WHOLE_VENUE, ['requires_approval' => true]);
    }

    private function booking(string $reference, string $status = Reservation::STATUS_PENDING, string $mode = Reservation::MODE_TABLE, array $overrides = []): Reservation
    {
        $code = $mode === Reservation::MODE_VENUE ? ReservationCategory::CODE_WHOLE_VENUE : ReservationCategory::CODE_TABLE;
        $category = ReservationCategory::where('code', $code)->firstOrFail();

        return Reservation::create(array_merge([
            'reference' => $reference,
            'reservation_category_id' => $category->id,
            'resource_mode' => $mode,
            'status' => $status,
            'party_size' => 4,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'contact_name' => 'Guest '.$reference,
            'contact_phone' => '+2332000'.substr((string) crc32($reference), 0, 6),
        ], $overrides));
    }

    private function superAdmin(): User
    {
        $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin']);
        $role->permissions()->sync(Permission::query()->pluck('id'));
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    public function test_guests_cannot_read_the_dashboard_reservation_section(): void
    {
        $this->getJson('/api/v1/admin/dashboard/services')->assertUnauthorized();
        $this->getJson('/api/v1/admin/dashboard/services/reservations')->assertUnauthorized();
        $this->getJson('/api/v1/admin/reservations')->assertUnauthorized();
    }

    public function test_an_authenticated_staff_session_loads_reservation_records(): void
    {
        $this->booking('RSV-LOAD-1');
        $waiter = $this->staffWith(['reservations.view', 'reservations.manage']);
        Sanctum::actingAs($waiter);

        $this->getJson('/api/v1/admin/reservations')
            ->assertOk()
            ->assertJsonPath('data.0.reference', 'RSV-LOAD-1')
            ->assertJsonPath('meta.total', 1);

        $this->getJson('/api/v1/admin/dashboard/services')
            ->assertOk()
            ->assertJsonPath('data.sections.reservations.total', 1);
    }

    public function test_the_shared_table_page_size_of_one_hundred_is_accepted(): void
    {
        // The regression: 100 rows per page used to answer 422 and the widget
        // showed "These records could not be loaded."
        $this->booking('RSV-PAGE-1');
        $waiter = $this->staffWith(['reservations.view', 'reservations.manage']);
        Sanctum::actingAs($waiter);

        $this->getJson('/api/v1/admin/dashboard/services/reservations?per_page=100')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100)
            ->assertJsonPath('meta.total', 1);

        $this->getJson('/api/v1/admin/dashboard/services/reservations?per_page=101')
            ->assertStatus(422);
    }

    public function test_staff_without_the_reservation_permission_are_denied(): void
    {
        $this->booking('RSV-DENY-1');
        $kitchen = $this->staffWith(['menu.view']);
        Sanctum::actingAs($kitchen);

        $this->getJson('/api/v1/admin/reservations')->assertForbidden();
        $this->getJson('/api/v1/admin/dashboard/services/reservations')->assertForbidden();
    }

    public function test_a_super_administrator_keeps_full_access_and_sees_money(): void
    {
        $this->booking('RSV-ADMIN-1');
        Sanctum::actingAs($this->superAdmin());

        $this->getJson('/api/v1/admin/reservations')
            ->assertOk()
            ->assertJsonPath('data.0.reference', 'RSV-ADMIN-1');

        $this->getJson('/api/v1/admin/dashboard/services/reservations')
            ->assertOk()
            ->assertJsonPath('data.0.reference', 'RSV-ADMIN-1')
            ->assertJsonStructure(['data' => [['financials']]]);
    }

    public function test_financial_information_is_withheld_without_the_financial_permission(): void
    {
        $this->booking('RSV-MONEY-1');
        $waiter = $this->staffWith(['reservations.view', 'reservations.manage']);
        Sanctum::actingAs($waiter);

        $this->getJson('/api/v1/admin/dashboard/services/reservations')
            ->assertOk()
            ->assertJsonPath('data.0.financials', null);
    }

    public function test_venue_bookings_are_scoped_to_their_own_section(): void
    {
        $this->booking('RSV-TABLE-1');
        $this->booking('RSV-VENUE-1', Reservation::STATUS_CONFIRMED, Reservation::MODE_VENUE);
        $waiter = $this->staffWith(['reservations.view', 'reservations.manage']);
        Sanctum::actingAs($waiter);

        $tables = $this->getJson('/api/v1/admin/dashboard/services/reservations')->assertOk()->json('data');
        $venues = $this->getJson('/api/v1/admin/dashboard/services/bookings')->assertOk()->json('data');

        $this->assertSame(['RSV-TABLE-1'], array_column($tables, 'reference'));
        $this->assertSame(['RSV-VENUE-1'], array_column($venues, 'reference'));
    }

    public function test_an_empty_register_is_an_empty_result_not_an_error(): void
    {
        $waiter = $this->staffWith(['reservations.view', 'reservations.manage']);
        Sanctum::actingAs($waiter);

        $this->getJson('/api/v1/admin/reservations')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);

        $this->getJson('/api/v1/admin/dashboard/services')
            ->assertOk()
            ->assertJsonPath('data.sections.reservations.total', 0);
    }

    public function test_pagination_status_and_date_filters_keep_working(): void
    {
        $this->booking('RSV-F-1', Reservation::STATUS_PENDING, Reservation::MODE_TABLE, ['starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHours(2)]);
        $this->booking('RSV-F-2', Reservation::STATUS_CONFIRMED, Reservation::MODE_TABLE, ['starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHours(2)]);
        $this->booking('RSV-F-3', Reservation::STATUS_CONFIRMED, Reservation::MODE_TABLE, ['starts_at' => now()->addDays(4), 'ends_at' => now()->addDays(4)->addHours(2)]);
        $waiter = $this->staffWith(['reservations.view', 'reservations.manage']);
        Sanctum::actingAs($waiter);

        $page = $this->getJson('/api/v1/admin/reservations?per_page=2&page=2')->assertOk();
        $this->assertSame(3, $page->json('meta.total'));
        $this->assertCount(1, $page->json('data'));

        $confirmed = $this->getJson('/api/v1/admin/reservations?status=confirmed')->assertOk();
        $this->assertSame(2, $confirmed->json('meta.total'));

        $date = now()->addDays(3)->toDateString();
        $byDate = $this->getJson('/api/v1/admin/reservations?date='.$date)->assertOk();
        $this->assertSame(['RSV-F-2'], array_column($byDate->json('data'), 'reference'));
    }

    public function test_search_matches_reference_and_guest_without_widening_scope(): void
    {
        $this->booking('RSV-SEARCH-1');
        $this->booking('RSV-OTHER-1');
        $waiter = $this->staffWith(['reservations.view', 'reservations.manage']);
        Sanctum::actingAs($waiter);

        $found = $this->getJson('/api/v1/admin/reservations?search=SEARCH')->assertOk();

        $this->assertSame(['RSV-SEARCH-1'], array_column($found->json('data'), 'reference'));
    }
}
