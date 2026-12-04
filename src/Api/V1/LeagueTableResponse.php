<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

final class LeagueTableResponse
{
    /** @var array<LeagueRowResponse> */
    public array $rows;

    /**
     * @param array<LeagueRowResponse> $rows
     */
    public function __construct(
        // null = the league has no divisions
        public null|string $division,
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
