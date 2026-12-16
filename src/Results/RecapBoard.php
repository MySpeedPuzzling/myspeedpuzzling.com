<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Where a solo time stands on its puzzle, for the result page after a save (docs/features/result-page.md): everybody's
 * best time as columns of a small chart, the closest faster player and the people the viewer follows. Built by
 * RecapBoardBuilder; loaded after the page in a frame of its own.
 */
readonly final class RecapBoard
{
    /**
     * @param list<RecapBoardColumn> $columns empty on a board too small for a chart
     * @param list<RecapBoardPerson> $people the player and those they follow, fastest first
     */
    public function __construct(
        public int $rank,
        public int $total,
        public int $seconds,
        // Players who took longer - the warm way to say a place in the lower half
        public int $slowerPlayers,
        // Seconds to the closest faster player, null for the fastest
        public null|int $secondsToNextPlace,
        public array $columns,
        public array $people,
    ) {
    }

    public function isUpperHalf(): bool
    {
        return $this->rank * 2 <= $this->total;
    }

    public function isFirstEver(): bool
    {
        return $this->total === 1;
    }
}
