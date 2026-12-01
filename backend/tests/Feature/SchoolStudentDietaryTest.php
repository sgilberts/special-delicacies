<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\SchoolDietaryChangeLog;
use App\Models\SchoolStudent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesCorporateFixtures;
use Tests\TestCase;

/**
 * Phase 14 (P14.3) — school meal groups, student records and dietary safety.
 *
 * Covers data minimisation, cross-school isolation, role enforcement,
 * allergy-versus-preference separation, the dietary change log and the rule
 * that records are deactivated, never deleted.
 */
class SchoolStudentDietaryTest extends TestCase
{
    use RefreshDatabase, CreatesCorporateFixtures;

    private function school(Customer $owner, string $name = 'Ridge International School'): Organisation
    {
        return $this->corporateOrganisation($owner, $name, OrganisationMembership::ROLE_OWNER, [
            'type' => Organisation::TYPE_SCHOOL,
        ]);
    }

    private function member(Organisation $school, string $role): Customer
    {
        $customer = $this->corporateCustomer('026'.str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT));
        $this->addMember($school, $customer, $role);

        return $customer;
    }

    public function test_a_school_adds_a_meal_group_and_a_minimal_student_record(): void
    {
        $owner = $this->corporateCustomer('0260000001');
        $school = $this->school($owner);
        Sanctum::actingAs($owner);

        $group = $this->postJson("/api/v1/customer/organisations/{$school->id}/school/meal-groups", [
            'label' => 'JHS 1',
            'grade_level' => 'JHS 1',
            'headcount' => 45,
            'dietary_summary' => 'Two vegetarian pupils.',
        ])->assertCreated()->assertJsonPath('data.label', 'JHS 1');

        $student = $this->postJson("/api/v1/customer/organisations/{$school->id}/school/students", [
            'display_label' => 'A.K. — JHS 1',
            'school_reference' => 'S-001',
            'grade_level' => 'JHS 1',
            'meal_group_id' => $group->json('data.id'),
        ])->assertCreated()
            ->assertJsonPath('data.display_label', 'A.K. — JHS 1')
            ->assertJsonPath('data.meal_group', 'JHS 1')
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('school_students', [
            'organisation_id' => $school->id,
            'school_reference' => 'S-001',
            'display_label' => 'A.K. — JHS 1',
        ]);
        $this->assertDatabaseHas('school_dietary_change_log', [
            'organisation_id' => $school->id,
            'subject_type' => SchoolDietaryChangeLog::SUBJECT_GROUP,
            'action' => SchoolDietaryChangeLog::ACTION_CREATED,
        ]);
        $this->assertDatabaseHas('school_dietary_change_log', [
            'organisation_id' => $school->id,
            'subject_type' => SchoolDietaryChangeLog::SUBJECT_STUDENT,
            'subject_id' => $student->json('data.id'),
            'action' => SchoolDietaryChangeLog::ACTION_CREATED,
        ]);

        $listed = $this->getJson("/api/v1/customer/organisations/{$school->id}/school/students")->assertOk();
        $this->assertCount(1, $listed->json('data.students'));
        $this->assertCount(1, $listed->json('data.meal_groups'));
    }

    public function test_student_records_require_a_display_label_and_a_unique_school_reference(): void
    {
        $owner = $this->corporateCustomer('0260000002');
        $school = $this->school($owner);
        $otherSchool = $this->school($this->corporateCustomer('0260000003'), 'Another School');
        Sanctum::actingAs($owner);

        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/students", [
            'school_reference' => 'S-001',
        ])->assertStatus(422)->assertJsonValidationErrors('display_label');

        $payload = ['display_label' => 'K.M. — JHS 2', 'school_reference' => 'S-001'];
        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/students", $payload)->assertCreated();
        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/students", $payload)
            ->assertStatus(422)->assertJsonValidationErrors('school_reference');

        // The same school reference is only unique inside one school.
        Sanctum::actingAs($otherSchool->owner);
        $this->postJson("/api/v1/customer/organisations/{$otherSchool->id}/school/students", $payload)->assertCreated();
    }

    public function test_a_school_cannot_read_or_change_another_schools_students(): void
    {
        $ownerA = $this->corporateCustomer('0260000010');
        $schoolA = $this->school($ownerA, 'School A');
        $ownerB = $this->corporateCustomer('0260000011');
        $schoolB = $this->school($ownerB, 'School B');

        $studentB = SchoolStudent::create([
            'organisation_id' => $schoolB->id,
            'display_label' => 'B.Y. — Basic 3',
        ]);

        Sanctum::actingAs($ownerA);

        $this->getJson("/api/v1/customer/organisations/{$schoolB->id}/school/students")->assertNotFound();
        $this->patchJson("/api/v1/customer/organisations/{$schoolB->id}/school/students/{$studentB->id}", [
            'display_label' => 'Hijacked',
        ])->assertNotFound();
        $this->postJson("/api/v1/customer/organisations/{$schoolB->id}/school/dietary/students/{$studentB->id}/requirements", [
            'restriction_type' => 'allergy',
            'allergen' => 'peanuts',
            'severity' => 'safety_critical',
        ])->assertNotFound();

        $own = $this->getJson("/api/v1/customer/organisations/{$schoolA->id}/school/students")->assertOk();
        $this->assertSame([], $own->json('data.students'));
    }

    public function test_view_only_representatives_can_read_but_not_change_student_records(): void
    {
        $owner = $this->corporateCustomer('0260000020');
        $school = $this->school($owner);
        $representative = $this->member($school, OrganisationMembership::ROLE_SCHOOL_REPRESENTATIVE);
        Sanctum::actingAs($representative);

        $this->getJson("/api/v1/customer/organisations/{$school->id}/school/students")->assertOk();
        $this->getJson("/api/v1/customer/organisations/{$school->id}/school/dietary")->assertOk();

        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/students", [
            'display_label' => 'Should not be created',
        ])->assertForbidden();
        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/meal-groups", [
            'label' => 'Should not be created',
        ])->assertForbidden();
        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/dietary/requirements", [
            'requirement_type' => 'vegetarian',
            'description' => 'Should not be created',
        ])->assertForbidden();

        $this->assertSame(0, SchoolStudent::count());
    }

    public function test_an_allergy_is_a_typed_safety_record_separate_from_a_preference(): void
    {
        $owner = $this->corporateCustomer('0260000030');
        $school = $this->school($owner);
        Sanctum::actingAs($owner);

        $student = SchoolStudent::create([
            'organisation_id' => $school->id,
            'display_label' => 'A.M. — Basic 2',
        ]);

        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/dietary/students/{$student->id}/requirements", [
            'restriction_type' => 'allergy',
            'allergen' => 'peanuts',
            'severity' => 'safety_critical',
            'preparation_instructions' => 'Prepare on a separate board.',
            'packaging_instructions' => 'Seal in a red-labelled box.',
            'cross_contact_instructions' => 'No shared utensils.',
        ])->assertCreated()
            ->assertJsonPath('data.severity', 'safety_critical')
            ->assertJsonPath('data.is_safety_critical', true);

        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/dietary/students/{$student->id}/requirements", [
            'restriction_type' => 'preference',
            'severity' => 'advisory',
            'notes' => 'Prefers no pepper.',
        ])->assertCreated()->assertJsonPath('data.is_safety_critical', false);

        // An allergy must name its allergen.
        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/dietary/students/{$student->id}/requirements", [
            'restriction_type' => 'allergy',
            'severity' => 'safety_critical',
        ])->assertStatus(422)->assertJsonValidationErrors('allergen');

        $overview = $this->getJson("/api/v1/customer/organisations/{$school->id}/school/dietary")->assertOk();
        $records = collect($overview->json('data.student_requirements'));

        $this->assertCount(2, $records);
        $this->assertSame('safety_critical', $records->first()['severity'], 'Safety-critical records must lead the list.');
        $this->assertTrue($records->contains(fn (array $row) => $row['restriction_type'] === 'preference' && $row['severity'] === 'advisory'));

        $listed = $this->getJson("/api/v1/customer/organisations/{$school->id}/school/students")->assertOk();
        $this->assertSame(2, $listed->json('data.students.0.active_dietary_count'));
        $this->assertSame(1, $listed->json('data.students.0.safety_critical_count'));
    }

    public function test_dietary_changes_are_logged_with_actor_and_order_impact(): void
    {
        $owner = $this->corporateCustomer('0260000040');
        $school = $this->school($owner);
        Sanctum::actingAs($owner);

        $student = SchoolStudent::create([
            'organisation_id' => $school->id,
            'display_label' => 'K.O. — JHS 3',
        ]);

        $created = $this->postJson("/api/v1/customer/organisations/{$school->id}/school/dietary/students/{$student->id}/requirements", [
            'restriction_type' => 'intolerance',
            'allergen' => 'milk',
            'severity' => 'advisory',
        ])->assertCreated();

        $this->patchJson("/api/v1/customer/organisations/{$school->id}/school/dietary/students/{$student->id}/requirements/{$created->json('data.id')}", [
            'severity' => 'safety_critical',
            'preparation_instructions' => 'Use lactose-free milk.',
        ])->assertOk();

        $entry = SchoolDietaryChangeLog::query()
            ->where('organisation_id', $school->id)
            ->where('subject_type', SchoolDietaryChangeLog::SUBJECT_STUDENT)
            ->where('subject_id', $student->id)
            ->where('action', SchoolDietaryChangeLog::ACTION_UPDATED)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame($owner->id, $entry->actor_customer_id);
        $this->assertFalse($entry->affects_submitted_orders);
        $this->assertSame('advisory', $entry->changed_fields['old']['severity']);
        $this->assertSame('safety_critical', $entry->changed_fields['new']['severity']);

        $log = $this->getJson("/api/v1/customer/organisations/{$school->id}/school/dietary")->assertOk()->json('data.change_log');
        $this->assertSame('K.O. — JHS 3', $log[0]['subject_label']);
        $this->assertSame($owner->name, $log[0]['actor']);
    }

    public function test_students_and_groups_are_deactivated_never_deleted(): void
    {
        $owner = $this->corporateCustomer('0260000050');
        $school = $this->school($owner);
        Sanctum::actingAs($owner);

        $group = $this->postJson("/api/v1/customer/organisations/{$school->id}/school/meal-groups", [
            'label' => 'Basic 4',
        ])->assertCreated();

        $student = $this->postJson("/api/v1/customer/organisations/{$school->id}/school/students", [
            'display_label' => 'N.A. — Basic 4',
            'meal_group_id' => $group->json('data.id'),
        ])->assertCreated();

        $this->deleteJson("/api/v1/customer/organisations/{$school->id}/school/students/{$student->json('data.id')}")->assertOk();
        $this->deleteJson("/api/v1/customer/organisations/{$school->id}/school/meal-groups/{$group->json('data.id')}")->assertOk();

        $this->assertDatabaseHas('school_students', ['id' => $student->json('data.id'), 'is_active' => false]);
        $this->assertDatabaseHas('school_meal_groups', ['id' => $group->json('data.id'), 'is_active' => false]);
        $this->assertSame(1, SchoolStudent::count());
    }

    public function test_school_wide_requirements_need_no_student_record(): void
    {
        $owner = $this->corporateCustomer('0260000060');
        $school = $this->school($owner);
        Sanctum::actingAs($owner);

        $requirement = $this->postJson("/api/v1/customer/organisations/{$school->id}/school/dietary/requirements", [
            'requirement_type' => 'vegetarian',
            'description' => 'Vegetarian option for 60 pupils',
            'instructions' => 'One vegetarian main per service day.',
            'effective_from' => '2026-12-01',
        ])->assertCreated()
            ->assertJsonPath('data.requirement_type', 'vegetarian')
            ->assertJsonPath('data.effective_from', '2026-12-01');

        $this->postJson("/api/v1/customer/organisations/{$school->id}/school/dietary/requirements", [
            'requirement_type' => 'not-a-type',
            'description' => 'Invalid',
        ])->assertStatus(422)->assertJsonValidationErrors('requirement_type');

        $this->patchJson("/api/v1/customer/organisations/{$school->id}/school/dietary/requirements/{$requirement->json('data.id')}", [
            'is_active' => false,
        ])->assertOk()->assertJsonPath('data.is_active', false);

        $overview = $this->getJson("/api/v1/customer/organisations/{$school->id}/school/dietary")->assertOk();
        $this->assertSame([], $overview->json('data.student_requirements'));
        $this->assertSame('deactivated', $overview->json('data.change_log.0.action'));
    }

    public function test_corporate_organisations_have_no_student_records(): void
    {
        $owner = $this->corporateCustomer('0260000070');
        $corporate = $this->corporateOrganisation($owner, 'Acme Ltd');
        Sanctum::actingAs($owner);

        $this->getJson("/api/v1/customer/organisations/{$corporate->id}/school/students")->assertNotFound();
        $this->getJson("/api/v1/customer/organisations/{$corporate->id}/school/dietary")->assertNotFound();
    }
}
