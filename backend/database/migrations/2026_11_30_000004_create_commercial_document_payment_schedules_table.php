<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11B.6.5 — configurable payment schedules and deposit terms for
 * commercial documents. Rows describe a planned instalment; they are never
 * payments and never mark an instalment as paid on their own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_document_payment_schedules', function (Blueprint $table) {
            $table->id();
            // Explicit short constraint names: MySQL caps identifiers at 64 characters.
            $table->unsignedBigInteger('commercial_document_id');
            $table->foreign('commercial_document_id', 'cd_payment_schedule_document_foreign')
                ->references('id')
                ->on('commercial_documents')
                ->restrictOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->string('kind', 20)->default('instalment');
            $table->date('due_date')->nullable();
            $table->decimal('percentage', 7, 4)->nullable();
            $table->decimal('amount', 14, 2);
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['commercial_document_id', 'position'], 'cd_payment_schedule_position_unique');
            $table->index(['commercial_document_id', 'due_date'], 'cd_payment_schedule_due_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_document_payment_schedules');
    }
};
