<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What the rows of a collection say beside their puzzles, to this viewer (Services\ResolveCollectionRows). The rows and the
 * list's data (Services\CollectionListData) both read it here.
 */
readonly final class CollectionRowFacts
{
    /**
     * @param list<PuzzleBoxView> $fullBoxes
     * @param null|non-empty-array<string, true> $ownerSolved
     * @param null|non-empty-array<string, PlayerPuzzleTimes> $practiceTimes
     * @param array<string, ClubLoan> $clubLoans
     * @param list<string> $clubLent
     * @param array<string, int> $clubTimes
     */
    public function __construct(
        public bool $isOwn,
        // The organization's team, and a librarian of this very collection (O23): add, remove, lend, take back, edit the look
        public bool $isTeam,
        public bool $looksAfter,
        // Anybody else signed in asks the club to lend (O14)
        public bool $asksClub,
        // Boxes with every puzzle here: one card each (docs/features/multi-box/README.md "As built: part 4")
        public array $fullBoxes,
        // The owner's lists: the badges on every card, and the owner's own menu. None on an organization's collection (O13)
        public UserPuzzleStatuses $ownerStatuses,
        // A signed-in visitor's own lists: the wishlist heart that stands in for the owner's menu
        public null|UserPuzzleStatuses $viewerStatuses,
        // The owner's solves for somebody who may know them (CollectionOwnerSolves), null for everybody else and when there are none
        public null|array $ownerSolved,
        // A Practice list, for its owner - null also when nothing of it was ever tried
        public null|array $practiceTimes,
        // Of wishes: the offers, and for their owner who could lend and the own asks too (Services\ResolveWishlistAvailability)
        public null|WishlistAvailability $wishlistAvailability,
        // Who has what since when, and the note: for whoever records the return, never for a member or a guest (O24)
        public array $clubLoans,
        // What the club has lent out now: shown as lent out, not askable (O14)
        public array $clubLent,
        // How often the club gave each puzzle to somebody, for whoever lends (O28)
        public array $clubTimes,
        // Its rows name people to this viewer: the owner, whoever lends for the club, the chosen people, who read who added a puzzle, and
        // whoever reads a name on a loan (docs/features/collections/loan-names.md)
        public bool $namesPeople = false,
    ) {
    }

    /**
     * Of a list that is no collection ("Solved puzzles", "Unsolved puzzles", the wishlist), told to its owner: no boxes, nobody else's solves
     */
    public static function ofOwnList(UserPuzzleStatuses $statuses, null|WishlistAvailability $wishlistAvailability = null): self
    {
        return new self(
            isOwn: true,
            isTeam: false,
            looksAfter: false,
            asksClub: false,
            fullBoxes: [],
            ownerStatuses: $statuses,
            viewerStatuses: null,
            ownerSolved: null,
            practiceTimes: null,
            wishlistAvailability: $wishlistAvailability,
            clubLoans: [],
            clubLent: [],
            clubTimes: [],
            namesPeople: true,
        );
    }

    /**
     * Of the solved or the unsolved puzzles, for whoever may see them. A visitor's search is told of no loan, only of
     * the people a row names to them, as on somebody else's collection (docs/features/collections/loan-names.md)
     *
     * @param UserPuzzleStatuses $ownerStatuses the owner's as this viewer may read them (GetUserPuzzleStatuses::ofOwnerFor())
     */
    public static function ofLibraryList(OpenedLibraryList $opened, UserPuzzleStatuses $ownerStatuses): self
    {
        return $opened->isOwn() ? self::ofOwnList($ownerStatuses) : new self(
            isOwn: false,
            isTeam: false,
            looksAfter: false,
            asksClub: false,
            fullBoxes: [],
            ownerStatuses: $ownerStatuses,
            viewerStatuses: null,
            ownerSolved: null,
            practiceTimes: null,
            wishlistAvailability: null,
            clubLoans: [],
            clubLent: [],
            clubTimes: [],
            namesPeople: $ownerStatuses->namesPeople(),
        );
    }

    /**
     * Of somebody else's wishlist: its rows say what is offered to this viewer. Nothing of the owner's lists, not even the names on their
     * loans - and nothing of the viewer's own, which stands on no filter there
     */
    public static function ofWishesOfSomebodyElse(WishlistAvailability $offers): self
    {
        return new self(
            isOwn: false,
            isTeam: false,
            looksAfter: false,
            asksClub: false,
            fullBoxes: [],
            ownerStatuses: UserPuzzleStatuses::empty(),
            viewerStatuses: null,
            ownerSolved: null,
            practiceTimes: null,
            wishlistAvailability: $offers,
            clubLoans: [],
            clubLent: [],
            clubTimes: [],
        );
    }

    /**
     * The full boxes among these, each drawn as one card
     *
     * @param list<string> $boxIds
     * @return list<PuzzleBoxView>
     */
    public function boxesOf(array $boxIds): array
    {
        return array_values(array_filter($this->fullBoxes, static fn (PuzzleBoxView $box): bool => in_array($box->boxId, $boxIds, true)));
    }

    /**
     * "Solved" is the viewer's own: the owner's on their page, a visitor's on somebody else's, null for a guest
     */
    public function solvedStatuses(): null|UserPuzzleStatuses
    {
        return $this->isOwn ? $this->ownerStatuses : $this->viewerStatuses;
    }

    /**
     * The puzzles that are lent out, null = this viewer is not told
     *
     * @return null|array<string, true>
     */
    public function lent(): null|array
    {
        return match (true) {
            $this->looksAfter => array_fill_keys(array_keys($this->clubLoans), true),
            $this->isOwn => array_fill_keys($this->ownerStatuses->lent, true),
            $this->asksClub => array_fill_keys($this->clubLent, true),
            default => null,
        };
    }

    /**
     * The people the row names to this viewer, for the search
     *
     * @return list<null|string>
     */
    public function peopleOf(string $puzzleId, null|WhoAddedPuzzle $whoAdded = null): array
    {
        return PeopleOnRow::of(
            $puzzleId,
            $this->ownerStatuses,
            $this->isOwn ? $this->wishlistAvailability : null,
            $this->clubLoans[$puzzleId] ?? null,
            $whoAdded,
        );
    }

    /**
     * How many of a box are lent out - said to whoever lends them, never to somebody who asks
     */
    public function lentInBox(PuzzleBoxView $box): null|int
    {
        return $this->isOwn || $this->looksAfter
            ? count(array_intersect_key(array_fill_keys($box->puzzleIds(), true), $this->lent() ?? []))
            : null;
    }
}
