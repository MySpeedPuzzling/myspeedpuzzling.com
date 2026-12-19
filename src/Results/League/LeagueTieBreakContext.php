<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * What a tie-break sees besides the two rows (J20): the division's weeks in order (latest week), every row of the
 * division with its cells (most week wins, head-to-head), the direction of the scoring mode and each row's solving
 * times (median time - carried here, not on the cells, so nothing a page, JSON or the API shows changes).
 */
readonly final class LeagueTieBreakContext
{
    /**
     * @param list<string> $weekIds the league's weeks in their order
     * @param list<LeagueRow> $rows the division's rows, before the tie-breaks ordered them
     * @param array<string, list<int>> $finishedTimes team id => the solving seconds of every finished result its row
     *     shows, in week order (dropped weeks too; a missed week, an unfinished result or one without a time left out)
     */
    public function __construct(
        public array $weekIds,
        public array $rows,
        public bool $lowerIsBetter,
        public null|string $divisionId = null,
        public array $finishedTimes = [],
    ) {
    }
}
