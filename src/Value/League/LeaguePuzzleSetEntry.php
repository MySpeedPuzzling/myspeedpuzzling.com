<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * One puzzle of a set as SetLeaguePuzzleSets takes it: whose set (a division, or null = the one set of the whole league)
 * and how many copies are on the tables of a night.
 */
readonly final class LeaguePuzzleSetEntry
{
    public function __construct(
        public null|string $divisionId,
        public string $puzzleId,
        public int $copies,
    ) {
    }
}
