<?php

namespace Tests\Feature;

use App\Models\CorporateMealOrder;
use App\Models\CustomerCreditLedgerEntry;
use App\Models\Order;
use App\Models\Organisation;
use App\Models\PaymentTransaction;
use App\Models\Role;
use App\Models\SchoolMealOrder;
use App\Models\User;
use App\Models\WeeklyMenu;
use App\Services\CorporateMealOrderService;
use App\Services\CustomerCreditReversalService;
use App\Services\CustomerCreditService;
use App\Services\GatewayPaymentService;
use App\Services\OrderService;
use App\Services\PaymentTransactionService;
use App\Services\SchoolMealOrderService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\CreatesCateringFixtures;
use Tests\Feature\Concerns\CreatesPaymentFixtures;
use Tests\Feature\Concerns\RunsRaces;
use Tests\TestCase;

/** Ordinary-order payments, cancellations and credit reversals, in parallel on MySQL. */
class OrderSettlementRaceTest extends TestCase
{
    use CreatesCateringFixtures;
    use CreatesPaymentFixtures;
    use RunsRaces;

    private const ROUNDS = 8;

    private User $admin;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRaceDatabase();
        Http::fake(['*' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example/pay']])]);
        $role = Role::query()->firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Administrator', 'description' => 'All']);
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->roles()->sync([$role->id]);
        $this->approver = User::factory()->create(['is_active' => true]);
        $this->paystackGateway();
    }

    public function test_a_charge_confirmed_while_its_order_is_cancelled_is_never_lost(): void
    {
        $order = $this->order(['payment_method' => Order::PAYMENT_METHOD_GATEWAY, 'payment_reference' => 'SD-'.Str::random(12), 'payment_gateway_id' => $this->paystackGateway()->id]);
        app(PaymentTransactionService::class)->recordPending($order);
        $this->raceCleanly([
            function () use ($order): void {
                // Hold the cancellation between reading the pending receipt and writing it.
                PaymentTransaction::updating(fn () => usleep(700_000));
                app(OrderService::class)->updateStatus($order->fresh(), Order::STATUS_CANCELLED, $this->admin);
            },
            function () use ($order): void {
                usleep(350_000);
                app(PaymentTransactionService::class)->recordGatewaySuccess($order->fresh(), 'p-1');
            },
        ]);
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame('succeeded', PaymentTransaction::where('order_id', $order->id)->sole()->status, 'Money received stays recorded as received.');
    }

    public function test_two_checkout_requests_for_one_order_open_one_receipt(): void
    {
        foreach (range(1, self::ROUNDS) as $ignored) {
            $order = $this->order(['payment_method' => Order::PAYMENT_METHOD_GATEWAY, 'customer_email' => 'buyer@example.test']);
            $open = fn () => app(GatewayPaymentService::class)->initialize($order->fresh());
            $this->raceCleanly([$open, $open, $open]);
            $this->assertSame(
                [$order->fresh()->payment_reference],
                PaymentTransaction::where('order_id', $order->id)->pluck('transaction_reference')->all(),
                'A replaced reference would lose the charge the customer pays.',
            );
        }
    }

    public function test_a_meal_order_is_never_cancelled_after_the_kitchen_accepted_it(): void
    {
        foreach ([[CorporateMealOrder::class, CorporateMealOrderService::class], [SchoolMealOrder::class, SchoolMealOrderService::class]] as [$model, $service]) {
            foreach (range(1, self::ROUNDS) as $ignored) {
                [$customer, $meal, $order] = $this->mealOrder($model);
                $this->raceCleanly([
                    $this->tolerating(fn () => app($service)->cancel($customer, $meal->fresh(), request())),
                    $this->tolerating(fn () => app(OrderService::class)->updateStatus($order->fresh(), Order::STATUS_CONFIRMED, $this->admin)),
                ]);
                $accepted = $order->statusHistories()->where('new_status', Order::STATUS_CONFIRMED)->exists();
                $this->assertSame($accepted ? Order::STATUS_CONFIRMED : Order::STATUS_CANCELLED, $order->fresh()->status);
            }
        }
    }

    public function test_the_same_credit_is_never_both_spent_and_reversed(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $customer = $this->cateringCustomer('024'.random_int(1000000, 9999999));
            $source = $this->looseReceipt($customer, '100.00');
            $credit = app(CustomerCreditService::class);
            $credit->classifyReceipt($source->id, 'advance', "intent-rev-$round", 'Advance', $this->admin);
            $entry = $credit->designateCredit($source->id, '100.00', "credit-rev-$round", 'Credit', $this->admin);
            $reversals = app(CustomerCreditReversalService::class);
            $first = $reversals->initiate($entry->id, '100.00', "reverse-a-$round", 'Return the money', $this->admin);
            $second = $reversals->initiate($entry->id, '100.00', "reverse-b-$round", 'Return the money', $this->admin);
            $invoice = $this->issuedInvoiceFor($customer, '500.00');

            $this->raceCleanly([
                $this->tolerating(fn () => app(CustomerCreditReversalService::class)->approve($first->id, $this->approver)),
                $this->tolerating(fn () => app(CustomerCreditReversalService::class)->approve($second->id, $this->approver)),
                $this->tolerating(fn () => app(CustomerCreditService::class)->applyCredit($invoice->id, '100.00', "spend-$round", 'Apply', $this->admin)),
            ]);
            $this->assertSame(0, $credit->balanceMinor($customer, 'GHS'));
            $this->assertSame(1, CustomerCreditLedgerEntry::where('customer_id', $customer->id)->whereIn('entry_type', ['reversal', 'application'])->count());
        }
    }

    private function order(array $overrides = []): Order
    {
        return Order::create($overrides + [
            'order_number' => 'ORD-'.Str::upper(Str::random(10)), 'order_type' => Order::TYPE_DELIVERY,
            'customer_name' => 'Race Customer', 'customer_phone' => '+233200000001', 'delivery_address' => 'Accra',
            'status' => Order::STATUS_PENDING, 'subtotal' => '50.00', 'delivery_fee' => '0.00', 'total' => '50.00',
            'payment_method' => Order::PAYMENT_METHOD_CASH, 'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);
    }

    /** @param class-string<CorporateMealOrder|SchoolMealOrder> $model */
    private function mealOrder(string $model): array
    {
        $customer = $this->cateringCustomer('055'.random_int(1000000, 9999999));
        $order = $this->order();
        $organisation = Organisation::forceCreate(['reference' => 'ORG-'.Str::random(10), 'owner_customer_id' => $customer->id, 'name' => 'Race Organisation']);
        $menu = WeeklyMenu::forceCreate(['reference' => 'WM-'.Str::random(10), 'title' => 'Race Menu', 'week_start' => today(), 'week_end' => today()->addDays(6)]);
        $meal = $model::forceCreate([
            'reference' => 'MEAL-'.Str::random(10), 'organisation_id' => $organisation->id, 'weekly_menu_id' => $menu->id,
            'submitted_by_customer_id' => $customer->id, 'contact_name' => 'Race', 'contact_phone' => '+233200000001',
            'status' => $model::STATUS_PENDING_APPROVAL, 'order_id' => $order->id,
        ]);
        return [$customer, $meal, $order];
    }
}
