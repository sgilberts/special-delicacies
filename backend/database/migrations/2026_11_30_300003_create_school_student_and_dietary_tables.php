<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 14 (P14.3) — school meal groups, students and dietary records.
 *
 * Data minimisation is the governing rule (design §4):
 *
 * - `school_meal_groups` — a class, grade or other grouping. No named children.
 * - `school_students` — only where the school needs individual dietary
 *   tracking. A school's own reference and a display label; never a legal name,
 *   contact detail or credential.
 * - `school_dietary_requirements` — school-wide rules that need no student row.
 * - `school_student_dietary_requirements` — individual records. Allergy is a
 *   dedicated `restriction_type` with a `severity`, never a boolean or a note.
 * - `school_dietary_change_log` — actor, subject, before/after and whether the
 *   change touches an already-submitted order.
 *
 * Additive only: no existing column is altered and the corporate tables are
 * untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_meal_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('label', 120);
            $table->string('grade_level', 60)->nullable();
            $table->unsignedInteger('headcount')->nullable();
            $table->text('dietary_summary')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['organisation_id', 'is_active'], 'school_meal_groups_org_active_index');
        });

        Schema::create('school_students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignId('meal_group_id')->nullable()->constrained('school_meal_groups')->nullOnDelete();
            $table->string('school_reference', 80)->nullable();
            $table->string('display_label', 80);
            $table->string('grade_level', 60)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'school_reference'], 'school_students_org_reference_unique');
            $table->index(['organisation_id', 'is_active'], 'school_students_org_active_index');
            $table->index(['organisation_id', 'meal_group_id'], 'school_students_org_group_index');
        });

        Schema::create('school_dietary_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('requirement_type', 30);
            $table->string('description', 200);
            $table->text('instructions')->nullable();
            $table->boolean('is_active')->default(true);
            $table->date('effective_from')->nullable();
            $table->timestamps();

            $table->index(['organisation_id', 'is_active'], 'school_dietary_requirements_org_active_index');
            $table->index(['organisation_id', 'requirement_type'], 'school_dietary_requirements_org_type_index');
        });

        Schema::create('school_student_dietary_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('school_students')->cascadeOnDelete();
            $table->string('restriction_type', 30);
            $table->string('allergen', 60)->nullable();
            $table->text('ingredients_to_avoid')->nullable();
            $table->text('preparation_instructions')->nullable();
            $table->text('packaging_instructions')->nullable();
            $table->text('cross_contact_instructions')->nullable();
            $table->string('severity', 20)->default('advisory');
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['organisation_id', 'is_active'], 'school_student_dietary_org_active_index');
            $table->index(['student_id', 'is_active'], 'school_student_dietary_student_active_index');
            $table->index(['organisation_id', 'severity'], 'school_student_dietary_org_severity_index');
        });

        Schema::create('school_dietary_change_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('organisations')->cascadeOnDelete();
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            $table->foreignId('actor_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 20);
            $table->json('changed_fields')->nullable();
            $table->boolean('affects_submitted_orders')->default(false);
            $table->timestamps();

            $table->index(['organisation_id', 'created_at'], 'school_dietary_log_org_created_index');
            $table->index(['subject_type', 'subject_id'], 'school_dietary_log_subject_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_dietary_change_log');
        Schema::dropIfExists('school_student_dietary_requirements');
        Schema::dropIfExists('school_dietary_requirements');
        Schema::dropIfExists('school_students');
        Schema::dropIfExists('school_meal_groups');
    }
};
