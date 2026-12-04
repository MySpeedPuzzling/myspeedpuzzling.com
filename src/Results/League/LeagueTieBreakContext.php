<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * What a tie-break sees besides the two rows (J20): the division's weeks in order (latest week), every row of the
 * division with its cells (most week wins, head-to-head) and the direction of the scoring mode.
 */
readonly final class LeagueTieBreakContext
{
    /**
     * @param list<string> $weekIds the league's weeks in their order
     * @param list<LeagueRow> $rows the division's rows, before the tie-breaks ordered them
     */
    public function __construct(
        public array $weekIds,
        public array $rows,
        public bool $lowerIsBetter,
        public null|string $divisionId = null,
    ) {
    }
}
