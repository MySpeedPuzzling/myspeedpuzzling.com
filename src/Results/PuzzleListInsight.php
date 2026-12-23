<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\PuzzleArtists;

readonly final class PuzzleListInsight
{
    public function __construct(
        public int $solvedTimes,
        public null|DifficultyTier $difficultyTier,
        // Orders the list by difficulty (members), finer than the tier
        public null|float $difficultyScore = null,
        // The puzzle's artists in order, empty for a secret one - the lists' artist filter (data-artists)
        public PuzzleArtists $artists = new PuzzleArtists(),
        // PuzzleOverview::$usualTimeSolo, the same rule
        public null|int $usualTimeSolo = null,
    ) {
    }
}
