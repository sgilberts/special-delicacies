<?php

namespace App\Services;

use App\Models\CateringClarificationMessage;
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
use Illuminate\Validation\ValidationException;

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
            // A public enquiry may not name the event or pick menu items yet:
            // staff prepare the quotation from the event type and notes. Items
            // remain validated whenever they are supplied.
            'event_name' => ['nullable', 'string', 'min:2', 'max:150'],
            'event_type' => ['nullable', 'string', 'max:60'],
            'event_date' => ['required', 'date_format:Y-m-d'],
            'service_time' => ['nullable', 'date_format:H:i'],
            'guest_count' => ['required_if:request_type,event', 'nullable', 'integer', 'min:1', 'max:100000'],
            'venue_name' => ['nullable', 'string', 'max:150'],
            'venue_address' => ['required_if:fulfilment_method,delivery', 'nullable', 'string', 'max:500'],
            'area' => ['nullable', 'string', 'max:120'],
            'fulfilment_method' => ['nullable', 'in:delivery,collection'],
            'delivery_zone_id' => ['required_if:fulfilment_method,delivery', 'nullable', 'integer', 'exists:delivery_zones,id'],
            'contact_name' => ['required', 'string', 'min:2', 'max:120'],
            'contact_phone' => ['required', 'string', 'min:5', 'max:30', 'regex:/^[0-9+().\-\s]+$/'],
            'contact_email' => ['required', 'email', 'max:255'],
            'additional_info' => ['nullable', 'string', 'max:3000'],
            'special_instructions' => ['nullable', 'string', 'max:3000'],
            'organisation_id' => ['nullable', 'integer', 'exists:organisations,id'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
            'items' => ['nullable', 'array', 'max:80'],
            'items.*.menu_item_id' => ['required', 'integer', 'exists:menu_items,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'items.*.special_instructions' => ['nullable', 'string', 'max:500'],
        ];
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

        // A quotation enquiry without a stated fulfilment preference is treated
        // as a collection enquiry; no delivery address or zone is invented.
        $fulfilment = (string) ($data['fulfilment_method'] ?? CateringRequest::FULFILMENT_COLLECTION);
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
                'event_name' => trim((string) ($data['event_name'] ?? '')) !== ''
                    ? trim((string) $data['event_name'])
                    : (trim((string) ($data['event_type'] ?? '')) !== ''
                        ? trim((string) $data['event_type']).' enquiry'
                        : 'Catering enquiry'),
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

            $this->broadcastToCustomer($catering);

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
     * Public secure lookup for the tracking link a guest receives by e-mail:
     * reference + the phone number the enquiry was submitted with.
     *
     * The number is normalised through the existing Ghanaian phone rules and
     * compared with the stored contact number, so a reformatted number still
     * matches its own enquiry while another customer's number never does. The
     * failure message is deliberately identical for an unknown reference and a
     * mismatched number.
     */
    public function lookupByPhone(string $reference, string $phone): CateringRequest
    {
        $catering = CateringRequest::query()->with(['items', 'quotation.lines'])->where('reference', trim($reference))->first();
        $stored = trim((string) $catering?->contact_phone);
        $mismatch = new DomainException('No catering request matches that reference and phone number.');

        if (! $catering || $stored === '') {
            throw $mismatch;
        }

        try {
            $normalized = GhanaPhoneNumber::normalize($phone);
        } catch (ValidationException) {
            throw $mismatch;
        }

        if (! GhanaPhoneNumber::sameNumber($stored, $normalized)) {
            throw $mismatch;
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

        // The guest's number must be free, exactly as at ordinary registration.
        return app(PhoneOwnership::class)->claim(Customer::class, trim((string) $catering->contact_phone), null, fn () => DB::transaction(function () use ($catering, $data, $email, $request): array {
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
            $issued = app(ApiTokenSession::class)->issue($customer, 'customer-session', false);

            // A claimed catering request creates a customer session, so it is
            // recorded as a sign-in like any other. Recording is best effort and
            // never blocks the claim.
            try {
                app(\App\Services\Security\AccountSessionService::class)->start($customer, $request, $issued['access_token_id'], [
                    'method' => 'registration',
                    'minutes' => $issued['minutes'],
                ]);
            } catch (\Throwable $exception) {
                report($exception);
            }

            return ['customer' => $customer, 'token' => $issued['token']];
        }));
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

            // A clarification request opens the conversation the customer can
            // answer, so the question itself is the first message in the thread.
            if ($action === 'clarify') {
                $locked->clarifications()->create([
                    'author_type' => CateringClarificationMessage::AUTHOR_STAFF,
                    'author_id' => $actor->id,
                    'author_name' => $actor->name,
                    'body' => $attributes['clarification_message'],
                ]);
            }

            $this->broadcastToCustomer($locked);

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
        // Enquiries are quoted by staff; a menu selection is optional until a
        // quotation is prepared, so an empty list is a valid enquiry.
        if ($rows === []) {
            return [];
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

    /**
     * Tell the signed-in customer's open views that this request changed, so the
     * catering list and detail pages refresh without a page reload.
     */
    private function broadcastToCustomer(CateringRequest $catering): void
    {
        if ($catering->customer_id === null) {
            return;
        }

        app(CustomerAccountBroadcaster::class)->updated(
            (int) $catering->customer_id,
            CustomerAccountBroadcaster::CATERING,
            (int) $catering->id,
        );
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
