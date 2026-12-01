<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\MarketingCampaign;
use App\Services\CustomerManagementService;
use App\Services\Marketing\CampaignService;
use App\Services\Marketing\MarketingConsentService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 20 — marketing consent and campaign administration.
 *
 * Consent is recorded here, separately from transactional notification
 * preferences. Campaign drafting and audience preview are available; sending is
 * refused by the backend until the owner approves the marketing policy, so no
 * live marketing message can be produced.
 */
class MarketingController extends Controller
{
    public function __construct(
        private readonly MarketingConsentService $consent,
        private readonly CampaignService $campaigns,
        private readonly CustomerManagementService $customers,
    ) {}

    // ------------------------------------------------------------- consent

    public function consentIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Customer::query()
            ->whereHas('marketingConsentEvents')
            ->with(['marketingConsentEvents' => fn ($events) => $events->orderByDesc('id')])
            ->orderByDesc('updated_at');

        if (filled($validated['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $validated['search']).'%';
            $query->where(fn ($where) => $where->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('phone', 'like', $term));
        }

        $page = $query->paginate(max(1, min((int) ($validated['per_page'] ?? 20), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (Customer $customer) => [
                'customer' => ['id' => $customer->id, 'name' => $customer->name, 'email' => $customer->email, 'phone' => $customer->phone],
                'channels' => $this->latestConsent($customer),
            ])->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'channels' => $this->consent->channels(),
            'transactional_preferences_are_separate' => true,
        ]);
    }

    public function recordConsent(Request $request, int $customerId): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['required', 'string', 'max:20'],
            'state' => ['required', 'string', 'in:granted,withdrawn'],
            'lawful_basis_note' => ['nullable', 'string', 'max:255'],
        ]);

        $customer = $this->customers->findOrFail($customerId);
        $this->consent->record($customer, $validated, 'staff', $request->user(), $request);

        return response()->json([
            'success' => true,
            'message' => 'Marketing consent recorded.',
            'data' => $this->consent->summary($customer),
        ]);
    }

    // ----------------------------------------------------------- campaigns

    public function campaigns(Request $request): JsonResponse
    {
        $page = MarketingCampaign::query()
            ->with('approver:id,name')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(max(1, min((int) $request->query('per_page', 20), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (MarketingCampaign $campaign) => $this->campaigns->present($campaign))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'sending' => [
                'enabled' => $this->campaigns->sendingEnabled(),
                'message' => $this->campaigns->sendingEnabled()
                    ? null
                    : 'Campaign sending is disabled until the owner approves the marketing consent and delivery policy. No message can be sent.',
            ],
            'channels' => $this->consent->channels(),
        ]);
    }

    public function storeCampaign(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'channel' => ['nullable', 'string', 'max:20'],
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:10000'],
        ]);

        $campaign = $this->campaigns->create($validated, $request->user(), $request);

        return response()->json(['success' => true, 'message' => 'Campaign drafted.', 'data' => $this->campaigns->present($campaign)], 201);
    }

    public function updateCampaign(Request $request, int $id): JsonResponse
    {
        $campaign = MarketingCampaign::query()->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'channel' => ['sometimes', 'string', 'max:20'],
            'subject' => ['sometimes', 'string', 'max:200'],
            'body' => ['sometimes', 'string', 'max:10000'],
        ]);

        try {
            $campaign = $this->campaigns->update($campaign, $validated, $request->user(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Campaign updated.', 'data' => $this->campaigns->present($campaign)]);
    }

    public function submitCampaign(Request $request, int $id): JsonResponse
    {
        $campaign = MarketingCampaign::query()->findOrFail($id);

        try {
            $campaign = $this->campaigns->submitForApproval($campaign, $request->user(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Campaign submitted for approval.', 'data' => $this->campaigns->present($campaign)]);
    }

    public function approveCampaign(Request $request, int $id): JsonResponse
    {
        $campaign = MarketingCampaign::query()->findOrFail($id);

        try {
            $campaign = $this->campaigns->approve($campaign, $request->user(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Campaign approved. Sending remains disabled.', 'data' => $this->campaigns->present($campaign)]);
    }

    public function sendCampaign(Request $request, int $id): JsonResponse
    {
        $campaign = MarketingCampaign::query()->findOrFail($id);

        try {
            $this->campaigns->send($campaign, $request->user());
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => false, 'message' => 'Campaign sending is not available.'], 409);
    }

    public function audience(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['nullable', 'string', 'max:20'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->campaigns->audiencePreview($validated['channel'] ?? 'email'),
        ]);
    }

    /** @return array<string, mixed> */
    private function latestConsent(Customer $customer): array
    {
        $latest = [];

        foreach ($customer->marketingConsentEvents->sortByDesc('id') as $event) {
            if (! array_key_exists($event->channel, $latest)) {
                $latest[$event->channel] = [
                    'state' => $event->state,
                    'source' => $event->source,
                    'recorded_at' => $event->recorded_at,
                ];
            }
        }

        return $latest;
    }
}
