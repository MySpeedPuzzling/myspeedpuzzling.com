<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineExtraTime;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Who is "in extra time" (docs/features/online-competitions/extra-time.md, Jan 2026-12-23): a finish after the limit; an
 * unfinished result when the puzzler did not stop within 2 minutes after it. Nothing without the setting.
 */
final class OnlineExtraTimeTest extends TestCase
{
    private const int START_MS = 1_794_333_600_000;
    private const int LIMIT_MS = self::START_MS + 2_700_000;

    public function testAStopWithinTwoMinutesCountsAsStoppingAtTheLimit(): void
    {
        $clock = self::clock(10);

        self::assertFalse(OnlineExtraTime::keptGoing($clock, self::LIMIT_MS - 5_000));
        self::assertFalse(OnlineExtraTime::keptGoing($clock, self::LIMIT_MS));
        self::assertFalse(OnlineExtraTime::keptGoing($clock, self::LIMIT_MS + 119_000), '1:59 after the limit = stopped at it');
        self::assertFalse(OnlineExtraTime::keptGoing($clock, self::LIMIT_MS + 120_000));
        self::assertTrue(OnlineExtraTime::keptGoing($clock, self::LIMIT_MS + 121_000), '2:01 after the limit = kept going');
        self::assertTrue(OnlineExtraTime::keptGoing($clock, null), 'Doing nothing means keeping going');
    }

    public function testNothingIsInExtraTimeWithoutTheSetting(): void
    {
        $clock = self::clock(null);

        self::assertFalse(OnlineExtraTime::keptGoing($clock, null));
        self::assertFalse(OnlineExtraTime::keptGoing($clock, self::LIMIT_MS + 600_000));
        self::assertFalse(OnlineExtraTime::finishedInExtraTime($clock, self::LIMIT_MS + 1_000));
    }

    public function testAFinishAfterTheLimitIsInExtraTime(): void
    {
        $clock = self::clock(10);

        self::assertFalse(OnlineExtraTime::finishedInExtraTime($clock, self::LIMIT_MS));
        self::assertTrue(OnlineExtraTime::finishedInExtraTime($clock, self::LIMIT_MS + 1_000));
        self::assertTrue(OnlineExtraTime::finishedInExtraTime($clock, self::LIMIT_MS + 600_000));
    }

    public function testTheStopIsTheLastStopNotTakenBackElseTheFirstPieces(): void
    {
        $stop = ['id' => '018d0050-0000-7000-8000-000000000001', 'type' => OnlineEventType::TimeUpStopped->value, 'client_ms' => self::LIMIT_MS + 30_000, 'payload' => []];
        $undo = ['id' => '018d0050-0000-7000-8000-000000000002', 'type' => OnlineEventType::TimeUpStoppedUndone->value, 'client_ms' => self::LIMIT_MS + 40_000, 'payload' => ['eventId' => '018d0050-0000-7000-8000-000000000001']];
        $later = ['id' => '018d0050-0000-7000-8000-000000000003', 'type' => OnlineEventType::TimeUpStopped->value, 'client_ms' => self::LIMIT_MS + 400_000, 'payload' => []];
        $pieces = ['id' => '018d0050-0000-7000-8000-000000000004', 'type' => OnlineEventType::TimeUpPieces->value, 'client_ms' => self::LIMIT_MS + 20_000, 'payload' => ['pieces' => 300]];
        $earlierRun = ['id' => '018d0050-0000-7000-8000-000000000005', 'type' => OnlineEventType::TimeUpStopped->value, 'client_ms' => self::START_MS - 60_000, 'payload' => []];

        self::assertSame(self::LIMIT_MS + 30_000, OnlineExtraTime::stopMomentMs([$stop], self::START_MS));
        self::assertNull(OnlineExtraTime::stopMomentMs([$stop, $undo], self::START_MS), 'A stop taken back is none');
        self::assertSame(self::LIMIT_MS + 400_000, OnlineExtraTime::stopMomentMs([$later, $stop, $undo], self::START_MS));
        self::assertSame(self::LIMIT_MS + 20_000, OnlineExtraTime::stopMomentMs([$pieces], self::START_MS), 'A page without the stop: the pieces report');
        self::assertSame(self::LIMIT_MS + 30_000, OnlineExtraTime::stopMomentMs([$pieces, $stop], self::START_MS));
        self::assertNull(OnlineExtraTime::stopMomentMs([$earlierRun], self::START_MS), 'An earlier run (before a Reset) does not count');
    }

    private static function clock(null|int $extraMinutes): RoundClock
    {
        return RoundClock::fromStopwatch(
            'running',
            new DateTimeImmutable('@' . intdiv(self::START_MS, 1000))->setTimezone(new DateTimeZone('UTC')),
            null,
            45,
            new DateTimeImmutable('@' . intdiv(self::LIMIT_MS + 3_600_000, 1000)),
            $extraMinutes,
        );
    }
}
