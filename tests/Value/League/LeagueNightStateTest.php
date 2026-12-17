<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\League;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\League\LeagueNightState;

final class LeagueNightStateTest extends TestCase
{
    #[DataProvider('published')]
    public function testAPublishedNightAsksForItsMissingTimesForTwoWeeks(string $day, int $withResult, LeagueNightState $expected): void
    {
        self::assertSame($expected, LeagueNightState::of(published: true, started: true, entries: 12, withResult: $withResult, day: $day, today: '2026-10-15'));
    }

    /**
     * @return iterable<string, array{string, int, LeagueNightState}>
     */
    public static function published(): iterable
    {
        yield 'tonight, everybody is in' => ['2026-10-15', 12, LeagueNightState::Published];
        yield 'tonight, one missing' => ['2026-10-15', 11, LeagueNightState::Incomplete];
        yield 'two weeks ago' => ['2026-10-01', 11, LeagueNightState::Incomplete];
        // Somebody who never came
        yield 'longer ago' => ['2026-09-30', 11, LeagueNightState::Published];
    }
}
