<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PreviouslyOwned;

/**
 * What a sale did to the seller's collections (docs/features/collections/home-collection/README.md "Selling and
 * swapping") - the answer of MarkPuzzleAsSoldOrSwappedHandler, so the page the dialog was opened on shows it: a card
 * that stays with one copy less, a card that goes, or nothing at all.
 */
readonly final class SaleAtHome
{
    public const string NOT_OWNED = 'not_owned';
    public const string ONE_COPY_LESS = 'one_copy_less';
    public const string REMOVED = 'removed';
    public const string KEPT = 'kept';

    /**
     * @param self::NOT_OWNED|self::ONE_COPY_LESS|self::REMOVED|self::KEPT $outcome
     * @param int $copiesLeft how many the player owns now (max over their items of the puzzle; 0 = none)
     * @param array<string, int> $copiesOfItems the items that stay, keyed by collection item id, with their copies now
     */
    public function __construct(
        public string $outcome,
        public int $copiesLeft = 0,
        public array $copiesOfItems = [],
    ) {
    }

    public function puzzleStays(): bool
    {
        return $this->outcome === self::ONE_COPY_LESS || $this->outcome === self::KEPT;
    }
}
