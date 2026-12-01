<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 22 — the starter recipe categories.
 *
 * Categories are a controlled, editable list; seeding them keeps the register
 * usable without inventing a policy. No recipe, version or ingredient is seeded.
 */
return new class extends Migration
{
    private const CATEGORIES = [
        ['Sauces & Bases', 'sauces-bases', 'Stews, soups, gravies and base preparations'],
        ['Mains', 'mains', 'Main dishes served on their own or with a side'],
        ['Sides & Accompaniments', 'sides', 'Rice, plantain, salad and other accompaniments'],
        ['Pastries & Desserts', 'pastries-desserts', 'Baked goods, cakes and desserts'],
        ['Drinks & Beverages', 'drinks', 'Juices, cocktails and hot drinks'],
    ];

    public function up(): void
    {
        foreach (self::CATEGORIES as $index => [$name, $slug, $description]) {
            DB::table('recipe_categories')->updateOrInsert(
                ['slug' => $slug],
                [
                    'name' => $name,
                    'description' => $description,
                    'sort_order' => $index + 1,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    public function down(): void
    {
        DB::table('recipe_categories')->whereIn('slug', array_column(self::CATEGORIES, 1))->delete();
    }
};
