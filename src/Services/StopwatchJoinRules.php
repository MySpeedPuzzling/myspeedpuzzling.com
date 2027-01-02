<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;

/**
 * For whom somebody else's stopwatch is there (docs/features/stopwatch.md "Joining"). The page with "Join", the line in the bell
 * and the row on the shelf ask the same, so that none of them leads to a page that is not found
 */
final class StopwatchJoinRules
{
    /**
     * The same as StopwatchSameClock::mayBeJoined()
     *
     * @param string $startedAfter SQL of the moment HOURS_TO_JOIN ago
     * @param null|string $sameClock StopwatchSameClock::sqlIsOnFor() of the same stopwatch
     */
    public static function sqlCanBeJoined(string $stopwatch, string $startedAfter, null|string $sameClock): string
    {
        $each = StopwatchKind::Each->value;
        $notStarted = StopwatchStatus::NotStarted->value;

        $withItsOwnClock = "({$stopwatch}.kind = '{$each}' AND ({$stopwatch}.status = '{$notStarted}' OR ({$stopwatch}.laps->0->>'start')::timestamp > {$startedAfter}))";

        if ($sameClock === null) {
            return $withItsOwnClock;
        }

        $finished = StopwatchStatus::Finished->value;

        return "({$withItsOwnClock} OR ({$stopwatch}.kind <> '{$each}' AND {$stopwatch}.status <> '{$finished}' AND {$stopwatch}.countdown_seconds = 0 AND {$sameClock}))";
    }

    /**
     * Who is on its list and is not gone: as long as it can be joined, or they are in it. That one asks no switch
     *
     * @param null|string $sameClock as in sqlCanBeJoined()
     */
    public static function sqlIsThereFor(string $person, string $stopwatch, string $startedAfter, null|string $sameClock): string
    {
        $together = StopwatchKind::Together->value;

        return "({$person}.gone_at IS NULL AND (" . self::sqlCanBeJoined($stopwatch, $startedAfter, $sameClock) . " OR ({$person}.joined_at IS NOT NULL AND ({$person}.own_stopwatch_id IS NOT NULL OR {$stopwatch}.kind = '{$together}'))))";
    }

    /**
     * A block either way, also one an admin made, hides it
     */
    public static function sqlNoBlock(string $stopwatch, string $playerId): string
    {
        return <<<SQL
NOT EXISTS (
        SELECT 1
        FROM user_block
        WHERE (user_block.blocker_id = {$playerId} AND user_block.blocked_id = {$stopwatch}.player_id)
            OR (user_block.blocked_id = {$playerId} AND user_block.blocker_id = {$stopwatch}.player_id)
    )
SQL;
    }
}
