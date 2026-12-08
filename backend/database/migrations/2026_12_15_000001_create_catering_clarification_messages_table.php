<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The persistent conversation attached to a catering clarification.
 *
 * A catering request already records the single clarification message the
 * restaurant asked for. Customers had no way to answer it, so this additive
 * table keeps both sides of the conversation in order without changing the
 * existing request row or its status history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catering_clarification_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_request_id')->constrained('catering_requests')->cascadeOnDelete();
            // customer | staff | system
            $table->string('author_type', 20);
            $table->unsignedBigInteger('author_id')->nullable();
            // The name is snapshotted so the thread still reads correctly if the
            // account is later renamed or deactivated.
            $table->string('author_name', 120)->nullable();
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            // Explicit short name: the auto-generated one exceeds MySQL's
            // 64-character identifier limit and fails the migration.
            $table->index(['catering_request_id', 'created_at'], 'catering_clarification_thread_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catering_clarification_messages');
    }
};
