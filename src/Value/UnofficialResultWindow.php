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
 * (GetUnofficialResultRounds) and SendUnofficialResultHandler both ask it.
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
        );
    }

    public static function fromColumns(
        null|string $stopwatchStatus,
        null|DateTimeImmutable $startedAt,
        null|DateTimeImmutable $stoppedAt,
        int $minutesLimit,
        int $days,
        DateTimeImmutable $now,
    ): null|DateTimeImmutable {
        if ($days <= 0) {
            return null;
        }

        $clock = RoundClock::fromStopwatch($stopwatchStatus, $startedAt, $stoppedAt, $minutesLimit, $now);

        if ($clock->hasEnded() === false || $clock->endsAtMs === null) {
            return null;
        }

        $closesAtMs = $clock->endsAtMs + $days * 86_400_000;

        if (RoundClock::milliseconds($now) >= $closesAtMs) {
            return null;
        }

        return new DateTimeImmutable('@' . intdiv($closesAtMs, 1000))->setTimezone(new DateTimeZone('UTC'));
    }
}
