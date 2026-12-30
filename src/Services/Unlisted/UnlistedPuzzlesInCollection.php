<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Unlisted;

use SpeedPuzzling\Web\Query\GetUnlistedPuzzles;
use SpeedPuzzling\Web\Results\OpenedCollection;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;

/**
 * The box "Unlisted puzzles" of a collection's page (docs/features/data-import/unlisted-puzzles.md "In a collection"): what
 * its owner put there and nobody else sees. **It takes no player id**: it asks for the signed-in player's own, and only on
 * their own page - never for a visitor, somebody the collection is shared with, a librarian or a team.
 *
 * These puzzles are beside the list, never in it: not in its number, filters, ticks, printed page, export or API.
 */
readonly final class UnlistedPuzzlesInCollection
{
    /** The first two are seen, the rest opens in the box; only more than these are behind a link to the whole list */
    private const int ROWS = 50;

    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private ViewerUnlistedPuzzles $viewerUnlistedPuzzles,
        private GetUnlistedPuzzles $getUnlistedPuzzles,
        private UnlistedPuzzlePictures $pictures,
    ) {
    }

    /**
     * Null: no box. A page with one answers `private, no-store` - it holds addresses of private pictures.
     *
     * @return null|array{total: int, puzzles: list<array{id: string, name: string, brandText: null|string, piecesCount: null|int, picture: null|string}>}
     */
    public function boxOf(OpenedCollection $opened): null|array
    {
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        // Nearly nobody has any: the remembered answer of the menu, no statement of its own
        if ($playerId === null || $opened->isOwn() === false || $opened->owner->playerId !== $playerId || $this->viewerUnlistedPuzzles->hasAny() === false) {
            return null;
        }

        $found = $this->getUnlistedPuzzles->inCollection($playerId, $opened->collection->collectionId, self::ROWS);

        if ($found['total'] === 0) {
            return null;
        }

        return [
            'total' => $found['total'],
            'puzzles' => array_map(fn (array $puzzle): array => [
                'id' => $puzzle['id'],
                'name' => $puzzle['name'],
                'brandText' => $puzzle['brandText'],
                'piecesCount' => $puzzle['piecesCount'],
                'picture' => $this->pictures->addressOf($puzzle['pictureThumbnailPath']),
            ], $found['puzzles']),
        ];
    }

    /**
     * Which of the signed-in player's own collections hold such a puzzle: deleting one leaves it on "Unlisted puzzles".
     *
     * @return list<string> collection ids
     */
    public function collectionsWithSome(): array
    {
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        return $playerId === null || $this->viewerUnlistedPuzzles->hasAny() === false ? [] : $this->getUnlistedPuzzles->collectionsWithSome($playerId);
    }
}
