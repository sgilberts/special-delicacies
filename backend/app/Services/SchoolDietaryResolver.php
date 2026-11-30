<?php

namespace App\Services;

use App\Models\Organisation;
use App\Models\SchoolDietaryRequirement;
use App\Models\SchoolMealGroup;
use App\Models\SchoolStudent;
use App\Models\SchoolStudentDietaryRequirement;

/**
 * Phase 14 (P14.5) — resolve the dietary instructions that apply to one school
 * order line, and freeze them as a snapshot.
 *
 * Inheritance (design §5):
 *
 *   school-wide → meal group → individual student
 *
 * The result is the **union** of every applicable record. Nothing is ever
 * discarded, deduplicated away or silently resolved: a conservative, additive
 * rule is the only safe handling when two records overlap, because a school's
 * allergy record and its vegetarian rule are both true at the same time. When
 * several safety-critical records apply, all of them are kept and the kitchen
 * receives each one separately.
 *
 * Severity is never inferred from a free note. A school-wide `restriction`, or
 * any individual record stored as `safety_critical`, is a safety warning;
 * everything else is advisory. The application never claims a meal is safe.
 */
class SchoolDietaryResolver
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function instructionsFor(Organisation $school, ?SchoolMealGroup $group = null, ?SchoolStudent $student = null): array
    {
        $rows = [];

        foreach ($this->schoolRequirements($school) as $requirement) {
            $rows[] = [
                'source_type' => 'school',
                'source_id' => $requirement->id,
                'student_id' => null,
                'subject_label' => 'School-wide',
                'restriction_type' => $requirement->requirement_type,
                'allergen' => null,
                'severity' => $requirement->requirement_type === SchoolDietaryRequirement::TYPE_RESTRICTION
                    ? 'safety_critical'
                    : 'advisory',
                'ingredients_to_avoid' => null,
                'preparation_instructions' => $requirement->requirement_type === SchoolDietaryRequirement::TYPE_PREPARATION ? $requirement->instructions : null,
                'packaging_instructions' => $requirement->requirement_type === SchoolDietaryRequirement::TYPE_PACKAGING ? $requirement->instructions : null,
                'cross_contact_instructions' => null,
                'notes' => trim($requirement->description.' '.($requirement->instructions ?? '')),
            ];
        }

        if ($group && trim((string) $group->dietary_summary) !== '') {
            $rows[] = [
                'source_type' => 'group',
                'source_id' => $group->id,
                'student_id' => null,
                'subject_label' => $group->label,
                'restriction_type' => 'preference',
                'allergen' => null,
                'severity' => 'advisory',
                'ingredients_to_avoid' => null,
                'preparation_instructions' => null,
                'packaging_instructions' => null,
                'cross_contact_instructions' => null,
                'notes' => $group->dietary_summary,
            ];
        }

        foreach ($this->studentInstructions($school, $group, $student) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The line's dietary profile: a safety warning outranks a preference. The
     * snapshot rows remain the authoritative detail.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function profileFor(array $rows): string
    {
        foreach ($rows as $row) {
            if (($row['severity'] ?? null) === 'safety_critical') {
                return 'allergy_specific';
            }
        }
        foreach ($rows as $row) {
            if (($row['restriction_type'] ?? null) === SchoolDietaryRequirement::TYPE_VEGETARIAN) {
                return 'vegetarian';
            }
        }

        return 'standard';
    }

    /**
     * Individual records for the students an order line covers. A line
     * allocated to one student covers that student; a line allocated to a class
     * covers every active student in the class; a whole-school line covers no
     * named child, so no child's allergy is attached to a shared quantity.
     *
     * @return array<int, array<string, mixed>>
     */
    public function studentInstructions(Organisation $school, ?SchoolMealGroup $group = null, ?SchoolStudent $student = null): array
    {
        if ($student) {
            return $this->requirementsFor($school, $student);
        }

        if (! $group) {
            return [];
        }

        $rows = [];
        $students = SchoolStudent::query()
            ->where('organisation_id', $school->id)
            ->where('meal_group_id', $group->id)
            ->where('is_active', true)
            ->orderBy('display_label')
            ->get();

        foreach ($students as $child) {
            foreach ($this->requirementsFor($school, $child) as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Active school-wide requirements that are effective today.
     *
     * @return \Illuminate\Support\Collection<int, SchoolDietaryRequirement>
     */
    private function schoolRequirements(Organisation $school)
    {
        return SchoolDietaryRequirement::query()
            ->where('organisation_id', $school->id)
            ->where('is_active', true)
            ->where(function ($query): void {
                $query->whereNull('effective_from')->orWhereDate('effective_from', '<=', today());
            })
            ->orderBy('requirement_type')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function requirementsFor(Organisation $school, SchoolStudent $student): array
    {
        $records = SchoolStudentDietaryRequirement::query()
            ->where('organisation_id', $school->id)
            ->where('student_id', $student->id)
            ->where('is_active', true)
            ->orderByRaw("case when severity = 'safety_critical' then 0 else 1 end")
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($records as $requirement) {
            $rows[] = [
                'source_type' => 'student',
                'source_id' => $requirement->id,
                'student_id' => $student->id,
                'subject_label' => $student->display_label,
                'restriction_type' => $requirement->restriction_type,
                'allergen' => $requirement->allergen,
                'severity' => $requirement->severity,
                'ingredients_to_avoid' => $requirement->ingredients_to_avoid,
                'preparation_instructions' => $requirement->preparation_instructions,
                'packaging_instructions' => $requirement->packaging_instructions,
                'cross_contact_instructions' => $requirement->cross_contact_instructions,
                'notes' => $requirement->notes,
            ];
        }

        return $rows;
    }
}
