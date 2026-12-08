<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

readonly final class RecapPodiumPuzzle
{
    public function __construct(
        public RecapPuzzle $puzzle,
        public int $players,
    ) {
    }
}
