<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Results\OpenedLibraryList;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\LibraryList;

/**
 * The gate of "Solved puzzles", "Unsolved puzzles" and the wishlist, as OpenCollection is of a collection: is their owner there for this viewer, and
 * may the viewer see the list. The page, the answers it fetches (list data, rows) and the list on paper all ask here, so none of them
 * can tell more than the page.
 */
readonly final class OpenLibraryList
{
    public function __construct(
        private GetPlayerProfile $getPlayerProfile,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * @throws PlayerNotFound Its owner is not there for this viewer
     */
    public function of(LibraryList $list, string $playerId): OpenedLibraryList
    {
        return self::opened($list, $this->getPlayerProfile->byId($playerId), $this->retrieveLoggedUserProfile->getProfile());
    }

    /**
     * For the answers a page fetches: whatever the reason, somebody who may not see it gets the same nothing
     */
    public function forAnswer(LibraryList $list, string $playerId): null|OpenedLibraryList
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        try {
            $opened = self::opened($list, $viewer?->playerId === $playerId ? $viewer : $this->getPlayerProfile->byId($playerId), $viewer);
        } catch (PlayerNotFound) {
            return null;
        }

        return $opened->mayBeSeen ? $opened : null;
    }

    private static function opened(LibraryList $list, PlayerProfile $owner, null|PlayerProfile $viewer): OpenedLibraryList
    {
        return new OpenedLibraryList(
            owner: $owner,
            viewer: $viewer,
            mayBeSeen: $list->visibilityOf($owner) === CollectionVisibility::Public || $viewer?->playerId === $owner->playerId,
        );
    }
}
