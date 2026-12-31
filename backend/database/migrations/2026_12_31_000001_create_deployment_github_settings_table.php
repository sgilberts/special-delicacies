<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GitHub connection for the Sync & Build Manager.
 *
 * One row holds the repository coordinates and the credential. The token
 * column is encrypted by the model's `encrypted` cast, so the value is never
 * stored in plain text and never returned by the API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deployment_github_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('repository_owner', 120)->default('sgilberts');
            $table->string('repository_name', 160)->default('special-delicacies');
            $table->string('repository_url', 255)->default('https://github.com/sgilberts/special-delicacies.git');
            $table->string('branch', 160)->default('main');
            $table->string('auth_method', 20)->default('token');
            // Encrypted at rest by the model cast; never serialised.
            $table->text('token')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->boolean('last_test_ok')->default(false);
            $table->string('last_test_message', 500)->nullable();
            $table->string('last_fetched_commit', 64)->nullable();
            $table->string('last_fetched_commit_message', 500)->nullable();
            $table->timestamp('last_fetched_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deployment_github_settings');
    }
};
