<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PreviouslyOwned;

/**
 * What a sale did to the seller's collections (docs/features/collections/home-collection/README.md "Selling and
 * swapping") - the answer of MarkPuzzleAsSoldOrSwappedHandler, so the page the dialog was opened on shows it: a card
 * that stays with one copy less, a card that goes, or nothing at all. Of a whole box it is one answer for all its puzzles.
 */
readonly final class SaleAtHome
{
    public const string NOT_OWNED = 'not_owned';
    public const string ONE_COPY_LESS = 'one_copy_less';
    public const string REMOVED = 'removed';
    public const string KEPT = 'kept';
    // Of a box: the last copies are gone, of others one copy less is there
    public const string REMOVED_AND_COPY = 'removed_and_copy';

    /**
     * @param self::NOT_OWNED|self::ONE_COPY_LESS|self::REMOVED|self::KEPT|self::REMOVED_AND_COPY $outcome
     * @param int $copiesLeft how many the player owns now (max over their items of the puzzle; 0 = none)
     * @param array<string, int> $copiesOfItems the items that stay, keyed by collection item id, with their copies now
     */
    public function __construct(
        public string $outcome,
        public int $copiesLeft = 0,
        public array $copiesOfItems = [],
        public bool $ofBox = false,
    ) {
    }

    /**
     * @param list<self> $ofPuzzles what became of each puzzle of the box
     */
    public static function ofBox(array $ofPuzzles): self
    {
        $outcomes = array_map(static fn (self $one): string => $one->outcome, $ofPuzzles);
        $isRemoved = in_array(self::REMOVED, $outcomes, true);
        $isLess = in_array(self::ONE_COPY_LESS, $outcomes, true);

        return new self(match (true) {
            $isRemoved && $isLess => self::REMOVED_AND_COPY,
            $isRemoved => self::REMOVED,
            $isLess => self::ONE_COPY_LESS,
            in_array(self::KEPT, $outcomes, true) => self::KEPT,
            default => self::NOT_OWNED,
        }, copiesOfItems: array_merge(...array_map(static fn (self $one): array => $one->copiesOfItems, $ofPuzzles)), ofBox: true);
    }

    /**
     * The key of the sentence for the seller. A box says no number: it could tell that a hidden puzzle left too
     */
    public function words(): string
    {
        return ($this->ofBox ? 'puzzle_box.offer.sold.' : 'previously_owned.sold.') . $this->outcome;
    }

    public function puzzleStays(): bool
    {
        return $this->outcome === self::ONE_COPY_LESS || $this->outcome === self::KEPT;
    }
}
