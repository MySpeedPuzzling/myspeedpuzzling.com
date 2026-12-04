<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueRoster;

/**
 * What a confirmed league roster did: the teams created and updated, the tickets of removed teams it skipped, and the
 * people added at the venues.
 */
readonly final class LeagueRosterImported
{
    /**
     * @param list<string> $skippedRemoved
     */
    public function __construct(
        public int $created,
        public int $updated,
        public array $skippedRemoved,
        public int $peopleAdded,
    ) {
    }
}
