<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\LeagueWizardNightTimeRefused;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardSeason;
use SpeedPuzzling\Web\Value\League\LeagueWizardCalendarWeek;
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
            LeagueWizardSeason::calendar(new DateTimeImmutable('2026-11-02'), 3),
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
            LeagueWizardSeason::calendar(new DateTimeImmutable('2026-11-02'), 1),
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
        $autumn = LeagueWizardSeason::nights(LeagueWizardSeason::calendar(new DateTimeImmutable('2026-10-26'), 2), [['weekday' => 1, 'startTime' => '19:00', 'timezone' => 'America/Chicago']]);
        self::assertSame([[0, 1, '2026-10-26', '2026-10-27 00:00'], [0, 2, '2026-11-02', '2026-11-03 01:00']], self::rows($autumn));

        $spring = LeagueWizardSeason::nights(LeagueWizardSeason::calendar(new DateTimeImmutable('2027-03-08'), 2), [['weekday' => 1, 'startTime' => '19:00', 'timezone' => 'America/Chicago']]);
        self::assertSame([[0, 1, '2027-03-08', '2027-03-09 01:00'], [0, 2, '2027-03-15', '2027-03-16 00:00']], self::rows($spring));

        // Prague enters summer time on 28 Mar 2027
        $prague = LeagueWizardSeason::nights(LeagueWizardSeason::calendar(new DateTimeImmutable('2027-03-22'), 2), [['weekday' => 2, 'startTime' => '18:00', 'timezone' => 'Europe/Prague']]);
        self::assertSame([[0, 1, '2027-03-23', '2027-03-23 17:00'], [0, 2, '2027-03-30', '2027-03-30 16:00']], self::rows($prague));
    }

    public function testASeasonCrossesTheNewYear(): void
    {
        // Weeks start on Monday 28 Dec: the Sunday place plays at the end of each week
        $nights = LeagueWizardSeason::nights(
            LeagueWizardSeason::calendar(new DateTimeImmutable('2026-12-28'), 3),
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
            LeagueWizardSeason::nights(LeagueWizardSeason::calendar(new DateTimeImmutable('2027-03-08'), 2), [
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

    /**
     * "The day changes" (RoundDay): the day picked for a week, else the week's first day with the day not known yet -
     * never a weekday made up for it
     */
    public function testAPlaceWhoseDayChangesPlaysOnThePickedDayElseItsWeekWithoutADay(): void
    {
        $nights = LeagueWizardSeason::nights(
            LeagueWizardSeason::calendar(new DateTimeImmutable('2026-11-02'), 3),
            [['weekday' => null, 'startTime' => '19:00', 'timezone' => 'America/Chicago', 'days' => ['2026-11-09' => new DateTimeImmutable('2026-11-12')]]],
        );

        self::assertSame([
            [0, 1, '2026-11-02', '2026-11-03 01:00'],
            [0, 2, '2026-11-12', '2026-11-13 01:00'],
            [0, 3, '2026-11-16', '2026-11-17 01:00'],
        ], self::rows($nights));
        self::assertSame([false, true, false], array_map(static fn (LeagueWizardNight $night): bool => $night->dayKnown, $nights));
    }

    public function testAWeekdayBeforeTheFirstDayFallsLaterInTheWeek(): void
    {
        // The season starts on a Wednesday: a Monday place plays on the following Monday, still week 1
        $first = new DateTimeImmutable('2026-11-04');

        self::assertSame('2026-11-09', LeagueWizardSeason::dayOf($first, 1)->format('Y-m-d'));
        self::assertSame('2026-11-04', LeagueWizardSeason::dayOf($first, 3)->format('Y-m-d'));
        self::assertSame('2026-11-16', LeagueWizardSeason::dayOf($first->modify('+7 days'), 1)->format('Y-m-d'));
    }

    public function testASkippedWeekHasNoNumberAndTheSeasonRunsOn(): void
    {
        // 6 weeks from Monday 18 January without the week of 8 February
        $calendar = LeagueWizardSeason::calendar(new DateTimeImmutable('2027-01-18'), 6, [new DateTimeImmutable('2027-02-08')]);

        self::assertSame([
            ['2027-01-18', 1],
            ['2027-01-25', 2],
            ['2027-02-01', 3],
            ['2027-02-08', null],
            ['2027-02-15', 4],
            ['2027-02-22', 5],
            ['2027-03-01', 6],
        ], self::calendarRows($calendar));

        $nights = LeagueWizardSeason::nights($calendar, [['weekday' => 2, 'startTime' => '18:00', 'timezone' => 'Europe/London']]);
        self::assertSame(['2027-01-19', '2027-01-26', '2027-02-02', '2027-02-16', '2027-02-23', '2027-03-02'], array_map(static fn (LeagueWizardNight $night): string => $night->day->format('Y-m-d'), $nights));
        self::assertSame([1, 2, 3, 4, 5, 6], array_map(static fn (LeagueWizardNight $night): int => $night->week, $nights));
    }

    public function testASkippedDayMeansItsWholeWeekAndOneOutsideTheSeasonNothing(): void
    {
        $first = new DateTimeImmutable('2027-01-18');

        // Any day of the week, the same week twice, two weeks in a row
        self::assertSame(
            [['2027-01-18', 1], ['2027-01-25', null], ['2027-02-01', null], ['2027-02-08', 2]],
            self::calendarRows(LeagueWizardSeason::calendar($first, 2, array_map(static fn (string $day): DateTimeImmutable => new DateTimeImmutable($day), ['2027-01-29', '2027-01-25', '2027-02-07']))),
        );
        // The first week, before and after the season
        self::assertSame(
            [['2027-01-18', 1], ['2027-01-25', 2]],
            self::calendarRows(LeagueWizardSeason::calendar($first, 2, array_map(static fn (string $day): DateTimeImmutable => new DateTimeImmutable($day), ['2027-01-20', '2027-01-11', '2026-12-01', '2027-02-01']))),
        );
    }

    /**
     * @param list<LeagueWizardCalendarWeek> $calendar
     * @return list<array{string, null|int}>
     */
    private static function calendarRows(array $calendar): array
    {
        return array_map(static fn (LeagueWizardCalendarWeek $week): array => [$week->startsOn->format('Y-m-d'), $week->week], $calendar);
    }
}
