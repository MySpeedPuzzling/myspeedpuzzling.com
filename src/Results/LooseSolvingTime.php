<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzlingType;

/**
 * A result of the signed-in player on a puzzle of an event, from its days and linked to no event
 * (GetLinkableSolvingTimes::likelyOnPuzzles())
 */
readonly final class LooseSolvingTime
{
    public function __construct(
        public string $puzzleId,
        public PuzzlingType $puzzlingType,
        public null|int $seconds,
    ) {
    }
}
