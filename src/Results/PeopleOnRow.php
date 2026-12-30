<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The people a row of a list names, for the search. The one place that says so: for the row itself (Twig: people_on_row()), for the
 * list's data (CollectionRowFacts::peopleOf()) and for a loan of a club that changes the row (_loan_changed_stream.html.twig).
 */
final class PeopleOnRow
{
    /**
     * @param null|UserPuzzleStatuses $ownerStatuses the owner's, as this viewer may read them (GetUserPuzzleStatuses::ofOwnerFor()): who has the puzzle, whose it is
     * @param null|WishlistAvailability $wishlistAvailability of the owner's own wishes: who could lend it
     * @param null|ClubLoan $clubLoan who borrowed it from the club and the note, for whoever lends
     * @param null|WhoAddedPuzzle $whoAdded who put it on the list, for whoever may know
     * @return list<null|string>
     */
    public static function of(
        string $puzzleId,
        null|UserPuzzleStatuses $ownerStatuses,
        null|WishlistAvailability $wishlistAvailability,
        null|ClubLoan $clubLoan,
        null|WhoAddedPuzzle $whoAdded,
    ): array {
        return [
            $ownerStatuses?->lentToNames[$puzzleId] ?? null,
            $ownerStatuses?->borrowedFromNames[$puzzleId] ?? null,
            ...($wishlistAvailability?->namesOn($puzzleId) ?? []),
            $clubLoan?->borrowerName,
            $clubLoan?->note,
            $whoAdded?->nameOnRow(),
        ];
    }
}
