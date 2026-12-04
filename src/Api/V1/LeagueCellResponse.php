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
        public bool $withSubstitute,
        public bool $makeUp,
    ) {
    }
}
