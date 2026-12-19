<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results\League;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeagueSeasonFacts;

/**
 * The season facts box of a public league page (LeagueSeasonFacts::fromRows()): dates from the weeks (their own day,
 * else their first night's local day), the weekday and time only when every night shares them - in
 * each night's own zone - and the dates really are weekly; at most three places.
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
                self::night('w2', '2026-12-17T17:30:00', 'Europe/Prague'),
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

    /**
     * "Every Saturday from 12:30" is said only when it is true as written.
     *
     * @param list<string> $dates
     */
    #[DataProvider('seasons')]
    public function testEveryIsSaidOfAWeeklySeasonOnly(array $dates, bool $weekly): void
    {
        $facts = self::factsOf(array_map(static fn (string $date): array => self::night('w', (new DateTimeImmutable($date . ' 12:30', new DateTimeZone('Europe/Bucharest')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'), 'Europe/Bucharest'), $dates));

        self::assertSame($weekly ? [6, '12:30'] : [null, null], [$facts->weekday, $facts->time]);
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function seasons(): iterable
    {
        yield 'weekly, over the change of the clocks' => [['2026-10-17', '2026-10-24', '2026-10-31', '2026-11-07'], true];
        yield 'two divisions on the same dates' => [['2026-10-03', '2026-10-03', '2026-10-10', '2026-10-10', '2026-10-17', '2026-10-17'], true];
        yield 'weekly with a holiday break' => [['2026-12-05', '2026-12-12', '2026-12-19', '2027-01-09', '2027-01-16', '2027-01-23'], true];
        yield 'weekly, one week skipped' => [['2026-10-03', '2026-10-10', '2026-10-17', '2026-10-31'], true];
        yield 'three dates, one of two steps longer' => [['2026-10-03', '2026-10-10', '2026-10-24'], false];
        yield 'fortnightly' => [['2026-10-03', '2026-10-17', '2026-10-31', '2026-11-14'], false];
        yield 'monthly, always a Saturday' => [['2026-01-10', '2026-02-07', '2026-03-07', '2026-04-11', '2026-05-09'], false];
        yield 'the first two Saturdays of a month' => [['2026-10-03', '2026-10-10', '2026-11-07', '2026-11-14', '2026-12-05', '2026-12-12'], false];
        yield 'two series with months between' => [['2026-03-07', '2026-03-14', '2026-03-21', '2026-09-05', '2026-09-12', '2026-09-19'], false];
        yield 'two dates' => [['2026-10-03', '2026-10-10'], false];
        yield 'one date of two nights' => [['2026-10-03', '2026-10-03'], false];
    }

    public function testANightWithoutAKnownTimeOrOnAnotherDaySaysNothingOfEveryNight(): void
    {
        $weekly = [self::night('w', '2026-12-03T17:30:00', 'Europe/Prague'), self::night('w', '2026-12-10T17:30:00', 'Europe/Prague'), self::night('w', '2026-12-17T17:30:00', 'Europe/Prague')];
        self::assertSame(4, self::factsOf($weekly)->weekday, 'No canary.');

        self::assertNull(self::factsOf([...$weekly, self::night('w', '2026-12-24T11:00:00', 'Europe/Prague', timeKnown: false)])->weekday);
        self::assertNull(self::factsOf([...$weekly, self::night('w', '2026-12-26T17:30:00', 'Europe/Prague')])->weekday);
    }

    /**
     * @param list<array{week_id: string, starts_at: string, timezone: null|string, country: null|string, series_country: null|string, time_known: bool, place: null|string}> $nights
     */
    private static function factsOf(array $nights): LeagueSeasonFacts
    {
        return LeagueSeasonFacts::fromRows([['id' => 'w', 'starts_on' => null]], $nights, teams: 0, divisions: 0, teamsInTables: 0);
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
