<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GitHub synchronisation and build operations join the existing operation
 * history rather than creating a second log: the deployment page shows
 * installs, migrations, seeders, syncs and builds in one table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployment_operations', function (Blueprint $table): void {
            $table->unsignedBigInteger('environment_id')->nullable()->after('environment');
            $table->string('reference', 160)->nullable()->after('environment_id');
            $table->string('previous_commit', 64)->nullable()->after('reference');
            $table->string('new_commit', 64)->nullable()->after('previous_commit');
            $table->unsignedInteger('duration_ms')->nullable()->after('finished_at');
            $table->text('error')->nullable()->after('output');

            $table->index('environment_id');
        });
    }

    public function down(): void
    {
        Schema::table('deployment_operations', function (Blueprint $table): void {
            $table->dropIndex(['environment_id']);
            $table->dropColumn(['environment_id', 'reference', 'previous_commit', 'new_commit', 'duration_ms', 'error']);
        });
    }
};
