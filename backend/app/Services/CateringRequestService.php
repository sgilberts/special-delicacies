<?php

namespace App\Services;

use App\Models\CateringRequest;
use App\Models\CateringRequestEvent;
use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\MenuItem;
use App\Models\Organisation;
use App\Models\RestaurantSetting;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 12 — catering request intake and staff review.
 *
 * The service owns reference generation, guest access tokens, server-side item
 * snapshotting, availability checks and the authorised request transitions.
 */
class CateringRequestService
{
    public const EVENT_TYPES = [
        'wedding', 'funeral', 'birthday', 'conference', 'corporate_function', 'church_programme',
        'private_event', 'family_gathering', 'bulk_order', 'other',
    ];

    public function __construct(
        private readonly OrganisationOrderService $organisationOrders,
        private readonly AuditService $audit,
    ) {}

    /** @return array<string, mixed> Shared intake validation for every audience. */
    public static function rules(): array
    {
        return [
            'request_type' => ['nullable', 'in:event,bulk'],
            'event_name' => ['required', 'string', 'min:2', 'max:150'],
            'event_type' => ['nullable', 'string', 'max:60'],
            'event_date' => ['required', 'date_format:Y-m-d'],
            'service_time' => ['nullable', 'date_format:H:i'],
            'guest_count' => ['required_if:request_type,event', 'nullable', 'integer', 'min:1', 'max:100000'],
            'venue_name' => ['nullable', 'string', 'max:150'],
            'venue_address' => ['required_if:fulfilment_method,delivery', 'nullable', 'string', 'max:500'],
            'area' => ['nullable', 'string', 'max:120'],
            'fulfilment_method' => ['required', 'in:delivery,collection'],
            'delivery_zone_id' => ['required_if:fulfilment_method,delivery', 'nullable', 'integer', 'exists:delivery_zones,id'],
            'contact_name' => ['required', 'string', 'min:2', 'max:120'],
            'contact_phone' => ['required', 'string', 'min:5', 'max:30', 'regex:/^[0-9+().\-\s]+$/'],
            'contact_email' => ['required', 'email', 'max:255'],
            'additional_info' => ['nullable', 'string', 'max:3000'],
            'special_instructions' => ['nullable', 'string', 'max:3000'],
            'organisation_id' => ['nullable', 'integer', 'exists:organisations,id'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
            'items' => ['required', 'array', 'min:1', 'max:80'],
            'items.*.menu_item_id' => ['required', 'integer', 'exists:menu_items,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'items.*.special_instructions' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Validation for the public quote enquiry: the customer describes the event
     * and asks for a proposal, so no menu items, delivery zone or fulfilment
     * method are required yet. Those are agreed with staff afterwards.
     *
     * @return array<string, mixed>
     */
    public static function enquiryRules(): array
    {
        return [
            'event_name' => ['nullable', 'string', 'min:2', 'max:150'],
            'event_type' => ['nullable', 'string', 'max:60'],
            'event_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'service_time' => ['nullable', 'date_format:H:i'],
            'guest_count' => ['required', 'integer', 'min:1', 'max:100000'],
            'venue_name' => ['nullable', 'string', 'max:150'],
            'venue_address' => ['nullable', 'string', 'max:500'],
            'area' => ['nullable', 'string', 'max:120'],
            'contact_name' => ['required', 'string', 'min:2', 'max:120'],
            'contact_phone' => ['required', 'string', 'min:5', 'max:30', 'regex:/^[0-9+().\-\s]+$/'],
            'contact_email' => ['required', 'email', 'max:255'],
            'additional_info' => ['nullable', 'string', 'max:3000'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ];
    }

    /**
     * Store a public quote enquiry as a catering request awaiting staff review.
     * It follows exactly the same record, reference and notification path as a
     * fully specified request, so staff find it in the existing catering queue.
     *
     * @return array{request: CateringRequest, access_token: ?string}
     */
    public function createEnquiry(array $data, ?Customer $customer, Request $request): array
    {
        $idempotencyKey = trim((string) ($data['idempotency_key'] ?? ''));
        if ($idempotencyKey !== '') {
            $existing = CateringRequest::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return ['request' => $existing->fresh(['items']), 'access_token' => null];
            }
        }

        $eventDate = \Illuminate\Support\Carbon::parse((string) $data['event_date'])->startOfDay();
        $leadDays = max(0, (int) RestaurantSetting::getValue('catering_min_lead_days', '0'));
        if ($eventDate->lt(today()->addDays($leadDays))) {
            throw new DomainException($leadDays > 0
                ? "Catering requests must be placed at least {$leadDays} day(s) before the event date."
                : 'Choose an event date on or after today.');
        }

        $venueAddress = trim((string) ($data['venue_address'] ?? ''));
        $eventType = trim((string) ($data['event_type'] ?? ''));
        $eventName = trim((string) ($data['event_name'] ?? ''));
        if ($eventName === '') {
            $eventName = $eventType !== '' ? $eventType : 'Catering enquiry';
        }

        return DB::transaction(function () use ($data, $customer, $request, $eventDate, $venueAddress, $eventType, $eventName, $idempotencyKey): array {
            $token = bin2hex(random_bytes(24));
            $catering = CateringRequest::create([
                'reference' => $this->uniqueReference(),
                'access_token_hash' => hash('sha256', $token),
                'request_type' => CateringRequest::TYPE_EVENT,
                'status' => CateringRequest::STATUS_RECEIVED,
                'customer_id' => $customer?->id,
                'submitted_by_customer_id' => $customer?->id,
                'event_name' => $eventName,
                'event_type' => $eventType !== '' ? $eventType : null,
                'event_date' => $eventDate->toDateString(),
                'service_time' => $data['service_time'] ?? null,
                'guest_count' => (int) $data['guest_count'],
                'venue_name' => $data['venue_name'] ?? null,
                'venue_address' => $venueAddress !== '' ? $venueAddress : null,
                // No fulfilment method has been agreed at enquiry stage; the
                // stored default matches the column default and is confirmed
                // with the customer during quotation.
                'fulfilment_method' => $venueAddress !== '' ? CateringRequest::FULFILMENT_DELIVERY : CateringRequest::FULFILMENT_COLLECTION,
                'contact_name' => trim((string) $data['contact_name']),
                'contact_phone' => trim((string) $data['contact_phone']),
                'contact_email' => mb_strtolower(trim((string) $data['contact_email'])),
                'additional_info' => $data['additional_info'] ?? null,
                'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                'submitted_at' => now(),
            ]);

            $this->recordEvent($catering, 'customer', $customer, 'submitted', null, $catering->status, $request, [
                'request_type' => $catering->request_type,
                'guest' => $customer === null,
                'quote_enquiry' => true,
            ]);

            return ['request' => $catering->fresh(['items']), 'access_token' => $token];
        });
    }

    /**
     * Create a guest, customer or organisation catering request.
     *
     * @return array{request: CateringRequest, access_token: ?string}
     */
    public function create(array $data, ?Customer $customer, Request $request): array
    {
        $idempotencyKey = trim((string) ($data['idempotency_key'] ?? ''));
        if ($idempotencyKey !== '') {
            $existing = CateringRequest::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return ['request' => $existing->fresh(['items']), 'access_token' => null];
            }
        }

        $organisation = null;
        if (! empty($data['organisation_id'])) {
            if (! $customer) {
                throw new DomainException('Sign in with your customer account to submit an organisation request.');
            }
            $organisation = $this->organisationOrders->resolveForOrder((int) $data['organisation_id'], $customer->id);
        }

        $fulfilment = (string) ($data['fulfilment_method'] ?? CateringRequest::FULFILMENT_DELIVERY);
        if (! in_array($fulfilment, [CateringRequest::FULFILMENT_DELIVERY, CateringRequest::FULFILMENT_COLLECTION], true)) {
            throw new DomainException('Choose delivery or collection.');
        }

        $eventDate = \Illuminate\Support\Carbon::parse((string) $data['event_date'])->startOfDay();
        $leadDays = max(0, (int) RestaurantSetting::getValue('catering_min_lead_days', '0'));
        if ($eventDate->lt(today()->addDays($leadDays))) {
            throw new DomainException($leadDays > 0
                ? "Catering requests must be placed at least {$leadDays} day(s) before the event date."
                : 'Choose an event date on or after today.');
        }

        $zone = null;
        if ($fulfilment === CateringRequest::FULFILMENT_DELIVERY) {
            if (empty($data['venue_address'])) {
                throw new DomainException('A delivery address is required for a delivered catering order.');
            }
            $zone = DeliveryZone::query()
                ->whereKey((int) ($data['delivery_zone_id'] ?? 0))
                ->where('is_active', true)
                ->first();
            if (! $zone) {
                throw new DomainException('Select an active delivery zone for a delivered catering order.');
            }
        }

        $items = $this->resolveItems($data['items'] ?? []);

        return DB::transaction(function () use ($data, $customer, $organisation, $request, $fulfilment, $eventDate, $items, $idempotencyKey, $zone): array {
            $token = bin2hex(random_bytes(24));
            $catering = CateringRequest::create([
                'reference' => $this->uniqueReference(),
                'access_token_hash' => hash('sha256', $token),
                'request_type' => ($data['request_type'] ?? CateringRequest::TYPE_EVENT) === CateringRequest::TYPE_BULK
                    ? CateringRequest::TYPE_BULK : CateringRequest::TYPE_EVENT,
                'status' => CateringRequest::STATUS_RECEIVED,
                'customer_id' => $customer?->id,
                'organisation_id' => $organisation?->id,
                'submitted_by_customer_id' => $customer?->id,
                'event_name' => trim((string) ($data['event_name'] ?? '')),
                'event_type' => $data['event_type'] ?? null,
                'event_date' => $eventDate->toDateString(),
                'service_time' => $data['service_time'] ?? null,
                'guest_count' => isset($data['guest_count']) ? (int) $data['guest_count'] : null,
                'venue_name' => $data['venue_name'] ?? null,
                'venue_address' => $data['venue_address'] ?? null,
                'area' => $data['area'] ?? null,
                'fulfilment_method' => $fulfilment,
                'delivery_zone_id' => $zone?->id,
                'contact_name' => trim((string) ($data['contact_name'] ?? $customer?->name ?? '')),
                'contact_phone' => trim((string) ($data['contact_phone'] ?? $customer?->phone ?? '')),
                'contact_email' => mb_strtolower(trim((string) ($data['contact_email'] ?? $customer?->email ?? ''))),
                'additional_info' => $data['additional_info'] ?? null,
                'special_instructions' => $data['special_instructions'] ?? null,
                'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                'submitted_at' => now(),
            ]);

            foreach ($items as $position => $item) {
                $catering->items()->create([
                    'menu_item_id' => $item['menu_item']->id,
                    'description' => $item['menu_item']->name,
                    'unit_price' => $item['menu_item']->price,
                    'quantity' => $item['quantity'],
                    'notes' => $item['notes'],
                    'special_instructions' => $item['special_instructions'],
                    'position' => $position,
                ]);
            }

            $this->recordEvent($catering, 'customer', $customer, 'submitted', null, $catering->status, $request, [
                'request_type' => $catering->request_type,
                'guest' => $customer === null,
                'organisation_id' => $organisation?->id,
            ]);

            return ['request' => $catering->fresh(['items']), 'access_token' => $token];
        });
    }

    /** Public secure lookup: reference + matching contact email. */
    public function lookup(string $reference, string $email): CateringRequest
    {
        $catering = CateringRequest::query()->with(['items', 'quotation.lines'])->where('reference', trim($reference))->first();
        if (! $catering || ! hash_equals(mb_strtolower($catering->contact_email), mb_strtolower(trim($email)))) {
            throw new DomainException('No catering request matches that reference and email address.');
        }

        return $catering;
    }

    /**
     * Claim a guest request by creating a customer account with the contact
     * email. Identity then follows the existing verification rules; financial
     * documents remain behind the fully-verified gate.
     *
     * @return array{customer: Customer, token: string}
     */
    public function claim(string $reference, array $data, Request $request): array
    {
        $catering = $this->lookup($reference, (string) $data['email']);
        if ($catering->customer_id !== null) {
            throw new DomainException('This request already belongs to a customer account. Sign in to view it.');
        }

        $email = mb_strtolower(trim((string) $data['email']));
        if (Customer::query()->where('email', $email)->exists()) {
            throw new DomainException('An account already exists for this email. Sign in to view your request.');
        }

        return DB::transaction(function () use ($catering, $data, $email, $request): array {
            $customer = Customer::create([
                'name' => trim((string) ($data['name'] ?? $catering->contact_name)),
                'email' => $email,
                'phone' => trim((string) $catering->contact_phone),
                'password' => (string) $data['password'],
                'is_active' => true,
            ]);

            $catering->forceFill([
                'customer_id' => $customer->id,
                'submitted_by_customer_id' => $catering->submitted_by_customer_id ?? $customer->id,
            ])->save();

            $this->recordEvent($catering, 'customer', $customer, 'claimed', $catering->status, $catering->status, $request);
            $token = app(ApiTokenSession::class)->issue($customer, 'customer-session', false)['token'];

            return ['customer' => $customer, 'token' => $token];
        });
    }

    /** Link a guest request to an existing registered customer (staff action). */
    public function linkCustomer(User $actor, CateringRequest $catering, string $email, Request $request): CateringRequest
    {
        if ($catering->customer_id !== null) {
            throw new DomainException('This request is already linked to a customer account.');
        }
        $customer = Customer::query()->where('email', mb_strtolower(trim($email)))->where('is_active', true)->first();
        if (! $customer) {
            throw new DomainException('No active customer account uses that email address.');
        }

        return DB::transaction(function () use ($actor, $catering, $customer, $request): CateringRequest {
            $catering->forceFill(['customer_id' => $customer->id, 'submitted_by_customer_id' => $customer->id])->save();
            $this->recordEvent($catering, 'staff', $actor, 'customer_linked', $catering->status, $catering->status, $request, [
                'customer_id' => $customer->id,
            ]);
            $this->audit->log($actor, 'catering.request.customer_linked', 'Linked catering request to a customer account', $catering, null, ['customer_id' => $customer->id], $request);

            return $catering->fresh(['items']);
        });
    }

    /**
     * Authorised staff request transition.
     *
     * @param  array<string, mixed>  $payload
     */
    public function transition(User $actor, CateringRequest $catering, string $action, array $payload, Request $request): CateringRequest
    {
        $action = str_replace('-', '_', $action);
        $map = [
            'review' => CateringRequest::STATUS_UNDER_REVIEW,
            'clarify' => CateringRequest::STATUS_AWAITING_CLARIFICATION,
            'start_quotation' => CateringRequest::STATUS_QUOTATION_PREPARATION,
            'decline' => CateringRequest::STATUS_DECLINED,
            'cancel' => CateringRequest::STATUS_CANCELLED,
        ];
        if (! isset($map[$action])) {
            throw new DomainException('Unsupported catering request action.');
        }
        $target = $map[$action];

        return DB::transaction(function () use ($actor, $catering, $action, $target, $payload, $request): CateringRequest {
            /** @var CateringRequest $locked */
            $locked = CateringRequest::query()->lockForUpdate()->findOrFail($catering->id);
            if (! $locked->canTransitionTo($target)) {
                throw new DomainException("This request cannot move from {$locked->status} to {$target}.");
            }

            $old = $locked->status;
            $attributes = ['status' => $target];

            if ($action === 'review') {
                $attributes['reviewed_at'] = now();
                $attributes['assigned_staff_id'] = $locked->assigned_staff_id ?? $actor->id;
            }
            if ($action === 'clarify') {
                $message = trim((string) ($payload['message'] ?? ''));
                if ($message === '') throw new DomainException('Enter the clarification you are requesting from the customer.');
                $attributes['clarification_message'] = $message;
            }
            if ($action === 'decline' || $action === 'cancel') {
                $reason = trim((string) ($payload['reason'] ?? ''));
                if (mb_strlen($reason) < 3) throw new DomainException('Record a reason for this decision.');
                if ($action === 'decline') {
                    $attributes['decline_reason'] = $reason;
                } else {
                    $attributes['cancelled_at'] = now();
                }
            }
            if ($action === 'start_quotation') {
                $attributes['reviewed_at'] = $locked->reviewed_at ?? now();
            }

            $locked->forceFill($attributes)->save();

            $this->recordEvent($locked, 'staff', $actor, $action, $old, $target, $request, array_filter([
                'message' => $payload['message'] ?? null,
                'reason' => $payload['reason'] ?? null,
            ]));
            $this->audit->log($actor, 'catering.request.'.$action, 'Catering request '.$action, $locked, ['status' => $old], ['status' => $target], $request);

            return $locked->fresh(['items']);
        });
    }

    /** Update internal planning fields that are never exposed to customers. */
    public function updateInternal(User $actor, CateringRequest $catering, array $payload, Request $request): CateringRequest
    {
        return DB::transaction(function () use ($actor, $catering, $payload, $request): CateringRequest {
            $locked = CateringRequest::query()->lockForUpdate()->findOrFail($catering->id);
            $changed = [];
            if (array_key_exists('internal_notes', $payload)) {
                $locked->internal_notes = $payload['internal_notes'];
                $changed[] = 'internal_notes';
            }
            if (array_key_exists('assigned_staff_id', $payload)) {
                $staffId = $payload['assigned_staff_id'];
                if ($staffId !== null && ! User::query()->whereKey($staffId)->where('is_active', true)->exists()) {
                    throw new DomainException('Select an active staff member.');
                }
                $locked->assigned_staff_id = $staffId;
                $changed[] = 'assigned_staff_id';
            }
            $locked->save();

            $this->recordEvent($locked, 'staff', $actor, 'internal_updated', $locked->status, $locked->status, $request, ['fields' => $changed]);
            $this->audit->log($actor, 'catering.request.internal_updated', 'Updated catering request internal planning', $locked, null, ['fields' => $changed], $request);

            return $locked->fresh(['items']);
        });
    }

    /** @return array<int, array{menu_item: MenuItem, quantity: string, notes: ?string, special_instructions: ?string}> */
    private function resolveItems(array $rows): array
    {
        if ($rows === []) {
            throw new DomainException('Select at least one menu item for this catering request.');
        }

        $ids = collect($rows)->pluck('menu_item_id')->filter()->unique()->values();
        $items = MenuItem::query()->whereIn('id', $ids)->get()->keyBy('id');

        $resolved = [];
        $unavailable = [];
        foreach (array_values($rows) as $row) {
            $menuItem = $items->get((int) ($row['menu_item_id'] ?? 0));
            if (! $menuItem) {
                throw new DomainException('One of the selected menu items no longer exists.');
            }
            if (! $menuItem->is_available) {
                $unavailable[] = $menuItem->name;
                continue;
            }
            $quantity = (string) ($row['quantity'] ?? '');
            if (! preg_match('/^\d{1,6}(\.\d{1,3})?$/', $quantity) || (float) $quantity <= 0) {
                throw new DomainException('Every selected item needs a quantity greater than zero.');
            }
            $resolved[] = [
                'menu_item' => $menuItem,
                'quantity' => number_format((float) $quantity, 3, '.', ''),
                'notes' => isset($row['notes']) ? trim((string) $row['notes']) : null,
                'special_instructions' => isset($row['special_instructions']) ? trim((string) $row['special_instructions']) : null,
            ];
        }

        if ($unavailable !== []) {
            throw new DomainException('These items are currently unavailable: '.implode(', ', array_unique($unavailable)).'.');
        }

        return $resolved;
    }

    private function uniqueReference(): string
    {
        do {
            $reference = 'CAT-'.now()->format('Ymd').'-'.strtoupper(Str::random(12));
        } while (CateringRequest::query()->where('reference', $reference)->exists());

        return $reference;
    }

    public function recordEvent(CateringRequest $catering, string $actorType, User|Customer|null $actor, string $action, ?string $from, ?string $to, ?Request $request, ?array $metadata = null): void
    {
        $event = CateringRequestEvent::create([
            'catering_request_id' => $catering->id,
            'actor_type' => $actorType,
            'user_id' => $actor instanceof User ? $actor->id : null,
            'customer_id' => $actor instanceof Customer ? $actor->id : null,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'metadata' => $metadata,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 500) : null,
        ]);

        // Phase 18: the recorded event is also the customer-visible milestone.
        app(LifecycleNotifier::class)->cateringEvent($catering, $action, $from, $to, $event->id);
    }
}
