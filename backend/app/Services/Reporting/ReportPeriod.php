<?php

namespace App\Services\Reporting;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Phase 19 — the reporting date window.
 *
 * Every report resolves its window through this class so that inclusive
 * boundaries, the business timezone and the previous-period comparison stay
 * consistent across reports.
 *
 * `from`/`to` are calendar dates in the application timezone. Report queries
 * compare date columns against these strings and timestamp columns against the
 * start of the first day and the end of the last day.
 */
final class ReportPeriod
{
    public const PRESETS = ['today', 'this_week', 'this_month', 'this_quarter', 'custom'];

    private function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly string $preset,
    ) {
    }

    public static function fromRequest(array $input): self
    {
        $timezone = (string) config('app.timezone', 'Africa/Accra');
        $preset = (string) ($input['preset'] ?? 'this_month');
        $today = CarbonImmutable::now($timezone)->startOfDay();

        switch ($preset) {
            case 'today':
                $from = $today;
                $to = $today;
                break;
            case 'this_week':
                $from = $today->startOfWeek(CarbonImmutable::MONDAY);
                $to = $today->endOfWeek(CarbonImmutable::SUNDAY)->startOfDay();
                break;
            case 'this_month':
                $from = $today->startOfMonth();
                $to = $today->endOfMonth()->startOfDay();
                break;
            case 'this_quarter':
                $from = $today->startOfQuarter();
                $to = $today->endOfQuarter()->startOfDay();
                break;
            case 'custom':
                $from = self::parseDate($input['from'] ?? null, $timezone);
                $to = self::parseDate($input['to'] ?? null, $timezone);
                break;
            default:
                throw ValidationException::withMessages(['preset' => 'Choose a supported reporting period.']);
        }

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages(['from' => 'The reporting period must start on or before the date it ends.']);
        }

        return new self($from, $to, $preset);
    }

    /** Number of calendar days in the window, both ends inclusive. */
    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    /** The immediately preceding window of equal duration. */
    public function previous(): self
    {
        $to = $this->from->subDay();

        return new self($to->subDays($this->days() - 1), $to, 'previous');
    }

    public function startDate(): string
    {
        return $this->from->toDateString();
    }

    public function endDate(): string
    {
        return $this->to->toDateString();
    }

    public function startDateTime(): string
    {
        return $this->from->startOfDay()->toDateTimeString();
    }

    public function endDateTime(): string
    {
        return $this->to->endOfDay()->toDateTimeString();
    }

    public function label(): string
    {
        return $this->from->format('j M Y').' – '.$this->to->format('j M Y');
    }

    /** @return array<string, mixed> */
    public function meta(): array
    {
        return [
            'preset' => $this->preset,
            'from' => $this->startDate(),
            'to' => $this->endDate(),
            'label' => $this->label(),
            'days' => $this->days(),
            'timezone' => (string) config('app.timezone', 'Africa/Accra'),
            'previous' => [
                'from' => $this->previous()->startDate(),
                'to' => $this->previous()->endDate(),
                'label' => $this->previous()->label(),
            ],
        ];
    }

    private static function parseDate(mixed $value, string $timezone): CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw ValidationException::withMessages(['from' => 'Choose a start date and an end date for a custom period.']);
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone);

        if (! $date) {
            throw ValidationException::withMessages(['from' => 'Choose a valid start date and end date.']);
        }

        return $date;
    }
}
