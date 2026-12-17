<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;

readonly final class UserPuzzleStatuses
{
    /**
     * The solved and lent puzzles as keys - a collection page asks for each of up to 1,754 cards, a list scan per card
     * would be quadratic
     *
     * @var array<string, true>
     */
    private array $solvedLookup;

    /** @var array<string, true> */
    private array $lentLookup;

    /**
     * @param list<string> $solved
     * @param list<string> $wishlist
     * @param list<string> $unsolved
     * @param list<string> $collection The puzzles the player owns: in their main collection or another one that counts as owned (OwnedCollectionItem)
     * @param list<string> $borrowed
     * @param list<string> $lent
     * @param list<string> $sellSwap
     * @param array<string, string> $lentPuzzleIds Mapping puzzleId -> lentPuzzleId (for owned lent puzzles)
     * @param array<string, string> $borrowedPuzzleIds Mapping puzzleId -> lentPuzzleId (for borrowed puzzles)
     * @param array<string, array<string, string>> $puzzleCollections Mapping puzzleId -> [collectionId => collectionName] - every collection holding it, also the lists that do not count as owned: never ask it whether the player has the puzzle
     * @param array<string, string> $sellSwapItemIds Mapping puzzleId -> sellSwapListItemId
     * @param array<string, string> $lentToNames Mapping puzzleId -> holderName (who has the puzzle)
     * @param array<string, string> $borrowedFromNames Mapping puzzleId -> ownerName (who lent the puzzle)
     * @param array<string, string> $sellSwapTypes Mapping puzzleId -> listingType (sell, swap, both)
     * @param list<string> $sellSwapReserved List of puzzle IDs that are reserved
     * @param array<string, string> $sellSwapReservedNames Mapping puzzleId -> reservee player name
     * @param array<string, CollectionType> $collectionTypes Mapping collectionId -> its type, of the custom collections in $puzzleCollections
     */
    public function __construct(
        public array $solved,
        public array $wishlist,
        public array $unsolved,
        public array $collection,
        public array $borrowed,
        public array $lent,
        public array $sellSwap,
        public array $lentPuzzleIds = [],
        public array $borrowedPuzzleIds = [],
        public array $puzzleCollections = [],
        public array $sellSwapItemIds = [],
        public array $lentToNames = [],
        public array $borrowedFromNames = [],
        public array $sellSwapTypes = [],
        public array $sellSwapReserved = [],
        public array $sellSwapReservedNames = [],
        public array $collectionTypes = [],
    ) {
        $this->solvedLookup = array_fill_keys($solved, true);
        $this->lentLookup = array_fill_keys($lent, true);
    }

    public function isSolved(string $puzzleId): bool
    {
        return isset($this->solvedLookup[$puzzleId]);
    }

    public function isLent(string $puzzleId): bool
    {
        return isset($this->lentLookup[$puzzleId]);
    }

    /**
     * The type of a collection holding at least one puzzle - null for the main collection and where there is none (a
     * page that is no collection's). A card replaced by a stream knows its page by this id alone.
     */
    public function collectionType(null|string $collectionId): null|CollectionType
    {
        return $collectionId === null ? null : ($this->collectionTypes[$collectionId] ?? null);
    }

    /**
     * Is the page a list of puzzles the player does not (necessarily) have (OwnedCollectionItem)? Its menus offer no
     * lending and no selling.
     */
    public function isNotOwnedList(null|string $collectionId): bool
    {
        return OwnedCollectionItem::in($this->collectionType($collectionId)) === false;
    }

    public static function empty(): self
    {
        return new self(
            solved: [],
            wishlist: [],
            unsolved: [],
            collection: [],
            borrowed: [],
            lent: [],
            sellSwap: [],
        );
    }

    public function isEmpty(): bool
    {
        return $this->solved === []
            && $this->wishlist === []
            && $this->unsolved === []
            && $this->collection === []
            && $this->borrowed === []
            && $this->lent === []
            && $this->sellSwap === [];
    }
}
