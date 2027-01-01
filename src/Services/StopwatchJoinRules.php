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
     * The same as StopwatchKind::canBeJoined()
     *
     * @param string $startedAfter SQL of the moment HOURS_TO_JOIN ago
     */
    public static function sqlCanBeJoined(string $stopwatch, string $startedAfter): string
    {
        $each = StopwatchKind::Each->value;
        $notStarted = StopwatchStatus::NotStarted->value;

        return "({$stopwatch}.kind = '{$each}' AND ({$stopwatch}.status = '{$notStarted}' OR ({$stopwatch}.laps->0->>'start')::timestamp > {$startedAfter}))";
    }

    /**
     * Who is on its list and is not gone: as long as it can be joined, or they have their own clock in it
     */
    public static function sqlIsThereFor(string $person, string $stopwatch, string $startedAfter): string
    {
        return "({$person}.gone_at IS NULL AND (" . self::sqlCanBeJoined($stopwatch, $startedAfter) . " OR ({$person}.joined_at IS NOT NULL AND {$person}.own_stopwatch_id IS NOT NULL)))";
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
