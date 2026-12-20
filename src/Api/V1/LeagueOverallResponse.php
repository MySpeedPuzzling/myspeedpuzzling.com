<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * The table across a league's divisions (moving-divisions.md Part 3) - every team, each week's value as its division
 * scored it; a cell's `division` names the division it was earned in. `name` null = the default name ("Overall").
 */
final class LeagueOverallResponse
{
    /** @var array<LeagueRowResponse> */
    public array $rows;

    /**
     * @param array<LeagueRowResponse> $rows
     */
    public function __construct(
        public null|string $name,
        // first | last - its tab before or after the divisions' on the league's page
        public string $position,
        // whether the page shows each value's division under it
        public bool $marks,
        public bool $provisional,
        public int $weeksCounted,
        public int $weeksCounting,
        // the unit of every value and total: seconds | points | basis_points | count | hundredths
        public string $format,
        array $rows,
    ) {
        $this->rows = $rows;
    }
}
