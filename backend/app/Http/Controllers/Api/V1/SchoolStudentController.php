<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Organisation;
use App\Models\SchoolDietaryRequirement;
use App\Models\SchoolMealGroup;
use App\Models\SchoolStudent;
use App\Models\SchoolStudentDietaryRequirement;
use App\Services\SchoolStudentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Phase 14 (P14.3) — school meal groups, students and dietary records.
 *
 * Every route resolves `{organisation}` through `EnsureOrganisationPermission`,
 * so a representative of one school can never read or change another school's
 * student records. No endpoint accepts an organisation id in the body, and no
 * student or dietary data is exposed on a public or order-tracking route.
 */
class SchoolStudentController extends Controller
{
    public function __construct(private readonly SchoolStudentService $students) {}

    public function index(Organisation $organisation): JsonResponse
    {
        abort_unless($organisation->isSchool(), 404);

        return response()->json(['success' => true, 'data' => $this->students->overview($organisation)]);
    }

    public function storeGroup(Request $request, Organisation $organisation): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->groupRules());
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        /** @var Customer $actor */
        $actor = $request->user();
        $group = $this->students->createGroup($actor, $organisation, $validator->validated());

        return response()->json(['success' => true, 'message' => 'Meal group added.', 'data' => $this->students->presentGroup($group)], 201);
    }

    public function updateGroup(Request $request, Organisation $organisation, SchoolMealGroup $group): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->groupRules(true));
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        /** @var Customer $actor */
        $actor = $request->user();
        $updated = $this->students->updateGroup($actor, $organisation, $group, $validator->validated());

        return response()->json(['success' => true, 'message' => 'Meal group updated.', 'data' => $this->students->presentGroup($updated)]);
    }

    public function destroyGroup(Request $request, Organisation $organisation, SchoolMealGroup $group): JsonResponse
    {
        /** @var Customer $actor */
        $actor = $request->user();
        $this->students->deactivateGroup($actor, $organisation, $group);

        return response()->json(['success' => true, 'message' => 'Meal group deactivated.']);
    }

    public function storeStudent(Request $request, Organisation $organisation): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->studentRules($organisation));
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        /** @var Customer $actor */
        $actor = $request->user();
        $student = $this->students->createStudent($actor, $organisation, $validator->validated());

        return response()->json(['success' => true, 'message' => 'Student record added.', 'data' => $this->students->presentStudent($student)], 201);
    }

    public function updateStudent(Request $request, Organisation $organisation, SchoolStudent $student): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->studentRules($organisation, $student));
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        /** @var Customer $actor */
        $actor = $request->user();
        $updated = $this->students->updateStudent($actor, $organisation, $student, $validator->validated());

        return response()->json(['success' => true, 'message' => 'Student record updated.', 'data' => $this->students->presentStudent($updated)]);
    }

    /** Deactivate, never delete: dietary history and future orders keep their subject. */
    public function destroyStudent(Request $request, Organisation $organisation, SchoolStudent $student): JsonResponse
    {
        /** @var Customer $actor */
        $actor = $request->user();
        $this->students->deactivateStudent($actor, $organisation, $student);

        return response()->json(['success' => true, 'message' => 'Student record deactivated.']);
    }

    public function dietary(Organisation $organisation): JsonResponse
    {
        abort_unless($organisation->isSchool(), 404);

        return response()->json(['success' => true, 'data' => $this->students->dietaryOverview($organisation)]);
    }

    public function storeRequirement(Request $request, Organisation $organisation): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->requirementRules());
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        /** @var Customer $actor */
        $actor = $request->user();
        $requirement = $this->students->createRequirement($actor, $organisation, $validator->validated());

        return response()->json(['success' => true, 'message' => 'Dietary requirement added.', 'data' => $this->students->presentRequirement($requirement)], 201);
    }

    public function updateRequirement(Request $request, Organisation $organisation, SchoolDietaryRequirement $requirement): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->requirementRules(true));
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        /** @var Customer $actor */
        $actor = $request->user();
        $updated = $this->students->updateRequirement($actor, $organisation, $requirement, $validator->validated());

        return response()->json(['success' => true, 'message' => 'Dietary requirement updated.', 'data' => $this->students->presentRequirement($updated)]);
    }

    public function destroyRequirement(Request $request, Organisation $organisation, SchoolDietaryRequirement $requirement): JsonResponse
    {
        /** @var Customer $actor */
        $actor = $request->user();
        $this->students->deactivateRequirement($actor, $organisation, $requirement);

        return response()->json(['success' => true, 'message' => 'Dietary requirement deactivated.']);
    }

    public function storeStudentRequirement(Request $request, Organisation $organisation, SchoolStudent $student): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->studentRequirementRules());
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        /** @var Customer $actor */
        $actor = $request->user();
        $requirement = $this->students->createStudentRequirement($actor, $organisation, $student, $validator->validated());

        return response()->json(['success' => true, 'message' => 'Student dietary record added.', 'data' => $this->students->presentStudentRequirement($requirement)], 201);
    }

    public function updateStudentRequirement(Request $request, Organisation $organisation, SchoolStudent $student, SchoolStudentDietaryRequirement $requirement): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->studentRequirementRules(true));
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        /** @var Customer $actor */
        $actor = $request->user();
        $updated = $this->students->updateStudentRequirement($actor, $organisation, $student, $requirement, $validator->validated());

        return response()->json(['success' => true, 'message' => 'Student dietary record updated.', 'data' => $this->students->presentStudentRequirement($updated)]);
    }

    public function destroyStudentRequirement(Request $request, Organisation $organisation, SchoolStudent $student, SchoolStudentDietaryRequirement $requirement): JsonResponse
    {
        /** @var Customer $actor */
        $actor = $request->user();
        $this->students->deactivateStudentRequirement($actor, $organisation, $student, $requirement);

        return response()->json(['success' => true, 'message' => 'Student dietary record deactivated.']);
    }

    /** @return array<string, array<int, mixed>> */
    private function groupRules(bool $partial = false): array
    {
        $presence = $partial ? 'sometimes' : 'required';

        return [
            'label' => [$presence, 'string', 'min:1', 'max:120'],
            'grade_level' => ['sometimes', 'nullable', 'string', 'max:60'],
            'headcount' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'dietary_summary' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, array<int, mixed>> */
    private function studentRules(Organisation $school, ?SchoolStudent $student = null): array
    {
        return [
            'display_label' => [$student ? 'sometimes' : 'required', 'string', 'min:1', 'max:80'],
            'school_reference' => [
                'sometimes', 'nullable', 'string', 'max:80',
                Rule::unique('school_students', 'school_reference')
                    ->where('organisation_id', $school->id)
                    ->ignore($student?->id),
            ],
            'grade_level' => ['sometimes', 'nullable', 'string', 'max:60'],
            'meal_group_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('school_meal_groups', 'id')->where('organisation_id', $school->id),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, array<int, mixed>> */
    private function requirementRules(bool $partial = false): array
    {
        return [
            'requirement_type' => [$partial ? 'sometimes' : 'required', Rule::in(SchoolDietaryRequirement::TYPES)],
            'description' => [$partial ? 'sometimes' : 'required', 'string', 'max:200'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'effective_from' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, array<int, mixed>> */
    private function studentRequirementRules(bool $partial = false): array
    {
        $presence = $partial ? 'sometimes' : 'required';

        return [
            'restriction_type' => [$presence, Rule::in(SchoolStudentDietaryRequirement::RESTRICTION_TYPES)],
            'allergen' => [
                $partial ? 'sometimes' : 'nullable', Rule::in(SchoolStudentDietaryRequirement::ALLERGENS),
                'required_if:restriction_type,'.SchoolStudentDietaryRequirement::TYPE_ALLERGY,
            ],
            'ingredients_to_avoid' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'preparation_instructions' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'packaging_instructions' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'cross_contact_instructions' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'severity' => [$presence, Rule::in(SchoolStudentDietaryRequirement::SEVERITIES)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @param array<string, array<int, string>> $errors */
    private function invalid(array $errors): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $errors], 422);
    }
}
