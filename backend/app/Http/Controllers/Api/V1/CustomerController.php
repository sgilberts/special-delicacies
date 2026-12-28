<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ProfileRecordUpdated;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerAuditLog;
use App\Models\Order;
use App\Models\Organisation;
use App\Models\TwoFactorChallenge;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use App\Services\ApiTokenSession;
use App\Services\CompatiblePasswordHasher;
use App\Services\CustomerAccountBroadcaster;
use App\Services\GhanaPhoneNumber;
use App\Services\OrganisationOrderService;
use App\Services\PhoneOwnership;
use App\Services\Security\AccountSessionService;
use App\Services\Security\DeviceRecognitionService;
use App\Services\TwoFactor\TwoFactorService;
use Symfony\Component\HttpFoundation\Response;

class CustomerController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['required', 'string', 'min:5', 'max:30', 'regex:/^[0-9+().\-\s]+$/'],
            'email' => ['nullable', 'email', 'max:255', 'unique:customers,email'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);
        // Whether a taken number is *verified* is only said for an otherwise
        // valid registration, so this is no cheap lookup. Alongside other
        // mistakes a taken number is reported as any duplicate is.
        $validator->after(function ($validator) use ($request): void {
            $phone = $request->input('phone');
            if ($validator->errors()->isNotEmpty() && ! $validator->errors()->has('phone')
                && is_string($phone) && app(PhoneOwnership::class)->matching(Customer::class, $phone)->exists()) {
                $validator->errors()->add('phone', 'The phone has already been taken.');
            }
        });

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            [$customer, $issued] = app(PhoneOwnership::class)->claim(Customer::class, $validator->validated()['phone'], null, fn () => DB::transaction(function () use ($validator, $request) {
                $customer = Customer::create([
                    'name' => trim($validator->validated()['name']),
                    'phone' => trim($validator->validated()['phone']),
                    'email' => isset($validator->validated()['email']) ? mb_strtolower(trim($validator->validated()['email'])) : null,
                    'password' => $validator->validated()['password'],
                    'is_active' => true,
                ]);

                // Phase 20 (C1): `individual` is recorded explicitly, never implied.
                app(\App\Services\Crm\CustomerCategoryService::class)->assignIndividualOnCreation($customer);

                $this->audit($request, $customer, 'registered', ['name', 'phone', 'email']);
                return [$customer, app(ApiTokenSession::class)->issue($customer, 'customer-session', false)];
            }));
        } catch (QueryException) {
            return response()->json(['success' => false, 'message' => 'An account with those contact details already exists.'], 409);
        }

        // Staff notification centre: a registration is inbound CRM work. The
        // customer record itself is never altered by this notification.
        try {
            app(\App\Services\StaffNotificationService::class)->dispatch([
                'category' => \App\Models\StaffNotification::CATEGORY_CUSTOMER,
                'event' => 'customer.registered',
                'title' => 'New customer registered — '.$customer->name,
                'body' => 'A new customer account has been created.',
                'subject' => $customer,
                'reference' => $customer->name,
                'action_path' => '/admin/customers?customer='.$customer->id,
                'action_label' => 'View Customer',
                'customer_id' => $customer->id,
                'permission' => 'customers.view',
                'dedupe_key' => 'customer.'.$customer->id.'.registered',
            ]);
        } catch (\Throwable $exception) {
            report($exception);
        }

        $response = response()->json(['success' => true, 'message' => 'Customer account created.', 'data' => [
            'token' => $issued['token'],
            'customer' => $this->customerData($customer),
        ]], Response::HTTP_CREATED);

        try {
            $started = app(AccountSessionService::class)->start($customer, $request, $issued['access_token_id'], [
                'method' => 'registration',
                'minutes' => $issued['minutes'],
            ]);

            if ($started['issued']) {
                $response = app(DeviceRecognitionService::class)->attachCookie($response, $started['identifier'], $request);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }

        return $response;
    }

    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $email = mb_strtolower(trim((string) ($validator->validated()['email'] ?? '')));
        $phone = trim((string) ($validator->validated()['phone'] ?? ''));
        if ($email === '' && $phone === '') {
            return response()->json(['success' => false, 'message' => 'Enter your email address or telephone number.', 'errors' => ['email' => ['Enter your email address or telephone number.']]], 422);
        }

        // The email address and the telephone number resolve to the same
        // customer account; either identifier authenticates that account.
        $customer = $email !== ''
            ? Customer::where('email', $email)->first()
            : Customer::where('phone', $phone)->first();
        if (! $customer || ! app(CompatiblePasswordHasher::class)->checkAndRehash($customer, $validator->validated()['password'])) {
            $customer
                ? app(AccountSessionService::class)->recordFailure($customer, $request, 'invalid_password', $email !== '' ? $email : $phone)
                : app(AccountSessionService::class)->recordUnidentifiedFailure($request, $email !== '' ? $email : $phone, 'unknown_account');

            return response()->json(['success' => false, 'message' => 'Invalid credentials. Check your email or telephone number and password.'], 422);
        }
        if (! $customer->is_active) {
            app(AccountSessionService::class)->recordFailure($customer, $request, 'inactive_account', $email !== '' ? $email : $phone);

            return response()->json(['success' => false, 'message' => 'This customer account is deactivated.'], 403);
        }

        // Customers who enrolled in two-factor authentication must pass the
        // second factor (or present a trusted device that already did) before a
        // session token is issued. No account data is returned before then.
        $twoFactor = app(TwoFactorService::class);

        if ($twoFactor->isEnabled($customer) && $twoFactor->matchingTrustedDevice($customer, $request) === null) {
            $challenge = $twoFactor->createChallenge($customer, TwoFactorChallenge::PURPOSE_LOGIN, $request);

            return response()->json([
                'success' => true,
                'message' => 'Enter the current code from your authenticator app to finish signing in.',
                'data' => [
                    'two_factor_required' => true,
                    'methods' => ['authenticator', 'recovery_code'],
                    'challenge' => $challenge,
                ],
            ]);
        }

        if ($twoFactor->isEnabled($customer)) {
            $twoFactor->record($customer, 'two_factor_trusted_device_login', $request);
        }

        return $this->completeCustomerLogin($customer, $request);
    }

    /**
     * Issue the customer session once every required factor has passed. Shared
     * by the password step, the second-factor step and trusted-device sign-in.
     */
    public function completeCustomerLogin(Customer $customer, Request $request, array $extra = []): JsonResponse
    {
        // A blocked device is refused after the credentials have been verified.
        $blocked = app(AccountSessionService::class)->blockedDeviceResponse($customer, $request);
        if ($blocked !== null) {
            return $blocked;
        }

        $remember = $request->boolean('remember');
        $session = app(ApiTokenSession::class)->issue($customer, 'customer-session', $remember);
        $method = (string) ($extra['authentication_method'] ?? 'password');

        $response = response()->json(['success' => true, 'message' => 'Authenticated successfully.', 'data' => array_merge([
            'token' => $remember ? null : $session['token'],
            'customer' => $this->customerData($customer),
        ], $extra)]);

        $response = $remember
            ? app(ApiTokenSession::class)->attachRememberCookie($response, ApiTokenSession::CUSTOMER_COOKIE, $session['token'], $session['minutes'], $request)
            : app(ApiTokenSession::class)->clearRememberCookie($response, ApiTokenSession::CUSTOMER_COOKIE, $request);

        try {
            $started = app(AccountSessionService::class)->start($customer, $request, $session['access_token_id'], [
                'method' => $method,
                'remember' => $remember,
                'minutes' => $session['minutes'],
                'mfa_satisfied' => in_array($method, ['password_totp', 'password_recovery_code', 'passkey_totp', 'trusted_device'], true),
            ]);

            if ($started['issued']) {
                $response = app(DeviceRecognitionService::class)->attachCookie($response, $started['identifier'], $request);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }

        return $response;
    }

    public function profile(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->customerData($request->user())]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $validator = Validator::make($request->all(), [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'phone' => ['sometimes', 'required', 'string', 'min:5', 'max:30', 'regex:/^[0-9+().\-\s]+$/'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', 'unique:customers,email,'.$customer->id],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $values = $validator->validated();
        if (array_key_exists('email', $values) && mb_strtolower(trim((string) $values['email'])) !== mb_strtolower((string) $customer->email)) {
            $customer->email_verified_at = null;
        }
        $phoneChanged = array_key_exists('phone', $values)
            && ! GhanaPhoneNumber::sameNumber((string) $values['phone'], (string) $customer->phone);
        if ($phoneChanged) {
            $customer->phone_verified_at = null;
        }
        foreach (['name', 'phone', 'email'] as $field) {
            if (array_key_exists($field, $values)) {
                $customer->{$field} = $field === 'email' && $values[$field] !== null
                    ? mb_strtolower(trim($values[$field]))
                    : (is_string($values[$field]) ? trim($values[$field]) : $values[$field]);
            }
        }
        $save = fn () => DB::transaction(function () use ($request, $customer, $values): void {
            $customer->save();
            $this->audit($request, $customer, 'profile_updated', array_keys($values));
        });
        try {
            $phoneChanged
                ? app(PhoneOwnership::class)->claim(Customer::class, (string) $values['phone'], $customer->id, $save)
                : $save();
        } catch (QueryException) {
            return response()->json(['success' => false, 'message' => 'An account with those contact details already exists.'], 409);
        }

        app(CustomerAccountBroadcaster::class)->updated($customer, CustomerAccountBroadcaster::PROFILE, $customer->id);
        ProfileRecordUpdated::announce($customer);

        return response()->json(['success' => true, 'message' => 'Profile updated.', 'data' => $this->customerData($customer->refresh())]);
    }

    public function orders(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $query = Order::query()->with(['items', 'statusHistories', 'organisation:id,name,reference', 'productionJobs']);
        app(OrganisationOrderService::class)->applyCustomerVisibility($query, $customer);
        $orders = $query->latest()->paginate(min(max($request->integer('per_page', 15), 1), 50));

        return response()->json([
            'success' => true,
            'data' => $orders->getCollection()->map(fn (Order $order) => $this->orderRow($order)),
            'meta' => $this->orderMeta($orders),
        ]);
    }

    /**
     * Organisation order history. The route middleware enforces an active
     * membership plus the orders.view organisation permission.
     */
    public function organisationOrders(Request $request, Organisation $organisation): JsonResponse
    {
        $orders = Order::query()
            ->where('organisation_id', $organisation->id)
            ->with(['items', 'statusHistories', 'organisation:id,name,reference', 'productionJobs'])
            ->latest()
            ->paginate(min(max($request->integer('per_page', 15), 1), 50));

        return response()->json([
            'success' => true,
            'data' => $orders->getCollection()->map(fn (Order $order) => $this->orderRow($order)),
            'meta' => $this->orderMeta($orders),
        ]);
    }

    private function orderRow(Order $order): array
    {
        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'order_type' => $order->order_type,
            'ownership' => $order->organisation_id ? 'organisation' : 'personal',
            'organisation' => $order->organisation ? [
                'id' => $order->organisation->id,
                'name' => $order->organisation->name,
                'reference' => $order->organisation->reference,
            ] : null,
            'commercial_document_id' => $order->commercial_document_id,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'subtotal' => $order->subtotal,
            'delivery_fee' => $order->delivery_fee,
            'total' => $order->total,
            'delivery_address' => $order->delivery_address,
            'created_at' => $order->created_at,
            'items' => $order->items->map(fn ($item) => [
                'item_name' => $item->item_name,
                'unit_price' => $item->unit_price,
                'quantity' => $item->quantity,
                'line_total' => $item->line_total,
                'special_instructions' => $item->special_instructions,
            ]),
            'status_history' => $order->statusHistories->map(fn ($history) => [
                'status' => $history->new_status,
                'created_at' => $history->created_at,
            ]),
            // Phase 17: coarse operational milestones only.
            'production_progress' => $order->productionJobs->map(fn (\App\Models\ProductionJob $job) => [
                'milestone' => \App\Events\ProductionProgressUpdated::milestone($job->status),
                'fulfilment_method' => $job->fulfilment_method,
                'fulfilment_date' => $job->fulfilment_date?->toDateString(),
            ])->values(),
        ];
    }

    private function orderMeta($orders): array
    {
        return [
            'current_page' => $orders->currentPage(),
            'last_page' => $orders->lastPage(),
            'per_page' => $orders->perPage(),
            'total' => $orders->total(),
        ];
    }

    /**
     * Change the signed-in customer's password. The current password is checked
     * server-side, the existing customer policy (minimum 10, confirmed) applies,
     * and every previously issued token is revoked before a replacement session
     * is returned. Staff accounts use their own separate endpoint and policy.
     */
    public function changePassword(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();

        $validator = Validator::make($request->all(), [
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }
        $values = $validator->validated();
        if (! app(CompatiblePasswordHasher::class)->checkAndRehash($customer, $values['current_password'])) {
            return response()->json([
                'success' => false,
                'message' => 'The current password is incorrect.',
                'errors' => ['current_password' => ['The current password is incorrect.']],
            ], 422);
        }

        DB::transaction(function () use ($customer, $request, $values): void {
            $customer->forceFill(['password' => Hash::make($values['password'])])->save();
            // Any token issued before the password change is no longer trusted,
            // and remembered browsers must re-verify the second factor.
            $customer->tokens()->delete();
            // The tokens are gone, so the tracked sessions end with them.
            \App\Models\AccountLoginSession::query()
                ->where('authenticatable_type', $customer->getMorphClass())
                ->where('authenticatable_id', $customer->id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoke_reason' => 'password_changed']);
            app(TwoFactorService::class)->revokeAllDevices($customer);
            $this->audit($request, $customer, 'password_changed', ['password']);
        });

        $session = app(ApiTokenSession::class)->issue($customer->fresh(), 'customer-session', false);
        $response = response()->json([
            'success' => true,
            'message' => 'Password changed. Other sessions have been signed out.',
            'data' => [
                'token' => $session['token'],
                'customer' => $this->customerData($customer->fresh()),
            ],
        ]);

        try {
            app(AccountSessionService::class)->start($customer->fresh(), $request, $session['access_token_id'], [
                'method' => 'password',
                'minutes' => $session['minutes'],
            ]);
        } catch (\Throwable $exception) {
            report($exception);
        }

        return app(ApiTokenSession::class)->clearRememberCookie($response, ApiTokenSession::CUSTOMER_COOKIE, $request);
    }

    /** Upload or replace the customer's profile image on the public disk. */
    public function uploadAvatar(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $validator = Validator::make($request->all(), [
            'avatar' => [
                'required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120',
                'dimensions:min_width=64,min_height=64,max_width=4096,max_height=4096',
            ],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $old = $customer->profile_photo_path;
        $path = $request->file('avatar')->store('customer-avatars', 'public');
        $customer->forceFill(['profile_photo_path' => $path])->save();
        if ($old) {
            Storage::disk('public')->delete($old);
        }
        $this->audit($request, $customer, 'avatar_updated', ['profile_photo_path']);
        app(CustomerAccountBroadcaster::class)->updated($customer, CustomerAccountBroadcaster::PROFILE, $customer->id);

        return response()->json(['success' => true, 'message' => 'Profile image updated.', 'data' => $this->customerData($customer->fresh())]);
    }

    public function removeAvatar(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        if ($customer->profile_photo_path) {
            Storage::disk('public')->delete($customer->profile_photo_path);
            $customer->forceFill(['profile_photo_path' => null])->save();
            $this->audit($request, $customer, 'avatar_removed', ['profile_photo_path']);
            app(CustomerAccountBroadcaster::class)->updated($customer, CustomerAccountBroadcaster::PROFILE, $customer->id);
        }

        return response()->json(['success' => true, 'message' => 'Profile image removed.', 'data' => $this->customerData($customer->fresh())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $customer = $request->user();
        $tokenId = app(AccountSessionService::class)->currentTokenId($request);
        $session = $tokenId !== null
            ? \App\Models\AccountLoginSession::query()->where('personal_access_token_id', $tokenId)->first()
            : null;

        if ($session !== null) {
            app(AccountSessionService::class)->revoke($session, $customer, null, 'signed_out_by_account', $request, false);
        } elseif ($customer->currentAccessToken() instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $customer->currentAccessToken()->delete();
        }

        return app(ApiTokenSession::class)->clearRememberCookie(response()->json(['success' => true, 'message' => 'Logged out successfully.']), ApiTokenSession::CUSTOMER_COOKIE, $request);
    }

    public function customerData(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'email' => $customer->email,
            'phone' => $customer->phone,
            'email_verified_at' => $customer->email_verified_at,
            'phone_verified_at' => $customer->phone_verified_at,
            'profile_photo_url' => $customer->profilePhotoUrl(),
            'is_active' => $customer->is_active,
            'two_factor_enabled' => $customer->hasEnabledTwoFactor(),
            'created_at' => $customer->created_at,
            'updated_at' => $customer->updated_at,
        ];
    }

    private function audit(Request $request, Customer $customer, string $action, array $changedFields): void
    {
        CustomerAuditLog::create([
            'customer_id' => $customer->id,
            'action' => $action,
            'entity_type' => Customer::class,
            'entity_id' => (string) $customer->id,
            'changed_fields' => array_values($changedFields),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);
    }
}
