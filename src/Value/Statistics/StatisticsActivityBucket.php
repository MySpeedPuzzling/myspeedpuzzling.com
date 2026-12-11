<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Statistics;

use DateTimeImmutable;

/**
 * One bar of the activity chart: a day, a month or a year (StatisticsPeriod::granularity())
 */
readonly final class StatisticsActivityBucket
{
    /**
     * @param 'day'|'month'|'year' $granularity
     */
    public function __construct(
        public string $granularity,
        public DateTimeImmutable $start,
        public int $solves,
        public int $seconds,
        public int $pieces,
    ) {
    }

    public function key(): string
    {
        return self::keyOf($this->granularity, $this->start);
    }

    /**
     * @param 'day'|'month'|'year' $granularity
     */
    public static function keyOf(string $granularity, DateTimeImmutable $date): string
    {
        return $date->format(match ($granularity) {
            'day' => 'Y-m-d',
            'month' => 'Y-m',
            'year' => 'Y',
        });
    }
}
