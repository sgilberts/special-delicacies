<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deployment operations are the durable record of every install, migration and
 * seeder run: what ran, who or what ran it, and how it ended. They also carry
 * the bootstrap completion state, which must exist before any administrator
 * account does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deployment_operations', function (Blueprint $table): void {
            $table->id();
            $table->string('action', 80);
            $table->string('status', 20)->default('running');
            $table->string('actor_type', 20)->default('system');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_label', 160)->nullable();
            $table->string('environment', 40)->nullable();
            $table->text('summary')->nullable();
            $table->text('output')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['action', 'created_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deployment_operations');
    }
};
