<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\CollectionVisibility;

/**
 * Which puzzles of a collection its owner has solved, for somebody else on the collection page ("Solved by Rodica" /
 * "Not solved by Rodica" and the card's marker - docs/features/collections/home-collection/README.md "Owner tools",
 * "Solved by the owner"). The one rule, and it reveals nothing new: the viewer already sees the collection (the
 * caller asked CollectionAccess) and may see the owner's "Solved puzzles" list -
 *
 * - that list is public (it can never be shared with chosen people - Player::changeSolvedPuzzlesVisibility()),
 * - the owner is not hidden from the viewer (PlayerProfile::$isPrivate is PrivateProfileAccess' answer for this
 *   viewer: a private owner only for a viewer on the allow list - stricter than the Solved puzzles page, which asks
 *   the list's setting only),
 * - no block either way: the viewer's own (HiddenPlayers - GetPlayerProfile::byId() already refused the page) and the
 *   owner's of the viewer (read by the same statement as the solves).
 *
 * The solves are exactly the rows that list shows this viewer (GetPlayerSolvedPuzzles::solvedAmongForViewer()).
 * Null = nothing about the owner's solves reaches the page: no chips, no marker, no data attribute. Costs at most one
 * statement - once the list's setting, the profile and the viewer's own blocks allow it (it also answers the owner's
 * block of the viewer, then null); none otherwise, none on the owner's own page (their own chips read their puzzle
 * statuses).
 */
final readonly class CollectionOwnerSolves
{
    public function __construct(
        private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    /**
     * @param list<string> $puzzleIds the collection's puzzles
     * @return null|array<string, true> puzzle id => true for the ones the owner solved
     */
    public function forViewer(PlayerProfile $owner, null|PlayerProfile $viewer, array $puzzleIds): null|array
    {
        if ($viewer !== null && strtolower($viewer->playerId) === strtolower($owner->playerId)) {
            return null;
        }

        if ($owner->solvedPuzzlesVisibility !== CollectionVisibility::Public) {
            return null;
        }

        if ($owner->isPrivate === true || $this->hiddenPlayers->isHidden($owner->playerId)) {
            return null;
        }

        return $this->getPlayerSolvedPuzzles->solvedAmongForViewer($owner->playerId, $viewer?->playerId, $puzzleIds);
    }
}
