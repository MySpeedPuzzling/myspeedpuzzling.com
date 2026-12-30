<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A result on one of the puzzles asked about that is the player's - or, not claimed yet, may be (GetOwnResultsOnPuzzles)
 */
readonly final class OwnResultOnPuzzle
{
    public function __construct(
        public string $puzzleId,
        public null|string $roundId,
        // Null for an unfinished one, one without a time, and one that waits to be shown
        public null|int $seconds,
        public null|int $piecesPlaced,
        // On their profile now - false: it waits to be shown, or it is an unclaimed one
        public bool $isShown,
        // From an organiser's sheet, nobody's yet
        public bool $isUnclaimed,
    ) {
    }

    /**
     * What an official result becomes on the profile: in its round, with its time or its pieces placed
     */
    public function isOnProfileAs(OwnOfficialTime $time): bool
    {
        return $this->isShown && $this->roundId === strtolower($time->round->id) && $this->hasResultOf($time);
    }

    public function hasResultOf(OwnOfficialTime $time): bool
    {
        return $time->seconds !== null
            ? $this->seconds === $time->seconds
            : $this->seconds === null && $this->piecesPlaced !== null && $this->piecesPlaced === $time->piecesPlaced;
    }
}
