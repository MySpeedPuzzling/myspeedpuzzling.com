<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

final class LeagueWeekResponse
{
    public function __construct(
        public int $position,
        // null = "Week <position>"
        public null|string $label,
        public null|string $startsOn,
        // false = a week that never counts (e.g. an awards night)
        public bool $counts,
    ) {
    }
}
