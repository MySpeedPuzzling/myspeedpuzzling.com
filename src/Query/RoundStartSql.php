<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Value\RoundStopwatchStatus;

/**
 * When a round starts for the people in it: a stopwatch counting down or running says it, not the schedule any more
 */
final class RoundStartSql
{
    public static function start(string $roundAlias): string
    {
        return sprintf('(CASE WHEN %s THEN %2$s.stopwatch_started_at ELSE %2$s.starts_at END)', self::clockIsSet($roundAlias), $roundAlias);
    }

    public static function isTimeKnown(string $roundAlias): string
    {
        return sprintf('(%s OR (%2$s.day_known AND %2$s.start_time_known))', self::clockIsSet($roundAlias), $roundAlias);
    }

    private static function clockIsSet(string $roundAlias): string
    {
        return sprintf("(%1\$s.stopwatch_started_at IS NOT NULL AND %1\$s.stopwatch_status IN ('%2\$s', '%3\$s'))", $roundAlias, RoundStopwatchStatus::SCHEDULED, RoundStopwatchStatus::RUNNING);
    }
}
