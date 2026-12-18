<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * One week of a team's row: `value` raw in the table's `format`, `value_text` formatted.
 */
final class LeagueCellResponse
{
    public function __construct(
        public int $week,
        // scored | dropped | missed | missed_scored | unfinished_without_limit | waiting | not_counted
        public string $status,
        public null|int $value,
        public null|string $valueText,
        public bool $dropped,
        public bool $playedTwice,
        // Played with a substitute (a league link or the result's own mark); on a missed week: the night played with a
        // substitute did not count (the league's rule)
        public bool $withSubstitute,
        // Played with somebody of the pair/team missing - it counts
        public bool $oneMissing,
        public bool $makeUp,
    ) {
    }
}
