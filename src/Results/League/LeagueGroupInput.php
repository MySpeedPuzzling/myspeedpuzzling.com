<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A league side (LeagueGroup, J12 - shown as "side").
 */
readonly final class LeagueGroupInput
{
    public function __construct(
        public string $id,
        public string $name,
    ) {
    }
}
