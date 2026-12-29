<?php

namespace Tests\Feature;

use App\Exceptions\PhoneAlreadyVerified;
use App\Models\CateringRequest;
use App\Models\CateringRequestEvent;
use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\Reservation;
use App\Models\ReservationLock;
use App\Models\StaffNotification;
use App\Models\User;
use App\Services\CateringRequestService;
use App\Services\CustomerCreditService;
use App\Services\CustomerInvoicePaymentService;
use App\Services\CustomerManagementService;
use App\Services\PaymentAllocationService;
use App\Services\RefundService;
use App\Services\ReservationInvoiceService;
use App\Services\ReservationPaymentService;
use App\Services\ReservationService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Concerns\CreatesCateringFixtures;
use Tests\Feature\Concerns\CreatesPaymentFixtures;
use Tests\TestCase;

/**
 * Payments, allocations, refunds and cancellations running in separate PHP
 * processes against a disposable MySQL database. Skipped on SQLite, which has
 * no row locks to prove anything about.
 *
 *   BASE44_MYSQL_TEST_DATABASE=special_delicacies_…_test \
 *     vendor/bin/phpunit -c phpunit.mysql.xml --filter FinancialConcurrencyTest
 */
class FinancialConcurrencyTest extends TestCase
{
    use CreatesCateringFixtures;
    use CreatesPaymentFixtures;

    private const ROUNDS = 6;

    private static bool $schemaReady = false;

    private Customer $customer;

    private User $staff;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Concurrency evidence requires the disposable MySQL test database.');
        }
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required to fork concurrent processes.');
        }
        // Rows are committed so the workers can see them. The schema is rebuilt
        // once for this class, and again by whichever class runs next.
        if (! self::$schemaReady) {
            Artisan::call('migrate:fresh', ['--force' => true]);
            self::$schemaReady = true;
        }
        RefreshDatabaseState::$migrated = false;
        ReservationLock::query()->firstOrCreate(['name' => 'reservations']);
        // Workers do not share an in-memory cache, so locks must live in the database.
        config(['cache.default' => 'database']);
        Http::fake(['*' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example/pay']])]);
        $this->customer = $this->cateringCustomer('020'.random_int(1000000, 9999999), ['name' => 'Kojo Asante']);
        $this->staff = $this->staffWith(['reservations.view', 'reservations.financials.view', 'catering.requests.manage', 'catering.requests.view']);
        $this->approver = User::factory()->create(['is_active' => true]);
        $this->paystackGateway();
    }

    public function test_deposits_and_invoice_payments_confirmed_together_never_overpay_or_deadlock(): void
    {
        foreach (range(1, self::ROUNDS) as $ignored) {
            $reservation = $this->reservationOf($this->customer, ['deposit_required' => '100.00']);
            $invoice = $this->issuedInvoiceFor($this->customer, '1000.00', $reservation);
            $jobs = [];
            foreach (['300.00', '250.00', '200.00'] as $amount) {
                $deposit = $this->depositCheckout($reservation, $amount);
                $payment = $this->reservationCheckout($invoice, $amount);
                // Each callback is delivered twice.
                $jobs = [...$jobs, ...array_fill(0, 2, fn () => app(ReservationPaymentService::class)->applyVerified($deposit, 'p-'.$deposit->id))];
                $jobs = [...$jobs, ...array_fill(0, 2, fn () => app(ReservationInvoiceService::class)->applyVerified($payment, 'p-'.$payment->id))];
            }
            $this->raceCleanly($jobs);

            $this->assertSame('0.00', $this->outstanding($invoice));
            $this->assertSame(100000, $this->allocatedTo($invoice), 'Exactly the invoice total is applied.');
            $this->assertSame('1000.00', $reservation->fresh()->amount_paid);
            $receipts = PaymentTransaction::where('reservation_id', $reservation->id)->get();
            $this->assertSame(['succeeded'], $receipts->pluck('status')->unique()->values()->all());
            // GHS 1,500 arrived: the other 500 is still on the receipts, none is lost.
            $this->assertSame(50000, (int) $receipts->sum(fn ($receipt) => app(PaymentAllocationService::class)->availableMinorForPayment($receipt->id)));
            $this->assertSame(6, StaffNotification::where('user_id', $this->staff->id)->where('subject_id', $reservation->id)->count());
        }
    }

    public function test_a_cancellation_and_a_confirmed_charge_settle_in_one_definite_order(): void
    {
        $outcomes = [];
        foreach (range(1, self::ROUNDS * 2) as $ignored) {
            $reservation = $this->reservationOf($this->customer);
            $invoice = $this->issuedInvoiceFor($this->customer, '1000.00', $reservation);
            $payment = $this->reservationCheckout($invoice, '400.00');
            $this->raceCleanly([
                fn () => app(ReservationService::class)->cancel($reservation, 'staff', $this->staff->id, request(), 'Called off'),
                fn () => app(ReservationInvoiceService::class)->applyVerified($payment, 'p-1'),
                fn () => app(ReservationInvoiceService::class)->applyVerified($payment, 'p-1'),
                $this->tolerating(fn () => app(ReservationInvoiceService::class)->createIntent($this->customer, $reservation, $invoice, '100.00', request())),
            ]);

            $this->assertSame([Reservation::STATUS_CANCELLED, 'succeeded'], [$reservation->fresh()->status, $payment->fresh()->status]);
            $events = $reservation->events()->pluck('event_type')->all();
            $applied = $this->allocatedTo($invoice) > 0;
            // Applied only when the payment was recorded first; otherwise flagged.
            $this->assertSame($applied ? ['invoice_payment_received', 'cancelled'] : ['cancelled', 'late_payment'], $events);
            $outcomes[] = $applied;
        }
        fwrite(STDERR, sprintf("\n  cancellation race: payment first %d, cancellation first %d\n", count(array_filter($outcomes)), count($outcomes) - count(array_filter($outcomes))));
    }

    public function test_a_bulk_order_cancelled_while_a_charge_is_confirmed_is_never_settled_afterwards(): void
    {
        foreach (range(1, self::ROUNDS) as $ignored) {
            $order = $this->approvedRequest($this->customer, $this->staff, ['request_type' => CateringRequest::TYPE_BULK, 'event_type' => 'bulk_order']);
            $payment = $this->receipt($this->customer, '100.00', ['commercial_document_id' => $order->invoice_id]);
            $this->raceCleanly([
                fn () => app(CateringRequestService::class)->transition($this->staff, $order->fresh(), 'cancel', ['reason' => 'Called off'], request()),
                fn () => app(CustomerInvoicePaymentService::class)->applyVerified($payment, 'p-1'),
                fn () => app(CustomerInvoicePaymentService::class)->applyVerified($payment, 'p-1'),
            ]);
            $this->assertSame(['cancelled', 'succeeded'], [$order->fresh()->status, $payment->fresh()->status]);
            $allocation = PaymentAllocation::where('commercial_document_id', $order->invoice_id)->first();
            if ($allocation) {
                $cancelled = CateringRequestEvent::where('catering_request_id', $order->id)->where('action', 'cancel')->sole();
                $this->assertLessThanOrEqual($cancelled->created_at->getTimestamp(), $allocation->allocated_at->getTimestamp());
            }
        }
    }

    public function test_the_same_money_is_never_both_refunded_and_applied(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $invoice = $this->issuedInvoiceFor($this->customer, '1000.00');
            $receipt = $this->looseReceipt($this->customer, '1000.00');
            $lines = [['commercial_document_id' => $invoice->id, 'amount' => '700.00']];
            $this->raceCleanly([
                $this->tolerating(fn () => app(PaymentAllocationService::class)->allocate($receipt->id, $lines, "race-alloc-$round", $this->staff)),
                $this->tolerating(fn () => app(RefundService::class)->create($receipt->id, '600.00', 'Agreed', "race-refund-$round", $this->staff)),
                $this->tolerating(fn () => app(PaymentAllocationService::class)->allocate($receipt->id, $lines, "race-alloc-b-$round", $this->staff)),
                $this->tolerating(fn () => app(RefundService::class)->create($receipt->id, '600.00', 'Agreed', "race-refund-b-$round", $this->staff)),
            ]);
            $refunded = (int) RefundRequest::where('payment_transaction_id', $receipt->id)->count();
            $applied = $this->allocatedTo($invoice);
            $this->assertContains([$refunded, $applied], [[1, 0], [0, 70000]], 'Exactly one side gets the money.');
        }
    }

    public function test_refund_completion_deposits_and_invoice_payments_share_one_lock_order(): void
    {
        foreach (range(1, self::ROUNDS) as $ignored) {
            $reservation = $this->reservationOf($this->customer, ['deposit_required' => '100.00']);
            $kept = $this->depositCheckout($reservation, '200.00');
            $returned = $this->depositCheckout($reservation, '300.00');
            app(ReservationPaymentService::class)->applyVerified($returned, 'p-0');
            $refund = $this->refund($returned, '300.00', RefundRequest::STATUS_SUBMITTED, $this->staff, $this->approver);
            $invoice = $this->issuedInvoiceFor($this->customer, '1000.00', $reservation);
            $payment = $this->reservationCheckout($invoice, '400.00');
            $confirm = fn () => app(RefundService::class)->confirm($refund->id, $this->approver, 'BANK-1', 'Signed receipt on file');

            $this->raceCleanly([
                $confirm, $confirm,
                fn () => app(ReservationPaymentService::class)->applyVerified($kept, 'p-1'),
                fn () => app(ReservationInvoiceService::class)->applyVerified($payment, 'p-2'),
                $this->tolerating(fn () => app(ReservationInvoiceService::class)->createIntent($this->customer, $reservation, $invoice, '100.00', request())),
                $this->tolerating(fn () => app(ReservationInvoiceService::class)->accept($this->customer, $reservation, request())),
            ]);
            $this->assertSame([60000, '600.00'], [$this->allocatedTo($invoice), $reservation->fresh()->amount_paid]);
            $this->assertSame(1, $refund->events()->where('action', 'confirmed')->count());
        }
    }

    public function test_customer_credit_and_payments_share_one_lock_order(): void
    {
        $credit = app(CustomerCreditService::class);
        foreach (range(1, self::ROUNDS) as $round) {
            $invoice = $this->issuedInvoiceFor($this->customer, '1000.00');
            $source = $this->looseReceipt($this->customer, '900.00');
            $credit->classifyReceipt($source->id, 'deposit', "intent-race-$round", 'Deposit', $this->staff);
            $credit->designateCredit($source->id, '600.00', "credit-race-$round", 'Credit', $this->staff);
            $before = $credit->balanceMinor($this->customer, 'GHS');
            $payment = $this->receipt($this->customer, '700.00', ['commercial_document_id' => $invoice->id]);

            $this->raceCleanly([
                $this->tolerating(fn () => app(CustomerInvoicePaymentService::class)->applyWalletCredit($this->customer, $invoice, '300.00', request())),
                $this->tolerating(fn () => app(CustomerCreditService::class)->applyCredit($invoice->id, '300.00', "apply-race-$round", 'Apply', $this->staff)),
                $this->tolerating(fn () => app(CustomerCreditService::class)->designateCredit($source->id, '300.00', "more-race-$round", 'Credit', $this->staff)),
                fn () => app(CustomerInvoicePaymentService::class)->applyVerified($payment, 'p-1'),
                $this->tolerating(fn () => app(CustomerInvoicePaymentService::class)->createIntent($this->customer, $invoice, '50.00', request())),
            ]);
            $used = $before + 30000 - $credit->balanceMinor($this->customer, 'GHS');
            $this->assertSame(100000 - PaymentAllocationService::toMinorUnits($this->outstanding($invoice)), $this->allocatedTo($invoice) + $used);
            $this->assertLessThanOrEqual(100000, $this->allocatedTo($invoice) + $used, 'Never more than the invoice total.');
        }
    }

    public function test_two_administrators_cannot_give_one_number_to_two_customers(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $number = '02011100'.str_pad((string) $round, 2, '0', STR_PAD_LEFT);
            $first = $this->cateringCustomer('02022200'.str_pad((string) $round, 2, '0', STR_PAD_LEFT));
            $second = $this->cateringCustomer('02033300'.str_pad((string) $round, 2, '0', STR_PAD_LEFT));
            Customer::query()->whereIn('id', [$first->id, $second->id])->update(['phone_verified_at' => null]);
            $edit = fn (Customer $customer, string $phone) => $this->tolerating(fn () => app(CustomerManagementService::class)->update($customer, ['phone' => $phone], $this->staff, request()));
            $this->raceCleanly([$edit($first, $number), $edit($second, '+233 '.substr($number, 1))]);

            $holders = Customer::query()->whereIn('id', [$first->id, $second->id])->where('phone', '+233'.substr($number, 1))->count();
            $this->assertSame(1, $holders);
        }
    }

    /** Refusals are a normal outcome of losing a race; database errors are not. */
    private function tolerating(callable $work): callable
    {
        return function () use ($work): void {
            try {
                $work();
            } catch (DomainException|ValidationException|PhoneAlreadyVerified) {
            }
        };
    }

    /** Run every job in its own process at the same instant; none may fail or deadlock. */
    private function raceCleanly(array $jobs): void
    {
        $deadlocks = $this->deadlocks();
        $startAt = microtime(true) + 0.4;
        $pids = [];
        foreach ($jobs as $job) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    DB::purge();
                    DB::reconnect();
                    DB::select('select 1');
                    while (microtime(true) < $startAt) {
                        usleep(500);
                    }
                    $job();
                    posix_kill(getmypid(), SIGKILL);
                } catch (\Throwable $exception) {
                    fwrite(STDERR, "\n  worker: ".substr($exception->getMessage(), 0, 220));
                    exit(1);
                }
            }
            $pids[] = $pid;
        }
        DB::purge();
        $failed = 0;
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            // A worker that finished ends itself without running test teardown.
            $failed += pcntl_wifsignaled($status) ? 0 : 1;
        }
        $this->assertSame(0, $failed, 'Every worker must finish without a database error.');
        if ($deadlocks !== null) {
            $this->assertSame($deadlocks, $this->deadlocks(), 'MySQL must report no deadlock.');
        }
    }

    /** MySQL's own count, when the test user may read it (needs PROCESS). */
    private function deadlocks(): ?int
    {
        try {
            return (int) DB::table('information_schema.INNODB_METRICS')->where('NAME', 'lock_deadlocks')->value('COUNT');
        } catch (\Throwable) {
            return null;
        }
    }

    private function allocatedTo(CommercialDocument $invoice): int
    {
        return PaymentAllocationService::toMinorUnits((string) PaymentAllocation::where('commercial_document_id', $invoice->id)->whereDoesntHave('reversal')->sum('amount'));
    }
}
