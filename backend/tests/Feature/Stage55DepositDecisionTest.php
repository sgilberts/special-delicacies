<?php

namespace Tests\Feature;

use App\Exceptions\AmbiguousDepositPolicyException;
use App\Models\Customer;
use App\Models\Reservation;
use App\Models\ReservationDepositObligation;
use App\Models\ReservationDepositPolicy;
use App\Models\Role;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueOperatingHour;
use App\Services\ReservationDepositObligationService;
use App\Services\ReservationDepositPolicyResolver;
use App\Services\ReservationDepositPolicyService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Stage 5.5 — the two owner-approved deposit policy decisions.
 *
 * D-5K: the policy effective window is measured against the reservation date,
 *       never the creation date, the activation date or a staff processing date,
 *       and activating or replacing a policy never rewrites history.
 * D-5L: an ambiguous policy set is refused with a controlled error; no policy is
 *       chosen by precedence, none is combined, and the conflict diagnostics
 *       reach only a caller who may administer deposit policies.
 *
 * Every percentage and window here is a fixture. No business percentage, amount,
 * deadline or role grant is asserted or introduced: D-2 and D-5E to D-5J stay
 * pending.
 */
class Stage55DepositDecisionTest extends TestCase
{
    use RefreshDatabase;

    private const RESERVATION_DATE = '2026-12-24';

    private ReservationDepositPolicyService $policies;

    private ReservationDepositObligationService $obligations;

    private ReservationDepositPolicyResolver $resolver;

    private User $admin;

    private User $superAdmin;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);

        $this->policies = app(ReservationDepositPolicyService::class);
        $this->obligations = app(ReservationDepositObligationService::class);
        $this->resolver = app(ReservationDepositPolicyResolver::class);

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::where('slug', 'admin')->first());

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->roles()->attach(Role::where('slug', 'super-admin')->first());
    }

    // ------------------------------------------------------------- fixtures

    private function venue(): Venue
    {
        $this->sequence++;

        $venue = Venue::create([
            'name' => 'Dining Room '.$this->sequence,
            'code' => 'D-'.$this->sequence,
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

    private function customer(): Customer
    {
        $this->sequence++;

        $phone = '0209'.str_pad((string) $this->sequence, 6, '0', STR_PAD_LEFT);

        return Customer::create([
            'name' => 'Ama Mensah',
            'email' => $phone.'@example.test',
            'phone' => $phone,
            'password' => 'Secret123!',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function reservation(string $date = self::RESERVATION_DATE, array $overrides = []): Reservation
    {
        return Reservation::create($overrides + [
            'reference' => 'RES-'.str_pad((string) (Reservation::query()->count() + 1), 6, '0', STR_PAD_LEFT),
            'customer_id' => $this->customer()->id,
            'venue_id' => $this->venue()->id,
            'category' => Reservation::CATEGORY_SINGLE_TABLE,
            'reservation_date' => $date,
            'start_time' => '19:00',
            'end_time' => '21:00',
            'guest_count' => 4,
            'status' => Reservation::STATUS_CONFIRMED,
            'booking_value' => '1000.00',
            'booking_currency' => 'GHS',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function activePolicy(array $overrides = []): ReservationDepositPolicy
    {
        $draft = $this->policies->create($this->admin, $overrides + [
            'name' => 'Deposit fixture',
            'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
            'percentage_basis_points' => 2500,
        ]);

        return $this->policies->activate($this->admin, $draft);
    }

    /**
     * Two active policies written directly, bypassing the activation guard, so
     * the resolver itself has to refuse. Both match a single-table reservation
     * on 2026-12-24 and their effective windows overlap.
     *
     * @return list<ReservationDepositPolicy>
     */
    private function overlappingActivePolicies(): array
    {
        $alpha = ReservationDepositPolicy::create([
            'name' => 'Overlap alpha',
            'status' => ReservationDepositPolicy::STATUS_ACTIVE,
            'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
            'percentage_basis_points' => 1000,
            'effective_from' => '2026-12-01',
            'effective_to' => '2026-12-31',
        ]);

        $beta = ReservationDepositPolicy::create([
            'name' => 'Overlap beta',
            'status' => ReservationDepositPolicy::STATUS_ACTIVE,
            'basis' => ReservationDepositPolicy::BASIS_PERCENTAGE,
            'percentage_basis_points' => 2000,
            'effective_from' => '2026-12-20',
            'effective_to' => '2027-01-10',
        ]);

        return [$alpha, $beta];
    }

    // --------------------------------------------------------------- D-5K

    public function test_the_effective_window_is_measured_against_the_reservation_date(): void
    {
        $policy = $this->activePolicy([
            'effective_from' => '2026-12-01',
            'effective_to' => '2026-12-31',
        ]);

        $this->assertSame($policy->id, $this->resolver->resolve($this->reservation('2026-12-24'))?->id);
        $this->assertNull($this->resolver->resolve($this->reservation('2026-11-30')));
        $this->assertNull($this->resolver->resolve($this->reservation('2027-01-01')));
    }

    public function test_the_effective_window_boundaries_are_inclusive(): void
    {
        $this->activePolicy([
            'effective_from' => self::RESERVATION_DATE,
            'effective_to' => self::RESERVATION_DATE,
        ]);

        $this->assertNotNull($this->resolver->resolve($this->reservation(self::RESERVATION_DATE)));
        $this->assertNull($this->resolver->resolve($this->reservation('2026-12-23')));
        $this->assertNull($this->resolver->resolve($this->reservation('2026-12-25')));
    }

    public function test_the_creation_date_never_overrides_the_reservation_date(): void
    {
        $policy = $this->activePolicy([
            'effective_from' => '2026-12-01',
            'effective_to' => '2026-12-31',
        ]);

        // Created inside the window, dining outside it: not eligible.
        $createdInside = $this->reservation('2027-02-01');
        DB::table('reservations')->where('id', $createdInside->id)
            ->update(['created_at' => '2026-12-10 09:00:00']);

        $this->assertNull($this->resolver->resolve($createdInside->fresh()));

        // Created before the window, dining inside it: eligible.
        $createdOutside = $this->reservation('2026-12-24');
        DB::table('reservations')->where('id', $createdOutside->id)
            ->update(['created_at' => '2026-11-01 09:00:00']);

        $this->assertSame($policy->id, $this->resolver->resolve($createdOutside->fresh())?->id);
    }

    public function test_activating_a_policy_creates_no_obligation_for_existing_reservations(): void
    {
        $reservation = $this->reservation();

        $this->activePolicy();

        $this->assertSame(0, ReservationDepositObligation::query()->count());
        $this->assertFalse((bool) $reservation->fresh()->deposit_required);

        $position = $this->obligations->position($reservation->fresh(), $this->admin);

        $this->assertTrue($position['policy_applies']);
        $this->assertFalse($position['required']);
        $this->assertNull($position['obligation']);
    }

    public function test_a_policy_change_does_not_rewrite_the_recorded_obligation(): void
    {
        $original = $this->activePolicy([
            'name' => 'December window',
            'percentage_basis_points' => 2500,
            'effective_from' => '2026-12-01',
            'effective_to' => '2026-12-31',
        ]);

        $reservation = $this->reservation();
        $obligation = $this->obligations->create($this->admin, $reservation);

        $this->assertSame(25000, $obligation->required_amount_minor);

        // A new window replaces the old policy; the activated one is frozen.
        $this->policies->deactivate($this->admin, $original, 'Replaced by a later window.');
        $this->activePolicy([
            'name' => 'January window',
            'percentage_basis_points' => 5000,
            'effective_from' => '2027-01-01',
            'effective_to' => '2027-01-31',
        ]);

        $obligation->refresh();

        $this->assertSame(25000, $obligation->required_amount_minor);
        $this->assertSame(2500, $obligation->policy_snapshot['policy']['percentage_basis_points']);
        $this->assertSame('2026-12-01', $obligation->policy_snapshot['policy']['effective_from']);
        $this->assertSame('2026-12-31', $obligation->policy_snapshot['policy']['effective_to']);
        $this->assertSame(1, ReservationDepositObligation::query()->count());
    }

    // --------------------------------------------------------------- D-5L

    public function test_no_matching_policy_produces_no_amount(): void
    {
        $position = $this->obligations->position($this->reservation(), $this->admin);

        $this->assertFalse($position['policy_applies']);
        $this->assertFalse($position['required']);
        $this->assertNull($position['policy']);
        $this->assertNull($position['obligation']);
        $this->assertNull($position['policy_conflict']);
        $this->assertSame(0, ReservationDepositObligation::query()->count());
    }

    public function test_a_single_matching_policy_is_resolved_among_non_matching_ones(): void
    {
        $reservation = $this->reservation();
        $otherVenue = $this->venue();

        $this->activePolicy([
            'name' => 'Other category',
            'category' => Reservation::CATEGORY_MULTIPLE_TABLES,
        ]);

        $this->activePolicy([
            'name' => 'Other venue',
            'category' => Reservation::CATEGORY_SINGLE_TABLE,
            'venue_id' => $otherVenue->id,
        ]);

        $matching = $this->activePolicy([
            'name' => 'The only match',
            'category' => Reservation::CATEGORY_SINGLE_TABLE,
            'venue_id' => $reservation->venue_id,
        ]);

        $this->assertSame($matching->id, $this->resolver->resolve($reservation)?->id);
    }

    public function test_two_matching_active_policies_are_refused(): void
    {
        [$alpha, $beta] = $this->overlappingActivePolicies();
        $reservation = $this->reservation();

        try {
            $this->resolver->resolve($reservation);
            $this->fail('An ambiguous policy set was resolved.');
        } catch (AmbiguousDepositPolicyException $exception) {
            $this->assertSame([$alpha->id, $beta->id], array_column($exception->candidates(), 'id'));
        }

        // The calculation entry point refuses too, and writes nothing.
        try {
            $this->obligations->create($this->admin, $reservation);
            $this->fail('An obligation was created from an ambiguous policy set.');
        } catch (AmbiguousDepositPolicyException) {
            $this->assertSame(0, ReservationDepositObligation::query()->count());
        }
    }

    public function test_overlapping_effective_windows_are_refused(): void
    {
        [$alpha, $beta] = $this->overlappingActivePolicies();

        $this->assertSame('2026-12-01', $alpha->effective_from->toDateString());
        $this->assertSame('2027-01-10', $beta->effective_to->toDateString());

        $this->expectException(AmbiguousDepositPolicyException::class);

        $this->resolver->resolve($this->reservation());
    }

    public function test_the_position_reports_an_ambiguity_without_an_amount(): void
    {
        $this->overlappingActivePolicies();

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/admin/reservations/'.$this->reservation()->id.'/deposit')
            ->assertOk()
            ->assertJsonPath('data.policy_applies', false)
            ->assertJsonPath('data.required', false)
            ->assertJsonPath('data.policy', null)
            ->assertJsonPath('data.obligation', null)
            ->assertJsonPath('data.policy_conflict.code', AmbiguousDepositPolicyException::CODE)
            // A reservation viewer without a deposit policy permission gets no diagnostics.
            ->assertJsonPath('data.policy_conflict.candidates', []);
    }

    public function test_policy_conflict_diagnostics_are_visible_to_policy_administrators(): void
    {
        [$alpha, $beta] = $this->overlappingActivePolicies();

        Sanctum::actingAs($this->superAdmin);

        $this->getJson('/api/v1/admin/reservations/'.$this->reservation()->id.'/deposit')
            ->assertOk()
            ->assertJsonCount(2, 'data.policy_conflict.candidates')
            ->assertJsonPath('data.policy_conflict.candidates.0.id', $alpha->id)
            ->assertJsonPath('data.policy_conflict.candidates.0.name', 'Overlap alpha')
            ->assertJsonPath('data.policy_conflict.candidates.0.effective_from', '2026-12-01')
            ->assertJsonPath('data.policy_conflict.candidates.1.id', $beta->id)
            ->assertJsonPath('data.policy_conflict.candidates.1.name', 'Overlap beta');
    }

    public function test_an_ambiguity_during_calculation_is_a_controlled_conflict(): void
    {
        $this->overlappingActivePolicies();

        // Stands in for any calculation entry point that reaches the resolver.
        Route::middleware('api')->get('/api/v1/__stage55/ambiguous-deposit', function (): void {
            throw new AmbiguousDepositPolicyException(
                ReservationDepositPolicy::query()->orderBy('id')->get()
            );
        });

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/__stage55/ambiguous-deposit')
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', AmbiguousDepositPolicyException::CODE)
            ->assertJsonPath('diagnostics.candidates', []);

        Sanctum::actingAs($this->superAdmin);

        $this->getJson('/api/v1/__stage55/ambiguous-deposit')
            ->assertStatus(409)
            ->assertJsonCount(2, 'diagnostics.candidates')
            ->assertJsonPath('diagnostics.candidates.0.name', 'Overlap alpha')
            ->assertJsonPath('diagnostics.candidates.1.name', 'Overlap beta');
    }
}
