<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A league team as the pages show it: the organiser's name, division and side, and the people of its kept cells
 * (deduplicated, masked). `removed` teams appear in the organiser view only.
 */
readonly final class LeagueViewTeam
{
    /**
     * @param list<LeagueViewPerson> $people
     */
    public function __construct(
        public string $id,
        public string $name,
        public null|string $divisionId,
        public null|string $groupId,
        public bool $removed = false,
        public array $people = [],
    ) {
    }
}
