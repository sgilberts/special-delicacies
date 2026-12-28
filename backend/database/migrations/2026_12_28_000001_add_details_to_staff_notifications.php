<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive: structured payment facts shown on a staff notification. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_notifications', function (Blueprint $table) {
            $table->json('details')->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('staff_notifications', function (Blueprint $table) {
            $table->dropColumn('details');
        });
    }
};
