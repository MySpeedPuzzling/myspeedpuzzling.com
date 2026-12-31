<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The place of every row in a list of one puzzle's times, and how far it is behind (Services\PuzzleTimesList)
 */
final readonly class PuzzleTimesPlaces
{
    public function __construct(
        /** @var array<string, int> a row with the same time as the row above shares its rank */
        public array $ranks,
        /** The fastest time of the list: every other row shows its gap to it */
        public null|int $leaderTime,
        /** @var array<string, int> to the closest faster time, only where that is not the fastest one (the leader gap says it) */
        public array $gapsToFaster,
    ) {
    }
}
