<?php

namespace Tests\Feature;

use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Reservation;
use App\Models\ReservationAllocation;
use App\Models\ReservationCategory;
use App\Services\ReservationPaymentService;
use App\Services\ReservationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/**
 * Phase 15 (P15.9) — true parallel-process concurrency evidence.
 *
 * These tests fork separate PHP processes against a disposable MySQL 8.4
 * database (run with phpunit.mysql.xml and BASE44_MYSQL_TEST_DATABASE). They
 * are skipped on SQLite, which cannot demonstrate MySQL locking behaviour.
 */
class ReservationConcurrencyTest extends TestCase
{
    use CreatesReservationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Concurrency evidence requires the disposable MySQL test database.');
        }
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required to fork concurrent booking processes.');
        }
        // Schema is rebuilt per test and never rolled back: forked children must
        // see committed rows, so a wrapping transaction (RefreshDatabase) would
        // hide the fixtures from them.
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        // Nothing in these cases is rolled back: their fixtures are committed so
        // forked workers can see them. Left in place, those rows leak into later
        // test classes in the same process (duplicate keys and inflated record
        // counts), so the disposable schema is rebuilt once more after the case.
        if (DB::connection()->getDriverName() === 'mysql') {
            Artisan::call('migrate:fresh', ['--force' => true]);
        }

        parent::tearDown();
    }

    /**
     * Run every callable in its own process, released by a shared barrier.
     *
     * @param  array<int, callable>  $jobs
     * @return array<int, int> exit codes
     */
    private function race(array $jobs): array
    {
        $startAt = microtime(true) + 1.5;
        $pids = [];

        foreach ($jobs as $job) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                $this->fail('Could not fork a concurrency worker.');
            }
            if ($pid === 0) {
                try {
                    DB::purge();
                    DB::reconnect();
                    while (microtime(true) < $startAt) {
                        usleep(2000);
                    }
                    $job();
                    exit(0);
                } catch (\Throwable $exception) {
                    fwrite(STDERR, $exception->getMessage()."\n");
                    exit(1);
                }
            }
            $pids[] = $pid;
        }

        $codes = [];
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            $codes[] = pcntl_wexitstatus($status);
        }

        return $codes;
    }

    public function test_two_simultaneous_bookings_cannot_take_the_same_table(): void
    {
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $table = $this->bookableTable('CC-1', 4);
        $payload = $this->reservationPayload(['table_ids' => [$table->id]]);

        $attempt = function () use ($payload): void {
            app(ReservationService::class)->create($payload, null, Request::create('/api/v1/reservations', 'POST'));
        };
        $codes = $this->race([$attempt, $attempt]);

        $this->assertSame(1, count(array_filter($codes, fn (int $code) => $code === 0)), 'Exactly one booking may succeed.');
        $this->assertSame(1, Reservation::count());
        $this->assertSame(1, Reservation::first()->allocations()->count());
    }

    public function test_two_simultaneous_bookings_cannot_take_the_same_seating_area(): void
    {
        $this->reservationCategory(ReservationCategory::CODE_SEATING_AREA);
        $area = $this->seatingArea('Concurrency Lounge', 20);
        $payload = $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_SEATING_AREA,
            'seating_area_ids' => [$area->id],
            'party_size' => 10,
        ]);

        $attempt = fn () => app(ReservationService::class)->create($payload, null, Request::create('/api/v1/reservations', 'POST'));
        $codes = $this->race([$attempt, $attempt]);

        $this->assertSame(1, count(array_filter($codes, fn (int $code) => $code === 0)), 'Exactly one area booking may succeed.');
        $this->assertSame(1, Reservation::count());
        $this->assertSame(1, ReservationAllocation::where('resource_type', ReservationAllocation::TYPE_AREA)->count());
    }

    public function test_whole_venue_and_table_booking_racing_have_exactly_one_winner(): void
    {
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $this->reservationCategory(ReservationCategory::CODE_WHOLE_VENUE, ['requires_approval' => false]);
        $table = $this->bookableTable('CC-2', 4);
        $date = now()->addDays(4)->toDateString();

        $tablePayload = $this->reservationPayload(['date' => $date, 'table_ids' => [$table->id]]);
        $venuePayload = $this->reservationPayload([
            'reservation_category' => ReservationCategory::CODE_WHOLE_VENUE,
            'date' => $date,
            'start_time' => '17:00',
            'end_time' => '23:00',
            'party_size' => 30,
        ]);

        $codes = $this->race([
            fn () => app(ReservationService::class)->create($tablePayload, null, Request::create('/api/v1/reservations', 'POST')),
            fn () => app(ReservationService::class)->create($venuePayload, null, Request::create('/api/v1/reservations', 'POST')),
        ]);

        $this->assertSame(1, count(array_filter($codes, fn (int $code) => $code === 0)));
        $this->assertSame(1, Reservation::count());
    }

    public function test_duplicate_submission_with_the_same_idempotency_key_creates_one_reservation(): void
    {
        $this->reservationCategory(ReservationCategory::CODE_TABLE);
        $table = $this->bookableTable('CC-3', 4);
        $payload = $this->reservationPayload(['table_ids' => [$table->id], 'idempotency_key' => 'race-idem-1']);

        $this->race([
            fn () => app(ReservationService::class)->create($payload, null, Request::create('/api/v1/reservations', 'POST')),
            fn () => app(ReservationService::class)->create($payload, null, Request::create('/api/v1/reservations', 'POST')),
        ]);

        $this->assertSame(1, Reservation::count());
    }

    public function test_simultaneous_deposit_initialisation_opens_one_checkout(): void
    {
        $this->reservationCategory(ReservationCategory::CODE_TABLE, [
            'pricing_mode' => ReservationCategory::PRICING_PER_GUEST,
            'price_per_guest' => '100.00',
            'deposit_percentage' => '10.00',
        ]);
        PaymentGateway::create([
            'provider' => 'paystack',
            'display_name' => 'Paystack',
            'public_key' => 'pk_race',
            'secret_key' => 'sk_race',
            'is_enabled' => true,
            'is_default' => true,
        ]);
        $table = $this->bookableTable('CC-4', 4);
        $reservation = app(ReservationService::class)->create(
            $this->reservationPayload(['table_ids' => [$table->id]]),
            null,
            Request::create('/api/v1/reservations', 'POST'),
        )['reservation'];
        $this->assertSame('awaiting_payment', $reservation->status);

        $this->race([
            fn () => app(ReservationPaymentService::class)->createIntent($reservation, Request::create('/api/v1/reservations/x/deposit', 'POST')),
            fn () => app(ReservationPaymentService::class)->createIntent($reservation, Request::create('/api/v1/reservations/x/deposit', 'POST')),
        ]);

        $this->assertSame(1, PaymentTransaction::where('reservation_id', $reservation->id)->where('status', 'pending')->count());
    }

    public function test_duplicate_payment_callbacks_credit_the_deposit_once(): void
    {
        $this->reservationCategory(ReservationCategory::CODE_TABLE, [
            'pricing_mode' => ReservationCategory::PRICING_PER_GUEST,
            'price_per_guest' => '100.00',
            'deposit_percentage' => '10.00',
        ]);
        PaymentGateway::create([
            'provider' => 'paystack',
            'display_name' => 'Paystack',
            'public_key' => 'pk_race2',
            'secret_key' => 'sk_race2',
            'is_enabled' => true,
            'is_default' => true,
        ]);
        $table = $this->bookableTable('CC-5', 4);
        $reservation = app(ReservationService::class)->create(
            $this->reservationPayload(['table_ids' => [$table->id]]),
            null,
            Request::create('/api/v1/reservations', 'POST'),
        )['reservation'];
        $transaction = app(ReservationPaymentService::class)->createIntent($reservation, Request::create('/api/v1/reservations/x/deposit', 'POST'));

        $this->race([
            fn () => app(ReservationPaymentService::class)->applyVerified($transaction, 'prov-race-1'),
            fn () => app(ReservationPaymentService::class)->applyVerified($transaction, 'prov-race-1'),
        ]);

        $fresh = $reservation->fresh();
        $this->assertSame('40.00', $fresh->amount_paid);
        $this->assertSame('deposit_paid', $fresh->payment_status);
        $this->assertSame('confirmed', $fresh->status);
        $this->assertSame(1, PaymentTransaction::where('reservation_id', $reservation->id)->where('status', 'succeeded')->count());
    }
}
