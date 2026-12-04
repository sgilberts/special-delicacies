<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff notification centre.
 *
 * Additive only: one new table. A row is the staff recipient's own copy of a
 * business event that already happened; deleting it never touches the order,
 * reservation, invoice, payment, refund or customer it describes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('category', 32);
            $table->string('event', 64);
            $table->string('title', 160);
            $table->text('body')->nullable();
            $table->string('subject_type', 60)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_reference', 64)->nullable();
            $table->string('action_path')->nullable();
            $table->string('action_label', 60)->nullable();
            $table->timestamp('read_at')->nullable();
            // One row per recipient per business milestone.
            $table->string('dedupe_key', 191)->unique();
            $table->timestamps();

            $table->index(['user_id', 'read_at', 'created_at']);
            $table->index(['user_id', 'category', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_notifications');
    }
};
