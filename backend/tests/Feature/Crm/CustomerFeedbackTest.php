<?php

namespace Tests\Feature\Crm;

use App\Models\CustomerFeedback;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCrmFixtures;
use Tests\TestCase;

/**
 * Phase 20 — decision C2 (owner approved): only authenticated customers submit
 * feedback, it is internal, and there is no public review surface.
 */
class CustomerFeedbackTest extends TestCase
{
    use CreatesCrmFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_an_unauthenticated_submission_is_rejected(): void
    {
        $this->postJson('/api/v1/customer/feedback', ['rating' => 5, 'comment' => 'Lovely.'])->assertUnauthorized();
    }

    public function test_an_authenticated_customer_submits_internal_feedback(): void
    {
        $customer = $this->customer('0244002001');
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/customer/feedback', ['rating' => 5, 'comment' => 'The jollof was excellent.'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('publication.public', false);

        $feedback = CustomerFeedback::query()->firstOrFail();
        $this->assertSame($customer->id, $feedback->customer_id);
        $this->assertSame(CustomerFeedback::STATUS_PENDING, $feedback->status);
    }

    public function test_the_customer_is_taken_from_the_session_not_the_request(): void
    {
        $owner = $this->customer('0244002002');
        $other = $this->customer('0244002003');

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/customer/feedback', [
            'comment' => 'Attempted impersonation.',
            'customer_id' => $other->id,
        ])->assertCreated();

        $this->assertSame($owner->id, CustomerFeedback::query()->firstOrFail()->customer_id);
    }

    public function test_a_feedback_record_needs_a_comment_or_a_rating(): void
    {
        Sanctum::actingAs($this->customer('0244002004'));

        $this->postJson('/api/v1/customer/feedback', [])->assertStatus(422);
    }

    public function test_an_identical_feedback_submission_is_rejected_as_a_duplicate(): void
    {
        $customer = $this->customer('0244002012');
        Sanctum::actingAs($customer);
        $payload = ['rating' => 4, 'comment' => 'Great food, slow dessert.'];

        $this->postJson('/api/v1/customer/feedback', $payload)->assertCreated();

        $this->postJson('/api/v1/customer/feedback', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('comment');

        $this->assertSame(1, CustomerFeedback::query()->where('customer_id', $customer->id)->count());
    }

    public function test_a_changed_message_is_accepted_after_a_submission(): void
    {
        $customer = $this->customer('0244002013');
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/customer/feedback', ['rating' => 4, 'comment' => 'Great food.'])->assertCreated();
        $this->postJson('/api/v1/customer/feedback', ['rating' => 5, 'comment' => 'The dessert was better the second time.'])->assertCreated();

        $this->assertSame(2, CustomerFeedback::query()->where('customer_id', $customer->id)->count());
    }

    public function test_an_order_reference_belonging_to_another_customer_is_rejected(): void
    {
        $owner = $this->customer('0244002005');
        $other = $this->customer('0244002006');
        $foreignOrder = $this->orderFor($other);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/customer/feedback', ['comment' => 'Not mine.', 'order_number' => $foreignOrder->order_number])
            ->assertStatus(422);
    }

    public function test_a_customer_sees_only_their_own_feedback(): void
    {
        $first = $this->customer('0244002007');
        $second = $this->customer('0244002008');

        CustomerFeedback::create(['customer_id' => $first->id, 'comment' => 'Mine.', 'status' => 'pending', 'source' => 'portal', 'submitted_at' => now()]);
        CustomerFeedback::create(['customer_id' => $second->id, 'comment' => 'Theirs.', 'status' => 'pending', 'source' => 'portal', 'submitted_at' => now()]);

        Sanctum::actingAs($first);
        $this->getJson('/api/v1/customer/feedback')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.comment', 'Mine.');
    }

    public function test_staff_read_the_internal_queue_only_with_the_feedback_permission(): void
    {
        $customer = $this->customer('0244002009');
        CustomerFeedback::create(['customer_id' => $customer->id, 'comment' => 'Internal only.', 'status' => 'pending', 'source' => 'portal', 'submitted_at' => now()]);

        $this->actingAs($this->staffWith(['crm.view']), 'sanctum')
            ->getJson('/api/v1/admin/customer-feedback')->assertForbidden();

        $this->actingAs($this->staffWith(['crm.view_feedback']), 'sanctum')
            ->getJson('/api/v1/admin/customer-feedback')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonPath('publication.public', false);
    }

    public function test_moderation_requires_its_own_permission_and_records_the_decision(): void
    {
        $customer = $this->customer('0244002010');
        $feedback = CustomerFeedback::create([
            'customer_id' => $customer->id, 'comment' => 'Please review.', 'status' => 'pending', 'source' => 'portal', 'submitted_at' => now(),
        ]);

        $this->actingAs($this->staffWith(['crm.view_feedback']), 'sanctum')
            ->patchJson('/api/v1/admin/customer-feedback/'.$feedback->id, ['status' => 'approved'])
            ->assertForbidden();

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->patchJson('/api/v1/admin/customer-feedback/'.$feedback->id, ['status' => 'approved', 'response_body' => 'Thank you for telling us.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertSame('approved', $feedback->refresh()->status);
        $this->assertNotNull($feedback->moderated_at);
        $this->assertNotNull($feedback->responded_at);
    }

    public function test_an_unknown_moderation_status_is_rejected(): void
    {
        $customer = $this->customer('0244002011');
        $feedback = CustomerFeedback::create([
            'customer_id' => $customer->id, 'comment' => 'Pending.', 'status' => 'pending', 'source' => 'portal', 'submitted_at' => now(),
        ]);

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->patchJson('/api/v1/admin/customer-feedback/'.$feedback->id, ['status' => 'published'])
            ->assertStatus(422);
    }

    public function test_there_is_no_public_feedback_endpoint(): void
    {
        $this->getJson('/api/v1/feedback')->assertNotFound();
        $this->getJson('/api/v1/reviews')->assertNotFound();
        $this->getJson('/api/v1/content/feedback')->assertNotFound();
    }
}
