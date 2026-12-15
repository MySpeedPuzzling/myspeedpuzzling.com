<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The player's last times on the puzzle, as v11 reads them (README "Candidate v11", RepeatRefinementModel) - one
 * definition for the daily fit (RepeatHistory, the same numbers by a window over its statement), the live readers and
 * the reconstruction:
 *
 * - recent: the mean ln seconds of their last COUNT solves of the puzzle before this one
 * - previous gap: the days between the last two of them
 *
 * The solves are the personal prediction's (solo, not suspicious, not unboxed, with seconds), strictly before the solve in
 * (solved, tracked), oldest first. No other player's time is read.
 */
final class RecentPuzzleTimes
{
    public const int COUNT = 3;

    /**
     * @param list<int> $seconds oldest first
     */
    public static function recentLog(array $seconds): null|float
    {
        $recent = array_slice($seconds, -self::COUNT);

        return $recent === [] ? null : array_sum(array_map(static fn (int $time): float => log(max(1, $time)), $recent)) / count($recent);
    }

    /**
     * Days between two moments of the insights order (Unix seconds of the wall time) - null without the earlier one.
     */
    public static function gapDays(null|float $earlier, null|float $later): null|float
    {
        return $earlier === null || $later === null ? null : ($later - $earlier) / 86400;
    }

    /**
     * A `timestamp without time zone` as the Unix seconds of its wall time - EXTRACT(EPOCH ...), whatever the PHP timezone.
     */
    public static function epoch(null|string $timestamp): null|float
    {
        return $timestamp === null ? null : (float) (new DateTimeImmutable($timestamp, new DateTimeZone('UTC')))->getTimestamp();
    }
}
