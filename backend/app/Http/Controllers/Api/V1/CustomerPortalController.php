<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Services\OrganisationAuthorization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Which customer portals this account may actually use.
 *
 * The flags come from active organisation memberships whose organisation is
 * active and whose type is corporate or school. They are used to build the
 * account navigation; every portal endpoint still enforces membership and
 * permission server-side, so hiding a link is never the protection.
 */
class CustomerPortalController extends Controller
{
    public function __construct(private readonly OrganisationAuthorization $authorization) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();

        $memberships = $customer->organisationMemberships()
            ->where('status', OrganisationMembership::STATUS_ACTIVE)
            ->with('organisation')
            ->get()
            ->filter(fn (OrganisationMembership $membership) => $membership->organisation !== null
                && $membership->organisation->status === Organisation::STATUS_ACTIVE);

        $corporate = $memberships->filter(fn (OrganisationMembership $membership) => $membership->organisation->type === Organisation::TYPE_CORPORATE
            && $this->authorization->allows($customer, $membership->organisation, 'weekly_menus.view'));
        $school = $memberships->filter(fn (OrganisationMembership $membership) => $membership->organisation->isSchool()
            && $this->authorization->allows($customer, $membership->organisation, 'weekly_menus.view'));

        return response()->json(['success' => true, 'data' => [
            'corporate' => $corporate->isNotEmpty(),
            'school' => $school->isNotEmpty(),
            'corporate_organisations' => $corporate->map(fn (OrganisationMembership $membership) => [
                'id' => $membership->organisation->id,
                'name' => $membership->organisation->name,
                'role' => $membership->role,
            ])->values(),
            'school_organisations' => $school->map(fn (OrganisationMembership $membership) => [
                'id' => $membership->organisation->id,
                'name' => $membership->organisation->name,
                'role' => $membership->role,
            ])->values(),
        ]]);
    }
}
