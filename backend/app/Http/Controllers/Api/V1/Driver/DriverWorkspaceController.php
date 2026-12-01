<?php

namespace App\Http\Controllers\Api\V1\Driver;

use App\Http\Controllers\Api\V1\Concerns\DeliveryResponses;
use App\Http\Controllers\Controller;
use App\Models\DeliveryException;
use App\Models\DeliveryProof;
use App\Models\ProductionJob;
use App\Services\Delivery\DriverDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 24 (P24.5, P24.7) — the authenticated driver delivery workspace.
 *
 * The signed-in staff member's own deliveries only; ownership is enforced on
 * every action, not just in the list query.
 */
class DriverWorkspaceController extends Controller
{
    use DeliveryResponses;

    public function __construct(private readonly DriverDeliveryService $deliveries) {}

    public function board(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->deliveries->board($request->user()),
            'labels' => [
                'dispatch' => ProductionJob::DISPATCH_LABELS,
                'exceptions' => DeliveryException::CATEGORY_LABELS,
                'proof_methods' => DeliveryProof::METHOD_LABELS,
            ],
        ]);
    }

    public function show(Request $request, ProductionJob $job): JsonResponse
    {
        return $this->attempt(fn () => $this->deliveries->present($job, $request->user()));
    }

    public function accept(Request $request, ProductionJob $job): JsonResponse
    {
        return $this->attempt(fn () => $this->deliveries->present(
            $this->deliveries->accept($request->user(), $job), $request->user()
        ));
    }

    public function arrive(Request $request, ProductionJob $job): JsonResponse
    {
        return $this->attempt(fn () => $this->deliveries->present(
            $this->deliveries->arrive($request->user(), $job), $request->user()
        ));
    }

    public function collect(Request $request, ProductionJob $job): JsonResponse
    {
        return $this->attempt(fn () => $this->deliveries->present(
            $this->deliveries->collect($request->user(), $job), $request->user()
        ));
    }

    public function start(Request $request, ProductionJob $job): JsonResponse
    {
        return $this->attempt(fn () => $this->deliveries->present(
            $this->deliveries->start($request->user(), $job), $request->user()
        ));
    }

    public function progress(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), ['note' => ['required', 'string', 'min:3', 'max:500']]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(fn () => $this->deliveries->present(
            $this->deliveries->progress($request->user(), $job, $validator->validated()['note']), $request->user()
        ));
    }

    public function complete(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'recipient_name' => ['required', 'string', 'min:2', 'max:120'],
            'method' => ['nullable', 'string', 'in:'.implode(',', DeliveryProof::METHODS)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(fn () => $this->deliveries->present(
            $this->deliveries->complete($request->user(), $job, $validator->validated()), $request->user()
        ));
    }

    public function exception(Request $request, ProductionJob $job): JsonResponse
    {
        $validator = validator($request->all(), [
            'category' => ['required', 'string', 'in:'.implode(',', DeliveryException::CATEGORIES)],
            'description' => ['required', 'string', 'min:5', 'max:1000'],
            'fail' => ['nullable', 'boolean'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        return $this->attempt(fn () => $this->deliveries->present(
            $this->deliveries->reportException($request->user(), $job, $validator->validated()), $request->user()
        ));
    }
}
