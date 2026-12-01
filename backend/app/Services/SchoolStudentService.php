<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Organisation;
use App\Models\SchoolDietaryChangeLog;
use App\Models\SchoolDietaryRequirement;
use App\Models\SchoolMealGroup;
use App\Models\SchoolMealOrder;
use App\Models\SchoolMealOrderItemDietaryInstruction;
use App\Models\SchoolStudent;
use App\Models\SchoolStudentDietaryRequirement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase 14 (P14.3) — school meal groups, students and dietary records.
 *
 * Data minimisation (design §4): a student row holds only the school's own
 * reference and a display label. This service never creates a customer, a
 * credential or a contact detail, and it never hard-deletes a record — a
 * student or group is deactivated so history stays intact (D13).
 *
 * Every dietary write appends to `school_dietary_change_log` with the actor,
 * subject and before/after values (design §5.4).
 */
class SchoolStudentService
{
    /** @return array<string, mixed> */
    public function overview(Organisation $school): array
    {
        $groups = $school->mealGroups()->orderBy('label')->get();
        $students = $school->students()
            ->with('mealGroup:id,label')
            ->withCount(['dietaryRequirements as active_dietary_count' => fn ($query) => $query->where('is_active', true)])
            ->withCount(['dietaryRequirements as safety_critical_count' => fn ($query) => $query
                ->where('is_active', true)
                ->where('severity', SchoolStudentDietaryRequirement::SEVERITY_SAFETY_CRITICAL)])
            ->orderBy('display_label')
            ->get();

        return [
            'meal_groups' => $groups->map(fn (SchoolMealGroup $group) => $this->presentGroup($group))->values(),
            'students' => $students->map(fn (SchoolStudent $student) => $this->presentStudent($student))->values(),
        ];
    }

    /** @return array<string, mixed> */
    public function dietaryOverview(Organisation $school): array
    {
        $requirements = $school->dietaryRequirements()->orderBy('requirement_type')->orderBy('description')->get();
        $studentRequirements = SchoolStudentDietaryRequirement::query()
            ->where('organisation_id', $school->id)
            ->with('student:id,display_label')
            ->orderByDesc('severity')
            ->orderBy('id')
            ->get();

        $labels = $this->subjectLabels($school);
        $changeLog = $school->dietaryChangeLog()
            ->with(['actorCustomer:id,name', 'actorUser:id,name'])
            ->latest('id')
            ->limit(100)
            ->get();

        return [
            'requirements' => $requirements->map(fn (SchoolDietaryRequirement $requirement) => $this->presentRequirement($requirement))->values(),
            'student_requirements' => $studentRequirements->map(fn (SchoolStudentDietaryRequirement $requirement) => $this->presentStudentRequirement($requirement))->values(),
            'change_log' => $changeLog->map(fn (SchoolDietaryChangeLog $entry) => [
                'id' => $entry->id,
                'subject_type' => $entry->subject_type,
                'subject_id' => $entry->subject_id,
                'subject_label' => $labels[$entry->subject_type][$entry->subject_id] ?? null,
                'action' => $entry->action,
                'changed_fields' => $entry->changed_fields ?? [],
                'affects_submitted_orders' => (bool) $entry->affects_submitted_orders,
                'actor' => $entry->actorCustomer?->name ?? $entry->actorUser?->name,
                'created_at' => $entry->created_at,
            ])->values(),
        ];
    }

    public function createGroup(Customer $actor, Organisation $school, array $values): SchoolMealGroup
    {
        return DB::transaction(function () use ($actor, $school, $values): SchoolMealGroup {
            $group = $school->mealGroups()->create($this->groupValues($values) + ['is_active' => true]);

            $this->record($actor, $school, SchoolDietaryChangeLog::SUBJECT_GROUP, $group->id,
                SchoolDietaryChangeLog::ACTION_CREATED, null, $group->only(['label', 'grade_level', 'headcount', 'dietary_summary']));

            return $group->fresh();
        });
    }

    public function updateGroup(Customer $actor, Organisation $school, SchoolMealGroup $group, array $values): SchoolMealGroup
    {
        $this->assertBelongs($school, $group);

        return DB::transaction(function () use ($actor, $school, $group, $values): SchoolMealGroup {
            $before = $group->only(['label', 'grade_level', 'headcount', 'dietary_summary', 'is_active']);
            $group->fill($this->groupValues($values));
            if (array_key_exists('is_active', $values)) {
                $group->is_active = (bool) $values['is_active'];
            }
            $group->save();

            $this->record($actor, $school, SchoolDietaryChangeLog::SUBJECT_GROUP, $group->id,
                $before['is_active'] && ! $group->is_active
                    ? SchoolDietaryChangeLog::ACTION_DEACTIVATED
                    : (! $before['is_active'] && $group->is_active
                        ? SchoolDietaryChangeLog::ACTION_REACTIVATED
                        : SchoolDietaryChangeLog::ACTION_UPDATED),
                $before, $group->only(array_keys($before)));

            return $group->fresh();
        });
    }

    public function deactivateGroup(Customer $actor, Organisation $school, SchoolMealGroup $group): SchoolMealGroup
    {
        $this->assertBelongs($school, $group);

        return DB::transaction(function () use ($actor, $school, $group): SchoolMealGroup {
            $group->is_active = false;
            $group->save();

            $this->record($actor, $school, SchoolDietaryChangeLog::SUBJECT_GROUP, $group->id,
                SchoolDietaryChangeLog::ACTION_DEACTIVATED, ['is_active' => true], ['is_active' => false]);

            return $group->fresh();
        });
    }

    public function createStudent(Customer $actor, Organisation $school, array $values): SchoolStudent
    {
        return DB::transaction(function () use ($actor, $school, $values): SchoolStudent {
            $this->assertGroupBelongs($school, $values['meal_group_id'] ?? null);

            $student = $school->students()->create($this->studentValues($values) + ['is_active' => true]);

            $this->record($actor, $school, SchoolDietaryChangeLog::SUBJECT_STUDENT, $student->id,
                SchoolDietaryChangeLog::ACTION_CREATED, null,
                $student->only(['display_label', 'school_reference', 'meal_group_id', 'grade_level']));

            return $student->fresh('mealGroup:id,label');
        });
    }

    public function updateStudent(Customer $actor, Organisation $school, SchoolStudent $student, array $values): SchoolStudent
    {
        $this->assertBelongs($school, $student);

        return DB::transaction(function () use ($actor, $school, $student, $values): SchoolStudent {
            $this->assertGroupBelongs($school, $values['meal_group_id'] ?? $student->meal_group_id);

            $before = $student->only(['display_label', 'school_reference', 'meal_group_id', 'grade_level', 'is_active']);
            $student->fill($this->studentValues($values));
            if (array_key_exists('is_active', $values)) {
                $student->is_active = (bool) $values['is_active'];
            }
            $student->save();

            $this->record($actor, $school, SchoolDietaryChangeLog::SUBJECT_STUDENT, $student->id,
                $before['is_active'] && ! $student->is_active
                    ? SchoolDietaryChangeLog::ACTION_DEACTIVATED
                    : (! $before['is_active'] && $student->is_active
                        ? SchoolDietaryChangeLog::ACTION_REACTIVATED
                        : SchoolDietaryChangeLog::ACTION_UPDATED),
                $before, $student->only(array_keys($before)));

            return $student->fresh('mealGroup:id,label');
        });
    }

    /** Deactivate, never delete: a dietary record may reference the student. */
    public function deactivateStudent(Customer $actor, Organisation $school, SchoolStudent $student): SchoolStudent
    {
        $this->assertBelongs($school, $student);

        return DB::transaction(function () use ($actor, $school, $student): SchoolStudent {
            $student->is_active = false;
            $student->save();

            $this->record($actor, $school, SchoolDietaryChangeLog::SUBJECT_STUDENT, $student->id,
                SchoolDietaryChangeLog::ACTION_DEACTIVATED, ['is_active' => true], ['is_active' => false]);

            return $student->fresh();
        });
    }

    public function createRequirement(Customer $actor, Organisation $school, array $values): SchoolDietaryRequirement
    {
        return DB::transaction(function () use ($actor, $school, $values): SchoolDietaryRequirement {
            $requirement = $school->dietaryRequirements()->create($this->requirementValues($values) + ['is_active' => true]);

            $this->record($actor, $school, SchoolDietaryChangeLog::SUBJECT_SCHOOL, $school->id,
                SchoolDietaryChangeLog::ACTION_CREATED, null, $requirement->only(['requirement_type', 'description', 'instructions']));

            return $requirement->fresh();
        });
    }

    public function updateRequirement(Customer $actor, Organisation $school, SchoolDietaryRequirement $requirement, array $values): SchoolDietaryRequirement
    {
        $this->assertBelongs($school, $requirement);

        return DB::transaction(function () use ($actor, $school, $requirement, $values): SchoolDietaryRequirement {
            $before = $requirement->only(['requirement_type', 'description', 'instructions', 'effective_from', 'is_active']);
            $requirement->fill($this->requirementValues($values));
            if (array_key_exists('is_active', $values)) {
                $requirement->is_active = (bool) $values['is_active'];
            }
            $requirement->save();

            $this->record($actor, $school, SchoolDietaryChangeLog::SUBJECT_SCHOOL, $school->id,
                $before['is_active'] && ! $requirement->is_active
                    ? SchoolDietaryChangeLog::ACTION_DEACTIVATED
                    : (! $before['is_active'] && $requirement->is_active
                        ? SchoolDietaryChangeLog::ACTION_REACTIVATED
                        : SchoolDietaryChangeLog::ACTION_UPDATED),
                $before, $requirement->only(array_keys($before)));

            return $requirement->fresh();
        });
    }

    public function deactivateRequirement(Customer $actor, Organisation $school, SchoolDietaryRequirement $requirement): SchoolDietaryRequirement
    {
        $this->assertBelongs($school, $requirement);

        return DB::transaction(function () use ($actor, $school, $requirement): SchoolDietaryRequirement {
            $requirement->is_active = false;
            $requirement->save();

            $this->record($actor, $school, SchoolDietaryChangeLog::SUBJECT_SCHOOL, $school->id,
                SchoolDietaryChangeLog::ACTION_DEACTIVATED, ['is_active' => true], ['is_active' => false]);

            return $requirement->fresh();
        });
    }

    public function createStudentRequirement(Customer $actor, Organisation $school, SchoolStudent $student, array $values): SchoolStudentDietaryRequirement
    {
        $this->assertBelongs($school, $student);

        return DB::transaction(function () use ($actor, $school, $student, $values): SchoolStudentDietaryRequirement {
            $requirement = $student->dietaryRequirements()->create(
                $this->studentRequirementValues($values) + [
                    'organisation_id' => $school->id,
                    'is_active' => true,
                ]
            );

            $this->record($actor, $school, SchoolDietaryChangeLog::SUBJECT_STUDENT, $student->id,
                SchoolDietaryChangeLog::ACTION_CREATED, null,
                $requirement->only(['restriction_type', 'allergen', 'severity', 'ingredients_to_avoid']));

            return $requirement->fresh('student:id,display_label');
        });
    }

    public function updateStudentRequirement(Customer $actor, Organisation $school, SchoolStudent $student, SchoolStudentDietaryRequirement $requirement, array $values): SchoolStudentDietaryRequirement
    {
        $this->assertBelongs($school, $student);
        $this->assertBelongs($school, $requirement);
        if ((int) $requirement->student_id !== (int) $student->id) {
            abort(404);
        }

        return DB::transaction(function () use ($actor, $school, $student, $requirement, $values): SchoolStudentDietaryRequirement {
            $before = $requirement->only([
                'restriction_type', 'allergen', 'ingredients_to_avoid', 'preparation_instructions',
                'packaging_instructions', 'cross_contact_instructions', 'severity', 'notes', 'is_active',
            ]);

            $requirement->fill($this->studentRequirementValues($values));
            if (array_key_exists('is_active', $values)) {
                $requirement->is_active = (bool) $values['is_active'];
            }
            $requirement->save();

            $this->record($actor, $school, SchoolDietaryChangeLog::SUBJECT_STUDENT, $student->id,
                $before['is_active'] && ! $requirement->is_active
                    ? SchoolDietaryChangeLog::ACTION_DEACTIVATED
                    : (! $before['is_active'] && $requirement->is_active
                        ? SchoolDietaryChangeLog::ACTION_REACTIVATED
                        : SchoolDietaryChangeLog::ACTION_UPDATED),
                $before, $requirement->only(array_keys($before)));

            return $requirement->fresh('student:id,display_label');
        });
    }

    public function deactivateStudentRequirement(Customer $actor, Organisation $school, SchoolStudent $student, SchoolStudentDietaryRequirement $requirement): SchoolStudentDietaryRequirement
    {
        $this->assertBelongs($school, $student);
        $this->assertBelongs($school, $requirement);
        if ((int) $requirement->student_id !== (int) $student->id) {
            abort(404);
        }

        return DB::transaction(function () use ($actor, $school, $student, $requirement): SchoolStudentDietaryRequirement {
            $requirement->is_active = false;
            $requirement->save();

            $this->record($actor, $school, SchoolDietaryChangeLog::SUBJECT_STUDENT, $student->id,
                SchoolDietaryChangeLog::ACTION_DEACTIVATED, ['is_active' => true], ['is_active' => false]);

            return $requirement->fresh();
        });
    }

    /** @return array<string, mixed> */
    public function presentGroup(SchoolMealGroup $group): array
    {
        return [
            'id' => $group->id,
            'label' => $group->label,
            'grade_level' => $group->grade_level,
            'headcount' => $group->headcount,
            'dietary_summary' => $group->dietary_summary,
            'is_active' => (bool) $group->is_active,
        ];
    }

    /** @return array<string, mixed> */
    public function presentStudent(SchoolStudent $student): array
    {
        return [
            'id' => $student->id,
            'school_reference' => $student->school_reference,
            'display_label' => $student->display_label,
            'grade_level' => $student->grade_level,
            'meal_group_id' => $student->meal_group_id,
            'meal_group' => $student->mealGroup?->label,
            'is_active' => (bool) $student->is_active,
            'active_dietary_count' => (int) ($student->active_dietary_count ?? 0),
            'safety_critical_count' => (int) ($student->safety_critical_count ?? 0),
        ];
    }

    /** @return array<string, mixed> */
    public function presentRequirement(SchoolDietaryRequirement $requirement): array
    {
        return [
            'id' => $requirement->id,
            'requirement_type' => $requirement->requirement_type,
            'description' => $requirement->description,
            'instructions' => $requirement->instructions,
            'is_active' => (bool) $requirement->is_active,
            'effective_from' => $requirement->effective_from?->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    public function presentStudentRequirement(SchoolStudentDietaryRequirement $requirement): array
    {
        return [
            'id' => $requirement->id,
            'student_id' => $requirement->student_id,
            'student_label' => $requirement->student?->display_label,
            'restriction_type' => $requirement->restriction_type,
            'allergen' => $requirement->allergen,
            'ingredients_to_avoid' => $requirement->ingredients_to_avoid,
            'preparation_instructions' => $requirement->preparation_instructions,
            'packaging_instructions' => $requirement->packaging_instructions,
            'cross_contact_instructions' => $requirement->cross_contact_instructions,
            'severity' => $requirement->severity,
            'is_safety_critical' => $requirement->severity === SchoolStudentDietaryRequirement::SEVERITY_SAFETY_CRITICAL,
            'notes' => $requirement->notes,
            'is_active' => (bool) $requirement->is_active,
        ];
    }

    /** @return array<string, mixed> */
    private function groupValues(array $values): array
    {
        $attributes = [];
        foreach (['label', 'grade_level', 'dietary_summary'] as $field) {
            if (array_key_exists($field, $values)) {
                $attributes[$field] = $this->trimOrNull($values[$field]);
            }
        }
        if (array_key_exists('headcount', $values)) {
            $attributes['headcount'] = $values['headcount'] === null || $values['headcount'] === ''
                ? null
                : (int) $values['headcount'];
        }

        return $attributes;
    }

    /** @return array<string, mixed> */
    private function studentValues(array $values): array
    {
        $attributes = [];
        foreach (['school_reference', 'display_label', 'grade_level'] as $field) {
            if (array_key_exists($field, $values)) {
                $attributes[$field] = $this->trimOrNull($values[$field]);
            }
        }
        if (array_key_exists('meal_group_id', $values)) {
            $attributes['meal_group_id'] = $values['meal_group_id'] === null || $values['meal_group_id'] === ''
                ? null
                : (int) $values['meal_group_id'];
        }

        return $attributes;
    }

    /** @return array<string, mixed> */
    private function requirementValues(array $values): array
    {
        $attributes = [];
        foreach (['requirement_type', 'description', 'instructions'] as $field) {
            if (array_key_exists($field, $values)) {
                $attributes[$field] = $this->trimOrNull($values[$field]);
            }
        }
        if (array_key_exists('effective_from', $values)) {
            $attributes['effective_from'] = $values['effective_from'] ?: null;
        }

        return $attributes;
    }

    /** @return array<string, mixed> */
    private function studentRequirementValues(array $values): array
    {
        $attributes = [];
        foreach ([
            'restriction_type', 'allergen', 'ingredients_to_avoid', 'preparation_instructions',
            'packaging_instructions', 'cross_contact_instructions', 'severity', 'notes',
        ] as $field) {
            if (array_key_exists($field, $values)) {
                $attributes[$field] = $this->trimOrNull($values[$field]);
            }
        }

        return $attributes;
    }

    /** @return array<string, array<int, string>> */
    private function subjectLabels(Organisation $school): array
    {
        return [
            SchoolDietaryChangeLog::SUBJECT_STUDENT => $school->students()->pluck('display_label', 'id')->all(),
            SchoolDietaryChangeLog::SUBJECT_GROUP => $school->mealGroups()->pluck('label', 'id')->all(),
            SchoolDietaryChangeLog::SUBJECT_SCHOOL => [$school->id => $school->name],
        ];
    }

    /**
     * Design §5.4: computed at write time. School orders arrive in P14.5, and
     * only an order that carries a dietary snapshot can be affected by a later
     * edit. Phase 14 (P14.5) snapshots the applicable instructions onto each
     * order line at submission, so a change now really can leave an in-flight
     * order untouched. This flags it so the school knows to contact the kitchen
     * for a change to an order that is already in preparation.
     */
    private function affectsSubmittedOrders(Organisation $school, string $subjectType, int $subjectId): bool
    {
        $query = SchoolMealOrderItemDietaryInstruction::query()
            ->whereHas('item.day.order', function ($order) use ($school): void {
                $order->where('organisation_id', $school->id)
                    ->where('status', SchoolMealOrder::STATUS_APPROVED);
            });

        match ($subjectType) {
            SchoolDietaryChangeLog::SUBJECT_STUDENT => $query->where('student_id', $subjectId),
            SchoolDietaryChangeLog::SUBJECT_GROUP => $query->where('source_type', 'group')->where('source_id', $subjectId),
            SchoolDietaryChangeLog::SUBJECT_SCHOOL => $query->where('source_type', 'school'),
            default => $query->whereRaw('1 = 0'),
        };

        return $query->exists();
    }

    private function record(Customer $actor, Organisation $school, string $subjectType, int $subjectId, string $action, ?array $old, ?array $new): void
    {
        SchoolDietaryChangeLog::create([
            'organisation_id' => $school->id,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'actor_customer_id' => $actor->id,
            'action' => $action,
            'changed_fields' => ['old' => $old, 'new' => $new],
            'affects_submitted_orders' => $this->affectsSubmittedOrders($school, $subjectType, $subjectId),
        ]);
    }

    private function assertBelongs(Organisation $school, object $record): void
    {
        if ((int) ($record->organisation_id ?? 0) !== (int) $school->id) {
            abort(404);
        }
    }

    private function assertGroupBelongs(Organisation $school, int|string|null $mealGroupId): void
    {
        if ($mealGroupId === null || $mealGroupId === '') {
            return;
        }

        $exists = SchoolMealGroup::query()
            ->where('organisation_id', $school->id)
            ->whereKey((int) $mealGroupId)
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'meal_group_id' => 'That meal group does not belong to this school.',
            ]);
        }
    }

    private function trimOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
