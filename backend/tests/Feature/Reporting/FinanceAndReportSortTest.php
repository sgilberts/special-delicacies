<?php

namespace Tests\Feature\Reporting;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Whitelisted server sorting on the finance registers, the services register and
 * the management reports.
 *
 * Every fixture creates three rows, A, B and C in that id order, so an expected
 * order is written as three letters.
 */
class FinanceAndReportSortTest extends TestCase
{
    use RefreshDatabase;

    private const PERIOD = ['preset' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-31'];

    /** Issue, creation or request day of rows A, B and C. */
    private const DAYS = ['A' => '2026-03-01', 'B' => '2026-03-03', 'C' => '2026-03-02'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    /** @return array<string, array{0: string, 1: list<string>, 2: string, 3: string, 4: string, 5: array<string, string>}> fixture, permissions, path, row identity, default order, ascending order per key */
    public static function listings(): array
    {
        $programme = [
            'reference' => 'ABC', 'status' => 'BCA', 'days_in_period' => 'BAC', 'meal_quantity' => 'ACB', 'deliveries' => 'BAC', 'total' => 'BCA',
        ];
        $registry = ['code' => 'ABC', 'name' => 'BCA', 'description' => 'CAB', 'status' => 'CAB', 'updated_at' => 'ACB'];

        return [
            'catering report' => ['catering', ['reports.catering.view'], 'reports/catering', 'reference', 'BCA', [
                'reference' => 'ABC', 'event_name' => 'BCA', 'status' => 'CAB', 'event_date' => 'CAB', 'guest_count' => 'BAC', 'quotation' => 'CAB', 'created_at' => 'ACB',
            ]],
            'corporate report' => ['corporate', ['reports.corporate.view'], 'reports/corporate', 'reference', 'BCA', $programme],
            'school report' => ['school', ['reports.school.view'], 'reports/school', 'reference', 'BCA', $programme],
            'production report' => ['production', ['reports.production.view'], 'reports/production', 'reference', 'ACB', [
                'reference' => 'ABC', 'status' => 'BCA', 'fulfilment_date' => 'ACB', 'planned_quantity' => 'CAB', 'dispatch_status' => 'BAC', 'requires_review' => 'BCA',
            ]],
            'delivery report' => ['production', ['reports.delivery.view'], 'reports/delivery', 'reference', 'ACB', [
                'reference' => 'ABC', 'dispatch_status' => 'BAC', 'fulfilment_date' => 'ACB', 'location_label' => 'BAC', 'delivery_completed_at' => 'CAB',
            ]],
            'reservation report' => ['reservations', ['reports.reservations.view', 'reports.payments.view'], 'reports/reservations', 'reference', 'BCA', [
                'reference' => 'ABC', 'status' => 'BCA', 'resource_mode' => 'BCA', 'party_size' => 'CAB', 'starts_at' => 'ACB', 'payment_status' => 'CAB', 'price_total' => 'CAB',
            ]],
            'quotation report' => ['quotations', ['reports.quotations.view'], 'reports/quotations', 'document_number', 'BCA', [
                'document_number' => 'ABC', 'payer' => 'BCA', 'issue_date' => 'ACB', 'status' => 'ABC', 'total' => 'ACB',
            ]],
            'receivable report' => ['invoices', ['reports.receivables.view'], 'reports/receivables', 'document_number', 'ACB', [
                'document_number' => 'ABC', 'payer' => 'BCA', 'issue_date' => 'ACB', 'due_date' => 'BCA', 'total' => 'BCA', 'outstanding_balance' => 'CAB', 'payment_state' => 'ACB',
            ]],
            'payment report' => ['invoices', ['reports.payments.view'], 'reports/payments', 'transaction_reference', 'BCA', [
                'transaction_reference' => 'ABC', 'payer' => 'BCA', 'payment_method' => 'ACB', 'amount' => 'BCA', 'status' => 'BAC', 'active_allocated_amount' => 'BCA', 'unallocated_amount' => 'BCA',
            ]],
            'refund report' => ['refunds', ['reports.refunds.view'], 'reports/refunds', 'refund_reference', 'BCA', [
                'refund_reference' => 'ABC', 'payer' => 'BCA', 'amount' => 'ACB', 'status' => 'BCA', 'requested_at' => 'ACB', 'confirmed_at' => 'BCA',
            ]],
            'customer report' => ['customerActivity', ['reports.customers.view'], 'reports/customers', 'phone', 'BCA', [
                'name' => 'BCA', 'email' => 'CAB', 'phone' => 'ABC', 'catering_requests' => 'BAC', 'reservations' => 'CBA', 'documents' => 'ACB', 'created_at' => 'ACB',
            ]],
            'financial categories' => ['categories', ['financials.categories.view'], 'financials/categories', 'code', 'BCA', $registry],
            'cost centres' => ['costCentres', ['financials.cost_centres.view'], 'financials/cost-centres', 'code', 'BCA', $registry],
            'credit limits' => ['creditLimits', ['financials.credit_limits.view'], 'financials/credit-limits', 'reason', 'BCA', [
                'payer' => 'BCA', 'payer_type' => 'ACB', 'limit_amount' => 'ACB', 'status' => 'CBA', 'proposed_by' => 'BCA',
            ]],
            'payables' => ['payables', ['financials.payables.view'], 'financials/payables', 'reference', 'BCA', [
                'reference' => 'ABC', 'supplier' => 'BCA', 'invoice_number' => 'CAB', 'invoice_date' => 'ACB', 'due_date' => 'BCA', 'amount' => 'ACB', 'purchase_order_reference' => 'ABC',
            ]],
            'supplier totals' => ['supplierTotals', ['financials.payables.view'], 'financials/payables/suppliers', 'supplier', 'ABC', [
                'supplier' => 'ABC', 'currency' => 'CAB', 'invoice_count' => 'BAC', 'recorded_total' => 'CAB', 'due_passed_total' => 'BCA', 'latest_invoice_date' => 'BCA',
            ]],
            'receivables' => ['invoices', ['financials.receivables.view'], 'financials/receivables', 'document_number', 'ACB', [
                'document_number' => 'ABC', 'payer' => 'BCA', 'issue_date' => 'ACB', 'due_date' => 'BCA', 'invoice_total' => 'BCA', 'allocated_amount' => 'BCA',
                'credit_applied_amount' => 'ABC', 'outstanding_balance' => 'CAB', 'payment_state' => 'ACB',
            ]],
            'services register' => ['services', ['reservations.view', 'reservations.financials.view'], 'dashboard/services/reservations', 'reference', 'BCA', [
                'reference' => 'ABC', 'customer' => 'BCA', 'scheduled_on' => 'BCA', 'status' => 'BCA', 'paid' => 'ACB', 'outstanding' => 'BAC', 'financial_status' => 'ABC',
            ]],
        ];
    }

    /**
     * @param  list<string>  $permissions
     * @param  array<string, string>  $sorts
     */
    #[DataProvider('listings')]
    public function test_a_listing_sorts_by_each_whitelisted_key_in_both_directions(string $fixture, array $permissions, string $path, string $identity, string $default, array $sorts): void
    {
        $this->{$fixture}();
        $this->actingWith($permissions);

        foreach ($sorts as $key => $ascending) {
            $this->assertSame($ascending, $this->order($path, $identity, ['sort' => $key, 'direction' => 'asc']), "$key ascending");
            $this->assertSame(strrev($ascending), $this->order($path, $identity, ['sort' => $key, 'direction' => 'desc']), "$key descending");
            $this->assertSame($ascending, $this->order($path, $identity, ['sort' => $key, 'direction' => 'sideways']), "$key with an unknown direction");
        }
    }

    /**
     * @param  list<string>  $permissions
     * @param  array<string, string>  $sorts
     */
    #[DataProvider('listings')]
    public function test_an_unknown_sort_key_keeps_the_default_order(string $fixture, array $permissions, string $path, string $identity, string $default, array $sorts): void
    {
        $this->{$fixture}();
        $this->actingWith($permissions);

        $this->assertSame($default, $this->order($path, $identity, []));
        $this->assertSame($default, $this->order($path, $identity, ['sort' => 'id; drop table users', 'direction' => 'asc']));
        $this->assertSame($default, $this->order($path, $identity, ['sort' => 'password', 'direction' => 'desc']));
    }

    /**
     * @param  list<string>  $permissions
     * @param  array<string, string>  $sorts
     */
    #[DataProvider('listings')]
    public function test_a_sorted_listing_pages_without_losing_or_repeating_rows(string $fixture, array $permissions, string $path, string $identity, string $default, array $sorts): void
    {
        $this->{$fixture}();
        $this->actingWith($permissions);

        foreach ($sorts as $key => $ascending) {
            $query = ['sort' => $key, 'direction' => 'asc', 'per_page' => 2];
            $response = $this->list($path, $query);
            $meta = $response->json($this->isReport($path) ? 'data.pagination' : 'meta');
            $this->assertSame([2, 2, 3], [$meta['per_page'], $meta['last_page'], $meta['total']], $key);
            $this->assertSame($ascending, $this->order($path, $identity, $query).$this->order($path, $identity, $query + ['page' => 2]), $key);
        }
    }

    public function test_sorting_by_a_withheld_price_does_not_reveal_it(): void
    {
        $this->reservations();
        $this->actingWith(['reports.reservations.view']);

        foreach (['asc', 'desc'] as $direction) {
            $response = $this->list('reports/reservations', ['sort' => 'price_total', 'direction' => $direction]);
            $this->assertFalse($response->json('data.financial_visible'));
            $this->assertArrayNotHasKey('price_total', $response->json('data.rows.0'));
            $this->assertSame('BCA', $this->order('reports/reservations', 'reference', ['sort' => 'price_total', 'direction' => $direction]));
        }
    }

    public function test_the_services_register_ignores_money_sorts_without_financial_access(): void
    {
        $this->services();
        $this->actingWith(['reservations.view']);

        foreach (['paid', 'outstanding', 'financial_status'] as $key) {
            foreach (['asc', 'desc'] as $direction) {
                $this->list('dashboard/services/reservations', ['sort' => $key, 'direction' => $direction])->assertJsonPath('data.0.financials', null);
                $this->assertSame('BCA', $this->order('dashboard/services/reservations', 'reference', ['sort' => $key, 'direction' => $direction]));
            }
        }
    }

    public function test_a_sort_does_not_change_report_totals_or_the_export(): void
    {
        $this->invoices();
        $this->actingWith(['reports.receivables.view', 'reports.export']);

        $this->assertSame(
            $this->list('reports/receivables', [])->json('data.summary'),
            $this->list('reports/receivables', ['sort' => 'total', 'direction' => 'desc'])->json('data.summary'),
        );
        $export = fn (array $query): string => $this->get('/api/v1/admin/reports/receivables/export.csv?'.http_build_query(self::PERIOD + $query))->assertOk()->streamedContent();
        $this->assertSame($export([]), $export(['sort' => 'total', 'direction' => 'desc']));
    }

    // ---- Requests -------------------------------------------------------------

    private function isReport(string $path): bool
    {
        return str_starts_with($path, 'reports/');
    }

    /** @param  array<string, string|int>  $query */
    private function list(string $path, array $query): TestResponse
    {
        $query += $this->isReport($path) ? self::PERIOD : [];

        return $this->getJson("/api/v1/admin/$path?".http_build_query($query))->assertOk();
    }

    /** @param  array<string, string|int>  $query */
    private function order(string $path, string $identity, array $query): string
    {
        $rows = $this->list($path, $query)->json($this->isReport($path) ? 'data.rows' : 'data');

        return implode('', array_map(fn (array $row): string => substr((string) $row[$identity], -1), $rows));
    }

    /** @param  list<string>  $permissions */
    private function actingWith(array $permissions): void
    {
        $ids = Permission::whereIn('slug', $permissions)->pluck('id');
        $this->assertCount(count($permissions), $ids, 'Every permission under test exists.');
        $role = Role::create(['name' => 'Sorting', 'slug' => 'sorting-'.bin2hex(random_bytes(4))]);
        $role->permissions()->sync($ids);
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);
        Sanctum::actingAs($user);
    }

    // ---- Fixtures -------------------------------------------------------------

    /** @param  array<string, mixed>  $values */
    private function insert(string $table, array $values, string $at = '2026-03-01'): int
    {
        return DB::table($table)->insertGetId($values + ['created_at' => $at.' 09:00:00', 'updated_at' => $at.' 09:00:00']);
    }

    /** @return array<string, int> customers named so that B sorts first and A last */
    private function customers(): array
    {
        $ids = [];
        foreach (['A' => ['Zoe', 'm'], 'B' => ['Ama', 'z'], 'C' => ['Kojo', 'b']] as $row => [$name, $email]) {
            $ids[$row] = $this->insert('customers', [
                'name' => $name, 'phone' => '020000000'.$row, 'email' => $email.'@example.test', 'password' => 'x', 'is_active' => true,
            ], self::DAYS[$row]);
        }

        return $ids;
    }

    private function organisation(int $owner, string $name): int
    {
        return $this->insert('organisations', [
            'reference' => 'ORG-'.bin2hex(random_bytes(4)), 'owner_customer_id' => $owner, 'name' => $name, 'type' => 'school', 'status' => 'active',
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function document(string $number, string $type, ?int $customer, string $total, string $day, array $overrides = []): int
    {
        return $this->insert('commercial_documents', $overrides + [
            'document_number' => $number, 'document_type' => $type, 'status' => 'issued', 'customer_id' => $customer, 'currency' => 'GHS',
            'subtotal' => $total, 'total' => $total, 'issue_date' => $day, 'issued_at' => $day.' 09:00:00',
        ], $day);
    }

    /** @param  array<string, mixed>  $overrides */
    private function cateringRequest(string $reference, string $day, array $overrides = []): void
    {
        $this->insert('catering_requests', $overrides + [
            'reference' => $reference, 'request_type' => 'event', 'status' => 'received', 'event_name' => 'Event', 'event_date' => $day, 'guest_count' => 10,
            'fulfilment_method' => 'delivery', 'contact_name' => 'Contact', 'contact_phone' => '0200000001', 'contact_email' => 'event@example.test',
        ], $day);
    }

    /** @param  array<string, mixed>  $overrides */
    private function reservation(string $reference, string $startsOn, array $overrides = []): void
    {
        $category = DB::table('reservation_categories')->value('id')
            ?? $this->insert('reservation_categories', ['code' => 'table', 'name' => 'Table', 'pricing_mode' => 'quote', 'deposit_percentage' => '0.00', 'is_active' => true]);
        $this->insert('reservations', $overrides + [
            'reference' => $reference, 'reservation_category_id' => $category, 'customer_id' => $this->owner(), 'resource_mode' => 'table', 'status' => 'pending',
            'payment_status' => 'not_required', 'party_size' => 4, 'starts_at' => $startsOn.' 18:00:00', 'ends_at' => $startsOn.' 20:00:00',
            'contact_name' => 'Contact', 'contact_phone' => '0200000001', 'contact_email' => 'guest@example.test', 'price_total' => '0.00', 'currency' => 'GHS',
            'deposit_percentage' => '0.00', 'deposit_required' => '0.00', 'amount_paid' => '0.00', 'submitted_at' => '2026-03-01 09:00:00',
        ]);
    }

    private function owner(): int
    {
        return DB::table('customers')->min('id')
            ?? $this->insert('customers', ['name' => 'Owner', 'phone' => '0201111111', 'email' => 'owner@example.test', 'password' => 'x', 'is_active' => true]);
    }

    private function catering(): void
    {
        $customer = $this->owner();
        foreach ([
            'A' => ['Zed', 'confirmed', '2026-05-02', 30, 'QUO-2'],
            'B' => ['Alpha', 'received', '2026-05-03', 9, 'QUO-3'],
            'C' => ['Mid', 'cancelled', '2026-05-01', 100, 'QUO-1'],
        ] as $row => [$event, $status, $date, $guests, $quotation]) {
            $this->cateringRequest('CAT-'.$row, self::DAYS[$row], [
                'event_name' => $event, 'status' => $status, 'event_date' => $date, 'guest_count' => $guests,
                'quotation_id' => $this->document($quotation, 'quotation', $customer, '100.00', '2026-03-01'),
            ]);
        }
    }

    private function corporate(): void
    {
        $this->programmes('corporate');
    }

    private function school(): void
    {
        $this->programmes('school');
    }

    private function programmes(string $kind): void
    {
        $organisation = $this->organisation($this->owner(), 'Programme Organisation');
        $menu = $this->insert('weekly_menus', ['reference' => 'WM-1', 'title' => 'Week', 'week_start' => '2026-03-02', 'week_end' => '2026-03-06', 'status' => 'published']);
        $school = $kind === 'school';

        // status, order value, service days, meals on the first day, completed deliveries
        foreach (['A' => ['rejected', '100.00', 2, 5, 1], 'B' => ['approved', '9.00', 1, 20, 0], 'C' => ['cancelled', '50.00', 3, 10, 2]] as $row => [$status, $total, $days, $meals, $delivered]) {
            $order = $this->insert($kind.'_meal_orders', [
                'reference' => 'PRG-'.$row, 'organisation_id' => $organisation, 'weekly_menu_id' => $menu, 'status' => $status,
                'contact_name' => 'Contact', 'contact_phone' => '0200000001', 'subtotal' => $total, 'total' => $total, 'currency' => 'GHS',
            ], self::DAYS[$row]);
            for ($day = 0; $day < $days; $day++) {
                $date = '2026-03-1'.$day;
                $id = $this->insert($kind.'_meal_order_days', [$kind.'_meal_order_id' => $order, 'service_date' => $date, 'fulfilment_method' => 'delivery']
                    + ($school ? ['occurrence_key' => $date, 'status' => 'scheduled'] : []));
                if ($day === 0) {
                    $this->insert($kind.'_meal_order_items', [$kind.'_meal_order_day_id' => $id, 'item_name' => 'Jollof', 'unit_price' => '1.00', 'quantity' => $meals, 'line_total' => '1.00']
                        + ($school ? ['meal_type' => 'lunch', 'dietary_profile' => 'standard'] : []));
                }
                $this->insert('production_jobs', [
                    'reference' => "JOB-$row-$day", 'source_type' => $kind, 'source_id' => $order, 'occurrence_key' => $date,
                    'fulfilment_method' => 'delivery', 'fulfilment_date' => $date, 'dispatch_status' => $day < $delivered ? 'delivered' : 'assigned',
                ]);
            }
        }
    }

    private function production(): void
    {
        foreach ([
            'A' => ['packaged', '2026-03-10', 20, 'delivered', true, 'Osu', '2026-03-12 10:00:00'],
            'B' => ['accepted', '2026-03-20', 100, 'assigned', false, 'Accra', '2026-03-21 10:00:00'],
            'C' => ['completed', '2026-03-15', 5, 'failed', false, 'Tema', '2026-03-11 10:00:00'],
        ] as $row => [$status, $date, $quantity, $dispatch, $review, $location, $delivered]) {
            $job = $this->insert('production_jobs', [
                'reference' => 'JOB-'.$row, 'source_type' => 'order', 'source_id' => ord($row), 'fulfilment_method' => 'delivery', 'status' => $status,
                'fulfilment_date' => $date, 'dispatch_status' => $dispatch, 'requires_review' => $review, 'location_label' => $location, 'delivery_completed_at' => $delivered,
            ]);
            $this->insert('production_job_items', ['production_job_id' => $job, 'item_name' => 'Jollof', 'quantity' => $quantity]);
        }
    }

    private function reservations(): void
    {
        $this->reservation('RSV-A', '2026-03-05', ['status' => 'pending', 'resource_mode' => 'venue', 'party_size' => 5, 'payment_status' => 'not_required', 'price_total' => '50.00']);
        $this->reservation('RSV-B', '2026-03-09', ['status' => 'cancelled', 'resource_mode' => 'seating_area', 'party_size' => 10, 'payment_status' => 'paid', 'price_total' => '500.00']);
        $this->reservation('RSV-C', '2026-03-07', ['status' => 'confirmed', 'resource_mode' => 'table', 'party_size' => 2, 'payment_status' => 'deposit_paid', 'price_total' => '9.00']);
    }

    private function services(): void
    {
        $customers = $this->customers();
        $day = fn (int $days): string => today()->addDays($days)->toDateString();
        $this->reservation('RSV-A', $day(3), ['customer_id' => $customers['A'], 'status' => 'pending', 'price_total' => '200.00', 'deposit_required' => '10.00', 'amount_paid' => '10.00']);
        $this->reservation('RSV-B', $day(1), ['customer_id' => $customers['B'], 'status' => 'completed', 'price_total' => '100.00', 'amount_paid' => '100.00']);
        $this->reservation('RSV-C', $day(2), ['customer_id' => $customers['C'], 'status' => 'confirmed', 'price_total' => '300.00', 'deposit_required' => '20.00', 'amount_paid' => '50.00']);
    }

    private function quotations(): void
    {
        $totals = ['A' => '9.00', 'B' => '100.00', 'C' => '50.00'];
        foreach ($this->customers() as $row => $customer) {
            $this->document('QUO-'.$row, 'quotation', $customer, $totals[$row], self::DAYS[$row]);
        }
    }

    /** Invoices of 900, 200 and 300 with 800, nothing and 290 allocated from matching payments. */
    private function invoices(): void
    {
        $values = ['A' => ['900.00', '800.00', '2026-04-03', 'cash', 'succeeded'], 'B' => ['200.00', null, '2026-04-01', 'gateway', 'pending'], 'C' => ['300.00', '290.00', '2026-04-02', 'cash', 'succeeded']];
        foreach ($this->customers() as $row => $customer) {
            [$total, $allocated, $due, $method, $status] = $values[$row];
            $invoice = $this->document('INV-'.$row, 'invoice', $customer, $total, self::DAYS[$row], ['expiry_date' => $due]);
            $payment = $this->paymentTransaction('PAY-'.$row, $customer, $total, self::DAYS[$row], $method, $status);
            if ($allocated === null) {
                continue;
            }
            $operation = $this->insert('payment_allocation_operations', [
                'payment_transaction_id' => $payment, 'operation_reference' => 'OP-'.$row, 'payment_unallocated_before' => $total,
                'payment_unallocated_after' => '0.00', 'allocated_at' => '2026-03-07 10:00:00',
            ]);
            $this->insert('payment_allocations', [
                'payment_allocation_operation_id' => $operation, 'commercial_document_id' => $invoice, 'amount' => $allocated, 'currency' => 'GHS',
                'invoice_balance_before' => $total, 'invoice_balance_after' => '0.00', 'allocated_at' => '2026-03-07 10:00:00',
            ]);
        }
    }

    private function paymentTransaction(string $reference, int $customer, string $amount, string $day, string $method = 'cash', string $status = 'succeeded'): int
    {
        return $this->insert('payment_transactions', [
            'payment_purpose' => 'invoice', 'transaction_reference' => $reference, 'payment_method' => $method, 'amount' => $amount, 'currency' => 'GHS',
            'status' => $status, 'customer_id' => $customer, 'reporting_date' => $day,
        ], $day);
    }

    private function refunds(): void
    {
        $values = ['A' => ['9.00', 'requested', '2026-03-12'], 'B' => ['100.00', 'approved', '2026-03-10'], 'C' => ['50.00', 'failed', '2026-03-11']];
        foreach ($this->customers() as $row => $customer) {
            [$amount, $status, $confirmed] = $values[$row];
            $this->insert('refund_requests', [
                'refund_reference' => 'REF-'.$row, 'payment_transaction_id' => $this->paymentTransaction('PAY-'.$row, $customer, '500.00', self::DAYS[$row]),
                'customer_id' => $customer, 'amount' => $amount, 'currency' => 'GHS', 'status' => $status, 'reason' => 'Test',
                'requested_at' => self::DAYS[$row].' 09:00:00', 'confirmed_at' => $confirmed.' 09:00:00',
            ]);
        }
    }

    private function customerActivity(): void
    {
        $counts = ['A' => [1, 2, 0], 'B' => [0, 1, 2], 'C' => [2, 0, 1]];
        foreach ($this->customers() as $row => $customer) {
            [$catering, $reservations, $documents] = $counts[$row];
            for ($i = 0; $i < $catering; $i++) {
                $this->cateringRequest("CAT-$row$i", '2026-03-05', ['customer_id' => $customer]);
            }
            for ($i = 0; $i < $reservations; $i++) {
                $this->reservation("RSV-$row$i", '2026-03-05', ['customer_id' => $customer]);
            }
            for ($i = 0; $i < $documents; $i++) {
                $this->document("QUO-$row$i", 'quotation', $customer, '10.00', '2026-03-05');
            }
        }
    }

    private function categories(): void
    {
        $this->registry('financial_categories', ['category_type' => 'income']);
    }

    private function costCentres(): void
    {
        $this->registry('cost_centres', []);
    }

    /** @param  array<string, mixed>  $extra */
    private function registry(string $table, array $extra): void
    {
        foreach (['A' => ['Zulu', 'b', true], 'B' => ['Alpha', 'c', true], 'C' => ['Mid', 'a', false]] as $row => [$name, $description, $active]) {
            $this->insert($table, $extra + ['code' => 'CODE-'.$row, 'name' => $name, 'description' => $description, 'is_active' => $active], self::DAYS[$row]);
        }
    }

    private function creditLimits(): void
    {
        $customers = $this->customers();
        $organisation = $this->organisation($customers['A'], 'Abena Foods');
        foreach ([
            'A' => [['customer_id' => $customers['A']], '9.00', 'suspended', 'Zed'],
            'B' => [['organisation_id' => $organisation], '100.00', 'pending', 'Abe'],
            'C' => [['customer_id' => $customers['C']], '50.00', 'approved', 'Moe'],
        ] as $row => [$payer, $amount, $status, $proposer]) {
            $this->insert('customer_credit_limits', $payer + [
                'currency' => 'GHS', 'status' => $status, 'limit_amount' => $amount, 'reason' => 'LIM-'.$row,
                'proposed_by' => User::factory()->create(['name' => $proposer])->id, 'proposed_at' => '2026-03-01 09:00:00',
            ], self::DAYS[$row]);
        }
    }

    private function supplier(string $name): int
    {
        return $this->insert('suppliers', ['code' => 'SUP-'.bin2hex(random_bytes(4)), 'name' => $name, 'is_active' => true]);
    }

    private function supplierInvoice(int $supplier, string $reference, string $number, string $day, ?string $due, string $amount, string $currency = 'GHS'): void
    {
        $this->insert('supplier_invoices', [
            'reference' => $reference, 'supplier_id' => $supplier, 'invoice_number' => $number, 'normalized_invoice_number' => $number, 'invoice_date' => $day,
            'due_date' => $due, 'currency' => $currency, 'amount' => $amount, 'recorded_by' => User::factory()->create()->id,
        ]);
    }

    private function payables(): void
    {
        $this->supplierInvoice($this->supplier('Zulu'), 'SI-A', 'N2', self::DAYS['A'], '2026-04-03', '9.00');
        $this->supplierInvoice($this->supplier('Alpha'), 'SI-B', 'N3', self::DAYS['B'], '2026-04-01', '100.00');
        $this->supplierInvoice($this->supplier('Mid'), 'SI-C', 'N1', self::DAYS['C'], '2026-04-02', '50.00');
    }

    private function supplierTotals(): void
    {
        [$a, $b, $c] = [$this->supplier('Supplier A'), $this->supplier('Supplier B'), $this->supplier('Supplier C')];
        $this->supplierInvoice($a, 'SI-1', 'N1', '2026-03-01', '2020-01-01', '10.00');
        $this->supplierInvoice($a, 'SI-2', 'N2', '2026-03-09', '2020-01-01', '10.00');
        $this->supplierInvoice($b, 'SI-3', 'N3', '2026-03-02', null, '100.00', 'USD');
        $this->supplierInvoice($c, 'SI-4', 'N4', '2026-03-03', '2020-01-01', '5.00', 'EUR');
        $this->supplierInvoice($c, 'SI-5', 'N5', '2026-03-05', null, '5.00', 'EUR');
        $this->supplierInvoice($c, 'SI-6', 'N6', '2026-03-04', null, '5.00', 'EUR');
    }
}
