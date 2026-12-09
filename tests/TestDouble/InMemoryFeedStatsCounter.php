<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Services\HomeFeed\FeedStatsCounter;

/**
 * The feed counters without Redis (CI runs none): kept in the process, so they survive the test browser's kernel reboots
 */
final class InMemoryFeedStatsCounter implements FeedStatsCounter
{
    /**
     * @var array<string, array<string, int>>
     */
    private static array $days = [];

    public function add(DateTimeImmutable $day, array $increments): void
    {
        $key = $day->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');

        foreach ($increments as $field => $count) {
            self::$days[$key][$field] = (self::$days[$key][$field] ?? 0) + $count;
        }
    }

    public function totals(DateTimeImmutable $day): array
    {
        return self::$days[$day->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d')] ?? [];
    }

    public static function clear(): void
    {
        self::$days = [];
    }
}
