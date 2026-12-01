<?php

namespace Tests\Feature\Crm;

use App\Models\CustomerFeedback;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Phase 20 — the unified CRM profile, consolidated history and computed segments.
 *
 * The profile is a read aggregation: it must not leak financial values without a
 * financial grant, and customer lifetime value must stay unavailable while C4 is
 * unapproved.
 */
class CrmProfileAndSegmentsTest extends TestCase
{
    use CreatesCrmFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_the_profile_aggregates_existing_records_without_duplicating_the_customer(): void
    {
        $customer = $this->customer('0244003001');
        $this->orderFor($customer);

        $response = $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/crm/customers/'.$customer->id)
            ->assertOk()
            ->assertJsonPath('data.customer.id', $customer->id)
            ->assertJsonPath('data.customer.activity_counts.orders', 1)
            ->assertJsonPath('data.customer_value.available', false);

        $this->assertCount(1, $response->json('data.customer.categories'));
        $this->assertSame(1, \App\Models\Customer::query()->where('phone', $customer->phone)->count());
    }

    public function test_the_history_includes_orders_and_hides_financial_rows_without_a_grant(): void
    {
        $customer = $this->customer('0244003002');
        $order = $this->orderFor($customer);
        $this->paidReceipt($order);

        $viewer = $this->staffWith(['crm.view', 'crm.view_customer_history']);

        $response = $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/v1/admin/crm/customers/'.$customer->id.'/history')
            ->assertOk()
            ->assertJsonPath('data.meta.financial_rows_included', false);

        $sources = collect($response->json('data.data'))->pluck('source')->unique()->values()->all();
        $this->assertContains('order', $sources);
        $this->assertNotContains('receipt', $sources);
        $this->assertNotContains('document', $sources);
    }

    public function test_a_financial_grant_reveals_receipt_rows(): void
    {
        $customer = $this->customer('0244003003');
        $order = $this->orderFor($customer);
        $this->paidReceipt($order);

        $viewer = $this->staffWith(['crm.view_customer_history', 'customers.view_financials']);

        $response = $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/v1/admin/crm/customers/'.$customer->id.'/history?source=receipt')
            ->assertOk()
            ->assertJsonPath('data.meta.financial_rows_included', true);

        $this->assertCount(1, $response->json('data.data'));
        $this->assertSame('receipt', $response->json('data.data.0.source'));
    }

    public function test_history_requires_its_own_permission(): void
    {
        $customer = $this->customer('0244003004');

        $this->actingAs($this->staffWith(['crm.view']), 'sanctum')
            ->getJson('/api/v1/admin/crm/customers/'.$customer->id.'/history')
            ->assertForbidden();
    }

    public function test_internal_notes_require_their_own_permission(): void
    {
        $customer = $this->customer('0244003005');

        $this->actingAs($this->staffWith(['crm.view']), 'sanctum')
            ->postJson('/api/v1/admin/crm/customers/'.$customer->id.'/notes', ['body' => 'Prefers a quiet table.'])
            ->assertForbidden();

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/v1/admin/crm/customers/'.$customer->id.'/notes', ['body' => 'Prefers a quiet table.', 'is_pinned' => true])
            ->assertCreated();

        $this->assertSame(1, $customer->internalNotes()->count());
    }

    public function test_segments_report_only_count_based_dimensions_with_their_definitions(): void
    {
        $withOrder = $this->customer('0244003006');
        $this->orderFor($withOrder);
        $this->customer('0244003007');

        $response = $this->actingAs($this->staffWith(['crm.manage_segments']), 'sanctum')
            ->getJson('/api/v1/admin/crm/segments')
            ->assertOk();

        $segments = collect($response->json('data.segments'))->keyBy('key');

        $this->assertSame(1, $segments['restaurant_orders']['count']);
        $this->assertSame(0, $segments['has_organisation']['count']);
        $this->assertSame('At least 1 restaurant order recorded against the customer account (guest orders are never matched).', $segments['restaurant_orders']['description']);

        // No spending or value dimension exists while C3/C4 are unapproved.
        $this->assertArrayNotHasKey('high_value', $segments->all());
        $this->assertArrayNotHasKey('spend', $segments->all());
    }

    public function test_segment_counts_require_the_segment_permission(): void
    {
        $this->actingAs($this->staffWith(['crm.view']), 'sanctum')
            ->getJson('/api/v1/admin/crm/segments')
            ->assertForbidden();
    }

    public function test_guest_orders_are_never_attributed_to_a_customer(): void
    {
        $customer = $this->customer('0244003008');
        $this->orderFor(null, ['customer_phone' => $customer->phone, 'customer_email' => $customer->email]);

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/crm/customers/'.$customer->id)
            ->assertOk()
            ->assertJsonPath('data.customer.activity_counts.orders', 0);
    }

    public function test_feedback_counts_appear_in_the_profile(): void
    {
        $customer = $this->customer('0244003009');
        CustomerFeedback::create(['customer_id' => $customer->id, 'comment' => 'Nice.', 'status' => 'pending', 'source' => 'portal', 'submitted_at' => now()]);

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/crm/customers/'.$customer->id)
            ->assertOk()
            ->assertJsonPath('data.customer.activity_counts.feedback', 1);
    }
}
