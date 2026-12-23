<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use SpeedPuzzling\Web\Value\League\LeagueKind;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * A league its organiser may edit, as the organiser lists show it ("Your leagues", "Add these nights to my league").
 * `holdsEvent` = the league already holds a round of the event the list was asked for, `fitsEvent` = the event has nights of
 * the league's kind (solo / pairs / teams), or none at all yet.
 */
readonly final class ManagedLeague
{
    public function __construct(
        public string $id,
        public string $name,
        public RoundCategory $category,
        public bool $published,
        public string $homeKind,
        public string $homeId,
        public string $homeName,
        public int $weekCount,
        public int $teamCount,
        public bool $holdsEvent = false,
        public bool $fitsEvent = false,
        public LeagueKind $kind = LeagueKind::Season,
        // What one date of the season is called (moving-divisions.md Part 4)
        public LeagueSeasonWord $seasonWord = LeagueSeasonWord::Week,
        // Theirs as its manager (LeagueManager) only - not an organiser of its home
        public bool $managedOnly = false,
    ) {
    }
}
