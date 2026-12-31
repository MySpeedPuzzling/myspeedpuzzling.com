<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzleCardLines;
use SpeedPuzzling\Web\Value\Puzzler;

/**
 * What a player has on one puzzle, for its card (GetPuzzleCardTimes): the best times are those that count, one that waits
 * for verification stands apart
 */
readonly final class PuzzleCardTimes
{
    /**
     * @param list<Puzzler> $partners whoever the best time together was with (the pair's, else the team's), without the player
     */
    public function __construct(
        /** Every solve: alone and together, with a time and without */
        public int $solveCount = 0,
        public null|int $bestSoloSeconds = null,
        public null|int $bestPairSeconds = null,
        public null|int $bestTeamSeconds = null,
        public null|int $waitingSoloSeconds = null,
        public null|int $waitingGroupSeconds = null,
        public PuzzleCardLines $lines = PuzzleCardLines::One,
        public array $partners = [],
        /** People of an imported event result nobody has claimed yet: they have no name, the card says "+2" */
        public int $unclaimedPartners = 0,
    ) {
    }

    public function hasTime(): bool
    {
        return ($this->bestSoloSeconds ?? $this->bestPairSeconds ?? $this->bestTeamSeconds) !== null || $this->hasWaitingTime();
    }

    public function hasWaitingTime(): bool
    {
        return ($this->waitingSoloSeconds ?? $this->waitingGroupSeconds) !== null;
    }
}
