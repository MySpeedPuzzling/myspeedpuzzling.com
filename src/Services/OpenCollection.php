<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Results\OpenedCollection;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The gate of a collection: is it there, is its owner there for this viewer (a block between the two says no, and only here -
 * CollectionAccess::canView() lets everybody see a public collection), and may the viewer see it. The page and the answers it
 * fetches (list data, rows) all ask here, so none of them can tell more than the page.
 */
readonly final class OpenCollection
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private GetPlayerProfile $getPlayerProfile,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private CollectionAccess $collectionAccess,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws PlayerNotFound Its owner is not there for this viewer
     */
    public function byId(string $collectionId): OpenedCollection
    {
        $collection = $this->collectionRepository->get($collectionId);
        $owner = $this->getPlayerProfile->byId($collection->player->id->toString());
        $organization = $collection->organization;

        return new OpenedCollection(
            collection: new CollectionOverview(
                playerId: $owner->playerId,
                collectionId: $collection->id->toString(),
                name: $collection->name,
                description: $collection->description,
                visibility: $collection->visibility,
                type: $collection->type,
                icon: $collection->icon,
                color: $collection->color,
                organizationId: $organization?->id->toString(),
                organizationName: $organization?->name,
            ),
            owner: $owner,
            viewer: $this->retrieveLoggedUserProfile->getProfile(),
            organization: $organization,
            mayBeSeen: $this->collectionAccess->canView(
                $owner->playerId,
                $collection->id->toString(),
                $collection->visibility,
                $organization?->id->toString(),
                $organization?->isPubliclyVisible() ?? true,
            ),
        );
    }

    /**
     * The main collection: no row of its own, its look and visibility are the player's
     *
     * @throws PlayerNotFound
     */
    public function mainOf(string $playerId): OpenedCollection
    {
        $owner = $this->getPlayerProfile->byId($playerId);

        return new OpenedCollection(
            collection: new CollectionOverview(
                playerId: $owner->playerId,
                collectionId: null,
                name: $this->translator->trans('collections.system_name'),
                description: null,
                visibility: $owner->puzzleCollectionVisibility,
                icon: $owner->collectionIcon,
                color: $owner->collectionColor,
            ),
            owner: $owner,
            viewer: $this->retrieveLoggedUserProfile->getProfile(),
            organization: null,
            mayBeSeen: $this->collectionAccess->canView($owner->playerId, null, $owner->puzzleCollectionVisibility, organizationId: null, organizationIsPublic: true),
        );
    }

    /**
     * For the answers a page fetches: whatever the reason, somebody who may not see it gets the same nothing
     */
    public function forAnswer(null|string $collectionId, null|string $playerId): null|OpenedCollection
    {
        try {
            $opened = match (true) {
                $collectionId !== null => $this->byId($collectionId),
                $playerId !== null => $this->mainOf($playerId),
                default => null,
            };
        } catch (CollectionNotFound | PlayerNotFound) {
            return null;
        }

        return $opened?->mayBeSeen === true ? $opened : null;
    }
}
