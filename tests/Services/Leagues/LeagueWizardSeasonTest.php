<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\LeagueWizardNightTimeRefused;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardSeason;
use SpeedPuzzling\Web\Value\League\LeagueWizardNight;

/**
 * The league wizard's calendar (creation-wizard.md "A league"): a week starts on the first week's day and lasts 7 days,
 * each place plays on the first day of its weekday inside the week, the start time is the place's local time.
 */
final class LeagueWizardSeasonTest extends TestCase
{
    public function testTwoPlacesOnMondayAndTuesdayShareTheirWeeks(): void
    {
        $nights = LeagueWizardSeason::nights(
            new DateTimeImmutable('2026-11-02'),
            3,
            [
                ['weekday' => 1, 'startTime' => '19:00', 'timezone' => 'America/Chicago'],
                ['weekday' => 2, 'startTime' => '18:30', 'timezone' => 'America/Chicago'],
            ],
        );

        self::assertSame([
            [0, 1, '2026-11-02', '2026-11-03 01:00'],
            [1, 1, '2026-11-03', '2026-11-04 00:30'],
            [0, 2, '2026-11-09', '2026-11-10 01:00'],
            [1, 2, '2026-11-10', '2026-11-11 00:30'],
            [0, 3, '2026-11-16', '2026-11-17 01:00'],
            [1, 3, '2026-11-17', '2026-11-18 00:30'],
        ], self::rows($nights));
    }

    public function testEachPlaceKeepsItsOwnZone(): void
    {
        // Chicago and Denver: the same 19:00 on the clock, an hour apart in UTC
        $nights = LeagueWizardSeason::nights(
            new DateTimeImmutable('2026-11-02'),
            1,
            [
                ['weekday' => 1, 'startTime' => '19:00', 'timezone' => 'America/Chicago'],
                ['weekday' => 1, 'startTime' => '19:00', 'timezone' => 'America/Denver'],
            ],
        );

        self::assertSame([
            [0, 1, '2026-11-02', '2026-11-03 01:00'],
            [1, 1, '2026-11-02', '2026-11-03 02:00'],
        ], self::rows($nights));
    }

    public function testTheLocalTimeStaysWhenTheClocksChange(): void
    {
        // Chicago leaves summer time on 1 Nov 2026 and enters it on 14 Mar 2027: 19:00 stays 19:00, UTC moves
        $autumn = LeagueWizardSeason::nights(new DateTimeImmutable('2026-10-26'), 2, [['weekday' => 1, 'startTime' => '19:00', 'timezone' => 'America/Chicago']]);
        self::assertSame([[0, 1, '2026-10-26', '2026-10-27 00:00'], [0, 2, '2026-11-02', '2026-11-03 01:00']], self::rows($autumn));

        $spring = LeagueWizardSeason::nights(new DateTimeImmutable('2027-03-08'), 2, [['weekday' => 1, 'startTime' => '19:00', 'timezone' => 'America/Chicago']]);
        self::assertSame([[0, 1, '2027-03-08', '2027-03-09 01:00'], [0, 2, '2027-03-15', '2027-03-16 00:00']], self::rows($spring));

        // Prague enters summer time on 28 Mar 2027
        $prague = LeagueWizardSeason::nights(new DateTimeImmutable('2027-03-22'), 2, [['weekday' => 2, 'startTime' => '18:00', 'timezone' => 'Europe/Prague']]);
        self::assertSame([[0, 1, '2027-03-23', '2027-03-23 17:00'], [0, 2, '2027-03-30', '2027-03-30 16:00']], self::rows($prague));
    }

    public function testASeasonCrossesTheNewYear(): void
    {
        // Weeks start on Monday 28 Dec: the Sunday place plays at the end of each week
        $nights = LeagueWizardSeason::nights(
            new DateTimeImmutable('2026-12-28'),
            3,
            [
                ['weekday' => 7, 'startTime' => '18:00', 'timezone' => 'Europe/Prague'],
                ['weekday' => 1, 'startTime' => '19:00', 'timezone' => 'Europe/Prague'],
            ],
        );

        self::assertSame([
            [0, 1, '2027-01-03', '2027-01-03 17:00'],
            [1, 1, '2026-12-28', '2026-12-28 18:00'],
            [0, 2, '2027-01-10', '2027-01-10 17:00'],
            [1, 2, '2027-01-04', '2027-01-04 18:00'],
            [0, 3, '2027-01-17', '2027-01-17 17:00'],
            [1, 3, '2027-01-11', '2027-01-11 18:00'],
        ], self::rows($nights));
    }

    public function testAStartTimeTheClocksSkipIsRefused(): void
    {
        // 02:30 does not exist in Chicago on Sunday 14 Mar 2027 - said for the place and the day, never a 500
        try {
            LeagueWizardSeason::nights(new DateTimeImmutable('2027-03-08'), 2, [
                ['weekday' => 1, 'startTime' => '19:00', 'timezone' => 'America/Chicago'],
                ['weekday' => 7, 'startTime' => '02:30', 'timezone' => 'America/Chicago'],
            ]);
            self::fail('A skipped start time must be refused');
        } catch (LeagueWizardNightTimeRefused $refused) {
            self::assertSame(1, $refused->place);
            self::assertSame('2027-03-14', $refused->day->format('Y-m-d'));
        }
    }

    /**
     * @param list<LeagueWizardNight> $nights
     * @return list<array{int, int, string, string}>
     */
    private static function rows(array $nights): array
    {
        return array_map(static fn (LeagueWizardNight $night): array => [
            $night->place,
            $night->week,
            $night->day->format('Y-m-d'),
            $night->startsAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i'),
        ], $nights);
    }

    public function testAWeekdayBeforeTheFirstDayFallsLaterInTheWeek(): void
    {
        // The season starts on a Wednesday: a Monday place plays on the following Monday, still week 1
        $first = new DateTimeImmutable('2026-11-04');

        self::assertSame('2026-11-09', LeagueWizardSeason::dayOf($first, 1, 1)->format('Y-m-d'));
        self::assertSame('2026-11-04', LeagueWizardSeason::dayOf($first, 1, 3)->format('Y-m-d'));
        self::assertSame('2026-11-11', LeagueWizardSeason::weekStart($first, 2)->format('Y-m-d'));
        self::assertSame('2026-11-16', LeagueWizardSeason::dayOf($first, 2, 1)->format('Y-m-d'));
    }
}
