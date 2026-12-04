<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A league team as the calculator sees it - never shown by its id. `hiddenFromViewer` = every person of the team is hidden from this
 * viewer (blocklist - set by the reader per view): ranked like the others (the places stay), dropped from the shown rows
 * after ranking, skipped by each side's top 3 and the award lines before they are cut.
 */
readonly final class LeagueEntrantInput
{
    public function __construct(
        public string $id,
        public string $name,
        public null|string $divisionId,
        public null|string $groupId,
        public bool $hiddenFromViewer = false,
    ) {
    }
}
