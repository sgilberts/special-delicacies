<?php

namespace Database\Seeders;

use App\Models\ReservationCategory;
use App\Models\RestaurantSetting;
use App\Services\ReservationSettings;
use Illuminate\Database\Seeder;

/**
 * Phase 15 — neutral starting configuration for reservations.
 *
 * These values are PROVISIONAL and documented as owner decisions in
 * docs/PHASE-15-RESERVATIONS-AND-VENUE-BOOKING-DESIGN.md. They are only
 * defaults: `firstOrCreate` never overwrites a value the owner has changed.
 * In particular no deposit percentage is imposed — every category starts at
 * 0% until the owner configures its default.
 */
class ReservationSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            [ReservationSettings::KEY_HOLD_MINUTES, '30'],
            [ReservationSettings::KEY_BUFFER_MINUTES, '0'],
            [ReservationSettings::KEY_MIN_ADVANCE_MINUTES, '0'],
            [ReservationSettings::KEY_MAX_DAYS_AHEAD, '365'],
            [ReservationSettings::KEY_MIN_DURATION_MINUTES, '60'],
            [ReservationSettings::KEY_MAX_DURATION_MINUTES, '1440'],
            [ReservationSettings::KEY_MAX_VENUE_DAYS, '30'],
            [ReservationSettings::KEY_CANCELLATION_DEADLINE_HOURS, '24'],
        ];

        foreach ($settings as [$key, $value]) {
            RestaurantSetting::firstOrCreate(
                ['key' => $key],
                ['value' => $value, 'group' => ReservationSettings::GROUP],
            );
        }

        $categories = [
            [
                'code' => ReservationCategory::CODE_TABLE,
                'name' => 'Table reservation',
                'description' => 'Reserve one or more tables in the dining room.',
                'pricing_mode' => ReservationCategory::PRICING_QUOTE,
                'deposit_percentage' => '0.00',
                'requires_approval' => false,
                'display_order' => 1,
            ],
            [
                'code' => ReservationCategory::CODE_SEATING_AREA,
                'name' => 'Seating area booking',
                'description' => 'Reserve a designated area of the restaurant.',
                'pricing_mode' => ReservationCategory::PRICING_QUOTE,
                'deposit_percentage' => '0.00',
                'requires_approval' => false,
                'display_order' => 2,
            ],
            [
                'code' => ReservationCategory::CODE_WHOLE_VENUE,
                'name' => 'Whole venue booking',
                'description' => 'Exclusive use of the restaurant, including multi-day events.',
                'pricing_mode' => ReservationCategory::PRICING_QUOTE,
                'deposit_percentage' => '0.00',
                'requires_approval' => true,
                'display_order' => 3,
            ],
        ];

        foreach ($categories as $category) {
            ReservationCategory::firstOrCreate(['code' => $category['code']], $category);
        }
    }
}
