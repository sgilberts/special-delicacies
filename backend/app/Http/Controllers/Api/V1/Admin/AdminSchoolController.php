<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\Concerns\ValidatesSchoolAccounts;
use App\Http\Controllers\Controller;
use App\Models\DeliveryZone;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\SchoolDeliveryLocation;
use App\Models\User;
use App\Services\SchoolAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Phase 14 (P14.2) — restaurant administration of school accounts.
 *
 * Staff create the school account, maintain its delivery locations and manage
 * its representatives. They never create a customer account, a student record
 * or a price: the owner representative must already hold a customer account.
 */
class AdminSchoolController extends Controller
{
    use ValidatesSchoolAccounts;

    public function __construct(private readonly SchoolAccountService $schools) {}

    public function index(Request $request): JsonResponse
    {
        $query = Organisation::query()
            ->where('type', Organisation::TYPE_SCHOOL)
            ->with('schoolProfile')
            ->withCount(['memberships', 'deliveryLocations']);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('search')) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $request->query('search')).'%';
            $query->where(fn ($search) => $search
                ->where('name', 'like', $term)
                ->orWhere('reference', 'like', $term)
                ->orWhere('business_email', 'like', $term));
        }

        $rows = $query->orderBy('name')->paginate(max(1, min((int) $request->query('per_page', 25), 100)));

        return response()->json([
            'success' => true,
            'data' => $rows->getCollection()->map(fn (Organisation $school) => [
                'id' => $school->id,
                'reference' => $school->reference,
                'name' => $school->name,
                'status' => $school->status,
                'business_email' => $school->business_email,
                'business_phone' => $school->business_phone,
                'student_population' => $school->schoolProfile?->student_population,
                'requires_order_approval' => (bool) $school->requires_order_approval,
                'representatives_count' => $school->memberships_count,
                'locations_count' => $school->delivery_locations_count,
            ])->values(),
            'meta' => [
                'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(), 'total' => $rows->total(),
            ],
        ]);
    }

    /** Editor lookups: delivery zones a location may be assigned to. */
    public function options(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'delivery_zones' => DeliveryZone::query()->orderBy('name')->get(['id', 'name', 'delivery_fee', 'is_active']),
                'roles' => OrganisationMembership::SCHOOL_ROLES,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $validator = Validator::make($request->all(), array_merge(
            $this->schoolAccountRules(),
            $this->schoolProfileRules(),
            [
                'name' => ['required', 'string', 'min:2', 'max:160'],
                'owner_email' => ['required_without:owner_phone', 'nullable', 'email', 'max:255'],
                'owner_phone' => ['required_without:owner_email', 'nullable', 'string', 'max:30'],
            ],
        ));

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $values = $validator->validated();
        $values['email'] = $values['owner_email'] ?? null;
        $values['phone'] = $values['owner_phone'] ?? null;

        $school = $this->schools->create($actor, $values, $request);

        return response()->json(['success' => true, 'message' => 'School account created.', 'data' => $this->schools->present($school)], 201);
    }

    public function show(Organisation $organisation): JsonResponse
    {
        abort_unless($organisation->isSchool(), 404);

        $school = $organisation->load(['schoolProfile', 'deliveryLocations.deliveryZone', 'memberships.customer:id,name,email,phone']);

        return response()->json(['success' => true, 'data' => $this->schools->present($school)]);
    }

    public function update(Request $request, Organisation $organisation): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $validator = Validator::make($request->all(), $this->schoolAccountRules() + $this->schoolProfileRules());

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $school = $this->schools->update($actor, $organisation, $validator->validated(), $request);

        return response()->json(['success' => true, 'message' => 'School account updated.', 'data' => $this->schools->present($school)]);
    }

    public function updateStatus(Request $request, Organisation $organisation): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $validator = Validator::make($request->all(), ['status' => ['required', 'in:active,suspended']]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $school = $this->schools->updateStatus($actor, $organisation, $validator->validated()['status'], $request);

        return response()->json(['success' => true, 'message' => 'School account status updated.', 'data' => $this->schools->present($school)]);
    }

    public function storeLocation(Request $request, Organisation $organisation): JsonResponse
    {
        /** @var User $actor */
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
        /** @var User $actor */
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
        /** @var User $actor */
        $actor = $request->user();
        $this->schools->deactivateLocation($actor, $organisation, $location, $request);

        return response()->json(['success' => true, 'message' => 'Delivery location deactivated.']);
    }

    public function storeRepresentative(Request $request, Organisation $organisation): JsonResponse
    {
        /** @var User $actor */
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
        /** @var User $actor */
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
        /** @var User $actor */
        $actor = $request->user();
        $validator = Validator::make($request->all(), ['status' => ['required', 'in:active,suspended,removed']]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        $updated = $this->schools->updateRepresentativeStatus($actor, $organisation, $membership, $validator->validated()['status'], $request);

        return response()->json(['success' => true, 'message' => 'Representative status updated.', 'data' => $this->schoolMembershipData($updated)]);
    }
}
