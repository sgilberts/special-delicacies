<?php

namespace App\Services\Marketing;

use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\User;
use App\Services\AuditService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Marketing campaigns (decisions M1–M6 — unresolved; the restrictive defaults
 * apply).
 *
 * Drafting and audience preview are available so the foundation exists. Sending
 * is refused by the backend while `marketing.campaigns.sending_enabled` is false,
 * which means no live marketing message can be produced during implementation or
 * testing — a hidden button would not be enough.
 *
 * The audience is resolved at send time from recorded consent, never at draft
 * time, and consent is re-checked per recipient. Reporting vocabulary is limited
 * to queued / sent / failed / skipped: nothing here can claim "delivered" or
 * "opened".
 */
class CampaignService
{
    public function __construct(
        private readonly MarketingConsentService $consent,
        private readonly AuditService $audit,
    ) {}

    public function sendingEnabled(): bool
    {
        return (bool) config('marketing.campaigns.sending_enabled', false);
    }

    /** @return array{count: int, sample: list<array<string, mixed>>, channel: string} */
    public function audiencePreview(string $channel, int $limit = 5): array
    {
        if (! in_array($channel, $this->consent->channels(), true)) {
            throw ValidationException::withMessages(['channel' => ['That marketing channel is not available.']]);
        }

        $query = $this->consent->consentedQuery($channel);

        return [
            'channel' => $channel,
            'count' => (clone $query)->count(),
            'sample' => (clone $query)->orderBy('name')->limit(max(1, min($limit, 20)))->get()
                ->map(fn ($customer) => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'email' => $this->mask((string) $customer->email),
                ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input, User $actor, Request $request): MarketingCampaign
    {
        $values = $this->validated($input);

        return DB::transaction(function () use ($values, $actor, $request): MarketingCampaign {
            $campaign = MarketingCampaign::create($values + [
                'status' => MarketingCampaign::STATUS_DRAFT,
                'created_by' => $actor->id,
            ]);

            $this->audit->log($actor, 'marketing.campaign.created', 'Drafted marketing campaign '.$campaign->name.'.', $campaign, null, ['name' => $campaign->name, 'channel' => $campaign->channel], $request);

            return $campaign;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(MarketingCampaign $campaign, array $input, User $actor, Request $request): MarketingCampaign
    {
        if (! in_array($campaign->status, [MarketingCampaign::STATUS_DRAFT, MarketingCampaign::STATUS_AWAITING_APPROVAL], true)) {
            throw new DomainException('Only a draft or a campaign awaiting approval can be edited.');
        }

        $values = $this->validated($input, $campaign);

        return DB::transaction(function () use ($campaign, $values, $actor, $request): MarketingCampaign {
            $campaign->fill($values)->save();
            $this->audit->log($actor, 'marketing.campaign.updated', 'Updated marketing campaign '.$campaign->name.'.', $campaign, null, $values, $request);

            return $campaign->refresh();
        });
    }

    /**
     * Approve a campaign. Drafting and sending remain separate authorities
     * (M3): the approver must not be the person who drafted it.
     */
    public function approve(MarketingCampaign $campaign, User $actor, Request $request): MarketingCampaign
    {
        if ($campaign->status === MarketingCampaign::STATUS_APPROVED) {
            return $campaign;
        }

        if ($campaign->status !== MarketingCampaign::STATUS_AWAITING_APPROVAL) {
            throw new DomainException('Only a campaign awaiting approval can be approved.');
        }

        if (config('marketing.campaigns.require_independent_sender', true) && (int) $campaign->created_by === (int) $actor->id) {
            throw new DomainException('A different staff member must approve this campaign.');
        }

        return DB::transaction(function () use ($campaign, $actor, $request): MarketingCampaign {
            $campaign->forceFill([
                'status' => MarketingCampaign::STATUS_APPROVED,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'estimated_recipients' => $this->consent->consentedQuery($campaign->channel)->count(),
            ])->save();

            $this->audit->log($actor, 'marketing.campaign.approved', 'Approved marketing campaign '.$campaign->name.'.', $campaign, null, ['status' => MarketingCampaign::STATUS_APPROVED], $request);

            return $campaign->refresh();
        });
    }

    public function submitForApproval(MarketingCampaign $campaign, User $actor, Request $request): MarketingCampaign
    {
        if ($campaign->status !== MarketingCampaign::STATUS_DRAFT) {
            throw new DomainException('Only a draft campaign can be submitted for approval.');
        }

        $campaign->forceFill(['status' => MarketingCampaign::STATUS_AWAITING_APPROVAL])->save();
        $this->audit->log($actor, 'marketing.campaign.submitted', 'Submitted marketing campaign '.$campaign->name.' for approval.', $campaign);

        return $campaign->refresh();
    }

    /**
     * Send a campaign. Refused while the owner-approved marketing policy is
     * outstanding, whatever the caller sends.
     */
    public function send(MarketingCampaign $campaign, User $actor): never
    {
        if (! $this->sendingEnabled()) {
            throw new DomainException('Marketing campaign sending is disabled until the owner approves the marketing consent and delivery policy. No message has been sent.');
        }

        if ($campaign->status !== MarketingCampaign::STATUS_APPROVED) {
            throw new DomainException('Only an approved campaign can be sent.');
        }

        if (config('marketing.campaigns.require_independent_sender', true) && (int) $campaign->created_by === (int) $actor->id) {
            throw new DomainException('A different staff member must send this campaign.');
        }

        throw new DomainException('Marketing campaign delivery has not been implemented. No message has been sent.');
    }

    /** @return array<string, mixed> */
    public function present(MarketingCampaign $campaign): array
    {
        return [
            'id' => $campaign->id,
            'name' => $campaign->name,
            'description' => $campaign->description,
            'channel' => $campaign->channel,
            'audience_type' => $campaign->audience_type,
            'subject' => $campaign->subject,
            'body' => $campaign->body,
            'status' => $campaign->status,
            'estimated_recipients' => $campaign->estimated_recipients,
            'approved_at' => $campaign->approved_at,
            'approved_by' => $campaign->approver?->name,
            'created_at' => $campaign->created_at,
            'recipients' => $campaign->recipients()
                ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(array $input, ?MarketingCampaign $existing = null): array
    {
        $channel = (string) ($input['channel'] ?? $existing?->channel ?? 'email');
        if (! in_array($channel, $this->consent->channels(), true)) {
            throw ValidationException::withMessages(['channel' => ['That marketing channel is not available.']]);
        }

        $subject = trim((string) ($input['subject'] ?? $existing?->subject ?? ''));
        $body = trim((string) ($input['body'] ?? $existing?->body ?? ''));

        if ($subject === '') {
            throw ValidationException::withMessages(['subject' => ['A campaign subject is required.']]);
        }
        if ($body === '') {
            throw ValidationException::withMessages(['body' => ['A campaign message is required.']]);
        }

        return [
            'name' => trim((string) ($input['name'] ?? $existing?->name ?? $subject)),
            'description' => isset($input['description']) ? substr(trim((string) $input['description']), 0, 255) : $existing?->description,
            'channel' => $channel,
            'audience_type' => 'all_consented',
            'subject' => substr($subject, 0, 200),
            'body' => $body,
        ];
    }

    private function mask(string $email): string
    {
        if (! str_contains($email, '@')) {
            return '***';
        }

        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 2).'***@'.$domain;
    }
}
