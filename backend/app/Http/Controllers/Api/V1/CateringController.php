<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CateringRequest;
use App\Models\Customer;
use App\Models\RestaurantSetting;
use App\Services\CateringPresenter;
use App\Services\CateringRequestService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Phase 12 — public catering enquiry intake and secure guest follow-up.
 */
class CateringController extends Controller
{
    public function __construct(
        private readonly CateringRequestService $requests,
        private readonly CateringPresenter $presenter,
    ) {}

    public function options(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'event_types' => CateringRequestService::EVENT_TYPES,
            'min_lead_days' => max(0, (int) RestaurantSetting::getValue('catering_min_lead_days', '0')),
            'request_types' => [CateringRequest::TYPE_EVENT, CateringRequest::TYPE_BULK],
            'fulfilment_methods' => [CateringRequest::FULFILMENT_DELIVERY, CateringRequest::FULFILMENT_COLLECTION],
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), CateringRequestService::rules());
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $customer = Auth::guard('sanctum')->user();
        $customer = $customer instanceof Customer && $customer->is_active ? $customer : null;

        try {
            $result = $this->requests->create($validator->validated(), $customer, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Catering request received.', 'data' => [
            'reference' => $result['request']->reference,
            'access_token' => $result['access_token'],
            'status' => $result['request']->status,
            'event_date' => $result['request']->event_date?->toDateString(),
            'signed_in' => $customer !== null,
        ]], 201);
    }

    /**
     * Public quote enquiry (no menu selection yet). Returns the enquiry
     * reference so the customer can track it immediately.
     */
    public function enquiry(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), CateringRequestService::enquiryRules());
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $customer = Auth::guard('sanctum')->user();
        $customer = $customer instanceof Customer && $customer->is_active ? $customer : null;

        try {
            $result = $this->requests->createEnquiry($validator->validated(), $customer, $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Catering enquiry received.', 'data' => [
            'reference' => $result['request']->reference,
            'access_token' => $result['access_token'],
            'status' => $result['request']->status,
            'event_date' => $result['request']->event_date?->toDateString(),
            'signed_in' => $customer !== null,
        ]], 201);
    }

    public function lookup(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reference' => ['required', 'string', 'max:40'],
            'email' => ['required', 'email', 'max:255'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $catering = $this->requests->lookup($validator->validated()['reference'], $validator->validated()['email']);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 404);
        }

        return response()->json(['success' => true, 'data' => $this->presenter->present($catering, 'public')]);
    }

    public function claim(Request $request, string $reference): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'min:2', 'max:120'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $result = $this->requests->claim($reference, $validator->validated(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => true, 'message' => 'Account created and request linked.', 'data' => [
            'token' => $result['token'],
            'customer' => ['name' => $result['customer']->name, 'email' => $result['customer']->email, 'phone' => $result['customer']->phone],
            'reference' => $reference,
        ]], 201);
    }

}
