<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 13 — staff management of the corporate order-approval policy.
 *
 * `organisations.requires_order_approval` defaults to false. Only staff holding
 * `corporate_orders.manage` may change it, and every change records the staff
 * member and the time so the policy has a visible audit trail.
 *
 * The read endpoint is the staff destination for organisation notifications.
 * It is authorised by the module that owns the organisation type (corporate
 * orders or school accounts) plus `customers.view`; it never grants financial
 * visibility. Member contact details stay behind `customers.view`.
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
     * Staff detail view for one organisation.
     *
     * The organisation type decides which module may open it: corporate
     * organisations belong to the corporate-orders module, schools to school
     * accounts. `customers.view` grants the CRM view. No financial permission is
     * implied, and representative contact details need `customers.view`.
     */
    public function show(Request $request, Organisation $organisation): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $allowed = $organisation->isSchool()
            ? ['customers.view', 'school_accounts.view', 'school_accounts.manage']
            : ['customers.view', 'corporate_orders.view', 'corporate_orders.manage', 'corporate_orders.approve'];

        abort_unless($user->hasAnyPermission($allowed), 403);

        $canSeeMembers = $user->hasPermission('customers.view');

        $organisation->load(['approvalPolicyUpdatedBy:id,name', 'owner:id,name,email,phone']);
        $organisation->loadCount(['memberships', 'corporateMealOrders', 'schoolMealOrders', 'commercialDocuments']);

        $members = $canSeeMembers
            ? $organisation->memberships()
                ->with('customer:id,name,email,phone')
                ->orderBy('created_at')
                ->get()
                ->map(fn (OrganisationMembership $membership) => [
                    'id' => $membership->id,
                    'customer' => $membership->customer ? [
                        'id' => $membership->customer->id,
                        'name' => $membership->customer->name,
                        'email' => $membership->customer->email,
                        'phone' => $membership->customer->phone,
                    ] : null,
                    'role' => $membership->role,
                    'status' => $membership->status,
                ])
                ->values()
            : [];

        return response()->json(['success' => true, 'data' => array_merge($this->data($organisation), [
            'description' => $organisation->description,
            'business_email' => $organisation->business_email,
            'business_phone' => $organisation->business_phone,
            'address' => $organisation->address,
            'created_at' => $organisation->created_at?->toIso8601String(),
            'memberships_count' => $organisation->memberships_count,
            'corporate_orders_count' => $organisation->corporate_meal_orders_count,
            'school_orders_count' => $organisation->school_meal_orders_count,
            'documents_count' => $organisation->commercial_documents_count,
            'can_view_members' => $canSeeMembers,
            'owner' => $canSeeMembers && $organisation->owner ? [
                'id' => $organisation->owner->id,
                'name' => $organisation->owner->name,
                'email' => $organisation->owner->email,
                'phone' => $organisation->owner->phone,
            ] : null,
            'members' => $members,
        ])]);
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
