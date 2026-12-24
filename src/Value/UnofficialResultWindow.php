<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;

/**
 * When a round takes unofficial results (docs/features/online-competitions/venue-parts.md §5 "Rules"): from the round's
 * end (RoundClock - the stop, or the time limit) for the round's days for sending in (OnlineRound::$unofficialDays,
 * 0 = never). Before the end nothing is offered and nothing is said about the round - its puzzle may still be secret to
 * others. A round whose clock never ran has no end, so it never takes one. The one rule: the venue's list of rounds
 * (GetUnofficialResultRounds) and RecordUnofficialResultHandler both ask it; the retention counts from closingMoment().
 */
final readonly class UnofficialResultWindow
{
    /**
     * The moment the window closes while it is open at $now - null when it is not open
     */
    public static function closesAt(CompetitionRound $round, OnlineRound $onlineRound, DateTimeImmutable $now): null|DateTimeImmutable
    {
        return self::fromColumns(
            $round->stopwatchStatus,
            $round->stopwatchStartedAt,
            $round->stopwatchStoppedAt,
            $round->minutesLimit ?? 0,
            $onlineRound->unofficialDays,
            $now,
            $onlineRound->extraMinutes,
        );
    }

    public static function fromColumns(
        null|string $stopwatchStatus,
        null|DateTimeImmutable $startedAt,
        null|DateTimeImmutable $stoppedAt,
        int $minutesLimit,
        int $days,
        DateTimeImmutable $now,
        null|int $extraMinutes = null,
    ): null|DateTimeImmutable {
        if ($days <= 0) {
            return null;
        }

        $closesAt = self::closingMoment($stopwatchStatus, $startedAt, $stoppedAt, $minutesLimit, $days, $now, $extraMinutes);

        if ($closesAt === null || $now >= $closesAt) {
            return null;
        }

        return $closesAt;
    }

    /**
     * The moment the window closes (or closed) - the round's end plus its days (0 days = the end itself); null while the
     * round has not ended (never run, running, in its extra time - docs/features/online-competitions/extra-time.md - or
     * Reset): a round with extra time ends when that does. The retention of unofficial results counts from it
     * (PruneUnofficialResultsHandler).
     */
    public static function closingMoment(
        null|string $stopwatchStatus,
        null|DateTimeImmutable $startedAt,
        null|DateTimeImmutable $stoppedAt,
        int $minutesLimit,
        int $days,
        DateTimeImmutable $now,
        null|int $extraMinutes = null,
    ): null|DateTimeImmutable {
        $clock = RoundClock::fromStopwatch($stopwatchStatus, $startedAt, $stoppedAt, $minutesLimit, $now, $extraMinutes);
        $endMs = $clock->finalEndsAtMs();

        if ($clock->isOverForEverybody() === false || $endMs === null) {
            return null;
        }

        $closesAtMs = $endMs + max(0, $days) * 86_400_000;

        return new DateTimeImmutable('@' . intdiv($closesAtMs, 1000))->setTimezone(new DateTimeZone('UTC'));
    }
}
