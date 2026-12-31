<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\BareCollectionItem;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\ItemContents;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use SpeedPuzzling\Web\Value\PuzzleCardLines;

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
     * @param list<string> $wishlist The built-in wishlist alone - "the player wishes for it" is isWished()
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
     * @param array<string, CollectionLook> $collectionLooks Mapping collectionId -> its look, the same collections
     * @param array<string, true> $organizationCollections The collections among them that belong to an organization: the club's puzzles, never the player's own (organization-collections.md)
     * @param array<string, true> $loansWithNote The lentPuzzleIds with a note: it is deleted at the return, so that asks first (docs/features/undo.md)
     * @param array<string, LoansTogether> $loansTogether Mapping lentPuzzleId -> the open loans of the same box with the same person, itself among them
     * @param null|array<string, array<string, ItemContents>> $itemContents Mapping puzzleId -> [collectionId => what goes with the item] - only the items that hold something, null = nobody asked
     * @param array<string, PuzzleCardLines> $puzzleCardLines Mapping puzzleId -> how high the player's box on its card is, of the puzzles with a time (puzzle_card())
     * @param array<string, true> $waitingTimes The puzzles with a time of theirs that waits for verification - the player's own statuses only
     * @param array<string, string> $sellSwapBoxes Mapping puzzleId -> the name of the box it is offered in, without those offered alone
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
        public array $collectionLooks = [],
        public array $organizationCollections = [],
        public null|array $itemContents = null,
        public array $loansWithNote = [],
        public array $puzzleCardLines = [],
        public array $loansTogether = [],
        public array $sellSwapBoxes = [],
        private array $waitingTimes = [],
    ) {
        $this->solvedLookup = array_fill_keys($solved, true);
        $this->lentLookup = array_fill_keys($lent, true);
    }

    public function isSolved(string $puzzleId): bool
    {
        return isset($this->solvedLookup[$puzzleId]);
    }

    /**
     * Told to the player alone: somebody else's statuses never say it
     */
    public function hasWaitingTime(string $puzzleId): bool
    {
        return isset($this->waitingTimes[$puzzleId]);
    }

    /**
     * The badges of the loans name somebody. Of somebody else's puzzles only whom this viewer may read (GetUserPuzzleStatuses::ofOwnerFor())
     */
    public function namesPeople(): bool
    {
        return $this->lentToNames !== [] || $this->borrowedFromNames !== [];
    }

    public function isLent(string $puzzleId): bool
    {
        return isset($this->lentLookup[$puzzleId]);
    }

    /**
     * How many of these puzzles, lent out or borrowed by the player, have a note on their loan
     *
     * @param list<string> $puzzleIds
     */
    public function loansWithNoteAmong(array $puzzleIds): int
    {
        return count(array_filter($puzzleIds, fn (string $puzzleId): bool => isset(
            $this->loansWithNote[$this->lentPuzzleIds[$puzzleId] ?? $this->borrowedPuzzleIds[$puzzleId] ?? ''],
        )));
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
     * The player wishes for the puzzle: on their built-in wishlist or on an open Wishlist collection (the PHP side of
     * Value\WishedPuzzle) - the badge. $wishlist alone is the built-in list: its heart and its menu item.
     */
    public function isWished(string $puzzleId): bool
    {
        if (in_array($puzzleId, $this->wishlist, true)) {
            return true;
        }

        foreach (array_keys($this->puzzleCollections[$puzzleId] ?? []) as $collectionId) {
            if (($this->collectionTypes[$collectionId] ?? null)?->countsAsWished() === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * On an Ordered list (open): the badge "Ordered" on the puzzle
     */
    public function isOrdered(string $puzzleId): bool
    {
        foreach (array_keys($this->puzzleCollections[$puzzleId] ?? []) as $collectionId) {
            if (($this->collectionTypes[$collectionId] ?? null) === CollectionType::Ordered) {
                return true;
            }
        }

        return false;
    }

    /**
     * The player's lists holding the puzzle that do not count as owned, other than Ordered and Wishlist (their badges say it): named
     * by name with their look, never "in your collection" (docs/features/collections/types-and-look.md)
     *
     * @return list<array{id: string, name: string, look: CollectionLook}>
     */
    public function listsOf(string $puzzleId): array
    {
        $lists = [];

        foreach ($this->puzzleCollections[$puzzleId] ?? [] as $collectionId => $name) {
            $type = $this->collectionTypes[$collectionId] ?? null;

            if ($type === null || $type === CollectionType::Ordered || $type->countsAsWished() || OwnedCollectionItem::in($type, isset($this->organizationCollections[$collectionId]))) {
                continue;
            }

            $lists[] = ['id' => (string) $collectionId, 'name' => $name, 'look' => $this->collectionLooks[$collectionId] ?? CollectionLook::of($type, null, null)];
        }

        return $lists;
    }

    /**
     * What would go with the puzzle when it leaves that collection. Null = nothing of the player's own.
     */
    public function contentsOf(string $puzzleId, string $collectionId): null|ItemContents
    {
        return $this->itemContents[$puzzleId][$collectionId] ?? null;
    }

    /**
     * May "Remove from X" do it at one tap, with Undo (BareCollectionItem)? The handler decides again.
     */
    public function leavesAtOnce(string $puzzleId, string $collectionId): bool
    {
        $type = $this->collectionType($collectionId);
        $ofOrganization = $this->isOfOrganization($collectionId);

        return $this->itemContents !== null && BareCollectionItem::leavesItsLineAtOnce(
            isOwned: OwnedCollectionItem::in($type, $ofOrganization),
            ofOrganization: $ofOrganization,
            isBare: isset($this->itemContents[$puzzleId][$collectionId]) === false,
            isForSale: in_array($puzzleId, $this->sellSwap, true),
            isLent: $this->isLent($puzzleId),
        );
    }

    public function isOfOrganization(string $collectionId): bool
    {
        return isset($this->organizationCollections[$collectionId]);
    }

    /**
     * Is the page a list of puzzles the player does not (necessarily) have (OwnedCollectionItem)? Its menus offer no
     * lending and no selling.
     */
    public function isNotOwnedList(null|string $collectionId): bool
    {
        return OwnedCollectionItem::in($this->collectionType($collectionId), $collectionId !== null && isset($this->organizationCollections[$collectionId])) === false;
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
