<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deployment environments the Sync & Build Manager may operate on.
 *
 * Every environment names its own directories: a ServBay install on Windows,
 * a shared-hosting account and a VPS do not share a layout, so nothing here
 * assumes one. The agent columns describe how the server reaches that host:
 * `local` (agent in this server process), `ssh` (restricted SSH commands) or
 * `http` (the signed agent package running on the host).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deployment_environments', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            // local_servbay | local_other | shared_hosting | vps | staging | production
            $table->string('type', 30)->default('local_other');
            // local | ssh | http
            $table->string('agent_mode', 20)->default('local');
            $table->string('endpoint', 255)->nullable();
            $table->unsignedSmallInteger('agent_port')->nullable();
            $table->string('ssh_user', 80)->nullable();
            // Encrypted by the model cast.
            $table->text('ssh_private_key')->nullable();
            // Shared secret for the signed HTTP agent; encrypted by the cast.
            $table->text('agent_token')->nullable();
            $table->string('project_dir', 500);
            $table->string('frontend_dir', 500)->nullable();
            $table->string('backend_dir', 500)->nullable();
            $table->string('branch', 160)->default('main');
            $table->string('repository_url', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('connection_status', 20)->default('unknown');
            $table->string('connection_detail', 500)->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamp('last_build_at')->nullable();
            $table->string('last_build_status', 20)->nullable();
            $table->string('last_build_scope', 20)->nullable();
            $table->string('deployed_commit', 64)->nullable();
            $table->timestamp('deployed_commit_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deployment_environments');
    }
};
