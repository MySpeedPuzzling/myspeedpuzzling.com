<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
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
            [['weekday' => 1, 'startTime' => '19:00'], ['weekday' => 2, 'startTime' => '18:30']],
            'America/Chicago',
        );

        self::assertSame([
            [0, 1, '2026-11-02', '2026-11-03 01:00'],
            [1, 1, '2026-11-03', '2026-11-04 00:30'],
            [0, 2, '2026-11-09', '2026-11-10 01:00'],
            [1, 2, '2026-11-10', '2026-11-11 00:30'],
            [0, 3, '2026-11-16', '2026-11-17 01:00'],
            [1, 3, '2026-11-17', '2026-11-18 00:30'],
        ], array_map(static fn (LeagueWizardNight $night): array => [
            $night->place,
            $night->week,
            $night->day->format('Y-m-d'),
            $night->startsAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i'),
        ], $nights));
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
