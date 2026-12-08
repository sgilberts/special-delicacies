<?php

namespace Tests\Feature;

use App\Models\CateringRequest;
use App\Models\CustomerNotification;
use App\Models\StaffNotification;
use App\Services\CateringRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCateringFixtures;
use Tests\TestCase;

/**
 * The clarification conversation between staff and the customer: one persisted
 * thread, a notification for the other side on every message, and the status
 * moving back to review when the customer answers a pending question.
 */
class CateringClarificationConversationTest extends TestCase
{
    use RefreshDatabase, CreatesCateringFixtures;

    public function test_staff_and_customer_exchange_one_persistent_thread(): void
    {
        $customer = $this->cateringCustomer('0207000401');
        $staff = $this->staffWith(['catering.requests.manage', 'catering.requests.view']);
        $catering = $this->submitRequest($customer);
        app(CateringRequestService::class)->transition($staff, $catering, 'review', [], request());

        // 1. Staff ask a follow-up question.
        Sanctum::actingAs($staff);
        $this->postJson("/api/v1/admin/catering/{$catering->id}/clarifications", ['message' => 'How many vegetarian guests?'])
            ->assertOk()
            ->assertJsonPath('data.clarifications.0.author_type', 'staff')
            ->assertJsonPath('data.clarifications.0.body', 'How many vegetarian guests?');

        $this->assertSame(1, CustomerNotification::query()
            ->where('customer_id', $customer->id)
            ->where('event', 'catering.clarification_message')
            ->count());

        // 2. The request is put back to the customer with a clarification
        //    question, which joins the same thread as the staff message.
        app(CateringRequestService::class)->transition($staff, $catering->fresh(), 'clarify', ['message' => 'Please confirm the headcount.'], request());
        Sanctum::actingAs($customer);

        $this->getJson("/api/v1/customer/catering/{$catering->reference}")
            ->assertOk()
            ->assertJsonPath('data.clarifications.0.body', 'How many vegetarian guests?')
            ->assertJsonPath('data.clarifications.1.body', 'Please confirm the headcount.');

        $this->postJson("/api/v1/customer/catering/{$catering->reference}/clarifications", ['message' => 'Twelve vegetarian guests.'])
            ->assertOk()
            ->assertJsonPath('data.status', CateringRequest::STATUS_UNDER_REVIEW)
            ->assertJsonPath('data.clarifications.2.author_type', 'customer')
            ->assertJsonPath('data.clarifications.2.body', 'Twelve vegetarian guests.');

        // 3. Both messages persist on the request and the reply reaches the desk.
        $this->assertDatabaseHas('catering_clarification_messages', [
            'catering_request_id' => $catering->id,
            'author_type' => 'staff',
            'body' => 'How many vegetarian guests?',
        ]);
        $this->assertDatabaseHas('catering_clarification_messages', [
            'catering_request_id' => $catering->id,
            'author_type' => 'customer',
            'body' => 'Twelve vegetarian guests.',
        ]);
        $this->assertSame(1, StaffNotification::query()->where('event', 'catering.clarification_reply')->count());

        // 4. A fresh read still shows the whole conversation.
        $this->getJson("/api/v1/customer/catering/{$catering->reference}")
            ->assertOk()
            ->assertJsonCount(3, 'data.clarifications');
    }

    public function test_a_closed_request_refuses_further_replies(): void
    {
        $customer = $this->cateringCustomer('0207000402');
        $staff = $this->staffWith(['catering.requests.manage', 'catering.requests.view']);
        $catering = $this->submitRequest($customer);
        app(CateringRequestService::class)->transition($staff, $catering, 'review', [], request());
        app(CateringRequestService::class)->transition($staff, $catering->fresh(), 'decline', ['reason' => 'Venue unavailable that day'], request());

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/customer/catering/{$catering->reference}/clarifications", ['message' => 'Can we change the date?'])
            ->assertStatus(409);

        $this->assertSame(0, \App\Models\CateringClarificationMessage::query()->count());
    }
}
