<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\RoundResult;
use SpeedPuzzling\Web\Results\RoundResultPlayer;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundResultStatus;

/**
 * A stopwatch started before the schedule beats it on the pages asking "has it started / is it over"
 * (docs/features/competitions-management/spws-demo-ux-leftovers.md §8.4) - a late or future stopwatch changes nothing.
 */
final class EditionRoundDetailTest extends TestCase
{
    public function testAnEarlyStopwatchStartBeatsTheSchedule(): void
    {
        $now = new DateTimeImmutable('2026-11-24 12:00:00');
        $june = new DateTimeImmutable('2027-06-03 14:00:00');

        self::assertEquals($june, self::round($june, null)->startedAt($now), 'no stopwatch: the schedule');
        self::assertEquals(new DateTimeImmutable('2026-11-24 11:50:00'), self::round($june, new DateTimeImmutable('2026-11-24 11:50:00'))->startedAt($now), 'started early: running now');
        self::assertEquals($june, self::round($june, new DateTimeImmutable('2026-11-24 12:30:00'))->startedAt($now), 'a countdown still ahead: the schedule');

        $past = new DateTimeImmutable('2026-11-24 10:00:00');
        self::assertEquals($past, self::round($past, new DateTimeImmutable('2026-11-24 10:05:00'))->startedAt($now), 'started late: the schedule said started already');
    }

    /**
     * The round starts on 28 February at 20:00 in Toronto, which is already 1 March in UTC and in Prague
     */
    #[DataProvider('days')]
    public function testOnlyATimeOfAnotherDaySaysItsDay(null|string $stored, bool $says, DatePrecision $precision = DatePrecision::Day, bool $dayKnown = true): void
    {
        $round = self::round(new DateTimeImmutable('2027-03-01 01:00:00'), null, 'America/Toronto', $dayKnown);
        $result = new RoundResult(
            timeId: '018d0000-0000-0000-0000-000000000002',
            puzzleId: '018d0000-0000-0000-0000-000000000003',
            players: [new RoundResultPlayer(null, 'Anna', null, null, false, null, false)],
            status: RoundResultStatus::Finished,
            seconds: 3600,
            piecesPlaced: null,
            finishedLaterSeconds: null,
            finishedAt: $stored !== null ? new DateTimeImmutable($stored) : null,
            datePrecision: $precision,
        );

        self::assertSame($says, $round->saysDayOf($result));
    }

    /**
     * @return iterable<string, array{0: null|string, 1: bool, 2?: DatePrecision, 3?: bool}>
     */
    public static function days(): iterable
    {
        yield 'the day of the round' => ['2027-02-28 00:00:00', false];
        yield 'the day after, as a player in Prague has it' => ['2027-03-01 00:00:00', false];
        yield 'the day after, a moment of an older result' => ['2027-03-01 02:00:00', false];
        yield 'the day before' => ['2027-02-27 00:00:00', false];
        yield 'two days after' => ['2027-03-02 00:00:00', true];
        yield 'two days before' => ['2027-02-26 00:00:00', true];
        yield 'the same day a year later' => ['2028-02-28 00:00:00', true];
        yield 'only the month is known' => ['2027-02-01 00:00:00', true, DatePrecision::Month];
        yield 'only the year is known' => ['2027-01-01 00:00:00', true, DatePrecision::Year];
        yield 'the day of the round is not known' => ['2027-02-28 00:00:00', true, DatePrecision::Day, false];
        yield 'no day stored' => [null, false];
    }

    private static function round(
        DateTimeImmutable $startsAt,
        null|DateTimeImmutable $stopwatchStartedAt,
        string $timezone = 'UTC',
        bool $dayKnown = true,
    ): EditionRoundDetail {
        return new EditionRoundDetail(
            id: '018d0000-0000-0000-0000-000000000001',
            name: 'Round',
            startsAt: $startsAt,
            minutesLimit: 60,
            category: RoundCategory::Solo,
            badgeBackgroundColor: null,
            badgeTextColor: null,
            puzzles: [],
            color: '#000000',
            textColor: '#ffffff',
            timezone: $timezone,
            stopwatchStartedAt: $stopwatchStartedAt,
            dayKnown: $dayKnown,
        );
    }
}
