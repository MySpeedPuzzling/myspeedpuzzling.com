<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The player's offer of this puzzle goes - of a whole box with every puzzle in it.
 */
readonly final class RemovePuzzleFromSellSwapList
{
    public function __construct(
        public string $playerId,
        public string $puzzleId,
        // The offer the player saw: with another one meanwhile, nothing goes
        public null|string $listingId = null,
    ) {
    }
}
