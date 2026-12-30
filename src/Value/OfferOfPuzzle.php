<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;

/**
 * A puzzle and one offer it is in, alone or in a box.
 */
readonly final class OfferOfPuzzle
{
    public function __construct(
        public Puzzle $puzzle,
        public SellSwapListItem $offer,
    ) {
    }
}
