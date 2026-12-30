<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;

/**
 * A league that holds a round of an event - the way from the event's organiser pages to the league and to its table.
 */
readonly final class LeagueOfEvent
{
    public function __construct(
        public string $id,
        public string $name,
        public LeagueSeasonWord $seasonWord,
    ) {
    }
}
