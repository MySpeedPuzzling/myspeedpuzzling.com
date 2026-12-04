<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A league team as the calculator sees it - never shown by its id.
 */
readonly final class LeagueEntrantInput
{
    public function __construct(
        public string $id,
        public string $name,
        public null|string $divisionId,
        public null|string $groupId,
    ) {
    }
}
