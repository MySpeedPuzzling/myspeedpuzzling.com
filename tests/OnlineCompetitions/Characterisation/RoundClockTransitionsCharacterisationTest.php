<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions\Characterisation;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\RoundStopwatchRefused;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundStopwatchRefusal;

/**
 * CHARACTERISATION - pins today (2026-12-09, before the join link streams of docs/features/online-competitions/
 * join-link.md) and must stay UNCHANGED through every later stream (contract §5).
 *
 * The round stopwatch of an online round as RoundClock reads it, through the entity's transitions the handlers use:
 * schedule ("Start in 10 s" / "Start at"), the countdown turning into running without a write, cancel, start now,
 * "End now" (rounded up to the next second), the time limit, and an ended round told to Reset.
 */
final class RoundClockTransitionsCharacterisationTest extends TestCase
{
    private const string NOW = '2026-12-20 18:00:00';
    private const int NOW_MS = 1_797_789_600_000;

    public function testAScheduledStartCountsDownThenRunsWithoutAWrite(): void
    {
        $round = self::round();
        $waiting = RoundClock::fromRound($round, self::at(self::NOW));
        self::assertSame(RoundClock::WAITING, $waiting->status);
        self::assertSame([null, null, null], [$waiting->startedAtMs, $waiting->stoppedAtMs, $waiting->endsAtMs]);

        $round->scheduleStopwatchStart(self::at('2026-12-20 18:00:10'), self::at(self::NOW), onlineTiming: true);
        self::assertSame('scheduled', $round->stopwatchStatus);

        $countdown = RoundClock::fromRound($round, self::at('2026-12-20 18:00:09.999'));
        self::assertSame(RoundClock::SCHEDULED, $countdown->status);
        self::assertTrue($countdown->isLive());
        self::assertSame(self::NOW_MS + 10_000, $countdown->startedAtMs);
        self::assertSame(self::NOW_MS + 10_000 + 3_600_000, $countdown->endsAtMs);
        self::assertNotSame($waiting->stateHash(), $countdown->stateHash());

        // The moment comes: running, nothing written - the hash stays (phones do not all refetch at once)
        $running = RoundClock::fromRound($round, self::at('2026-12-20 18:00:10'));
        self::assertSame(RoundClock::RUNNING, $running->status);
        self::assertSame($countdown->stateHash(), $running->stateHash());

        // The time limit passes: ended, still without a write
        $ended = RoundClock::fromRound($round, self::at('2026-12-20 19:00:10'));
        self::assertSame(RoundClock::ENDED, $ended->status);
        self::assertTrue($ended->hasEnded());
        self::assertSame($countdown->stateHash(), $ended->stateHash());
    }

    public function testACountdownCanBeCancelledOrMovedButNotAfterItsMoment(): void
    {
        $round = self::round();
        $waitingHash = RoundClock::fromRound($round, self::at(self::NOW))->stateHash();

        $round->scheduleStopwatchStart(self::at('2026-12-20 18:00:10'), self::at(self::NOW), onlineTiming: true);
        // Moved to a later moment
        $round->scheduleStopwatchStart(self::at('2026-12-20 18:05:00'), self::at('2026-12-20 18:00:05'), onlineTiming: true);
        self::assertSame(self::NOW_MS + 300_000, RoundClock::fromRound($round, self::at('2026-12-20 18:00:06'))->startedAtMs);

        $round->cancelScheduledStart(self::at('2026-12-20 18:01:00'));
        $cancelled = RoundClock::fromRound($round, self::at('2026-12-20 18:01:00'));
        self::assertSame(RoundClock::WAITING, $cancelled->status);
        self::assertSame($waitingHash, $cancelled->stateHash());
        self::assertNull($round->stopwatchStatus);

        $round->scheduleStopwatchStart(self::at('2026-12-20 18:10:00'), self::at('2026-12-20 18:02:00'), onlineTiming: true);
        $this->expectRefusal(RoundStopwatchRefusal::TooLateToCancel, fn () => $round->cancelScheduledStart(self::at('2026-12-20 18:10:01')));

        // A start in the past is refused
        $fresh = self::round();
        $this->expectRefusal(RoundStopwatchRefusal::StartInThePast, fn () => $fresh->scheduleStopwatchStart(self::at('2026-12-20 17:59:59'), self::at(self::NOW), onlineTiming: true));
    }

    public function testStartNowThenEndNowRoundedUpAndAnEndedRoundIsToldToReset(): void
    {
        $round = self::round();

        $round->startStopwatch(self::at('2026-12-20 18:00:00.700'), onlineTiming: true);
        $running = RoundClock::fromRound($round, self::at('2026-12-20 18:00:01'));
        self::assertSame(RoundClock::RUNNING, $running->status);
        // Stored on the whole second
        self::assertSame(self::NOW_MS, $running->startedAtMs);

        // "End now" at 18:30:39.926 - stored as 18:30:40, never before the click
        $round->endStopwatch(self::at('2026-12-20 18:30:39.926'));
        $ended = RoundClock::fromRound($round, self::at('2026-12-20 18:31:00'));
        self::assertSame(RoundClock::ENDED, $ended->status);
        self::assertSame(self::NOW_MS + 1_840_000, $ended->stoppedAtMs);
        self::assertSame(self::NOW_MS + 1_840_000, $ended->endsAtMs);
        self::assertNotSame($running->stateHash(), $ended->stateHash());

        $this->expectRefusal(RoundStopwatchRefusal::EndedUseReset, fn () => $round->startStopwatch(self::at('2026-12-20 18:32:00'), onlineTiming: true));
        $this->expectRefusal(RoundStopwatchRefusal::EndedUseReset, fn () => $round->scheduleStopwatchStart(self::at('2026-12-20 18:40:00'), self::at('2026-12-20 18:32:00'), onlineTiming: true));

        // Reset: waiting again
        $round->resetStopwatch();
        self::assertSame(RoundClock::WAITING, RoundClock::fromRound($round, self::at('2026-12-20 18:33:00'))->status);
    }

    public function testEndNowDuringACountdownCallsItOff(): void
    {
        $round = self::round();
        $round->scheduleStopwatchStart(self::at('2026-12-20 18:00:10'), self::at(self::NOW), onlineTiming: true);

        $round->endStopwatch(self::at('2026-12-20 18:00:05'));

        self::assertSame(RoundClock::WAITING, RoundClock::fromRound($round, self::at('2026-12-20 18:00:20'))->status);
        self::assertNull($round->stopwatchStatus);
    }

    /**
     * @param \Closure(): void $action
     */
    private function expectRefusal(RoundStopwatchRefusal $refusal, \Closure $action): void
    {
        try {
            $action();
            self::fail('Expected the refusal ' . $refusal->value);
        } catch (RoundStopwatchRefused $refused) {
            self::assertSame($refusal, $refused->reason);
        }
    }

    private static function at(string $moment): DateTimeImmutable
    {
        return new DateTimeImmutable($moment, new DateTimeZone('UTC'));
    }

    private static function round(): CompetitionRound
    {
        $competition = new Competition(
            id: Uuid::fromString('018d0050-0000-0000-0000-00000000c7a1'),
            name: 'Characterisation Cup',
            slug: null,
            shortcut: null,
            logo: null,
            description: null,
            link: null,
            registrationLink: null,
            resultsLink: null,
            location: null,
            locationCountryCode: null,
            dateFrom: null,
            dateTo: null,
            tag: null,
            isOnline: true,
        );

        return new CompetitionRound(
            id: Uuid::fromString('018d0050-0000-0000-0000-00000000c7a2'),
            competition: $competition,
            name: 'Round',
            minutesLimit: 60,
            startsAt: self::at(self::NOW),
        );
    }
}
