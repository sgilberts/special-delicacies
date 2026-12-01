<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ValidatesSchoolAccounts;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\SchoolDeliveryLocation;
use App\Services\OrganisationAuthorization;
use App\Services\SchoolAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Phase 14 (P14.2) — school portal foundation.
 *
 * Every route resolves `{organisation}` through `EnsureOrganisationPermission`,
 * so a representative of one school can never read or change another school's
 * account: the middleware returns 404 for a non-member. No endpoint accepts an
 * organisation id in the request body.
 */
class SchoolController extends Controller
{
    use ValidatesSchoolAccounts;

    public function __construct(
        private readonly SchoolAccountService $schools,
        private readonly OrganisationAuthorization $authorization,
    ) {}

    /** The school accounts this customer represents. */
    public function dashboard(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();

        $schools = $customer->organisationMemberships()
            ->where('status', OrganisationMembership::STATUS_ACTIVE)
            ->with(['organisation.schoolProfile'])
            ->get()
            ->filter(fn (OrganisationMembership $membership) => $membership->organisation?->isSchool())
            ->map(function (OrganisationMembership $membership) use ($customer): array {
                $organisation = $membership->organisation;

                return [
                    'id' => $organisation->id,
                    'reference' => $organisation->reference,
                    'name' => $organisation->name,
                    'status' => $organisation->status,
                    'role' => $membership->role,
                    'student_population' => $organisation->schoolProfile?->student_population,
                    'requires_order_approval' => (bool) $organisation->requires_order_approval,
                    'abilities' => [
                        'update_profile' => $this->authorization->allows($customer, $organisation, 'profile.update'),
                        'manage_locations' => $this->authorization->allows($customer, $organisation, 'locations.manage'),
                        'manage_representatives' => $this->authorization->allows($customer, $organisation, 'members.manage'),
                        'view_representatives' => $this->authorization->allows($customer, $organisation, 'members.view'),
                        'view_students' => $this->authorization->allows($customer, $organisation, 'students.view'),
                        'manage_students' => $this->authorization->allows($customer, $organisation, 'students.manage'),
                        'view_dietary' => $this->authorization->allows($customer, $organisation, 'dietary.view'),
                        'manage_dietary' => $this->authorization->allows($customer, $organisation, 'dietary.manage'),
                        // Phase 14 (P14.4/P14.5): menu and meal-order abilities.
                        'view_menus' => $this->authorization->allows($customer, $organisation, 'weekly_menus.view'),
                        'view_orders' => $this->authorization->allows($customer, $organisation, 'orders.view'),
                        'place_orders' => $this->authorization->allows($customer, $organisation, 'orders.place'),
                        'approve_orders' => $this->authorization->allows($customer, $organisation, 'orders.approve'),
                        'view_documents' => $this->authorization->allows($customer, $organisation, 'documents.view'),
                        'accept_documents' => $this->authorization->allows($customer, $organisation, 'documents.accept'),
                        'view_financials' => $this->authorization->allows($customer, $organisation, 'financials.view'),
                    ],
                    'pending_approvals' => $this->authorization->allows($customer, $organisation, 'orders.approve')
                        ? \App\Models\SchoolMealOrder::query()
                            ->forOrganisation($organisation->id)
                            ->where('status', \App\Models\SchoolMealOrder::STATUS_PENDING_APPROVAL)
                            ->where('submitted_by_customer_id', '!=', $customer->id)
                            ->count()
                        : 0,
                ];
            })->values();

        return response()->json(['success' => true, 'data' => $schools]);
    }

    public function show(Request $request, Organisation $organisation): JsonResponse
    {
        abort_unless($organisation->isSchool(), 404);

        $school = $organisation->load(['schoolProfile', 'deliveryLocations.deliveryZone', 'memberships.customer:id,name,email,phone']);

        return response()->json(['success' => true, 'data' => $this->schools->present($school)]);
    }

    public function update(Request $request, Organisation $organisation): JsonResponse
    {
        /** @var Customer $actor */
        $actor = $request->user();
        $validator = Validator::make($request->all(), $this->schoolAccountRules() + $this->schoolProfileRules());

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $school = $this->schools->updateProfile($actor, $organisation, $validator->validated(), $request);

        return response()->json(['success' => true, 'message' => 'School profile updated.', 'data' => $this->schools->present($school)]);
    }

    public function storeLocation(Request $request, Organisation $organisation): JsonResponse
    {
        /** @var Customer $actor */
        $actor = $request->user();
        $validator = Validator::make($request->all(), $this->schoolLocationRules());

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $location = $this->schools->createLocation($actor, $organisation, $validator->validated(), $request);

        return response()->json(['success' => true, 'message' => 'Delivery location added.', 'data' => $this->schools->presentLocation($location)], 201);
    }

    public function updateLocation(Request $request, Organisation $organisation, SchoolDeliveryLocation $location): JsonResponse
    {
        /** @var Customer $actor */
        $actor = $request->user();
        $validator = Validator::make($request->all(), $this->schoolLocationRules(true));

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $updated = $this->schools->updateLocation($actor, $organisation, $location, $validator->validated(), $request);

        return response()->json(['success' => true, 'message' => 'Delivery location updated.', 'data' => $this->schools->presentLocation($updated)]);
    }

    public function destroyLocation(Request $request, Organisation $organisation, SchoolDeliveryLocation $location): JsonResponse
    {
        /** @var Customer $actor */
        $actor = $request->user();
        $this->schools->deactivateLocation($actor, $organisation, $location, $request);

        return response()->json(['success' => true, 'message' => 'Delivery location deactivated.']);
    }

    public function storeRepresentative(Request $request, Organisation $organisation): JsonResponse
    {
        /** @var Customer $actor */
        $actor = $request->user();
        $validator = Validator::make($request->all(), $this->schoolRepresentativeRules());

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $membership = $this->schools->addRepresentative($actor, $organisation, $validator->validated(), $request);

        return response()->json(['success' => true, 'message' => 'Representative added.', 'data' => $this->schoolMembershipData($membership)], 201);
    }

    public function updateRepresentativeRole(Request $request, Organisation $organisation, OrganisationMembership $membership): JsonResponse
    {
        /** @var Customer $actor */
        $actor = $request->user();
        $validator = Validator::make($request->all(), [
            'role' => ['required', 'string', Rule::in(OrganisationMembership::SCHOOL_ROLES)],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $updated = $this->schools->updateRepresentativeRole($actor, $organisation, $membership, $validator->validated()['role'], $request);

        return response()->json(['success' => true, 'message' => 'Representative role updated.', 'data' => $this->schoolMembershipData($updated)]);
    }

    public function updateRepresentativeStatus(Request $request, Organisation $organisation, OrganisationMembership $membership): JsonResponse
    {
        /** @var Customer $actor */
        $actor = $request->user();
        $validator = Validator::make($request->all(), [
            'status' => ['required', 'in:active,suspended,removed'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $updated = $this->schools->updateRepresentativeStatus($actor, $organisation, $membership, $validator->validated()['status'], $request);

        return response()->json(['success' => true, 'message' => 'Representative status updated.', 'data' => $this->schoolMembershipData($updated)]);
    }
}
