<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use Symfony\Component\Serializer\Attribute\Context;

/**
 * One week of a team's row: `value` raw in the table's `format`, `value_text` formatted.
 */
final class LeagueCellResponse
{
    public function __construct(
        public int $week,
        // scored | dropped | missed | missed_scored | unfinished_without_limit | waiting | not_counted | played_elsewhere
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
        // Divisions from the event: the division the week was played in, when not this table's (played_elsewhere, or a
        // value brought from another division); else left out (a league without it answers as before)
        #[Context(normalizationContext: ['skip_null_values' => true])]
        public null|string $division = null,
    ) {
    }
}
