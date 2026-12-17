<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results\League;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeagueSeasonFacts;

/**
 * The season facts box of a public league page (LeagueSeasonFacts::fromRows()): dates from the weeks (their own day,
 * else their first night's local day), the weekday and time only when every night with a known start shares them -
 * in each night's own zone - and at most three places.
 */
final class LeagueSeasonFactsTest extends TestCase
{
    public function testNightsInTheirOwnZonesShareAWeekdayAndTime(): void
    {
        $facts = LeagueSeasonFacts::fromRows(
            [['id' => 'w1', 'starts_on' => null], ['id' => 'w2', 'starts_on' => '2026-12-10']],
            [
                // 18:30 in Toronto = 23:30 UTC; 18:30 in Prague = 17:30 UTC - both Thursdays at 18:30 locally
                self::night('w1', '2026-12-03T23:30:00', 'America/Toronto'),
                self::night('w2', '2026-12-10T17:30:00', 'Europe/Prague'),
                // Only the day is known (noon placeholder) - it never decides the time
                self::night('w2', '2026-12-11T11:00:00', 'Europe/Prague', timeKnown: false),
            ],
            teams: 21,
            divisions: 2,
            teamsInTables: 19,
        );

        self::assertSame(4, $facts->weekday);
        self::assertSame('18:30', $facts->time);
        self::assertSame('2026-12-03', $facts->firstDay?->format('Y-m-d'), 'the first night\'s local day, not its UTC day');
        self::assertSame('2026-12-10', $facts->lastDay?->format('Y-m-d'));
        self::assertSame(2, $facts->weeks);
        self::assertSame([21, 19], [$facts->teams, $facts->teamsInTables]);
        self::assertSame(2, $facts->divisions);
    }

    public function testNightsAtDifferentTimesShowNoTimeAndPlacesAreCapped(): void
    {
        $facts = LeagueSeasonFacts::fromRows(
            [['id' => 'w1', 'starts_on' => '2026-12-01']],
            [
                self::night('w1', '2026-12-01T17:00:00', 'Europe/Prague', 'Hall A'),
                self::night('w1', '2026-12-01T18:00:00', 'Europe/Prague', 'Hall B'),
                self::night('w1', '2026-12-02T17:00:00', 'Europe/Prague', 'Hall A'),
                self::night('w1', '2026-12-03T17:00:00', 'Europe/Prague', 'Hall C'),
                self::night('w1', '2026-12-04T17:00:00', 'Europe/Prague', 'Hall D'),
            ],
            teams: 0,
            divisions: 0,
            teamsInTables: 0,
        );

        self::assertNull($facts->weekday);
        self::assertNull($facts->time);
        self::assertSame(['Hall A', 'Hall B', 'Hall C'], $facts->places);
        self::assertTrue($facts->morePlaces);
    }

    public function testASeasonWithoutDatesHasNone(): void
    {
        $facts = LeagueSeasonFacts::fromRows([['id' => 'w1', 'starts_on' => null]], [], teams: 3, divisions: 0, teamsInTables: 3);

        self::assertNull($facts->firstDay);
        self::assertNull($facts->weekday);
        self::assertSame([], $facts->places);
        self::assertSame(1, $facts->weeks);
    }

    /**
     * @return array{week_id: string, starts_at: string, timezone: null|string, country: null|string, series_country: null|string, time_known: bool, place: null|string}
     */
    private static function night(string $weekId, string $startsAtUtc, string $zone, null|string $place = null, bool $timeKnown = true): array
    {
        return ['week_id' => $weekId, 'starts_at' => $startsAtUtc, 'timezone' => $zone, 'country' => null, 'series_country' => null, 'time_known' => $timeKnown, 'place' => $place];
    }
}
