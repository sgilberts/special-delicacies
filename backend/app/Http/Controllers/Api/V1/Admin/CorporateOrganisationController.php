<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 13 — staff management of the corporate order-approval policy.
 *
 * `organisations.requires_order_approval` defaults to false. Only staff holding
 * `corporate_orders.manage` may change it, and every change records the staff
 * member and the time so the policy has a visible audit trail.
 */
class CorporateOrganisationController extends Controller
{
    public function __construct(private readonly AuditService $audit) {}

    public function index(Request $request): JsonResponse
    {
        $query = Organisation::query()->with('approvalPolicyUpdatedBy:id,name');

        if ($request->filled('search')) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $request->query('search')).'%';
            $query->where(fn ($search) => $search->where('name', 'like', $term)->orWhere('reference', 'like', $term));
        }

        $rows = $query->orderBy('name')->paginate(max(1, min((int) $request->query('per_page', 50), 100)));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (Organisation $organisation) => $this->data($organisation))->values(),
            'meta' => [
                'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(), 'total' => $rows->total(),
            ],
        ]);
    }

    /**
     * Read-only organisation detail for staff.
     *
     * This is the destination behind the "View Organisation" action on an
     * organisation notification. It returns only the organisation's own
     * profile fields, aggregate membership counts, and — only for a staff
     * member who may already read customer records — the individual members.
     * It never exposes financial, order-value or customer-contact data.
     */
    public function show(Request $request, Organisation $organisation): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $organisation->loadMissing('owner:id,name');
        $organisation->loadCount([
            'memberships',
            'memberships as active_memberships_count' => fn ($query) => $query->where('status', OrganisationMembership::STATUS_ACTIVE),
            'corporateMealOrders',
        ]);

        $canReadMembers = $user->hasPermission('customers.view');
        $roleCounts = $organisation->memberships()
            ->selectRaw('role, count(*) as total')
            ->groupBy('role')
            ->pluck('total', 'role')
            ->all();

        $data = [
            'id' => $organisation->id,
            'reference' => $organisation->reference,
            'name' => $organisation->name,
            'type' => $organisation->type,
            'status' => $organisation->status,
            'description' => $organisation->description,
            'business_email' => $organisation->business_email,
            'business_phone' => $organisation->business_phone,
            'address' => $organisation->address,
            'requires_order_approval' => (bool) $organisation->requires_order_approval,
            'approval_policy_updated_at' => $organisation->approval_policy_updated_at?->toIso8601String(),
            'approval_policy_updated_by' => $organisation->approvalPolicyUpdatedBy?->name,
            'owner_name' => $organisation->owner?->name,
            'created_at' => $organisation->created_at?->toIso8601String(),
            'counts' => [
                'memberships' => (int) $organisation->memberships_count,
                'active_memberships' => (int) $organisation->active_memberships_count,
                'corporate_meal_orders' => (int) $organisation->corporate_meal_orders_count,
            ],
            'membership_roles' => array_map('intval', $roleCounts),
            'members' => [],
        ];

        if ($canReadMembers) {
            $data['members'] = $organisation->memberships()
                ->with('customer:id,name,email,phone')
                ->orderBy('role')
                ->orderBy('id')
                ->get()
                ->map(fn (OrganisationMembership $membership) => [
                    'id' => $membership->id,
                    'name' => $membership->customer?->name,
                    'email' => $membership->customer?->email,
                    'phone' => $membership->customer?->phone,
                    'role' => $membership->role,
                    'status' => $membership->status,
                    // `joined_at` is not cast on the model, so it may arrive as a
                    // stored string; parse either form before formatting it.
                    'joined_at' => $membership->joined_at === null
                        ? null
                        : Carbon::parse($membership->joined_at)->toIso8601String(),
                ])->values()->all();
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function updateApprovalPolicy(Request $request, Organisation $organisation): JsonResponse
    {
        $validated = $request->validate([
            'requires_order_approval' => ['required', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $required = (bool) $validated['requires_order_approval'];

        $updated = DB::transaction(function () use ($organisation, $required, $actor, $request): Organisation {
            /** @var Organisation $locked */
            $locked = Organisation::query()->lockForUpdate()->findOrFail($organisation->id);
            $previous = (bool) $locked->requires_order_approval;

            if ($previous !== $required) {
                $locked->forceFill([
                    'requires_order_approval' => $required,
                    'approval_policy_updated_by' => $actor->id,
                    'approval_policy_updated_at' => now(),
                ])->save();

                $this->audit->log($actor, 'corporate.approval_policy.updated', 'Changed the corporate order approval policy', $locked,
                    ['requires_order_approval' => $previous], ['requires_order_approval' => $required], $request);
            }

            return $locked->fresh('approvalPolicyUpdatedBy:id,name');
        });

        return response()->json([
            'success' => true,
            'message' => $updated->requires_order_approval
                ? 'Corporate orders for this organisation now require internal approval.'
                : 'Corporate orders for this organisation are now placed directly.',
            'data' => $this->data($updated),
        ]);
    }

    /** @return array<string, mixed> */
    private function data(Organisation $organisation): array
    {
        return [
            'id' => $organisation->id,
            'reference' => $organisation->reference,
            'name' => $organisation->name,
            'status' => $organisation->status,
            'type' => $organisation->type,
            'requires_order_approval' => (bool) $organisation->requires_order_approval,
            'approval_policy_updated_at' => $organisation->approval_policy_updated_at?->toIso8601String(),
            'approval_policy_updated_by' => $organisation->approvalPolicyUpdatedBy?->name,
        ];
    }
}
