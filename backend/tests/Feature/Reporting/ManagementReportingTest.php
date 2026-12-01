<?php

namespace Tests\Feature\Reporting;

use App\Models\Customer;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 19 — management reporting.
 *
 * These tests run against the SQLite in-memory database (the suite default) and
 * never touch a protected database.
 */
class ManagementReportingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_overview_counts_use_inclusive_date_boundaries(): void
    {
        $this->cateringRequest('CAT-IN-1', '2026-03-01 00:00:01');
        $this->cateringRequest('CAT-IN-2', '2026-03-31 23:59:59');
        $this->cateringRequest('CAT-OUT-1', '2026-04-01 00:00:01');
        $this->cateringRequest('CAT-OUT-2', '2026-02-28 23:59:59');

        $response = $this->actingAsReportUser(['reports.dashboard.view'])
            ->getJson('/api/v1/admin/reports/overview?preset=custom&from=2026-03-01&to=2026-03-31')
            ->assertOk()
            ->assertJsonPath('success', true);

        $metrics = collect($response->json('data.metrics'))->keyBy('key');
        $this->assertSame(2, $metrics['catering_requests']['value']);
        $this->assertSame('2026-03-01', $response->json('data.period.from'));
        $this->assertSame('2026-03-31', $response->json('data.period.to'));
        $this->assertSame(31, $response->json('data.period.days'));
        // The previous window is the same length and ends the day before.
        $this->assertSame('2026-02-28', $response->json('data.period.previous.to'));
        $this->assertSame('2026-01-29', $response->json('data.period.previous.from'));
    }

    public function test_previous_period_comparison_handles_a_zero_baseline(): void
    {
        $this->cateringRequest('CAT-NEW', '2026-03-10 10:00:00');

        $response = $this->actingAsReportUser(['reports.dashboard.view'])
            ->getJson('/api/v1/admin/reports/overview?preset=custom&from=2026-03-01&to=2026-03-31')
            ->assertOk();

        $metric = collect($response->json('data.metrics'))->firstWhere('key', 'catering_requests');
        $this->assertSame(1, $metric['value']);
        $this->assertSame(0, $metric['previous']);
        $this->assertNull($metric['change']['percent'], 'A zero baseline must not produce an infinite percentage.');
        $this->assertSame('new', $metric['change']['direction']);
    }

    public function test_amounts_are_separated_by_currency(): void
    {
        $customer = $this->customer();
        $this->quotation($customer, 'Q-GHS', 'GHS', '1200.00', '2026-03-05 09:00:00');
        $this->quotation($customer, 'Q-USD', 'USD', '300.00', '2026-03-06 09:00:00');

        $response = $this->actingAsReportUser(['reports.dashboard.view', 'reports.quotations.view'])
            ->getJson('/api/v1/admin/reports/overview?preset=custom&from=2026-03-01&to=2026-03-31')
            ->assertOk();

        $metric = collect($response->json('data.metrics'))->firstWhere('key', 'quoted_value');
        $values = collect($metric['value'])->keyBy('currency');

        $this->assertSame('1200.00', $values['GHS']['amount']);
        $this->assertSame('300.00', $values['USD']['amount']);
        $this->assertCount(2, $metric['value'], 'Currencies must never be combined into one total.');
    }

    public function test_receivables_use_active_allocations_and_applied_credit_only(): void
    {
        $customer = $this->customer();
        $staff = $this->reportUser(['reports.receivables.view']);
        $invoice = $this->invoice($customer, 'INV-REC-1', '1000.00', '2026-03-04');

        $payment = $this->payment($customer, 'PAY-REC-1', '400.00', '2026-03-05');
        $this->allocate($payment, $invoice, '400.00', 'op-active-1', reversed: false);

        $reversedPayment = $this->payment($customer, 'PAY-REC-2', '100.00', '2026-03-06');
        $this->allocate($reversedPayment, $invoice, '100.00', 'op-reversed-1', reversed: true);

        $this->applyCredit($customer, $invoice, '100.00', 'credit-op-1');

        $response = $this->actingAs($staff)
            ->getJson('/api/v1/admin/reports/receivables?preset=custom&from=2026-03-01&to=2026-03-31')
            ->assertOk();

        $row = collect($response->json('data.rows'))->firstWhere('document_number', 'INV-REC-1');
        $this->assertSame('1000.00', $row['total']);
        $this->assertSame('400.00', $row['allocated_amount'], 'A reversed allocation must not count.');
        $this->assertSame('100.00', $row['credit_applied_amount']);
        $this->assertSame('500.00', $row['outstanding_balance']);
        $this->assertSame('partially_paid', $row['payment_state']);
        $this->assertSame('500.00', collect($response->json('data.summary.outstanding'))->firstWhere('currency', 'GHS')['amount']);
    }

    public function test_pending_and_failed_transactions_are_not_verified_receipts(): void
    {
        $customer = $this->customer();
        $this->payment($customer, 'PAY-OK', '250.00', '2026-03-10', 'succeeded');
        $this->payment($customer, 'PAY-PENDING', '90.00', '2026-03-11', 'pending');
        $this->payment($customer, 'PAY-FAILED', '60.00', '2026-03-12', 'failed');

        $response = $this->actingAsReportUser(['reports.payments.view'])
            ->getJson('/api/v1/admin/reports/payments?preset=custom&from=2026-03-01&to=2026-03-31')
            ->assertOk();

        $this->assertSame('250.00', collect($response->json('data.summary.verified_receipts'))->firstWhere('currency', 'GHS')['amount']);
        $this->assertSame('90.00', collect($response->json('data.summary.pending_value'))->firstWhere('currency', 'GHS')['amount']);
        $this->assertSame('60.00', collect($response->json('data.summary.failed_value'))->firstWhere('currency', 'GHS')['amount']);
        $this->assertSame(3, $response->json('data.summary.transactions'));
    }

    public function test_unallocated_receipts_exclude_reversed_allocations(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer, 'INV-UNALLOC', '1000.00', '2026-03-04');
        $payment = $this->payment($customer, 'PAY-UNALLOC', '500.00', '2026-03-05');
        $this->allocate($payment, $invoice, '200.00', 'op-unalloc-active', reversed: false);
        $this->allocate($payment, $invoice, '150.00', 'op-unalloc-reversed', reversed: true);

        $response = $this->actingAsReportUser(['reports.payments.view'])
            ->getJson('/api/v1/admin/reports/payments?preset=custom&from=2026-03-01&to=2026-03-31')
            ->assertOk();

        $this->assertSame('300.00', collect($response->json('data.summary.unallocated'))->firstWhere('currency', 'GHS')['amount']);
        $this->assertSame('200.00', collect($response->json('data.summary.active_allocated'))->firstWhere('currency', 'GHS')['amount']);
        $this->assertSame('150.00', collect($response->json('data.summary.reversed_allocated'))->firstWhere('currency', 'GHS')['amount']);
    }

    public function test_refund_states_are_kept_distinct(): void
    {
        $customer = $this->customer();
        $payment = $this->payment($customer, 'PAY-REF', '400.00', '2026-03-05');

        foreach ([
            ['REF-REQ', 'requested', '100.00', null],
            ['REF-APP', 'approved', '80.00', null],
            ['REF-SUB', 'submitted', '60.00', null],
            ['REF-CON', 'confirmed', '40.00', '2026-03-20 12:00:00'],
            ['REF-REJ', 'rejected', '20.00', null],
        ] as [$reference, $status, $amount, $confirmedAt]) {
            DB::table('refund_requests')->insert([
                'refund_reference' => $reference,
                'payment_transaction_id' => $payment,
                'customer_id' => $customer->id,
                'amount' => $amount,
                'currency' => 'GHS',
                'status' => $status,
                'reason' => 'Reporting test',
                'requested_at' => '2026-03-15 10:00:00',
                'confirmed_at' => $confirmedAt,
                'created_at' => '2026-03-15 10:00:00',
                'updated_at' => '2026-03-15 10:00:00',
            ]);
        }

        $response = $this->actingAsReportUser(['reports.refunds.view'])
            ->getJson('/api/v1/admin/reports/refunds?preset=custom&from=2026-03-01&to=2026-03-31')
            ->assertOk();

        $summary = $response->json('data.summary');
        $this->assertSame(5, $summary['refunds']);
        $this->assertSame(1, $summary['requested']);
        $this->assertSame(1, $summary['approved']);
        $this->assertSame(1, $summary['submitted']);
        $this->assertSame(1, $summary['confirmed']);
        $this->assertSame(1, $summary['rejected']);
        $this->assertSame('300.00', collect($summary['amounts_by_status'])->firstWhere('currency', 'GHS')['amount']);
    }

    public function test_school_report_never_exposes_student_identity_or_dietary_detail(): void
    {
        $owner = $this->customer();
        $school = $this->organisation($owner, 'Sunrise Academy');
        $order = DB::table('school_meal_orders')->insertGetId([
            'reference' => 'SCH-REP-1',
            'organisation_id' => $school,
            'weekly_menu_id' => $this->weeklyMenu(),
            'status' => 'approved',
            'contact_name' => 'Catering Lead',
            'contact_phone' => '0200000111',
            'subtotal' => '500.00',
            'total' => '500.00',
            'currency' => 'GHS',
            'created_at' => '2026-03-02 08:00:00',
            'updated_at' => '2026-03-02 08:00:00',
        ]);
        $day = DB::table('school_meal_order_days')->insertGetId([
            'school_meal_order_id' => $order,
            'occurrence_key' => '2026-03-05-collection',
            'service_date' => '2026-03-05',
            'fulfilment_method' => 'collection',
            'status' => 'scheduled',
            'created_at' => '2026-03-02 08:00:00',
            'updated_at' => '2026-03-02 08:00:00',
        ]);
        DB::table('school_meal_order_items')->insert([
            'school_meal_order_day_id' => $day,
            'item_name' => 'Jollof Rice',
            'meal_type' => 'lunch',
            'unit_price' => '25.00',
            'quantity' => 20,
            'line_total' => '500.00',
            'dietary_profile' => 'standard',
            'notes' => 'Student Ama Mensah — severe peanut allergy',
            'position' => 0,
            'created_at' => '2026-03-02 08:00:00',
            'updated_at' => '2026-03-02 08:00:00',
        ]);

        $response = $this->actingAsReportUser(['reports.school.view'])
            ->getJson('/api/v1/admin/reports/school?preset=custom&from=2026-03-01&to=2026-03-31')
            ->assertOk();

        $payload = json_encode($response->json('data'));
        $this->assertStringNotContainsString('Ama Mensah', $payload);
        $this->assertStringNotContainsString('peanut', $payload);
        $this->assertSame(20, $response->json('data.summary.meal_quantity'));
        $this->assertSame(1, $response->json('data.summary.service_days'));
        $this->assertArrayHasKey('privacy', $response->json('data.summary'));
    }

    public function test_reports_return_zeroed_summaries_for_an_empty_period(): void
    {
        $response = $this->actingAsReportUser(['reports.catering.view', 'reports.payments.view'])
            ->getJson('/api/v1/admin/reports/catering?preset=custom&from=2025-01-01&to=2025-01-31')
            ->assertOk();

        $this->assertSame(0, $response->json('data.summary.requests'));
        $this->assertSame([], $response->json('data.rows'));
        $this->assertSame(0, $response->json('data.pagination.total'));

        $payments = $this->actingAsReportUser(['reports.payments.view'])
            ->getJson('/api/v1/admin/reports/payments?preset=custom&from=2025-01-01&to=2025-01-31')
            ->assertOk();

        $this->assertSame(0, $payments->json('data.summary.transactions'));
        $this->assertSame([], $payments->json('data.summary.verified_receipts'));
    }

    public function test_each_report_endpoint_requires_its_own_permission(): void
    {
        $cateringOnly = $this->reportUser(['reports.catering.view']);

        $this->actingAs($cateringOnly)
            ->getJson('/api/v1/admin/reports/catering')
            ->assertOk();

        $this->actingAs($cateringOnly)
            ->getJson('/api/v1/admin/reports/receivables')
            ->assertForbidden();

        $this->actingAs($cateringOnly)
            ->getJson('/api/v1/admin/reports/overview')
            ->assertForbidden();

        $this->actingAs($cateringOnly)
            ->getJson('/api/v1/admin/reports/catering/export.csv')
            ->assertForbidden();

        // Viewing a report is not permission to export it.
        $viewerWithExport = $this->reportUser(['reports.catering.view', 'reports.export']);
        $this->actingAs($viewerWithExport)
            ->get('/api/v1/admin/reports/catering/export.csv')
            ->assertOk();
    }

    public function test_customer_accounts_cannot_reach_management_reports(): void
    {
        $customer = $this->customer();
        Sanctum::actingAs($customer, ['*']);

        $this->getJson('/api/v1/admin/reports/overview')->assertForbidden();
        $this->getJson('/api/v1/admin/reports/customers')->assertForbidden();
    }

    public function test_csv_export_neutralises_formula_injection(): void
    {
        $this->cateringRequest('CAT-CSV-1', '2026-03-05 10:00:00', ['event_name' => '=SUM(A1:A9)']);

        $response = $this->actingAsReportUser(['reports.catering.view', 'reports.export'])
            ->get('/api/v1/admin/reports/catering/export.csv?preset=custom&from=2026-03-01&to=2026-03-31')
            ->assertOk();

        $content = $response->streamedContent();
        $this->assertStringContainsString('CAT-CSV-1', $content);
        $this->assertStringContainsString("'=SUM(A1:A9)", $content);
    }

    public function test_reporting_permissions_are_not_granted_to_ordinary_administrators(): void
    {
        $superAdmin = Role::where('slug', 'super-admin')->firstOrFail();
        $admin = Role::where('slug', 'admin')->firstOrFail();
        $reportingSlugs = Permission::where('slug', 'like', 'reports.%')->pluck('slug')->all();

        $this->assertCount(14, $reportingSlugs);
        $this->assertSame([], array_values(array_diff($reportingSlugs, $superAdmin->permissions()->pluck('slug')->all())));
        $this->assertSame([], array_values(array_intersect($reportingSlugs, $admin->permissions()->pluck('slug')->all())));
    }

    public function test_export_scopes_match_the_visible_report(): void
    {
        $this->cateringRequest('CAT-SCOPE-1', '2026-03-05 10:00:00');
        $this->cateringRequest('CAT-SCOPE-OUT', '2026-04-05 10:00:00');

        $response = $this->actingAsReportUser(['reports.catering.view', 'reports.export'])
            ->get('/api/v1/admin/reports/catering/export.csv?preset=custom&from=2026-03-01&to=2026-03-31')
            ->assertOk();

        $content = $response->streamedContent();
        $this->assertStringContainsString('CAT-SCOPE-1', $content);
        $this->assertStringNotContainsString('CAT-SCOPE-OUT', $content);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function reportUser(array $permissions): User
    {
        return $this->staffWith($permissions);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function actingAsReportUser(array $permissions): static
    {
        return $this->actingAs($this->reportUser($permissions));
    }

    /**
     * @param  list<string>  $permissions
     */
    private function staffWith(array $permissions): User
    {
        $role = Role::create([
            'name' => 'Reporting '.bin2hex(random_bytes(4)),
            'slug' => 'reporting-'.bin2hex(random_bytes(6)),
        ]);
        $role->permissions()->sync(Permission::whereIn('slug', $permissions)->pluck('id'));
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function customer(string $phone = '0200000900'): Customer
    {
        static $sequence = 0;
        $sequence++;

        return Customer::create([
            'name' => 'Reporting Customer '.$sequence,
            'phone' => substr($phone, 0, 6).str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'email' => 'reporting'.$sequence.'@example.test',
            'password' => 'test-password',
            'is_active' => true,
        ]);
    }

    private function organisation(Customer $owner, string $name): int
    {
        return DB::table('organisations')->insertGetId([
            'reference' => 'ORG-'.strtoupper(bin2hex(random_bytes(4))),
            'owner_customer_id' => $owner->id,
            'name' => $name,
            'type' => 'school',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function weeklyMenu(): int
    {
        return DB::table('weekly_menus')->insertGetId([
            'reference' => 'WM-'.strtoupper(bin2hex(random_bytes(4))),
            'title' => 'Week of 2 March 2026',
            'week_start' => '2026-03-02',
            'week_end' => '2026-03-06',
            'status' => 'published',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function cateringRequest(string $reference, string $createdAt, array $overrides = []): void
    {
        DB::table('catering_requests')->insert(array_merge([
            'reference' => $reference,
            'request_type' => 'event',
            'status' => 'received',
            'event_name' => 'Reporting event',
            'event_date' => substr($createdAt, 0, 10),
            'guest_count' => 40,
            'fulfilment_method' => 'delivery',
            'contact_name' => 'Event Contact',
            'contact_phone' => '0200000001',
            'contact_email' => 'event@example.test',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ], $overrides));
    }

    private function quotation(Customer $customer, string $number, string $currency, string $total, string $issuedAt): int
    {
        return DB::table('commercial_documents')->insertGetId([
            'document_number' => $number,
            'document_type' => 'quotation',
            'status' => 'issued',
            'customer_id' => $customer->id,
            'issue_date' => substr($issuedAt, 0, 10),
            'currency' => $currency,
            'subtotal' => $total,
            'total' => $total,
            'issued_at' => $issuedAt,
            'created_at' => $issuedAt,
            'updated_at' => $issuedAt,
        ]);
    }

    private function invoice(Customer $customer, string $number, string $total, string $issueDate): int
    {
        return DB::table('commercial_documents')->insertGetId([
            'document_number' => $number,
            'document_type' => 'invoice',
            'status' => 'issued',
            'customer_id' => $customer->id,
            'issue_date' => $issueDate,
            'currency' => 'GHS',
            'subtotal' => $total,
            'total' => $total,
            'issued_at' => $issueDate.' 09:00:00',
            'created_at' => $issueDate.' 09:00:00',
            'updated_at' => $issueDate.' 09:00:00',
        ]);
    }

    private function payment(Customer $customer, string $reference, string $amount, string $reportingDate, string $status = 'succeeded'): int
    {
        return DB::table('payment_transactions')->insertGetId([
            'order_id' => null,
            'payment_purpose' => 'invoice',
            'transaction_reference' => $reference,
            'payment_method' => 'cash',
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => $status,
            'customer_id' => $customer->id,
            'reporting_date' => $reportingDate,
            'received_at' => $status === 'succeeded' ? $reportingDate.' 12:00:00' : null,
            'verified_at' => $status === 'succeeded' ? $reportingDate.' 12:00:00' : null,
            'created_at' => $reportingDate.' 12:00:00',
            'updated_at' => $reportingDate.' 12:00:00',
        ]);
    }

    private function allocate(int $paymentId, int $documentId, string $amount, string $operationReference, bool $reversed): void
    {
        $operationId = DB::table('payment_allocation_operations')->insertGetId([
            'payment_transaction_id' => $paymentId,
            'operation_reference' => $operationReference,
            'payment_unallocated_before' => $amount,
            'payment_unallocated_after' => '0.00',
            'allocated_at' => '2026-03-07 10:00:00',
            'created_at' => '2026-03-07 10:00:00',
            'updated_at' => '2026-03-07 10:00:00',
        ]);

        $allocationId = DB::table('payment_allocations')->insertGetId([
            'payment_allocation_operation_id' => $operationId,
            'commercial_document_id' => $documentId,
            'amount' => $amount,
            'currency' => 'GHS',
            'invoice_balance_before' => '1000.00',
            'invoice_balance_after' => '600.00',
            'allocated_at' => '2026-03-07 10:00:00',
            'created_at' => '2026-03-07 10:00:00',
            'updated_at' => '2026-03-07 10:00:00',
        ]);

        if ($reversed) {
            DB::table('payment_allocation_reversals')->insert([
                'payment_allocation_id' => $allocationId,
                'operation_reference' => $operationReference.'-reversal',
                'reversed_by' => null,
                'reason' => 'Reporting test reversal',
                'payment_unallocated_before' => '0.00',
                'payment_unallocated_after' => $amount,
                'invoice_balance_before' => '600.00',
                'invoice_balance_after' => '700.00',
                'reversed_at' => '2026-03-08 10:00:00',
                'created_at' => '2026-03-08 10:00:00',
                'updated_at' => '2026-03-08 10:00:00',
            ]);
        }
    }

    private function applyCredit(Customer $customer, int $documentId, string $amount, string $operationReference): void
    {
        $user = User::factory()->create(['is_active' => true]);

        DB::table('customer_credit_ledger_entries')->insert([
            'entry_type' => 'application',
            'operation_reference' => $operationReference,
            'commercial_document_id' => $documentId,
            'customer_id' => $customer->id,
            'actor_user_id' => $user->id,
            'actor_user_id_snapshot' => $user->id,
            'actor_name_snapshot' => $user->name,
            'actor_reference_snapshot' => 'TEST-'.$user->id,
            'amount' => $amount,
            'currency' => 'GHS',
            'reason' => 'Reporting test credit',
            'credit_balance_before' => $amount,
            'credit_balance_after' => '0.00',
            'created_at' => '2026-03-09 10:00:00',
        ]);
    }
}
