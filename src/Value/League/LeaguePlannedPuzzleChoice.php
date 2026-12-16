<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * One place of the puzzle plan as SetLeaguePlannedPuzzles takes it: the team, its night and the puzzle the organiser
 * picked - null = empty the place.
 */
readonly final class LeaguePlannedPuzzleChoice
{
    public function __construct(
        public string $entrantId,
        public string $roundId,
        public null|string $puzzleId,
    ) {
    }
}
