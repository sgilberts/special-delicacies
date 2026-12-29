<?php

namespace Tests\Feature;

use App\Models\CateringRequest;
use App\Models\Customer;
use App\Models\Organisation;
use App\Models\PurchaseOrder;
use App\Models\RecurringServiceOccurrence;
use App\Models\RecurringServicePlan;
use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Models\ServiceContract;
use App\Models\User;
use App\Models\Voucher;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesInventoryFixtures;
use Tests\TestCase;

/**
 * Server-side sorting of the paginated operations registers: whitelisted keys
 * only, both directions, stable paging and an unchanged default order.
 *
 * Every register holds three records created in the order B, C, A, and each sort
 * is checked in both directions so a default order cannot pass for a sort.
 */
class OperationsListingSortTest extends TestCase
{
    use CreatesInventoryFixtures, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->admin = $this->superAdmin();
        $this->actingAs($this->admin, 'sanctum');
    }

    /**
     * @param  array<int, string>  $default  expected `$field` values without a sort
     * @param  array<string, array<int, string>>  $sorts  sort key => expected `$field` values, ascending
     */
    private function assertListingSorts(string $path, string $field, array $default, array $sorts): void
    {
        $url = '/api/v1/admin/'.$path;
        $values = fn (string $query): array => array_column($this->getJson($url.$query)->assertOk()->json('data'), $field);

        $this->assertSame($default, $values(''), "{$path} default");

        // An unknown key keeps the default order, whatever direction comes with it.
        foreach (['?sort=unknown&direction=asc', '?sort=unknown&direction=desc', '?sort=id;drop&direction=asc', '?sort[]=status&direction[]=asc'] as $query) {
            $this->assertSame($default, $values($query), "{$path} {$query}");
        }

        foreach ($sorts as $sort => $ascending) {
            $this->assertSame($ascending, $values("?sort={$sort}&direction=asc"), "{$path} {$sort} asc");
            $this->assertSame(array_reverse($ascending), $values("?sort={$sort}&direction=desc"), "{$path} {$sort} desc");
            $this->assertSame($ascending, $values("?sort={$sort}&direction=sideways"), "{$path} {$sort} invalid direction");

            $second = $this->getJson("{$url}?sort={$sort}&direction=desc&per_page=2&page=2")->assertOk();
            $this->assertSame([$ascending[0]], array_column($second->json('data'), $field), "{$path} {$sort} page 2");
            $second->assertJsonPath('meta.per_page', 2)
                ->assertJsonPath('meta.current_page', 2)
                ->assertJsonPath('meta.last_page', 2)
                ->assertJsonPath('meta.total', 3);
        }

        // The page size stays bounded at 100: vouchers reject more, the others clamp it.
        $this->getJson("{$url}?per_page=100")->assertOk()->assertJsonPath('meta.per_page', 100)->assertJsonPath('meta.last_page', 1);
        $oversized = $this->getJson("{$url}?per_page=500");
        $path === 'vouchers'
            ? $oversized->assertUnprocessable()
            : $oversized->assertOk()->assertJsonPath('meta.per_page', 100);
    }

    public function test_supplier_directory_sorts(): void
    {
        $this->supplier(['code' => 'S-B', 'name' => 'Mango', 'contact_person' => 'Zed', 'is_active' => true]);
        $this->supplier(['code' => 'S-C', 'name' => 'Apple', 'contact_person' => 'Kofi', 'is_active' => false]);
        $this->supplier(['code' => 'S-A', 'name' => 'Zebra', 'contact_person' => 'Ama', 'is_active' => true]);

        $this->assertListingSorts('suppliers', 'code', ['S-C', 'S-B', 'S-A'], [
            'code' => ['S-A', 'S-B', 'S-C'],
            'supplier' => ['S-C', 'S-B', 'S-A'],
            'contact' => ['S-A', 'S-C', 'S-B'],
            'status' => ['S-C', 'S-B', 'S-A'],
        ]);
    }

    public function test_stock_item_register_sorts(): void
    {
        $this->item(['sku' => 'I-B', 'name' => 'Mango', 'minimum_stock_quantity' => '100', 'is_active' => true]);
        $this->item(['sku' => 'I-C', 'name' => 'Apple', 'minimum_stock_quantity' => '20', 'is_active' => false]);
        $this->item(['sku' => 'I-A', 'name' => 'Zebra', 'minimum_stock_quantity' => '9', 'is_active' => true]);

        $this->assertListingSorts('inventory/items', 'sku', ['I-C', 'I-B', 'I-A'], [
            'sku' => ['I-A', 'I-B', 'I-C'],
            'item' => ['I-C', 'I-B', 'I-A'],
            // Numeric, not textual: 9 comes before 20 and 100.
            'minimum' => ['I-A', 'I-C', 'I-B'],
            'status' => ['I-C', 'I-B', 'I-A'],
        ]);
    }

    public function test_purchase_order_register_sorts(): void
    {
        $supplier = $this->supplier();
        foreach ([
            ['PO-B', 'submitted', '100', '2026-03-01'],
            ['PO-C', 'approved', '9', '2026-01-01'],
            ['PO-A', 'draft', '20', '2026-02-01'],
        ] as [$reference, $status, $total, $expected]) {
            (new PurchaseOrder)->forceFill([
                'reference' => $reference,
                'supplier_id' => $supplier->id,
                'status' => $status,
                'total_amount' => $total,
                'expected_delivery_date' => $expected,
                'created_by' => $this->admin->id,
            ])->save();
        }

        $this->assertListingSorts('purchase-orders', 'reference', ['PO-A', 'PO-C', 'PO-B'], [
            'reference' => ['PO-A', 'PO-B', 'PO-C'],
            'status' => ['PO-C', 'PO-A', 'PO-B'],
            'total' => ['PO-C', 'PO-A', 'PO-B'],
            'expected' => ['PO-C', 'PO-A', 'PO-B'],
        ]);
    }

    public function test_reservation_register_sorts(): void
    {
        $category = ReservationCategory::create([
            'code' => 'sort-test',
            'name' => 'Sort test',
            'pricing_mode' => ReservationCategory::PRICING_QUOTE,
            'is_active' => true,
        ]);
        foreach ([
            ['RSV-B', 'Yaw', '2026-03-02 18:00:00', 'pending'],
            ['RSV-C', 'Ama', '2026-03-01 18:00:00', 'confirmed'],
            ['RSV-A', 'Kofi', '2026-03-03 18:00:00', 'cancelled'],
        ] as [$reference, $guest, $startsAt, $status]) {
            Reservation::create([
                'reference' => $reference,
                'reservation_category_id' => $category->id,
                'resource_mode' => 'table',
                'status' => $status,
                'party_size' => 2,
                'starts_at' => $startsAt,
                'ends_at' => str_replace('18:00', '20:00', $startsAt),
                'contact_name' => $guest,
                'contact_phone' => '0244000111',
            ]);
        }

        $this->assertListingSorts('reservations', 'reference', ['RSV-C', 'RSV-B', 'RSV-A'], [
            'reference' => ['RSV-A', 'RSV-B', 'RSV-C'],
            'guest' => ['RSV-C', 'RSV-A', 'RSV-B'],
            'time' => ['RSV-C', 'RSV-B', 'RSV-A'],
            'status' => ['RSV-A', 'RSV-C', 'RSV-B'],
        ]);
    }

    public function test_catering_register_sorts(): void
    {
        foreach ([
            ['CAT-B', 'Yaw', '2026-05-02', 'event', 'under_review'],
            ['CAT-C', 'Ama', '2026-05-03', 'bulk', 'received'],
            ['CAT-A', 'Kofi', '2026-05-01', 'event', 'confirmed'],
        ] as [$reference, $contact, $date, $type, $status]) {
            CateringRequest::create([
                'reference' => $reference,
                'request_type' => $type,
                'status' => $status,
                'event_date' => $date,
                'contact_name' => $contact,
                'contact_phone' => '0244000111',
                'contact_email' => 'contact@example.test',
            ]);
        }

        $this->assertListingSorts('catering', 'reference', ['CAT-A', 'CAT-C', 'CAT-B'], [
            'reference' => ['CAT-A', 'CAT-B', 'CAT-C'],
            'contact' => ['CAT-C', 'CAT-A', 'CAT-B'],
            'schedule' => ['CAT-A', 'CAT-B', 'CAT-C'],
            // Equal types fall back to the primary key.
            'request_type' => ['CAT-C', 'CAT-B', 'CAT-A'],
            'status' => ['CAT-A', 'CAT-C', 'CAT-B'],
        ]);
    }

    public function test_contract_register_sorts(): void
    {
        $organisation = $this->organisation();
        $this->contract($organisation, 'CTR-B', ['title' => 'Mango', 'contract_type' => 'school', 'status' => 'draft', 'start_date' => '2026-03-01', 'billing_frequency' => 'weekly', 'contract_value' => '100']);
        $this->contract($organisation, 'CTR-C', ['title' => 'Zebra', 'contract_type' => 'catering', 'status' => 'active', 'start_date' => '2026-01-01', 'billing_frequency' => 'monthly', 'contract_value' => '20']);
        $this->contract($organisation, 'CTR-A', ['title' => 'Apple', 'contract_type' => 'corporate', 'status' => 'submitted', 'start_date' => '2026-02-01', 'billing_frequency' => 'per_occurrence', 'contract_value' => '9']);

        // Default: active, approved, submitted, then the rest.
        $this->assertListingSorts('contracts', 'reference', ['CTR-C', 'CTR-A', 'CTR-B'], [
            'contract' => ['CTR-A', 'CTR-B', 'CTR-C'],
            'type' => ['CTR-C', 'CTR-A', 'CTR-B'],
            'duration' => ['CTR-C', 'CTR-A', 'CTR-B'],
            'status' => ['CTR-C', 'CTR-B', 'CTR-A'],
            'billing' => ['CTR-C', 'CTR-A', 'CTR-B'],
            'value' => ['CTR-A', 'CTR-C', 'CTR-B'],
        ]);
    }

    public function test_recurring_plan_register_sorts(): void
    {
        $contract = $this->contract($this->organisation(), 'CTR-1');
        $this->plan($contract, 'PLN-B', ['name' => 'Mango', 'meal_type' => 'lunch', 'unit_price' => '100', 'default_quantity' => 9, 'frequency' => 'weekly', 'status' => 'paused']);
        $this->plan($contract, 'PLN-C', ['name' => 'Zebra', 'meal_type' => 'breakfast', 'unit_price' => '20', 'default_quantity' => 100, 'frequency' => 'daily', 'status' => 'active']);
        $this->plan($contract, 'PLN-A', ['name' => 'Apple', 'meal_type' => 'dinner', 'unit_price' => '9', 'default_quantity' => 20, 'frequency' => 'monthly', 'status' => 'draft']);

        // Default: active, paused, then the rest.
        $this->assertListingSorts('recurring-plans', 'reference', ['PLN-C', 'PLN-B', 'PLN-A'], [
            'plan' => ['PLN-A', 'PLN-B', 'PLN-C'],
            'meal' => ['PLN-C', 'PLN-A', 'PLN-B'],
            'price' => ['PLN-A', 'PLN-C', 'PLN-B'],
            'quantity' => ['PLN-B', 'PLN-A', 'PLN-C'],
            'schedule' => ['PLN-C', 'PLN-A', 'PLN-B'],
            'status' => ['PLN-C', 'PLN-A', 'PLN-B'],
        ]);
    }

    public function test_recurring_occurrence_register_sorts(): void
    {
        $contract = $this->contract($this->organisation(), 'CTR-1');
        $plan = $this->plan($contract, 'PLN-1');
        foreach ([
            ['OCC-B', '2026-03-02', 'lunch', 100, 9, 'pending'],
            ['OCC-C', '2026-03-01', 'dinner', 9, 100, 'confirmed'],
            ['OCC-A', '2026-03-03', 'breakfast', 20, 20, 'pending'],
        ] as [$reference, $date, $meal, $planned, $confirmed, $status]) {
            RecurringServiceOccurrence::create([
                'reference' => $reference,
                'occurrence_key' => $reference,
                'service_contract_id' => $contract->id,
                'recurring_service_plan_id' => $plan->id,
                'organisation_id' => $contract->organisation_id,
                'service_date' => $date,
                'meal_type' => $meal,
                'menu_name' => 'Jollof Rice',
                'planned_quantity' => $planned,
                'confirmed_quantity' => $confirmed,
                'unit_price' => '25.00',
                'confirmation_status' => $status,
            ]);
        }

        $this->assertListingSorts('recurring-occurrences', 'reference', ['OCC-C', 'OCC-B', 'OCC-A'], [
            'service_date' => ['OCC-C', 'OCC-B', 'OCC-A'],
            'meal' => ['OCC-A', 'OCC-C', 'OCC-B'],
            'planned' => ['OCC-C', 'OCC-A', 'OCC-B'],
            'confirmed' => ['OCC-B', 'OCC-A', 'OCC-C'],
            'status' => ['OCC-C', 'OCC-B', 'OCC-A'],
        ]);
    }

    /**
     * A contract's schedule used to be sliced at 60 occurrences inside the
     * contract payload. The register pages every one of them, and the contract
     * detail no longer carries a truncated copy.
     */
    public function test_recurring_occurrence_register_pages_beyond_sixty_records(): void
    {
        $contract = $this->contract($this->organisation(), 'CTR-PAGED');
        $plan = $this->plan($contract, 'PLN-PAGED');
        foreach (range(1, 65) as $index) {
            RecurringServiceOccurrence::create([
                'reference' => sprintf('OCC-P%03d', $index),
                'occurrence_key' => sprintf('occ-paged-%03d', $index),
                'service_contract_id' => $contract->id,
                'recurring_service_plan_id' => $plan->id,
                'organisation_id' => $contract->organisation_id,
                'service_date' => today()->addDays($index)->toDateString(),
                'meal_type' => 'lunch',
                'menu_name' => 'Jollof Rice',
                'planned_quantity' => 10,
                'unit_price' => '25.00',
                'confirmation_status' => 'pending',
            ]);
        }

        $first = $this->getJson("/api/v1/admin/recurring-occurrences?contract_id={$contract->id}&per_page=10")->assertOk();
        $first->assertJsonPath('meta.total', 65)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.last_page', 7);
        $this->assertCount(10, $first->json('data'));

        // The 61st–65th occurrences are on the seventh page, past the old 60-row slice.
        $seventh = $this->getJson("/api/v1/admin/recurring-occurrences?contract_id={$contract->id}&per_page=10&page=7")->assertOk();
        $seventh->assertJsonPath('meta.current_page', 7)->assertJsonPath('meta.total', 65);
        $this->assertSame('OCC-P065', $seventh->json('data.4.reference'));

        foreach ([5, 10, 20, 25, 50, 100] as $size) {
            $this->getJson("/api/v1/admin/recurring-occurrences?contract_id={$contract->id}&per_page={$size}")
                ->assertOk()
                ->assertJsonPath('meta.per_page', $size)
                ->assertJsonPath('meta.total', 65);
        }

        // Sorting by the generation state is offered and stays inside the page.
        $this->getJson("/api/v1/admin/recurring-occurrences?contract_id={$contract->id}&sort=generation&direction=asc&per_page=10")
            ->assertOk()
            ->assertJsonPath('meta.total', 65);

        $detail = $this->getJson("/api/v1/admin/contracts/{$contract->id}")->assertOk();
        $this->assertArrayNotHasKey('occurrences', $detail->json('data'));
        $this->assertNotNull($detail->json('data.next_scheduled_service'));
    }

    public function test_voucher_register_sorts(): void
    {
        foreach ([
            ['V-B', '100', 9, true, '2026-01-01 08:00:00'],
            ['V-C', '9', 100, false, '2026-01-03 08:00:00'],
            ['V-A', '20', 20, true, '2026-01-02 08:00:00'],
        ] as [$code, $value, $limit, $active, $createdAt]) {
            (new Voucher)->forceFill([
                'code' => $code,
                'name' => 'Voucher '.$code,
                'discount_value' => $value,
                'usage_limit_total' => $limit,
                'is_active' => $active,
                'created_at' => $createdAt,
            ])->save();
        }

        $this->assertListingSorts('vouchers', 'code', ['V-C', 'V-A', 'V-B'], [
            'code' => ['V-A', 'V-B', 'V-C'],
            'value' => ['V-C', 'V-A', 'V-B'],
            'limits' => ['V-B', 'V-A', 'V-C'],
            'status' => ['V-C', 'V-B', 'V-A'],
        ]);
    }

    private function organisation(): Organisation
    {
        $owner = Customer::create([
            'name' => 'Owner',
            'phone' => '0244000101',
            'email' => 'owner@example.test',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);

        return Organisation::create([
            'reference' => 'ORG-SORT',
            'owner_customer_id' => $owner->id,
            'name' => 'Acme Ltd',
            'type' => Organisation::TYPE_CORPORATE,
            'status' => Organisation::STATUS_ACTIVE,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function contract(Organisation $organisation, string $reference, array $overrides = []): ServiceContract
    {
        return ServiceContract::create(array_merge([
            'reference' => $reference,
            'title' => 'Weekday lunch',
            'contract_type' => ServiceContract::TYPE_CORPORATE,
            'organisation_id' => $organisation->id,
            'status' => ServiceContract::STATUS_ACTIVE,
            'start_date' => '2026-01-01',
            'primary_contact_name' => 'Ama Mensah',
            'primary_contact_phone' => '0244000111',
        ], $overrides));
    }

    /** @param array<string, mixed> $overrides */
    private function plan(ServiceContract $contract, string $reference, array $overrides = []): RecurringServicePlan
    {
        return RecurringServicePlan::create(array_merge([
            'reference' => $reference,
            'service_contract_id' => $contract->id,
            'organisation_id' => $contract->organisation_id,
            'name' => 'Weekday lunch',
            'menu_name' => 'Jollof Rice',
            'unit_price' => '25.00',
            'default_quantity' => 40,
            'start_date' => '2026-01-01',
        ], $overrides));
    }
}
