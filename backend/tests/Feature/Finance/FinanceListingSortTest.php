<?php

namespace Tests\Feature\Finance;

use App\Models\CommercialDocument;
use App\Models\CreditReversalRequest;
use App\Models\Customer;
use App\Models\CustomerCreditLedgerEntry;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The finance and menu tables page and sort on the server, so every record has
 * to be reachable by paging and only whitelisted columns may order the list.
 */
class FinanceListingSortTest extends TestCase
{
    use RefreshDatabase;

    /** More than the 50 rows the pages used to stop at. */
    private const ROWS = 55;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = Customer::create([
            'name' => 'Listing Customer', 'phone' => '0200000955', 'email' => 'listing@example.test',
            'password' => 'customer-password', 'is_active' => true,
        ]);
    }

    /** @return array<string, array{string, string, string, list<array{string, string}>}> */
    public static function listings(): array
    {
        return [
            'credit notes' => ['creditNotes', '/api/v1/admin/financials/credit-notes', 'financials.credit_notes.view',
                [['document', 'document_number'], ['amount', 'total'], ['status', 'status']]],
            'refunds' => ['refunds', '/api/v1/admin/financials/refunds', 'financials.refunds.view',
                [['reference', 'refund_reference'], ['amount', 'amount'], ['status', 'status'], ['requested', 'requested_at']]],
            'credit reversals' => ['reversals', '/api/v1/admin/financials/credit-reversals', 'financials.credit_reversals.view',
                [['reference', 'operation_reference'], ['amount', 'amount'], ['status', 'status'], ['requested', 'requested_at']]],
            'credit ledger' => ['ledger', '/api/v1/admin/customer-credit/ledger', 'financials.customer_credit.view',
                [['date', 'created_at'], ['reason', 'reason'], ['balance', 'credit_balance_after']]],
            'credit receipts' => ['receipts', '/api/v1/admin/customer-credit/receipts', 'financials.deposits.view',
                [['receipt', 'reference'], ['verified', 'verified_at']]],
            'allocation receipts' => ['receipts', '/api/v1/admin/financials/payment-allocations/payments', 'financials.allocations.view',
                [['receipt', 'transaction_reference'], ['received', 'received_at'], ['amount', 'amount']]],
        ];
    }

    /** @param list<array{string, string}> $keys */
    #[DataProvider('listings')]
    public function test_each_whitelisted_key_sorts_in_both_directions(string $seed, string $url, string $permission, array $keys): void
    {
        $this->{$seed}(12);
        Sanctum::actingAs($this->staffWith([$permission]));

        foreach ($keys as [$key, $field]) {
            $ascending = $this->rows($url, ['sort' => $key, 'direction' => 'asc', 'per_page' => 100]);
            $descending = $this->rows($url, ['sort' => $key, 'direction' => 'desc', 'per_page' => 100]);
            $values = array_map($this->comparable(...), array_column($ascending, $field));
            $expected = $values;
            sort($expected);

            $this->assertCount(12, $values);
            $this->assertGreaterThan(1, count(array_unique($values)), "{$key} needs distinct values to prove an order.");
            $this->assertSame($expected, $values, "{$key} ascending");
            $this->assertSame(array_reverse(array_column($ascending, 'id')), array_column($descending, 'id'), "{$key} descending");
        }
    }

    /** @param list<array{string, string}> $keys */
    #[DataProvider('listings')]
    public function test_unknown_sort_key_keeps_the_default_newest_first_order(string $seed, string $url, string $permission, array $keys): void
    {
        $this->{$seed}(12);
        Sanctum::actingAs($this->staffWith([$permission]));

        $default = array_column($this->rows($url), 'id');
        $newestFirst = $default;
        rsort($newestFirst);

        $this->assertSame($newestFirst, $default);
        $this->assertSame($default, array_column($this->rows($url, ['sort' => 'currency', 'direction' => 'asc']), 'id'));
        $this->assertSame($default, array_column($this->rows($url, ['sort' => 'id; drop table users']), 'id'));
    }

    /** @param list<array{string, string}> $keys */
    #[DataProvider('listings')]
    public function test_every_record_beyond_fifty_is_reachable_by_paging(string $seed, string $url, string $permission, array $keys): void
    {
        $this->{$seed}(self::ROWS);
        Sanctum::actingAs($this->staffWith([$permission]));

        // The last key has ties in some listings; paging must still never repeat or skip a row.
        foreach ([[], ['sort' => $keys[count($keys) - 1][0], 'direction' => 'asc']] as $sort) {
            $seen = [];
            for ($page = 1; $page <= 6; $page++) {
                $response = $this->getJson($url.'?'.http_build_query($sort + ['page' => $page, 'per_page' => 10]))->assertOk()
                    ->assertJsonPath('meta.current_page', $page)->assertJsonPath('meta.per_page', 10)
                    ->assertJsonPath('meta.last_page', 6)->assertJsonPath('meta.total', self::ROWS)
                    ->assertJsonCount($page === 6 ? 5 : 10, 'data');
                array_push($seen, ...array_column($response->json('data'), 'id'));
            }
            $this->assertCount(self::ROWS, array_unique($seen));
        }
    }

    /** @param list<array{string, string}> $keys */
    #[DataProvider('listings')]
    public function test_permission_and_page_size_limit_are_still_enforced(string $seed, string $url, string $permission, array $keys): void
    {
        Sanctum::actingAs($this->staffWith([]));
        $this->getJson($url.'?sort='.$keys[0][0].'&direction=asc')->assertForbidden();

        Sanctum::actingAs($this->staffWith([$permission]));
        $this->getJson($url.'?per_page=101')->assertUnprocessable();
    }

    public function test_every_invoice_for_a_receipt_is_reachable_and_the_page_size_is_honoured(): void
    {
        $this->receipts(1);
        for ($i = 1; $i <= self::ROWS; $i++) {
            $this->document('invoice', $i);
        }
        $url = '/api/v1/admin/financials/payment-allocations/payments/'.PaymentTransaction::query()->value('id').'/invoices';

        Sanctum::actingAs($this->staffWith([]));
        $this->getJson($url)->assertForbidden();

        Sanctum::actingAs($this->staffWith(['financials.allocations.view']));
        $this->getJson($url)->assertOk()->assertJsonCount(50, 'data')->assertJsonPath('meta.last_page', 2);
        $this->getJson($url.'?page=2')->assertOk()->assertJsonCount(5, 'data');
        $this->getJson($url.'?per_page=100')->assertOk()->assertJsonCount(self::ROWS, 'data')->assertJsonPath('meta.last_page', 1);
        $this->getJson($url.'?per_page=10&page=6')->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('meta.last_page', 6);
    }

    public function test_menu_items_sort_page_and_fall_back_to_the_menu_order(): void
    {
        $category = MenuCategory::create(['name' => 'Mains', 'slug' => 'mains', 'is_active' => true]);
        for ($i = 1; $i <= self::ROWS; $i++) {
            MenuItem::create([
                'category_id' => $category->id, 'name' => 'Same name', 'slug' => "dish-{$i}",
                'price' => 100 - $i, 'is_available' => $i % 2 === 0, 'sort_order' => 0,
            ]);
        }
        $url = '/api/v1/admin/menu/items';
        Sanctum::actingAs($this->staffWith([]));
        $this->getJson($url)->assertForbidden();

        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin']));
        Sanctum::actingAs($admin);

        $prices = array_map(floatval(...), array_column($this->rows($url, ['sort_by' => 'price', 'sort_dir' => 'asc', 'per_page' => 100]), 'price'));
        $sorted = $prices;
        sort($sorted);
        $this->assertSame($sorted, $prices);
        $descending = array_map(floatval(...), array_column($this->rows($url, ['sort_by' => 'price', 'sort_dir' => 'desc', 'per_page' => 100]), 'price'));
        $this->assertSame(array_reverse($sorted), $descending);

        $default = array_column($this->rows($url, ['per_page' => 100]), 'id');
        $this->assertSame($default, array_column($this->rows($url, ['sort_by' => 'slug', 'per_page' => 100]), 'id'));

        foreach (['sort_order', 'is_available'] as $key) {
            $seen = [];
            for ($page = 1; $page <= 6; $page++) {
                array_push($seen, ...array_column($this->rows($url, ['sort_by' => $key, 'page' => $page, 'per_page' => 10]), 'id'));
            }
            $this->assertCount(self::ROWS, array_unique($seen), $key);
        }
    }

    private function creditNotes(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->document('credit_note', $i, ['status' => ['draft', 'issued', 'voided'][$i % 3]]);
        }
    }

    private function refunds(int $count): void
    {
        $this->receipts(1);
        $paymentId = PaymentTransaction::query()->value('id');
        for ($i = 1; $i <= $count; $i++) {
            RefundRequest::create([
                'refund_reference' => $this->reference('refund', $i), 'payment_transaction_id' => $paymentId,
                'customer_id' => $this->customer->id, 'amount' => $this->amount($i), 'currency' => 'GHS', 'reason' => 'Listing',
                'status' => ['requested', 'approved', 'rejected'][$i % 3], 'requested_at' => now()->addMinutes($i),
            ]);
        }
    }

    private function reversals(int $count): void
    {
        $this->ledger(1);
        $entryId = CustomerCreditLedgerEntry::query()->value('id');
        for ($i = 1; $i <= $count; $i++) {
            CreditReversalRequest::create([
                'operation_reference' => $this->reference('reversal', $i), 'ledger_entry_id' => $entryId,
                'customer_id' => $this->customer->id, 'amount' => $this->amount($i), 'currency' => 'GHS', 'reason' => 'Listing',
                'status' => ['requested', 'approved', 'rejected'][$i % 3], 'requested_at' => now()->addMinutes($i),
            ]);
        }
    }

    private function ledger(int $count): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        for ($i = 1; $i <= $count; $i++) {
            CustomerCreditLedgerEntry::forceCreate([
                'entry_type' => 'credit_note_credit', 'operation_reference' => $this->reference('ledger', $i),
                'customer_id' => $this->customer->id, 'amount' => '1.00', 'currency' => 'GHS',
                'reason' => 'Reason '.($i % 4), 'credit_balance_before' => '0.00', 'credit_balance_after' => $this->amount($i),
                'commercial_document_id' => $this->document('credit_note', $i)->id,
                'actor_user_id' => $actor->id, 'actor_user_id_snapshot' => $actor->id, 'actor_name_snapshot' => $actor->name,
                'actor_reference_snapshot' => 'user:'.$actor->id,
                'created_at' => now()->addMinutes($i),
            ]);
        }
    }

    private function receipts(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            PaymentTransaction::create([
                'order_id' => null, 'customer_id' => $this->customer->id, 'organisation_id' => null, 'payment_purpose' => 'invoice',
                'transaction_reference' => $this->reference('receipt', $i), 'payment_method' => 'cash', 'provider' => 'cash',
                'amount' => $this->amount($i), 'currency' => 'GHS', 'status' => 'succeeded',
                'verified_at' => now()->subMinutes($i), 'received_at' => now()->addMinutes($i), 'reporting_date' => now()->toDateString(),
            ]);
        }
    }

    private function document(string $type, int $i, array $overrides = []): CommercialDocument
    {
        return CommercialDocument::create(array_merge([
            'document_number' => $this->reference($type, $i), 'document_type' => $type, 'status' => 'issued',
            'customer_id' => $this->customer->id, 'currency' => 'GHS', 'subtotal' => $this->amount($i),
            'discount_amount' => '0.00', 'tax_amount' => '0.00', 'total' => $this->amount($i),
            'issue_date' => today(), 'issued_at' => now(),
        ], $overrides));
    }

    /** Unique, and in a different order from the ids so a sort cannot pass by accident. */
    private function reference(string $prefix, int $i): string
    {
        return sprintf('%s-%03d', $prefix, ($i * 37) % 101);
    }

    /** Spans 9.00 to 1000.00 with repeats, so text ordering or a missing tiebreak would show. */
    private function amount(int $i): string
    {
        return ['9.00', '100.00', '20.50', '1000.00', '35.00'][$i % 5];
    }

    private function comparable(string $value): string|float
    {
        return is_numeric($value) ? (float) $value : $value;
    }

    private function rows(string $url, array $query = []): array
    {
        return $this->getJson($url.'?'.http_build_query($query))->assertOk()->json('data');
    }

    private function staffWith(array $slugs): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'Role '.uniqid(), 'slug' => 'role-'.uniqid()]);
        foreach ($slugs as $slug) {
            $permission = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'description' => $slug]);
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }
        $user->roles()->attach($role);

        return $user;
    }
}
