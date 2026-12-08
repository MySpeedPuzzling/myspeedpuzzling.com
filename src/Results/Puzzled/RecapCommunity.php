<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

readonly final class RecapCommunity
{
    /**
     * @param list<RecapPodiumPuzzle> $podium
     */
    public function __construct(
        public int $puzzlers,
        public int $solves,
        public int $pieces,
        public array $podium,
    ) {
    }
}
