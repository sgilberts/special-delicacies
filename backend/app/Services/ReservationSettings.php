<?php

namespace App\Services;

use App\Models\RestaurantSetting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Phase 15 — reads the reservation policy from the existing restaurant settings
 * store. No policy is hardcoded in application logic; every value below is an
 * owner-editable setting and is surfaced in the admin reservation settings.
 *
 * Values shipped in ReservationSeeder are explicitly marked provisional in the
 * Phase 15 design document until the owner approves them.
 */
class ReservationSettings
{
    public const GROUP = 'reservations';

    public const KEY_HOLD_MINUTES = 'reservation_hold_minutes';
    public const KEY_BUFFER_MINUTES = 'reservation_buffer_minutes';
    public const KEY_MIN_ADVANCE_MINUTES = 'reservation_min_advance_minutes';
    public const KEY_MAX_DAYS_AHEAD = 'reservation_max_days_ahead';
    public const KEY_MIN_DURATION_MINUTES = 'reservation_min_duration_minutes';
    public const KEY_MAX_DURATION_MINUTES = 'reservation_max_duration_minutes';
    public const KEY_MAX_VENUE_DAYS = 'reservation_max_venue_days';
    public const KEY_CANCELLATION_DEADLINE_HOURS = 'reservation_cancellation_deadline_hours';

    // Whole-venue configuration. Capacity 0 means "not configured yet" and is
    // reported as such; a positive value is enforced on every venue booking.
    public const KEY_VENUE_NAME = 'venue_name';
    public const KEY_VENUE_DESCRIPTION = 'venue_description';
    public const KEY_VENUE_CAPACITY = 'venue_capacity';
    public const KEY_VENUE_BOOKING_ENABLED = 'venue_booking_enabled';
    public const KEY_VENUE_IMAGE_PATH = 'venue_image_path';

    public function value(string $key, string $default = ''): string
    {
        return (string) RestaurantSetting::getValue($key, $default);
    }

    public function int(string $key, int $default): int
    {
        $value = RestaurantSetting::getValue($key);
        return is_numeric($value) ? (int) $value : $default;
    }

    public function bool(string $key, bool $default): bool
    {
        $value = RestaurantSetting::getValue($key);
        if ($value === null || $value === '') {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Persisted whole-venue configuration shown on the public reservation page.
     * Every value is owner-editable; nothing here is hardcoded in the client.
     */
    public function venue(): array
    {
        $imagePath = $this->value(self::KEY_VENUE_IMAGE_PATH);

        return [
            'name' => $this->value(self::KEY_VENUE_NAME, 'Whole venue'),
            'description' => $this->value(self::KEY_VENUE_DESCRIPTION),
            'capacity' => max(0, $this->int(self::KEY_VENUE_CAPACITY, 0)),
            'booking_enabled' => $this->bool(self::KEY_VENUE_BOOKING_ENABLED, true),
            'image_url' => $imagePath !== '' ? \Illuminate\Support\Facades\Storage::disk('public')->url($imagePath) : null,
        ];
    }

    public function venueCapacity(): int
    {
        return max(0, $this->int(self::KEY_VENUE_CAPACITY, 0));
    }

    public function venueBookingEnabled(): bool
    {
        return $this->bool(self::KEY_VENUE_BOOKING_ENABLED, true);
    }

    public function timezone(): string
    {
        return $this->value('timezone', (string) config('app.timezone', 'Africa/Accra')) ?: 'Africa/Accra';
    }

    public function holdMinutes(): int
    {
        return max(1, $this->int(self::KEY_HOLD_MINUTES, 30));
    }

    public function bufferMinutes(): int
    {
        return max(0, $this->int(self::KEY_BUFFER_MINUTES, 0));
    }

    public function minAdvanceMinutes(): int
    {
        return max(0, $this->int(self::KEY_MIN_ADVANCE_MINUTES, 0));
    }

    public function maxDaysAhead(): int
    {
        return max(1, $this->int(self::KEY_MAX_DAYS_AHEAD, 365));
    }

    public function minDurationMinutes(): int
    {
        return max(15, $this->int(self::KEY_MIN_DURATION_MINUTES, 60));
    }

    public function maxDurationMinutes(): int
    {
        // 24 hours (1440 minutes) is the approved maximum booking length.
        return max($this->minDurationMinutes(), $this->int(self::KEY_MAX_DURATION_MINUTES, 1440));
    }

    public function maxVenueDays(): int
    {
        return max(1, $this->int(self::KEY_MAX_VENUE_DAYS, 30));
    }

    public function cancellationDeadlineHours(): int
    {
        return max(0, $this->int(self::KEY_CANCELLATION_DEADLINE_HOURS, 24));
    }

    /**
     * Opening hours parsed from the existing `operating_hours` setting
     * ("11:00 - 22:00"). Falls back to no restriction only when unset/invalid.
     *
     * @return array{open: string, close: string}|null
     */
    public function openingHours(): ?array
    {
        $raw = RestaurantSetting::getValue('operating_hours');
        if (! is_string($raw) || ! preg_match('/^\s*(\d{1,2}:\d{2})\s*-\s*(\d{1,2}:\d{2})\s*$/', $raw, $matches)) {
            return null;
        }

        return ['open' => $this->normaliseTime($matches[1]), 'close' => $this->normaliseTime($matches[2])];
    }

    /** Interpret a booking date/time in the restaurant timezone. */
    public function at(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse(trim($date.' '.$time), $this->timezone());
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone());
    }

    /** The policy summary shown to customers and staff. */
    public function publicPolicy(): array
    {
        return [
            'timezone' => $this->timezone(),
            'opening_hours' => $this->openingHours(),
            'min_advance_minutes' => $this->minAdvanceMinutes(),
            'max_days_ahead' => $this->maxDaysAhead(),
            'min_duration_minutes' => $this->minDurationMinutes(),
            'max_duration_minutes' => $this->maxDurationMinutes(),
            'hold_minutes' => $this->holdMinutes(),
            'buffer_minutes' => $this->bufferMinutes(),
            'max_venue_days' => $this->maxVenueDays(),
            'cancellation_deadline_hours' => $this->cancellationDeadlineHours(),
            'venue' => $this->venue(),
        ];
    }

    private function normaliseTime(string $time): string
    {
        [$hours, $minutes] = explode(':', $time);
        return str_pad((string) ((int) $hours), 2, '0', STR_PAD_LEFT).':'.$minutes;
    }

    /** CarbonInterface helper for callers that only need a comparison value. */
    public function toAppTimezone(CarbonInterface $moment): CarbonInterface
    {
        return $moment->setTimezone((string) config('app.timezone', 'Africa/Accra'));
    }
}
