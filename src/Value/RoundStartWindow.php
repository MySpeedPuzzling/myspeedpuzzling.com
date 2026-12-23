<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Whether a round is still ahead for somebody who takes or gives back a place in it by themselves
 * (docs/features/competitions-management/registration.md "Per round"): until its stopwatch or its start; without a known
 * time until its day is over, without a known day until its week is. One rule for CompetitionRound and the pages' queries.
 */
final readonly class RoundStartWindow
{
    public static function isAhead(
        DateTimeImmutable $now,
        DateTimeImmutable $startsAt,
        bool $startTimeKnown,
        bool $dayKnown,
        string $timezone,
        null|string $stopwatchStatus,
        null|DateTimeImmutable $stopwatchStartedAt,
    ): bool {
        if (RoundStopwatchStatus::hasStarted($stopwatchStatus, $stopwatchStartedAt, $now)) {
            return false;
        }

        if ($startTimeKnown && $dayKnown) {
            return $now < $startsAt;
        }

        $lastDay = RoundDay::latestStart($startsAt, $dayKnown)->setTimezone(new DateTimeZone($timezone));

        return $now < $lastDay->setTime(0, 0)->modify('+1 day');
    }
}
