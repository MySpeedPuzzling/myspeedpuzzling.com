<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

final class LeagueRowResponse
{
    /** @var array<LeaguePersonResponse> */
    public array $people;

    /** @var array<LeagueCellResponse> */
    public array $cells;

    /**
     * @param array<LeaguePersonResponse> $people
     * @param array<LeagueCellResponse> $cells
     */
    public function __construct(
        // null = not ranked (not enough weeks yet), listed after the ranked teams
        public null|int $rank,
        public bool $complete,
        public string $name,
        public null|string $side,
        array $people,
        public null|int $total,
        public null|string $totalText,
        public int $played,
        public int $kept,
        array $cells,
    ) {
        $this->people = $people;
        $this->cells = $cells;
    }
}
