<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\CountsAsSolve;
use SpeedPuzzling\Web\Query\IsRelayResult;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * Which results are a nice memory (docs/features/quiet-notices.md "A year ago today")? Asked when somebody is told, when the push
 * goes out and whenever the line is listed or counted - by jobs and workers too, so the reader is named here and never the viewer.
 *
 * A finished puzzle that knows its day, not waiting for verification, no share of a relay, no secret puzzle, and nobody in the pair
 * or team blocks the reader or is blocked by them: the page it opens names them all. A hidden result is no result yet.
 */
readonly final class YearAgoRules
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string $result alias of puzzle_solving_time
     * @param string $puzzle alias of its puzzle
     * @param string $readerId SQL, a parameter or a column
     */
    public function sqlIsNiceFor(string $result, string $puzzle, string $readerId): string
    {
        $now = "'{$this->clock->now()->format('Y-m-d H:i:s')}'";
        $isSolve = CountsAsSolve::condition($result);
        $knowsItsDay = DatePrecision::sqlExactDay($result);
        $notRelay = IsRelayResult::notRelay($result);
        $isSecret = PuzzleSecrecy::sqlSecret($puzzle, $now);
        $puzzlers = "({$result}.team::jsonb -> 'puzzlers')";

        return <<<SQL
{$result}.finished_at IS NOT NULL
    AND {$knowsItsDay}
    AND {$result}.suspicious = false
    AND {$isSolve}
    AND {$notRelay}
    AND NOT {$isSecret}
    AND ({$puzzle}.hide_until IS NULL OR {$puzzle}.hide_until <= {$now}::timestamp)
    AND NOT EXISTS (
        SELECT 1 FROM user_block year_ago_block
        WHERE (year_ago_block.blocker_id = {$readerId} AND (year_ago_block.blocked_id = {$result}.player_id OR {$puzzlers} @> jsonb_build_array(jsonb_build_object('player_id', year_ago_block.blocked_id))))
            OR (year_ago_block.blocked_id = {$readerId} AND (year_ago_block.blocker_id = {$result}.player_id OR {$puzzlers} @> jsonb_build_array(jsonb_build_object('player_id', year_ago_block.blocker_id))))
    )
SQL;
    }

    /**
     * One's own result: tracked by them, or they are one of its pair or team
     */
    public function sqlIsOf(string $result, string $readerId): string
    {
        return "({$result}.player_id = {$readerId} OR ({$result}.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', {$readerId})))";
    }
}
