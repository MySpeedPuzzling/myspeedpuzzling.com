<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SoldSwappedItem;

/**
 * A sale just recorded and every puzzle that left with it: one, or all of a box.
 */
readonly final class SoldOffer
{
    /**
     * @param non-empty-list<Puzzle> $puzzles the sale's own first
     */
    public function __construct(
        public SoldSwappedItem $sale,
        public array $puzzles,
    ) {
    }
}
