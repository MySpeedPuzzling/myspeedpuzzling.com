<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineExtraTime;
use SpeedPuzzling\Web\Value\OnlineTimeUpStop;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Who is "in extra time" (docs/features/online-competitions/extra-time.md, Jan 2026-12-23): a finish after the limit; an
 * unfinished result unless the puzzler said "I have not finished" within 2 minutes after it, told in time. Nothing without
 * the setting.
 */
final class OnlineExtraTimeTest extends TestCase
{
    private const int START_MS = 1_794_333_600_000;
    private const int LIMIT_MS = self::START_MS + 2_700_000;

    public function testAStopWithinTwoMinutesCountsAsStoppingAtTheLimit(): void
    {
        $clock = self::clock(10);

        self::assertFalse(OnlineExtraTime::keptGoing($clock, self::stop(self::LIMIT_MS - 5_000)));
        self::assertFalse(OnlineExtraTime::keptGoing($clock, self::stop(self::LIMIT_MS)));
        self::assertFalse(OnlineExtraTime::keptGoing($clock, self::stop(self::LIMIT_MS + 119_000)), '1:59 after the limit = stopped at it');
        self::assertFalse(OnlineExtraTime::keptGoing($clock, self::stop(self::LIMIT_MS + 120_000)));
        self::assertTrue(OnlineExtraTime::keptGoing($clock, self::stop(self::LIMIT_MS + 121_000)), '2:01 after the limit = kept going');
        self::assertTrue(OnlineExtraTime::keptGoing($clock, null), 'Doing nothing means keeping going');
    }

    /**
     * A stop that claims a moment inside the grace but reached the server more than 15 s later never counts as stopping
     * at the limit by itself (it waits for a host - OnlineLateReport)
     */
    public function testAStopToldLateIsNoStopAtTheLimit(): void
    {
        $clock = self::clock(10);

        self::assertFalse(OnlineExtraTime::keptGoing($clock, self::stop(self::LIMIT_MS + 10_000, receivedAtMs: self::LIMIT_MS + 25_000)));
        self::assertTrue(OnlineExtraTime::keptGoing($clock, self::stop(self::LIMIT_MS + 10_000, receivedAtMs: self::LIMIT_MS + 25_001)));
        self::assertTrue(OnlineExtraTime::keptGoing($clock, self::stop(self::LIMIT_MS + 10_000, receivedAtMs: self::LIMIT_MS + 600_000)), 'Backdated after 10 extra minutes');
    }

    public function testNothingIsInExtraTimeWithoutTheSetting(): void
    {
        $clock = self::clock(null);

        self::assertFalse(OnlineExtraTime::keptGoing($clock, null));
        self::assertFalse(OnlineExtraTime::keptGoing($clock, self::stop(self::LIMIT_MS + 600_000)));
        self::assertFalse(OnlineExtraTime::finishedInExtraTime($clock, self::LIMIT_MS + 1_000));
    }

    /**
     * The time a puzzler who kept going solved: to their stop that stands (kept between the limit and the extra time's
     * end), else to the extra time's end. A 45-minute limit + 10 minutes.
     */
    public function testTheTimeSolvedByKeepingGoing(): void
    {
        $clock = self::clock(10);

        self::assertSame(55 * 60, OnlineExtraTime::keptGoingSeconds($clock, null), 'No stop: to the extra time\'s end');
        self::assertSame(50 * 60, OnlineExtraTime::keptGoingSeconds($clock, self::stop(self::LIMIT_MS + 300_000)));
        self::assertSame(45 * 60 + 10, OnlineExtraTime::keptGoingSeconds($clock, self::stop(self::LIMIT_MS + 10_000, receivedAtMs: self::LIMIT_MS + 600_000)), 'A late stop: its own moment');
        self::assertSame(45 * 60, OnlineExtraTime::keptGoingSeconds($clock, self::stop(self::LIMIT_MS - 5_000)), 'Never before the limit');
        self::assertSame(55 * 60, OnlineExtraTime::keptGoingSeconds($clock, self::stop(self::LIMIT_MS + 900_000)), 'Never after the extra time');
        self::assertNull(OnlineExtraTime::keptGoingSeconds(self::clock(null), null), 'Without extra time nothing');
    }

    public function testAFinishAfterTheLimitIsInExtraTime(): void
    {
        $clock = self::clock(10);

        self::assertFalse(OnlineExtraTime::finishedInExtraTime($clock, self::LIMIT_MS));
        self::assertTrue(OnlineExtraTime::finishedInExtraTime($clock, self::LIMIT_MS + 1_000));
        self::assertTrue(OnlineExtraTime::finishedInExtraTime($clock, self::LIMIT_MS + 600_000));
    }

    /**
     * Only an explicit "I have not finished" is a stop: pieces alone - the ones the phone asks for when the extra time
     * runs out, inside the grace when the extra time is 2 minutes or less - never are
     */
    public function testTheStopIsTheLastStopNotTakenBackAndNeverThePieces(): void
    {
        $stop = self::event('018d0050-0000-7000-8000-000000000001', OnlineEventType::TimeUpStopped, self::LIMIT_MS + 30_000);
        $undo = self::event('018d0050-0000-7000-8000-000000000002', OnlineEventType::TimeUpStoppedUndone, self::LIMIT_MS + 40_000, ['eventId' => '018d0050-0000-7000-8000-000000000001']);
        $later = self::event('018d0050-0000-7000-8000-000000000003', OnlineEventType::TimeUpStopped, self::LIMIT_MS + 400_000);
        $pieces = self::event('018d0050-0000-7000-8000-000000000004', OnlineEventType::TimeUpPieces, self::LIMIT_MS + 20_000, ['pieces' => 300]);
        $earlierRun = self::event('018d0050-0000-7000-8000-000000000005', OnlineEventType::TimeUpStopped, self::START_MS - 60_000);

        self::assertSame(self::LIMIT_MS + 30_000, OnlineExtraTime::standingStop([$stop], self::START_MS)?->momentMs);
        self::assertNull(OnlineExtraTime::standingStop([$stop, $undo], self::START_MS), 'A stop taken back is none');
        self::assertSame(self::LIMIT_MS + 400_000, OnlineExtraTime::standingStop([$later, $stop, $undo], self::START_MS)?->momentMs);
        self::assertNull(OnlineExtraTime::standingStop([$pieces], self::START_MS), 'Pieces alone are no stop');
        self::assertNull(OnlineExtraTime::standingStop([$stop, $pieces, $undo], self::START_MS), 'Pieces sent before the undo do not stand in for it');
        self::assertNull(OnlineExtraTime::standingStop([$earlierRun], self::START_MS), 'An earlier run (before a Reset) does not count');

        // Two minutes of extra time: whoever kept going reports pieces when it runs out - inside the grace, still group 4
        $short = self::clock(2);
        $atTheEnd = self::event('018d0050-0000-7000-8000-000000000006', OnlineEventType::TimeUpPieces, self::LIMIT_MS + 120_000, ['pieces' => 300]);
        self::assertTrue(OnlineExtraTime::keptGoing($short, OnlineExtraTime::standingStop([$atTheEnd], self::START_MS)));
    }

    private static function stop(int $momentMs, null|int $receivedAtMs = null): OnlineTimeUpStop
    {
        return new OnlineTimeUpStop('018d0050-0000-7000-8000-000000000009', $momentMs, $receivedAtMs ?? $momentMs + 300);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{id: string, type: string, client_ms: int, received_at_ms: int, payload: array<string, mixed>}
     */
    private static function event(string $id, OnlineEventType $type, int $clientMs, array $payload = []): array
    {
        return ['id' => $id, 'type' => $type->value, 'client_ms' => $clientMs, 'received_at_ms' => $clientMs + 300, 'payload' => $payload];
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
