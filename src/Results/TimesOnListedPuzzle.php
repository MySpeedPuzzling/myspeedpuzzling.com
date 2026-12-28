<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzleCardLines;

/**
 * What a player's own times say about one puzzle in a list of somebody else's results (GetTimesOnListedPuzzles)
 */
readonly final class TimesOnListedPuzzle
{
    public function __construct(
        /** Seconds, for "My time": as GetPlayerBestSoloTimes has it */
        public null|int $bestSolo,
        /** How high the player's box on the puzzle's card is */
        public PuzzleCardLines $cardLines,
    ) {
    }
}
