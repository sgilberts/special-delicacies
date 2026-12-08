<?php

namespace Tests\Feature;

use App\Models\CateringRequest;
use App\Models\CustomerNotification;
use App\Services\CateringRequestService;
use App\Services\LifecycleNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\NullTransport;
use Tests\Feature\Concerns\CreatesCateringFixtures;
use Tests\TestCase;

/**
 * The public "Track Catering Enquiry" link: the e-mail URL, the reference +
 * phone lookup behind it, and what the public payload is allowed to expose.
 */
class CateringTrackingTest extends TestCase
{
    use RefreshDatabase, CreatesCateringFixtures;

    public function test_the_tracking_link_carries_the_reference_and_phone_and_opens_the_public_route(): void
    {
        $request = $this->submitRequest(null);

        $path = LifecycleNotifier::cateringTrackingPath($request);

        $this->assertStringStartsWith('/track-catering-enquiry?', $path);
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $this->assertSame($request->reference, $query['reference']);
        $this->assertSame($request->contact_phone, $query['phone']);
    }

    public function test_a_guest_notification_links_to_the_tracking_page_and_labels_the_email_link(): void
    {
        $request = $this->submitRequest(null);
        Mail::mailer()->getSymfonyTransport();

        app(LifecycleNotifier::class)->cateringEvent($request, 'review', $request->status, CateringRequest::STATUS_UNDER_REVIEW);

        $notification = CustomerNotification::query()->latest('id')->firstOrFail();
        $this->assertStringStartsWith('/track-catering-enquiry?', (string) $notification->action_path);
        $this->assertStringContainsString('reference='.$request->reference, (string) $notification->action_path);
        $this->assertStringContainsString('phone='.urlencode((string) $request->contact_phone), (string) $notification->action_path);

        $body = $this->lastMailBody();
        $this->assertStringContainsString('Track Catering Enquiry', $body);
        $this->assertStringContainsString('/track-catering-enquiry?', $body);
        $this->assertStringContainsString(urlencode((string) $request->contact_phone), $body);
    }

    public function test_a_registered_customer_still_links_to_their_account_instead(): void
    {
        $customer = $this->cateringCustomer('0244000301');
        $request = $this->submitRequest($customer);

        app(LifecycleNotifier::class)->cateringEvent($request, 'review', $request->status, CateringRequest::STATUS_UNDER_REVIEW);

        $notification = CustomerNotification::query()->latest('id')->firstOrFail();
        $this->assertSame('/account/catering/'.urlencode((string) $request->reference), $notification->action_path);
    }

    public function test_the_reference_and_phone_open_the_matching_enquiry(): void
    {
        $request = $this->submitRequest(null);

        $this->postJson('/api/v1/catering/track', [
            'reference' => $request->reference,
            'phone' => '0244000111',
        ])->assertOk()
            ->assertJsonPath('data.reference', $request->reference)
            ->assertJsonPath('data.status', CateringRequest::STATUS_RECEIVED)
            ->assertJsonPath('data.event_name', 'Adjoa and Kwame Wedding');
    }

    public function test_a_reformatted_phone_number_still_matches_its_own_enquiry(): void
    {
        $request = $this->submitRequest(null, ['contact_phone' => '0244000111']);

        foreach (['0244000111', '+233244000111', '233244000111', '244000111'] as $variant) {
            $this->postJson('/api/v1/catering/track', [
                'reference' => $request->reference,
                'phone' => $variant,
            ])->assertOk()->assertJsonPath('data.reference', $request->reference);
        }
    }

    public function test_a_wrong_phone_an_unknown_reference_and_a_malformed_number_are_all_rejected_identically(): void
    {
        $request = $this->submitRequest(null);
        $expected = 'No catering request matches that reference and phone number.';

        foreach ([
            ['reference' => $request->reference, 'phone' => '0244000999'],
            ['reference' => 'CAT-DOES-NOT-EXIST', 'phone' => '0244000111'],
            ['reference' => $request->reference, 'phone' => 'not-a-number'],
            ['reference' => $request->reference, 'phone' => ''],
        ] as $index => $payload) {
            $response = $this->postJson('/api/v1/catering/track', $payload);
            $response->assertStatus($index === 3 ? 422 : 404);
            if ($index !== 3) {
                $this->assertSame($expected, $response->json('message'));
            }
        }
    }

    public function test_another_customers_reference_and_phone_pair_never_cross(): void
    {
        $first = $this->submitRequest(null, ['contact_phone' => '0244000111', 'contact_email' => 'first@example.test']);
        $second = $this->submitRequest(null, ['contact_phone' => '0209999888', 'contact_email' => 'second@example.test']);

        $this->postJson('/api/v1/catering/track', [
            'reference' => $first->reference,
            'phone' => '0209999888',
        ])->assertStatus(404);

        $this->postJson('/api/v1/catering/track', [
            'reference' => $second->reference,
            'phone' => '0244000111',
        ])->assertStatus(404);
    }

    public function test_tracking_never_exposes_staff_only_or_financial_detail(): void
    {
        $request = $this->submitRequest(null, ['internal_notes' => 'Internal: margin is thin, do not discount.']);

        $payload = $this->postJson('/api/v1/catering/track', [
            'reference' => $request->reference,
            'phone' => $request->contact_phone,
        ])->assertOk()->json('data');

        $this->assertArrayNotHasKey('id', $payload);
        $this->assertArrayNotHasKey('internal_notes', $payload);
        $this->assertArrayNotHasKey('assigned_staff', $payload);
        $this->assertArrayNotHasKey('payment_schedule', $payload);
        $this->assertStringNotContainsString('do not discount', json_encode($payload) ?: '');
    }

    public function test_tracking_is_rate_limited(): void
    {
        $request = $this->submitRequest(null);

        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $this->postJson('/api/v1/catering/track', [
                'reference' => $request->reference,
                'phone' => '0244000999',
            ])->assertStatus(404);
        }

        $this->postJson('/api/v1/catering/track', [
            'reference' => $request->reference,
            'phone' => '0244000999',
        ])->assertStatus(429);
    }

    private function lastMailBody(): string
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertNotInstanceOf(NullTransport::class, $transport);
        $messages = $transport->messages();
        $this->assertGreaterThan(0, $messages->count(), 'No e-mail was sent.');
        $message = $messages->last()->getOriginalMessage();

        return (string) ($message->getTextBody() ?: $message->getHtmlBody());
    }
}
