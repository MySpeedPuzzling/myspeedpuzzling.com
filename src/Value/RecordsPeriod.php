<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * The period chips of Records (docs/features/leaderboards.md "Records"). The presets are free; a custom range is a
 * members' filter (RecordsFilter). Calendar years and "the last 12 months" count by the solve day.
 */
enum RecordsPeriod: string
{
    case AllTime = 'all';
    case ThisYear = 'this-year';
    case LastYear = 'last-year';
    case Last12Months = 'last-12-months';
    case Custom = 'custom';

    /**
     * [from, to) of a preset - null for all time and for the custom range (its dates come from the request)
     *
     * @return null|array{from: DateTimeImmutable, to: DateTimeImmutable}
     */
    public function presetRange(DateTimeImmutable $now): null|array
    {
        $year = (int) $now->format('Y');
        $today = $now->setTime(0, 0);

        return match ($this) {
            self::ThisYear => ['from' => $today->setDate($year, 1, 1), 'to' => $today->setDate($year + 1, 1, 1)],
            self::LastYear => ['from' => $today->setDate($year - 1, 1, 1), 'to' => $today->setDate($year, 1, 1)],
            self::Last12Months => ['from' => $today->modify('-12 months'), 'to' => $today->modify('+1 day')],
            self::AllTime, self::Custom => null,
        };
    }
}
