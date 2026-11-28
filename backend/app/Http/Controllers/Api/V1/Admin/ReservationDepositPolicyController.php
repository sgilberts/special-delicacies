<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\ReservationDepositPolicy;
use App\Services\ReservationDepositPolicyService;
use App\Services\ReservationDepositPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stage 5.5 — deposit policy administration.
 *
 * Server-side authorisation is the route middleware; the controller only shapes
 * the request and delegates every rule to ReservationDepositPolicyService, which
 * validates, freezes activated policies and audits every write.
 *
 * No role is granted `reservations.deposits.policy.manage` in this stage, so no
 * deposit policy can be created or activated until the owner approves the
 * policy and the role mapping (D-5E to D-5J).
 */
class ReservationDepositPolicyController extends Controller
{
    private const FIELDS = [
        'name',
        'description',
        'basis',
        'percentage_basis_points',
        'fixed_amount_minor',
        'minimum_amount_minor',
        'maximum_amount_minor',
        'currency',
        'category',
        'venue_id',
        'effective_from',
        'effective_to',
    ];

    public function __construct(
        protected ReservationDepositPolicyService $policies
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(ReservationDepositPolicy::STATUSES)],
        ]);

        $query = ReservationDepositPolicy::query()->orderByDesc('id');

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        return response()->json([
            'success' => true,
            'data' => $query->get()
                ->map(fn (ReservationDepositPolicy $policy): ?array => ReservationDepositPresenter::policy($policy))
                ->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $policy = $this->policies->create($request->user(), $request->only(self::FIELDS));

        return $this->respond($policy, 'Deposit policy created as a draft.', Response::HTTP_CREATED);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $policy = $this->policies->update(
            $request->user(),
            ReservationDepositPolicy::query()->findOrFail($id),
            $request->only(self::FIELDS)
        );

        return $this->respond($policy, 'Deposit policy updated.');
    }

    public function activate(Request $request, int $id): JsonResponse
    {
        $policy = $this->policies->activate(
            $request->user(),
            ReservationDepositPolicy::query()->findOrFail($id)
        );

        return $this->respond($policy, 'Deposit policy activated.');
    }

    public function deactivate(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $policy = $this->policies->deactivate(
            $request->user(),
            ReservationDepositPolicy::query()->findOrFail($id),
            $validated['reason'] ?? null
        );

        return $this->respond($policy, 'Deposit policy deactivated.');
    }

    private function respond(ReservationDepositPolicy $policy, string $message, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => ReservationDepositPresenter::policy($policy),
        ], $status);
    }
}
