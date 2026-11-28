<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Customer;
use App\Models\Reservation;
use App\Models\ReservationDepositObligation;
use App\Models\ReservationDepositPolicy;
use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueOperatingHour;
use App\Services\ReservationDepositCalculator;
use App\Services\ReservationDepositObligationService;
use App\Services\ReservationDepositPolicyResolver;
use App\Services\ReservationDepositPolicyService;
use App\Services\ReservationLifecycleService;
use Database\Seeders\RoleAndPermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Stage 5.5 — reservation deposit foundation.
 *
 * Covers the policy model, its activation lifecycle, integer-minor-unit
 * calculation and rounding, policy selection, immutable obligation snapshots,
 * duplicate prevention, authorisation and audit — plus the guarantee that the
 * accepted Stage 5.4 lifecycle is unchanged.
 *
 * No test asserts a business percentage: every percentage and amount here is a
 * fixture, not an approved default.
 */
class Stage55DepositFoundationTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-24';

    private ReservationDepositPolicyService $policies;

    private ReservationDepositObligationService $obligations;

    private User $admin;

    private User $waiter;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);

        $this->policies = app(ReservationDepositPolicyService::class);
        $this->obligations = app(ReservationDepositObligationService::class);

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('slug', 'admin')->first());

        $this->waiter = User::factory()->create();
        $this->waiter->roles()->attach(Role::where('slug', 'waiter-waitress')->first());

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->roles()->attach(Role::where('slug', 'super-admin')->first());
    }

    // ------------------------------------------------------------- fixtures

    private function venue(string $code = 'MAIN'): Venue
    {
        $venue = Venue::create([
            'name' => 'Main Dining Room',
            'code' => $code,
            'venue_type' => Venue::TYPE_DINING_AREA,
            'operational_status' => Venue::STATUS_ACTIVE,
            'reservation_enabled' => true,
        ]);

        for ($day = 0; $day <= 6; $day++) {
            VenueOperatingHour::create([
                'venue_id' => $venue->id,
                'day_of_week' => $day,
                'opens_at' => '11:00',
                'closes_at' => '22:00',
                'is_closed' => false,
            ]);
        }

        return $venue;
    }

    private function table(Venue $venue, string $number = 'T1'): RestaurantTable
    {
        return RestaurantTable::create([
            'table_number' => $number,
            'venue_id' => $venue->id,
            'capacity' => 4,
            'is_active' => true,
            'operational_status' => RestaurantTable::OPERATIONAL_AVAILABLE,
            'reservation_eligible' => true,
        ]);
    }

    private function customer(string $phone = '0209000001'): Customer
    {
        return Customer::create([
            'name' => 'Ama Mensah',
            'email' => $phone.'@example.test',
            'phone' => $phone,
            'password' => 'Secret123!',
        ]);
    }

    private function reservation(?string $bookingValue = '1234.50', array $overrides = []): Reservation
    {
        $venue = $overrides['venue'] ?? $this->venue();
        unset($overrides['venue']);

        return Reservation::create($overrides + [
            'reference' => 'RES-'.str_pad((string) (Reservation::query()->count() + 1), 6, '0', STR_PAD_LEFT),
            'customer_id' => $this->customer('0209'.str_pad((string) (Customer::query()->count() + 1), 6, '0', STR_PAD_LEFT))->id,
            'venue_id' => $venue->id,
            'category' => Reservation::CATEGORY_SINGLE_TABLE,
            'reservation_date' => self::DATE,
            'start_time' => '19:00',
            'end_time' => '21:00',
            'guest_count' => 4,
            'status' => Reservation::STATUS_CONFIRMED,
            'booking_value' => $bookingValue,
            'booking_currency' => 'GHS',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function percentagePolicy(array $overrides = []): ReservationDepositPolicy
    {
        return $this->policies->create($this->admin, $overrides + [
            'name' => 'Percentage fixture',
            'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
            'percentage_basis_points' => 2500,
        ]);
    }

    // -------------------------------------------------- policy validation

    public function test_a_percentage_policy_requires_a_percentage(): void
    {
        $this->expectException(ValidationException::class);

        $this->policies->create($this->admin, [
            'name' => 'Missing percentage',
            'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
        ]);
    }

    public function test_a_percentage_must_be_greater_than_zero_and_at_most_one_hundred(): void
    {
        foreach ([0, 10001] as $basisPoints) {
            try {
                $this->policies->create($this->admin, [
                    'name' => 'Out of range',
                    'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
                    'percentage_basis_points' => $basisPoints,
                ]);
                $this->fail("Percentage {$basisPoints} was accepted.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('percentage_basis_points', $exception->errors());
            }
        }

        $this->assertSame(0, ReservationDepositPolicy::query()->count());
    }

    public function test_a_fixed_policy_requires_an_amount_greater_than_zero(): void
    {
        foreach ([null, 0] as $amount) {
            try {
                $this->policies->create($this->admin, [
                    'name' => 'Fixed fixture',
                    'basis' => ReservationDepositPolicy::BASIS_FIXED_AMOUNT,
                    'fixed_amount_minor' => $amount,
                ]);
                $this->fail('A fixed policy without an amount was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('fixed_amount_minor', $exception->errors());
            }
        }
    }

    public function test_a_policy_cannot_mix_percentage_and_fixed_amounts(): void
    {
        try {
            $this->policies->create($this->admin, [
                'name' => 'Mixed',
                'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
                'percentage_basis_points' => 2000,
                'fixed_amount_minor' => 5000,
            ]);
            $this->fail('A mixed policy was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('fixed_amount_minor', $exception->errors());
        }
    }

    public function test_minimum_above_maximum_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->policies->create($this->admin, [
            'name' => 'Bad clamps',
            'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
            'percentage_basis_points' => 2000,
            'minimum_amount_minor' => 10000,
            'maximum_amount_minor' => 5000,
        ]);
    }

    public function test_an_effective_end_before_its_start_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->policies->create($this->admin, [
            'name' => 'Bad window',
            'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
            'percentage_basis_points' => 2000,
            'effective_from' => '2027-02-01',
            'effective_to' => '2027-01-01',
        ]);
    }

    public function test_an_unknown_category_or_currency_is_rejected(): void
    {
        try {
            $this->policies->create($this->admin, [
                'name' => 'Bad category',
                'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
                'percentage_basis_points' => 2000,
                'category' => 'banquet',
            ]);
            $this->fail('An unknown category was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('category', $exception->errors());
        }

        try {
            $this->policies->create($this->admin, [
                'name' => 'Bad currency',
                'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
                'percentage_basis_points' => 2000,
                'currency' => 'USD',
            ]);
            $this->fail('An unsupported currency was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('currency', $exception->errors());
        }
    }

    // ------------------------------------------- activation and immutability

    public function test_a_policy_is_created_as_a_draft_and_activates_and_deactivates(): void
    {
        $policy = $this->percentagePolicy();

        $this->assertSame(ReservationDepositPolicy::STATUS_DRAFT, $policy->status);

        $activated = $this->policies->activate($this->admin, $policy);
        $this->assertSame(ReservationDepositPolicy::STATUS_ACTIVE, $activated->status);
        $this->assertNotNull($activated->activated_at);

        $deactivated = $this->policies->deactivate($this->admin, $activated, 'Owner withdrew the policy.');
        $this->assertSame(ReservationDepositPolicy::STATUS_INACTIVE, $deactivated->status);
        $this->assertNotNull($deactivated->deactivated_at);
    }

    public function test_a_draft_can_be_edited_but_an_activated_policy_cannot(): void
    {
        $policy = $this->percentagePolicy();

        $updated = $this->policies->update($this->admin, $policy, ['percentage_basis_points' => 3000]);
        $this->assertSame(3000, $updated->percentage_basis_points);

        $updated = $this->policies->activate($this->admin, $updated);

        try {
            $this->policies->update($this->admin, $updated, ['percentage_basis_points' => 4000]);
            $this->fail('An activated policy was edited.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        // The model refuses a direct write too, so no code path can bypass it.
        $this->expectException(DomainException::class);
        $updated->percentage_basis_points = 4000;
        $updated->save();
    }

    public function test_a_second_overlapping_active_policy_is_refused(): void
    {
        $first = $this->policies->activate($this->admin, $this->percentagePolicy(['name' => 'First']));
        $second = $this->percentagePolicy(['name' => 'Second']);

        $this->expectException(ValidationException::class);
        $this->policies->activate($this->admin, $second);
    }

    public function test_non_overlapping_scopes_can_both_be_active(): void
    {
        $single = $this->policies->activate($this->admin, $this->percentagePolicy([
            'name' => 'Single table',
            'category' => Reservation::CATEGORY_SINGLE_TABLE,
        ]));

        $multiple = $this->policies->activate($this->admin, $this->percentagePolicy([
            'name' => 'Multiple tables',
            'category' => Reservation::CATEGORY_MULTIPLE_TABLES,
        ]));

        $this->assertTrue($single->isActive());
        $this->assertTrue($multiple->isActive());
    }

    // ---------------------------------------------------------- calculation

    public function test_a_percentage_calculates_in_pesewas(): void
    {
        $policy = $this->percentagePolicy(['percentage_basis_points' => 2500]);

        $result = app(ReservationDepositCalculator::class)->calculate($policy, '1234.50', 4);

        // 25.00 % of GHS 1,234.50 = GHS 308.625 -> 30,863 pesewas.
        $this->assertSame(123450, $result['booking_value_minor']);
        $this->assertSame(30863, $result['required_amount_minor']);
        $this->assertSame('GHS', $result['currency']);
    }

    public function test_a_half_pesewa_rounds_up(): void
    {
        $policy = $this->percentagePolicy(['percentage_basis_points' => 5000]);

        // 50 % of GHS 0.01 = 0.5 pesewas -> 1 pesewa.
        $result = app(ReservationDepositCalculator::class)->calculate($policy, '0.01', 1);

        $this->assertSame(1, $result['required_amount_minor']);
    }

    public function test_minimum_and_maximum_clamps_apply(): void
    {
        $calculator = app(ReservationDepositCalculator::class);

        $floor = $this->percentagePolicy([
            'name' => 'Floor',
            'percentage_basis_points' => 1000,
            'minimum_amount_minor' => 20000,
        ]);
        $this->assertSame(20000, $calculator->calculate($floor, '100.00', 2)['required_amount_minor']);

        $ceiling = $this->percentagePolicy([
            'name' => 'Ceiling',
            'percentage_basis_points' => 5000,
            'maximum_amount_minor' => 15000,
        ]);
        $this->assertSame(15000, $calculator->calculate($ceiling, '1000.00', 2)['required_amount_minor']);
    }

    public function test_a_fixed_policy_ignores_the_booking_value(): void
    {
        $policy = $this->policies->create($this->admin, [
            'name' => 'Fixed fixture',
            'basis' => ReservationDepositPolicy::BASIS_FIXED_AMOUNT,
            'fixed_amount_minor' => 12345,
        ]);

        $result = app(ReservationDepositCalculator::class)->calculate($policy, null, 6);

        $this->assertSame(12345, $result['required_amount_minor']);
        $this->assertNull($result['booking_value_minor']);
    }

    public function test_a_percentage_policy_without_a_booking_value_cannot_calculate(): void
    {
        $policy = $this->percentagePolicy();

        $this->expectException(DomainException::class);
        app(ReservationDepositCalculator::class)->calculate($policy, null, 4);
    }

    // ------------------------------------------------------------- selection

    public function test_the_resolver_matches_on_category_venue_and_effective_window(): void
    {
        $resolver = app(ReservationDepositPolicyResolver::class);
        $venue = $this->venue();

        $reservation = $this->reservation(null, ['venue' => $venue]);

        // No policy at all -> no deposit.
        $this->assertNull($resolver->resolve($reservation));

        // A different category never matches.
        $other = $this->policies->activate($this->admin, $this->percentagePolicy([
            'name' => 'Other category',
            'category' => Reservation::CATEGORY_MULTIPLE_TABLES,
        ]));
        $this->assertNull($resolver->resolve($reservation));

        // A policy outside the effective window never matches.
        $other->update(['status' => ReservationDepositPolicy::STATUS_INACTIVE]);
        $future = $this->policies->activate($this->admin, $this->percentagePolicy([
            'name' => 'Future',
            'effective_from' => '2027-01-01',
        ]));
        $this->assertNull($resolver->resolve($reservation));

        // An in-window policy for this venue and category matches.
        $future->update(['status' => ReservationDepositPolicy::STATUS_INACTIVE]);
        $matching = $this->policies->activate($this->admin, $this->percentagePolicy([
            'name' => 'Matching',
            'category' => Reservation::CATEGORY_SINGLE_TABLE,
            'venue_id' => $venue->id,
            'effective_from' => '2026-12-01',
            'effective_to' => '2026-12-31',
        ]));

        $this->assertSame($matching->id, $resolver->resolve($reservation)?->id);
    }

    public function test_an_ambiguous_policy_set_is_refused_rather_than_guessed(): void
    {
        // Two active policies written directly, bypassing the activation guard.
        ReservationDepositPolicy::create([
            'name' => 'A',
            'status' => ReservationDepositPolicy::STATUS_ACTIVE,
            'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
            'percentage_basis_points' => 1000,
        ]);
        ReservationDepositPolicy::create([
            'name' => 'B',
            'status' => ReservationDepositPolicy::STATUS_ACTIVE,
            'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
            'percentage_basis_points' => 2000,
        ]);

        $this->expectException(DomainException::class);
        app(ReservationDepositPolicyResolver::class)->resolve($this->reservation());
    }

    // ------------------------------------------------------------ obligations

    public function test_no_policy_means_no_obligation(): void
    {
        $reservation = $this->reservation();

        try {
            $this->obligations->create($this->admin, $reservation);
            $this->fail('An obligation was created without a policy.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('policy', $exception->errors());
        }

        $this->assertSame(0, ReservationDepositObligation::query()->count());
    }

    public function test_an_obligation_snapshots_the_policy_and_amount(): void
    {
        $policy = $this->policies->activate($this->admin, $this->percentagePolicy(['percentage_basis_points' => 2500]));
        $reservation = $this->reservation('1234.50');

        $obligation = $this->obligations->create($this->admin, $reservation);

        $this->assertSame(ReservationDepositObligation::STATUS_OPEN, $obligation->status);
        $this->assertSame(30863, $obligation->required_amount_minor);
        $this->assertSame(123450, $obligation->booking_value_minor);
        $this->assertSame($policy->id, $obligation->policy_id);
        $this->assertSame(2500, $obligation->policy_snapshot['policy']['percentage_basis_points']);
        $this->assertSame(30863, $obligation->policy_snapshot['calculation']['required_amount_minor']);

        $this->assertSame(
            1,
            AdminAuditLog::query()->where('action', 'reservation.deposit.obligation_created')->count()
        );
    }

    public function test_a_duplicate_obligation_is_not_created(): void
    {
        $this->policies->activate($this->admin, $this->percentagePolicy());
        $reservation = $this->reservation();

        $first = $this->obligations->create($this->admin, $reservation);
        $second = $this->obligations->create($this->admin, $reservation);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, ReservationDepositObligation::query()->count());
    }

    public function test_a_policy_change_never_rewrites_an_existing_obligation(): void
    {
        $first = $this->policies->activate($this->admin, $this->percentagePolicy([
            'name' => 'Original',
            'percentage_basis_points' => 2500,
        ]));
        $reservation = $this->reservation('1234.50');
        $obligation = $this->obligations->create($this->admin, $reservation);

        // A different, more expensive policy replaces the original one.
        $this->policies->deactivate($this->admin, $first, 'Replaced.');
        $this->policies->activate($this->admin, $this->percentagePolicy([
            'name' => 'Replacement',
            'percentage_basis_points' => 5000,
        ]));

        $obligation->refresh();

        $this->assertSame(30863, $obligation->required_amount_minor);
        $this->assertSame(2500, $obligation->policy_snapshot['policy']['percentage_basis_points']);
        $this->assertSame(1, ReservationDepositObligation::query()->count());
    }

    public function test_an_obligation_cannot_be_edited_or_deleted(): void
    {
        $this->policies->activate($this->admin, $this->percentagePolicy());
        $obligation = $this->obligations->create($this->admin, $this->reservation());

        try {
            $obligation->required_amount_minor = 1;
            $obligation->save();
            $this->fail('An obligation amount was rewritten.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('immutable', $exception->getMessage());
        }

        $this->expectException(DomainException::class);
        $obligation->delete();
    }

    public function test_only_the_open_obligation_lifecycle_may_be_written(): void
    {
        $this->policies->activate($this->admin, $this->percentagePolicy());
        $obligation = $this->obligations->create($this->admin, $this->reservation());

        $obligation->update([
            'status' => ReservationDepositObligation::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancellation_reason' => 'Withdrawn.',
        ]);

        $this->assertSame(ReservationDepositObligation::STATUS_CANCELLED, $obligation->fresh()->status);
    }

    public function test_a_closed_reservation_cannot_acquire_an_obligation(): void
    {
        $this->policies->activate($this->admin, $this->percentagePolicy());
        $reservation = $this->reservation(null, ['status' => Reservation::STATUS_CANCELLED]);

        $this->expectException(ValidationException::class);
        $this->obligations->create($this->admin, $reservation);
    }

    // --------------------------------------- lifecycle stays untouched (5.4)

    public function test_the_stage_54_lifecycle_does_not_create_a_deposit_obligation(): void
    {
        $this->policies->activate($this->admin, $this->percentagePolicy());

        $venue = $this->venue('LIFECYCLE');
        $table = $this->table($venue, 'L1');
        $customer = $this->customer('0209111222');

        $lifecycle = app(ReservationLifecycleService::class);

        $reservation = $lifecycle->create($this->admin, [
            'customer_id' => $customer->id,
            'venue_id' => $venue->id,
            'reservation_date' => self::DATE,
            'start_time' => '18:00',
            'end_time' => '20:00',
            'guest_count' => 4,
            'table_ids' => [$table->id],
        ]);

        $lifecycle->confirm($this->admin, $reservation);

        $this->assertSame(Reservation::STATUS_CONFIRMED, $reservation->fresh()->status);
        $this->assertSame(0, ReservationDepositObligation::query()->count());
        $this->assertFalse((bool) $reservation->fresh()->deposit_required);
    }

    public function test_rescheduling_leaves_an_existing_obligation_untouched(): void
    {
        $this->policies->activate($this->admin, $this->percentagePolicy());

        $venue = $this->venue('RESCHEDULE');
        $table = $this->table($venue, 'R1');
        $customer = $this->customer('0209333444');

        $lifecycle = app(ReservationLifecycleService::class);

        $reservation = $lifecycle->create($this->admin, [
            'customer_id' => $customer->id,
            'venue_id' => $venue->id,
            'reservation_date' => self::DATE,
            'start_time' => '18:00',
            'end_time' => '20:00',
            'guest_count' => 4,
            'table_ids' => [$table->id],
        ]);

        $reservation->update(['booking_value' => '1000.00']);
        $obligation = $this->obligations->create($this->admin, $reservation);

        $lifecycle->reschedule($this->admin, $reservation->fresh(), [
            'reservation_date' => '2026-12-26',
            'start_time' => '18:00',
            'end_time' => '20:00',
        ]);

        $obligation->refresh();

        $this->assertSame(25000, $obligation->required_amount_minor);
        $this->assertSame(100000, $obligation->booking_value_minor);
        $this->assertSame(1, ReservationDepositObligation::query()->count());
    }

    // ------------------------------------------------------- authorisation

    public function test_deposit_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/admin/reservations/1/deposit')->assertStatus(401);
        $this->getJson('/api/v1/admin/reservation-deposit-policies')->assertStatus(401);
        $this->postJson('/api/v1/admin/reservation-deposit-policies', [])->assertStatus(401);
    }

    public function test_a_staff_member_without_the_deposit_permissions_is_denied(): void
    {
        Sanctum::actingAs($this->waiter);

        $this->getJson('/api/v1/admin/reservation-deposit-policies')->assertStatus(403);
        $this->postJson('/api/v1/admin/reservation-deposit-policies', [
            'name' => 'Denied',
            'basis' => 'percentage',
            'percentage_basis_points' => 1000,
        ])->assertStatus(403);

        $this->assertSame(0, ReservationDepositPolicy::query()->count());
    }

    public function test_no_role_is_granted_policy_management_in_this_stage(): void
    {
        // The permission exists for authorisation, but no role grant is written.
        $this->assertDatabaseHas('permissions', ['slug' => 'reservations.deposits.policy.manage']);

        $adminPermissionSlugs = $this->admin->fresh()->roles
            ->flatMap(fn (Role $role) => $role->permissions)
            ->pluck('slug')
            ->all();

        $this->assertNotContains('reservations.deposits.policy.manage', $adminPermissionSlugs);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/admin/reservation-deposit-policies')->assertStatus(403);
    }

    public function test_super_admin_can_administer_policies_and_the_write_is_audited(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $created = $this->postJson('/api/v1/admin/reservation-deposit-policies', [
            'name' => 'Fixture policy',
            'basis' => 'percentage',
            'percentage_basis_points' => 2000,
        ])->assertStatus(201)
            ->assertJsonPath('data.status', ReservationDepositPolicy::STATUS_DRAFT)
            ->assertJsonPath('data.percentage', '20.00');

        $id = (int) $created->json('data.id');

        $this->postJson("/api/v1/admin/reservation-deposit-policies/{$id}/activate")
            ->assertOk()
            ->assertJsonPath('data.status', ReservationDepositPolicy::STATUS_ACTIVE);

        $this->getJson('/api/v1/admin/reservation-deposit-policies?status=active')
            ->assertOk()
            ->assertJsonPath('data.0.id', $id);

        $this->assertSame(1, AdminAuditLog::query()->where('action', 'reservation.deposit.policy_created')->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'reservation.deposit.policy_activated')->count());
    }

    public function test_a_reservation_viewer_can_read_the_deposit_position(): void
    {
        $policy = $this->policies->activate($this->admin, $this->percentagePolicy());
        $reservation = $this->reservation('1234.50');
        $this->obligations->create($this->admin, $reservation);

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/admin/reservations/'.$reservation->id.'/deposit')
            ->assertOk()
            ->assertJsonPath('data.required', true)
            ->assertJsonPath('data.policy.id', $policy->id)
            ->assertJsonPath('data.obligation.required_amount_minor', 30863)
            ->assertJsonPath('data.obligation.required_amount', '308.63')
            ->assertJsonPath('data.obligation.payment_recorded', false);
    }

    public function test_a_reservation_without_a_policy_reports_no_deposit(): void
    {
        $reservation = $this->reservation();

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/admin/reservations/'.$reservation->id.'/deposit')
            ->assertOk()
            ->assertJsonPath('data.policy_applies', false)
            ->assertJsonPath('data.required', false)
            ->assertJsonPath('data.policy', null)
            ->assertJsonPath('data.obligation', null);
    }
}
