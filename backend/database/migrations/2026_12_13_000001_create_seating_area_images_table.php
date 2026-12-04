<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seating-area gallery images. Binaries live on the configured filesystem
 * disk; only the relative storage path is persisted here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seating_area_images', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('seating_area_id')->constrained('seating_areas')->cascadeOnDelete();
            $table->string('path');
            $table->unsignedInteger('display_order')->default(0);
            $table->timestamps();

            $table->index(['seating_area_id', 'display_order'], 'seating_area_images_area_order_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seating_area_images');
    }
};
