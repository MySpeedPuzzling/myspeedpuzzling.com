<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use DateTimeImmutable;

/**
 * A league week as the pages list it: `label` = the organiser's name of the week (null = the template's "Week N" from
 * `position`), its rounds by start.
 */
readonly final class LeagueViewWeek
{
    /**
     * @param list<LeagueViewRound> $rounds
     */
    public function __construct(
        public string $id,
        public int $position,
        public null|string $label,
        public null|DateTimeImmutable $startsOn,
        public bool $counts,
        public array $rounds,
    ) {
    }
}
